<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Controller;

use App\Api\Order\Repository\OrdersRepository;
use App\Api\Order\Search\CircuitBreaker\CircuitBreaker;
use App\Api\Order\Search\ManticoreClientInterface;
use App\Api\Order\Search\ManticoreUnavailable;
use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Idempotency\CreateOrderFingerprinter;
use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Tests\Fixtures\OrdersTestSchema;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Contracts\Service\ResetInterface;

/**
 * SOAP endpoint tests for POST /api/orders/soap. All requests run against a
 * dedicated test table (the kernel is booted with ORDERS_TABLE pointing at
 * it), so the real `orders` table is never written. Covers both operations'
 * success envelopes, the row effects, and every fault path: schema-gate
 * violations collected from the WSDL XSD (Client), non-finite xsd:double
 * values (INF/-INF/NaN decode to null through the typemap, like xsi:nil),
 * unknown id (Client), database errors (Server + HTTP 500) and malformed
 * XML (Client). Both SOAP versions (1.1 and 1.2) are exercised, including
 * their version-specific fault layouts. UpdateOrder is a full replacement:
 * requests carry every contract field and skipped fields fault. Date
 * elements decode through the SoapServer typemap to DateTimeImmutable and
 * serialize back to the XSD lexical forms (dates "Y-m-d", date-times
 * "Y-m-dTH:i:s"); storage keeps the MySQL lexical forms.
 *
 * CreateOrder is idempotent within the idempotency TTL: a duplicate payload
 * (including cosmetic transport variants) replays the original response
 * without inserting a second row or re-syncing the index, a differing
 * payload creates independently, and a duplicate of a failed attempt
 * proceeds as a fresh attempt.
 *
 * The Manticore client is overridden with a recording stub for every test,
 * so the best-effort write sync never contacts the real Manticore: syncs of
 * created/updated rows, the silent-failure contract, and the circuit breaker
 * skipping later writes are all covered here against the stub. The
 * idempotency pool is cleared per test: its filesystem cache dir survives
 * across kernel boots and stale entries would replay across tests.
 */
final class OrdersSoapEndpointTest extends WebTestCase
{
    private const TEST_TABLE = 'orders_soap_create_test';

    private const ENV_NS = 'urn:app:orders:soap:v1';

    private const ENV_NS_11 = 'http://schemas.xmlsoap.org/soap/envelope/';

    private const ENV_NS_12 = 'http://www.w3.org/2003/05/soap-envelope';

    private Connection $connection;

    private RecordingClient $manticore;

    private ArrayAdapter $breakerPool;

    protected function setUp(): void
    {
        $this->useTestTable();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `'.self::TEST_TABLE.'`');
        }
        $this->setTtl(5);
        $this->useDefaultTable();
        self::ensureKernelShutdown();
    }

    public function testCreateOrderStoresRowAndReturnsStoredOrder(): void
    {
        $client = $this->soapClient();
        $fields = OrdersTestSchema::fullRow();
        unset($fields['status'], $fields['user_id']);
        $fields['user_id'] = '42';

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', $fields));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        self::assertGreaterThan(0, (int) $this->value($order, 'id'));
        self::assertSame('a1', $this->value($order, 'hash'));
        self::assertSame('42', $this->value($order, 'user_id'));
        self::assertSame('client@example.com', $this->value($order, 'email'));
        self::assertSame('9.5', $this->value($order, 'delivery'));
        self::assertSame('2024-01-31', $this->value($order, 'delivery_time_min'));
        self::assertSame('2024-01-31T10:20:30', $this->value($order, 'pay_date_execution'), 'xs:dateTime values serialize back in the XSD lexical form.');
        self::assertSame('1', $this->value($order, 'status'), 'Omitted NOT NULL DEFAULT columns come back with the DB default.');
        self::assertNotEmpty($this->value($order, 'create_date'));

        $row = $this->rowById((int) $this->value($order, 'id'));
        self::assertSame('a1', $row['hash']);
        self::assertSame(42, $row['user_id']);
        self::assertSame(9.5, $row['delivery']);
        self::assertSame(1, $row['status']);
        self::assertSame('client@example.com', $row['email']);
        self::assertSame('2024-01-31 10:20:30', $row['pay_date_execution'], 'xs:dateTime input is stored in the MySQL lexical form.');
        self::assertIsString($row['create_date']);
    }

    public function testCreateOrderOmittedOptionalFieldsTakeDefaultsOrNull(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'min',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Minimal',
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        $id = (int) $this->value($order, 'id');

        $row = $this->rowById($id);
        self::assertSame(1, $row['status']);
        self::assertSame(0, $row['vat_type']);
        self::assertSame(1.0, $row['cur_rate']);
        self::assertSame('EUR', $row['currency']);
        self::assertSame('m', $row['measure']);
        self::assertSame(1, $row['step']);
        self::assertSame(0, $row['payment_euro']);
        self::assertNull($row['email']);
        self::assertNull($row['number']);
        self::assertNull($row['delivery_time_min']);
        self::assertNull($row['warehouse_data']);
    }

    public function testCreateOrderIsDeduplicatedWithinTtl(): void
    {
        $client = $this->soapClient();
        $envelope = $this->envelope('CreateOrderRequest', [
            'hash' => 'dup',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Same payload',
        ]);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertNoFault($client->getResponse()->getContent());
        $first = $this->orderElement($client->getResponse()->getContent());
        $firstId = (int) $this->value($first, 'id');

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertNoFault($client->getResponse()->getContent());
        $second = $this->orderElement($client->getResponse()->getContent());

        self::assertSame($firstId, (int) $this->value($second, 'id'), 'The duplicate is replayed with the original id.');
        self::assertSame($this->value($first, 'hash'), $this->value($second, 'hash'), 'The replay carries the original stored data.');
        self::assertSame($this->value($first, 'name'), $this->value($second, 'name'));
        self::assertSame($this->value($first, 'create_date'), $this->value($second, 'create_date'), 'The replay carries the original server-set create date.');
        self::assertSame(1, $this->rowCount(), 'Exactly one row is inserted.');
        self::assertCount(1, $this->manticore->replaced, 'No second search-index sync runs.');
    }

    public function testCreateOrderDifferingPayloadCreatesIndependently(): void
    {
        $client = $this->soapClient();
        $firstEnvelope = $this->envelope('CreateOrderRequest', [
            'hash' => 'diff',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'First payload',
        ]);
        $secondEnvelope = $this->envelope('CreateOrderRequest', [
            'hash' => 'diff',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Second payload',
        ]);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $firstEnvelope);
        $this->assertNoFault($client->getResponse()->getContent());
        $firstId = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $secondEnvelope);
        $this->assertNoFault($client->getResponse()->getContent());
        $secondId = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        self::assertGreaterThan($firstId, $secondId, 'A differing field value produces a new fingerprint and a new row.');
        self::assertSame(2, $this->rowCount());
        self::assertSame('Second payload', $this->value($this->orderElement($client->getResponse()->getContent()), 'name'));
    }

    public function testCosmeticTransportVariantsReplayTheSameResponse(): void
    {
        $client = $this->soapClient();
        $fields = [
            'hash' => 'cos',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Cosmetic order',
            'email' => 'cos@example.com',
            'delivery_time_min' => '2024-01-31',
        ];

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', $fields));
        $this->assertNoFault($client->getResponse()->getContent());
        $first = $this->orderElement($client->getResponse()->getContent());
        $firstId = (int) $this->value($first, 'id');

        // Same order content, different transport: a SOAP 1.2 envelope with
        // reformatted XML (indentation, extra whitespace, reordered envelope
        // attributes, leading/trailing document whitespace).
        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'application/soap+xml; charset=UTF-8'], $this->reformattedSoap12Envelope($fields));
        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());
        $second = $this->orderElement($client->getResponse()->getContent());

        self::assertSame($firstId, (int) $this->value($second, 'id'), 'Cosmetic transport differences map to the same fingerprint and are replayed.');
        self::assertSame($this->value($first, 'create_date'), $this->value($second, 'create_date'));
        self::assertSame('application/soap+xml', strtolower((string) strtok((string) $client->getResponse()->headers->get('Content-Type'), ';')), 'The replay answers in the request envelope version.');
        self::assertSame(1, $this->rowCount(), 'No second row for a cosmetic variant.');
        self::assertCount(1, $this->manticore->replaced, 'No second search-index sync for a cosmetic variant.');
    }

    public function testDuplicateOfFailedCreateIsAFreshAttempt(): void
    {
        $client = $this->soapClient();
        $envelope = $this->envelope('CreateOrderRequest', [
            'hash' => 'fail',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Fails first',
        ]);

        $this->connection->executeStatement('DROP TABLE `'.self::TEST_TABLE.'`');
        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertResponseStatusCodeSame(500);
        [$code] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Server', $code);

        // The first attempt faulted, so nothing was cached: after the table
        // is back, the duplicate proceeds as a fresh attempt.
        $this->connection->executeStatement(OrdersTestSchema::ddl(self::TEST_TABLE));
        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertSame('Fails first', $this->value($this->orderElement($client->getResponse()->getContent()), 'name'));
        self::assertSame(1, $this->rowCount(), 'The fresh attempt inserted exactly one row.');
    }

    public function testDuplicateOfInvalidRequestFaultsTheSameWay(): void
    {
        $client = $this->soapClient();
        $envelope = $this->envelope('CreateOrderRequest', [
            'hash' => 'inv',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
        ]);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertResponseStatusCodeSame(200);
        [$code] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertResponseStatusCodeSame(200);
        [$code] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code, 'A duplicate of an invalid request faults the same way again.');
        self::assertSame(0, $this->rowCount());
    }

    public function testRepeatedIdenticalUpdateOrderRequestsBehaveAsBefore(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();
        $envelope = $this->updateEnvelope((int) $seeded['id'], [
            'email' => 'new@example.com',
            'delivery_time_min' => '2024-02-29',
            'pay_type' => '1',
        ]);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertSame((string) $seeded['id'], $this->value($this->orderElement($client->getResponse()->getContent()), 'id'));
        self::assertSame($seeded['create_date'], $this->storedDateTime($this->value($this->orderElement($client->getResponse()->getContent()), 'create_date')));

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent(), 'The repeated update is processed as an update, not replayed or faulted.');
        $order = $this->orderElement($client->getResponse()->getContent());
        self::assertSame((string) $seeded['id'], $this->value($order, 'id'), 'UpdateOrder keeps its full-replacement semantics.');
        self::assertSame('new@example.com', $this->value($order, 'email'));
        self::assertSame($seeded['create_date'], $this->storedDateTime($this->value($order, 'create_date')), 'create_date is untouched by updates.');
        self::assertSame(1, $this->rowCount(), 'No second row, no replay: repeated updates just update.');
    }

    public function testSamePayloadAfterTtlExpiryCreatesANewRow(): void
    {
        $client = $this->soapClient();
        $fields = [
            'hash' => 'exp',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Expiring order',
            'delivery_time_min' => '2024-01-31',
        ];
        $envelope = $this->envelope('CreateOrderRequest', $fields);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        $this->assertNoFault($client->getResponse()->getContent());
        $firstId = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        // Age the cached response past the TTL instead of sleeping it out.
        $pool = self::getContainer()->get('app.create_order_idempotency.cache');
        \assert($pool instanceof CacheItemPoolInterface);
        $item = $pool->getItem((new CreateOrderFingerprinter())->fingerprint($this->idempotencyDto($fields)));
        self::assertTrue($item->isHit(), 'The first create cached its response.');
        $item->expiresAfter(-1);
        $pool->save($item);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        $this->assertNoFault($client->getResponse()->getContent(), 'After the TTL the payload is treated as a fresh create.');
        $secondId = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        self::assertGreaterThan($firstId, $secondId, 'A new row with a new id is inserted.');
        self::assertSame(2, $this->rowCount());
        self::assertCount(2, $this->manticore->replaced, 'The fresh create syncs the index again.');
    }

    public function testConcurrentDuplicateGivesUpWithRetryableServerFault(): void
    {
        $this->setTtl(1);
        $client = $this->soapClient();
        $fields = [
            'hash' => 'conc',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Contended order',
        ];
        $envelope = $this->envelope('CreateOrderRequest', $fields);

        // The first request is still in flight: the test holds its fingerprint
        // lock, exactly like a slower twin request would.
        $lockDir = (string) self::getContainer()->getParameter('kernel.cache_dir').'/lock';
        $holder = (new LockFactory(new FlockStore($lockDir)))->createLock('create_order_idempotency_'.(new CreateOrderFingerprinter())->fingerprint($this->idempotencyDto($fields)), 1);
        self::assertTrue($holder->acquire(false), 'The test acquired the fingerprint lock.');

        $started = microtime(true);
        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        $elapsed = microtime(true) - $started;

        self::assertResponseStatusCodeSame(500, 'A duplicate that waits past the TTL fails with a server fault.');
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Server', $code);
        self::assertSame('Duplicate order creation is already in progress, please retry shortly.', $message);
        self::assertSame(0, $this->rowCount(), 'The waiting request inserts nothing.');
        self::assertGreaterThanOrEqual(0.9, $elapsed, 'The duplicate waits for the TTL (the lock wait timeout).');
        self::assertLessThan(4.0, $elapsed, 'The duplicate gives up right after the TTL.');

        // Once the in-flight request is done, the retry is processed normally.
        $holder->release();
        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertSame(1, $this->rowCount());
    }

    public function testBrokenIdempotencyBackendDegradesToPlainProcessing(): void
    {
        // Lock backend with a directory that breaks after construction: every
        // acquire fails with a storage error. Cache backend that fails on
        // every read and write. Both are swapped in at boot (before the lazy
        // SOAP stack resolves them).
        $lockDir = sys_get_temp_dir().'/broken-idempotency-lock-'.uniqid('', true);
        mkdir($lockDir, 0o777, true);
        $brokenLockFactory = new LockFactory(new FlockStore($lockDir));
        rmdir($lockDir);

        $client = $this->soapClient(new BrokenIdempotencyPool(), $brokenLockFactory);

        $envelope = $this->envelope('CreateOrderRequest', [
            'hash' => 'brk',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Degraded order',
        ]);

        foreach ([0, 1] as $attempt) {
            $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
            self::assertResponseStatusCodeSame(200, 'A backend failure never affects the response.');
            $this->assertNoFault($client->getResponse()->getContent());
            self::assertSame('Degraded order', $this->value($this->orderElement($client->getResponse()->getContent()), 'name'));
            self::assertSame($attempt + 1, $this->rowCount(), 'Without a usable backend every request creates.');
        }

        self::assertSame(2, $this->rowCount(), 'Degraded mode performs no dedup.');
    }

    public function testCreateOrderMissingMandatoryFieldYieldsClientFaultWithoutInsert(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'h',
            'token' => 't',
            'pay_type' => '1',
            'locale' => 'en',
        ]));

        self::assertResponseStatusCodeSame(200);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
        self::assertStringContainsString('name', $message);
        self::assertSame(0, $this->rowCount());
    }

    public function testCreateOrderReportsEverySchemaViolationTogether(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'h',
            'token' => 't',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'n',
            'user_id' => 'abc',
            'email' => str_repeat('a', 101),
            'delivery_time_min' => '2024-02-30',
        ]));

        self::assertResponseStatusCodeSame(200);
        [, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertStringContainsString('user_id', $message);
        self::assertStringContainsString('email', $message);
        self::assertStringContainsString('delivery_time_min', $message);
        self::assertStringContainsString('not a valid value', $message, 'Invalid xsd:int lexical form is rejected by the schema gate.');
        self::assertSame(0, $this->rowCount());
    }

    public function testUpdateOrderReplacesAllFieldsAndRefreshesUpdateDate(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope((int) $seeded['id'], [
            'email' => 'new@example.com',
            'delivery_time_min' => '2024-02-29',
            'pay_type' => '1',
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        self::assertSame((string) $seeded['id'], $this->value($order, 'id'));
        self::assertSame('new@example.com', $this->value($order, 'email'));
        self::assertSame('2024-02-29', $this->value($order, 'delivery_time_min'));
        self::assertSame('1', $this->value($order, 'pay_type'));
        self::assertSame('2', $this->value($order, 'status'), 'Fields resubmitted with their current values are stored unchanged.');
        self::assertSame('A-10', $this->value($order, 'number'));
        self::assertSame($seeded['create_date'], $this->storedDateTime($this->value($order, 'create_date')), 'create_date is untouched by update.');
        self::assertNotSame('', $this->value($order, 'update_date'), 'update_date is refreshed by the server.');
        self::assertNotSame($seeded['update_date'], $this->storedDateTime($this->value($order, 'update_date')));

        $row = $this->rowById($seeded['id']);
        self::assertSame('new@example.com', $row['email']);
        self::assertSame('2024-02-29', $row['delivery_time_min']);
        self::assertSame(1, $row['pay_type']);
        self::assertSame('Order 1', $row['name']);
        self::assertSame($seeded['create_date'], $row['create_date']);
        self::assertIsString($row['update_date']);
    }

    public function testUpdateOrderExplicitNullClearsNullableColumn(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope((int) $seeded['id'], [
            'email' => null,
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        $email = $order->getElementsByTagNameNS(self::ENV_NS, 'email')->item(0);
        self::assertNotNull($email);
        self::assertSame('true', $email->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'), 'Cleared nullable columns come back as xsi:nil.');

        self::assertNull($this->rowById($seeded['id'])['email']);
        self::assertSame('A-10', $this->rowById($seeded['id'])['number'], 'Resubmitted fields keep their values.');
    }

    public function testUpdateOrderSkippedFieldYieldsClientFaultWithoutWrite(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();
        $fields = $this->updateFields((int) $seeded['id']);
        unset($fields['number'], $fields['email']);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('UpdateOrderRequest', $fields));

        self::assertResponseStatusCodeSame(200);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
        self::assertStringContainsString('number', $message, 'Updates cannot skip fields.');

        $row = $this->rowById($seeded['id']);
        self::assertSame('client@example.com', $row['email'], 'Nothing changed.');
        self::assertNull($row['update_date']);
    }

    public function testUpdateOrderMissingMandatoryFieldYieldsClientFaultWithoutWrite(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();
        $fields = $this->updateFields((int) $seeded['id']);
        unset($fields['locale']);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('UpdateOrderRequest', $fields));

        self::assertResponseStatusCodeSame(200);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
        self::assertStringContainsString('locale', $message);

        $row = $this->rowById($seeded['id']);
        self::assertSame('client@example.com', $row['email'], 'Nothing changed.');
        self::assertNull($row['update_date']);
    }

    public function testUpdateOrderNilOnNonNullableColumnYieldsClientFaultWithoutWrite(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope((int) $seeded['id'], [
            'status' => null,
        ]));

        self::assertResponseStatusCodeSame(200);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
        self::assertStringContainsString('status', $message);

        $row = $this->rowById($seeded['id']);
        self::assertSame(2, $row['status'], 'Nothing changed.');
        self::assertNull($row['update_date']);
    }

    public function testUpdateOrderUnknownIdYieldsNotFoundFaultWithoutChanges(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope(999999, [
            'email' => 'ghost@example.com',
        ]));

        self::assertResponseStatusCodeSame(200);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
        self::assertSame('order not found', $message);

        $row = $this->rowById($seeded['id']);
        self::assertSame('client@example.com', $row['email'], 'Nothing changed.');
        self::assertNull($row['update_date']);
    }

    public function testUpdateOrderTypeViolationYieldsClientFaultWithoutWrite(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope((int) $seeded['id'], [
            'email' => str_repeat('a', 101),
            'status' => 'letters',
        ]));

        self::assertResponseStatusCodeSame(200);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
        self::assertStringContainsString('email', $message);
        self::assertStringContainsString('status', $message);

        $row = $this->rowById($seeded['id']);
        self::assertSame('client@example.com', $row['email'], 'Rejected before any write.');
        self::assertSame(2, $row['status']);
        self::assertNull($row['update_date']);
    }

    public function testNonFiniteDoubleDecodesToNullLikeXsiNil(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'h',
            'token' => 't',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'n',
            'delivery' => 'INF',
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        $delivery = $order->getElementsByTagNameNS(self::ENV_NS, 'delivery')->item(0);
        self::assertNotNull($delivery);
        self::assertSame('true', $delivery->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'), 'INF decodes like xsi:nil and comes back as xsi:nil.');
        self::assertNull($this->rowById((int) $this->value($order, 'id'))['delivery']);
    }

    public function testSoap12CreateOrderAnswersWithSoap12Envelope(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'application/soap+xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'v12',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'SOAP 1.2 order',
        ], soap12: true));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertSame('application/soap+xml', strtolower((string) strtok((string) $client->getResponse()->headers->get('Content-Type'), ';')));

        $body = (string) $client->getResponse()->getContent();
        self::assertStringContainsString(self::ENV_NS_12, $body, 'A SOAP 1.2 request is answered with a SOAP 1.2 envelope.');

        $order = $this->orderElement($body);
        $id = (int) $this->value($order, 'id');
        $row = $this->rowById($id);
        self::assertSame('v12', $row['hash']);
        self::assertSame('SOAP 1.2 order', $row['name']);
    }

    public function testSoap12FaultUsesCodeValueAndReason(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'application/soap+xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'h',
            'token' => 't',
            'pay_type' => '1',
            'locale' => 'en',
        ], soap12: true));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('application/soap+xml', strtolower((string) strtok((string) $client->getResponse()->headers->get('Content-Type'), ';')));

        $body = (string) $client->getResponse()->getContent();
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($body), 'Fault responses must be valid XML.');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('env', self::ENV_NS_12);

        $fault = $xpath->query('//env:Fault')->item(0);
        self::assertNotNull($fault, "Expected a SOAP fault in:\n".$body);

        $code = $xpath->query('.//env:Code/env:Value', $fault)->item(0);
        $text = $xpath->query('.//env:Reason/env:Text', $fault)->item(0);
        self::assertNotNull($code);
        self::assertNotNull($text);
        self::assertSame('env:Sender', $code->textContent, 'Client faults map to the SOAP 1.2 Sender code.');
        self::assertStringContainsString('name', $text->textContent);
        self::assertSame(0, $this->rowCount());
    }

    public function testDatabaseFailureYieldsServerFaultWithHttp500(): void
    {
        $client = $this->soapClient();
        $this->connection->executeStatement('DROP TABLE `'.self::TEST_TABLE.'`');

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'h',
            'token' => 't',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'n',
        ]));

        self::assertResponseStatusCodeSame(500);
        [$code, $message] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Server', $code);
        self::assertStringNotContainsString('orders_soap_create_test', $message, 'Internals must not leak.');
        self::assertNotSame('', $message);
    }

    public function testMalformedXmlYieldsClientFault(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], 'this is not xml');

        self::assertResponseStatusCodeSame(200);
        [$code] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
    }

    public function testEmptyBodyYieldsClientFault(): void
    {
        $client = $this->soapClient();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], '');

        self::assertResponseStatusCodeSame(200);
        [$code] = $this->assertFault($client->getResponse()->getContent());
        self::assertSame('Client', $code);
    }

    public function testCreateOrderSyncsStoredRowIntoManticoreIndex(): void
    {
        $client = $this->soapClient();
        $fields = OrdersTestSchema::fullRow();
        unset($fields['status'], $fields['user_id']);
        $fields['user_id'] = '42';

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', $fields));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $id = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        self::assertCount(1, $this->manticore->replaced, 'Exactly one sync ran for the create.');
        self::assertSame('orders', $this->manticore->replaced[0]['table'], 'The row is pushed into the MANTICORE_TABLE table.');
        self::assertCount(1, $this->manticore->replaced[0]['rows']);
        $pushed = $this->manticore->replaced[0]['rows'][0];
        self::assertSame($id, $pushed['id']);
        self::assertSame('a1', $pushed['hash']);
        self::assertSame(42, $pushed['user_id'], 'The full stored row (DB shapes) is pushed.');
        self::assertSame('client@example.com', $pushed['email']);
    }

    public function testUpdateOrderSyncsUpdatedRowIntoManticoreIndex(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope((int) $seeded['id'], [
            'email' => 'new@example.com',
            'delivery_time_min' => '2024-02-29',
            'pay_type' => '1',
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        self::assertCount(1, $this->manticore->replaced, 'Exactly one sync ran for the update.');
        self::assertSame('orders', $this->manticore->replaced[0]['table']);
        self::assertCount(1, $this->manticore->replaced[0]['rows']);
        $pushed = $this->manticore->replaced[0]['rows'][0];
        self::assertSame((int) $seeded['id'], $pushed['id']);
        self::assertSame('new@example.com', $pushed['email'], 'The synced row carries the updated fields.');
        self::assertIsString($pushed['update_date'], 'The pushed row is the full stored row with the refreshed update date.');
    }

    public function testCreateOrderStillSucceedsWhenManticoreIsUnavailable(): void
    {
        $client = $this->soapClient();
        $this->manticore->fail = true;

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'down',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Manticore is down',
        ]));

        // A sync failure must not change the response.
        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());
        $order = $this->orderElement($client->getResponse()->getContent());
        $id = (int) $this->value($order, 'id');
        self::assertSame('down', $this->value($order, 'hash'), 'The normal success envelope still comes back.');
        self::assertSame(1, \count($this->manticore->replaced), 'The sync attempt happened.');
        self::assertSame('down', $this->rowById($id)['hash'], 'The order is stored regardless.');
    }

    public function testUpdateOrderStillSucceedsWhenManticoreIsUnavailable(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();
        $this->manticore->fail = true;

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->updateEnvelope((int) $seeded['id'], [
            'email' => 'unreachable@example.com',
        ]));

        self::assertResponseStatusCodeSame(200, 'A sync failure must not change the response.');
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertSame('unreachable@example.com', $this->value($this->orderElement($client->getResponse()->getContent()), 'email'));
        self::assertSame('unreachable@example.com', $this->rowById((int) $seeded['id'])['email'], 'The update is stored regardless.');
    }

    public function testCircuitOpensAfterThreeFailuresAndLaterWritesSkipTheClient(): void
    {
        $client = $this->soapClient();
        $this->manticore->fail = true;

        for ($i = 0; 4 > $i; ++$i) {
            $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
                'hash' => 'c'.$i,
                'token' => 'tok',
                'pay_type' => '1',
                'locale' => 'en',
                'name' => 'Breaker order '.$i,
            ]));
            self::assertResponseStatusCodeSame(200);
            // Every write still gets its success envelope.
            $this->assertNoFault($client->getResponse()->getContent());
        }

        self::assertCount(3, $this->manticore->replaced, 'Three consecutive failures open the circuit; the fourth write skips the client.');
        self::assertSame(4, $this->rowCount(), 'All four writes are stored.');
    }

    public function testSyncResumesAfterCooldownWithASuccessfulTrial(): void
    {
        $client = $this->soapClient();
        $this->manticore->fail = true;

        for ($i = 0; 3 > $i; ++$i) {
            $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
                'hash' => 'r'.$i,
                'token' => 'tok',
                'pay_type' => '1',
                'locale' => 'en',
                'name' => 'Resume order '.$i,
            ]));
            $this->assertNoFault($client->getResponse()->getContent());
        }
        self::assertCount(3, $this->manticore->replaced, 'Three consecutive failures opened the circuit.');
        self::assertSame('open', $this->breakerState()['status']);

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'r3',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Skipped by the open circuit',
        ]));
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertCount(3, $this->manticore->replaced, 'While open, writes skip the client entirely.');

        // Age the persisted breaker state instead of sleeping out the cooldown.
        $item = $this->breakerPool->getItem(CircuitBreaker::CACHE_KEY);
        $item->set(['status' => 'open', 'failures' => 3, 'opened_at' => time() - 31]);
        $this->breakerPool->save($item);

        $this->manticore->fail = false;
        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'r4',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Half-open trial',
        ]));
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertCount(4, $this->manticore->replaced, 'After the cooldown exactly one trial sync runs.');
        self::assertSame('r4', $this->manticore->replaced[3]['rows'][0]['hash'], 'The trial pushes the written row.');
        self::assertSame('closed', $this->breakerState()['status'], 'A successful trial closes the circuit.');

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('CreateOrderRequest', [
            'hash' => 'r5',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Closed again',
        ]));
        $this->assertNoFault($client->getResponse()->getContent());
        self::assertCount(5, $this->manticore->replaced, 'Syncing resumes normally after the closed trial.');
        self::assertSame(6, $this->rowCount());
    }

    /**
     * The persisted breaker state as the last request left it.
     *
     * @return array<string, mixed>
     */
    private function breakerState(): array
    {
        $state = $this->breakerPool->getItem(CircuitBreaker::CACHE_KEY)->get();
        self::assertIsArray($state);

        return $state;
    }

    /**
     * Boots the kernel with ORDERS_TABLE bound to the dedicated test table
     * and creates it, overriding the container's Manticore client with a
     * recording stub and the breaker with a fresh instance backed by
     * $this->breakerPool (so tests can age its persisted state), keeping the
     * sync path fully observable and off the real Manticore. The kernel must
     * not reboot between requests or the overrides would be lost; the SOAP
     * stack is wired lazily, so the overrides must be in place before the
     * first request. The idempotency pool is cleared per test (its
     * filesystem cache dir survives across kernel boots); tests that need a
     * broken idempotency backend pass replacement instances here — after
     * boot, the named services are already initialized and cannot be
     * replaced.
     */
    private function soapClient(
        ?CacheItemPoolInterface $idempotencyPool = null,
        ?LockFactory $idempotencyLockFactory = null,
    ): KernelBrowser {
        $this->useTestTable();
        $client = self::createClient();
        $client->disableReboot();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement(OrdersTestSchema::ddl(self::TEST_TABLE));

        $this->manticore = new RecordingClient();
        $this->breakerPool = new ArrayAdapter();
        self::getContainer()->set(ManticoreClientInterface::class, $this->manticore);
        self::getContainer()->set(CircuitBreaker::class, new CircuitBreaker($this->breakerPool, 3, 30));

        if (null !== $idempotencyPool) {
            self::getContainer()->set('app.create_order_idempotency.cache', $idempotencyPool);
        } else {
            // The idempotency pool persists on disk across kernel boots; clear
            // it so tests never replay entries left by a previous test.
            $idempotencyCache = self::getContainer()->get('app.create_order_idempotency.cache');
            \assert($idempotencyCache instanceof CacheItemPoolInterface);
            $idempotencyCache->clear();
        }

        if (null !== $idempotencyLockFactory) {
            self::getContainer()->set('app.create_order_idempotency.lock_factory', $idempotencyLockFactory);
        }

        return $client;
    }

    /**
     * Overrides IDEMPOTENCY_TTL for the next kernel boot (env vars are
     * resolved at runtime, so this must happen before createClient); tearDown
     * restores the default.
     */
    private function setTtl(int $ttl): void
    {
        putenv('IDEMPOTENCY_TTL='.$ttl);
        $_ENV['IDEMPOTENCY_TTL'] = (string) $ttl;
        $_SERVER['IDEMPOTENCY_TTL'] = (string) $ttl;
    }

    /**
     * The decoded CreateOrder DTO the SOAP stack would build from the given
     * request fields, for computing the fingerprint a payload maps to.
     *
     * @param array<string, string|null> $fields
     */
    private function idempotencyDto(array $fields): CreateOrderRequest
    {
        $request = new CreateOrderRequest();
        $request->hash = (string) $fields['hash'];
        $request->token = (string) $fields['token'];
        $request->pay_type = (int) $fields['pay_type'];
        $request->locale = (string) $fields['locale'];
        $request->name = (string) $fields['name'];
        if (isset($fields['email'])) {
            $request->email = (string) $fields['email'];
        }
        if (isset($fields['delivery_time_min'])) {
            $request->delivery_time_min = new StringableDateImmutable((string) $fields['delivery_time_min']);
        }

        return $request;
    }

    /**
     * Seeds one full order through the repository (same binding the endpoint
     * uses, thanks to the ORDERS_TABLE env override).
     *
     * @return array<string, int|float|string|null>
     */
    private function seedOrder(): array
    {
        $repository = new OrdersRepository($this->connection, self::TEST_TABLE);
        $stored = $repository->insert(OrdersTestSchema::fullRow());
        self::assertNull($stored['update_date']);

        return $stored;
    }

    /**
     * The full update field map: id + every contract column (updates are
     * full replacements), with per-field overrides. Unset a key to simulate
     * a skipped field.
     *
     * @param array<string, string|null> $overrides
     *
     * @return array<string, string|null>
     */
    private function updateFields(int $id, array $overrides = []): array
    {
        return array_merge(OrdersTestSchema::fullRow(), ['id' => (string) $id], $overrides);
    }

    /**
     * A full-field UpdateOrder request wrapped in a SOAP envelope.
     *
     * @param array<string, string|null> $overrides
     */
    private function updateEnvelope(int $id, array $overrides = []): string
    {
        return $this->envelope('UpdateOrderRequest', $this->updateFields($id, $overrides));
    }

    /**
     * The same order content as envelope() emits, but as a reformatted SOAP
     * 1.2 envelope: indented elements, extra whitespace around the XML
     * declaration and document, reordered envelope attributes — cosmetic
     * transport differences that must map to the same fingerprint.
     *
     * @param array<string, string|null> $fields
     */
    private function reformattedSoap12Envelope(array $fields): string
    {
        $sequence = array_merge(
            ['hash', 'token', 'pay_type', 'locale', 'name'],
            array_keys(OrdersTestSchema::fullRow()),
        );
        $ordered = [];
        foreach ($sequence as $name) {
            if (\array_key_exists($name, $fields)) {
                $ordered[$name] = $fields[$name];
            }
        }

        $elements = '';
        foreach ($ordered as $name => $value) {
            $elements .= null === $value
                ? sprintf("      <ns:%s xsi:nil=\"true\"/>\n", $name)
                : sprintf("      <ns:%s>%s</ns:%s>\n", $name, htmlspecialchars((string) $value, ENT_XML1 | ENT_NOQUOTES), $name);
        }

        return sprintf(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n\n  <env:Envelope xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\"\n      xmlns:ns=\"%s\"\n      xmlns:env=\"%s\">\n    <env:Body>\n      <ns:CreateOrderRequest>\n%s      </ns:CreateOrderRequest>\n    </env:Body>\n</env:Envelope>\n\n",
            self::ENV_NS,
            self::ENV_NS_12,
            $elements,
        );
    }

    /**
     * Wraps the fields in a SOAP envelope (1.1 by default, 1.2 via $soap12),
     * emitting the elements in the WSDL-declared sequence (mandatory fields
     * first, then the remaining columns in table order) — the schema gate
     * validates against xsd:sequence, so element order matters.
     *
     * @param array<string, string|null> $fields
     */
    private function envelope(string $requestElement, array $fields, bool $soap12 = false): string
    {
        $sequence = array_merge(
            'UpdateOrderRequest' === $requestElement ? ['id'] : [],
            ['hash', 'token', 'pay_type', 'locale', 'name'],
            array_keys(OrdersTestSchema::fullRow()),
        );
        $ordered = [];
        foreach ($sequence as $name) {
            if (\array_key_exists($name, $fields)) {
                $ordered[$name] = $fields[$name];
            }
        }

        $elements = '';
        foreach ($ordered as $name => $value) {
            $elements .= null === $value
                ? sprintf('<ns:%s xsi:nil="true"/>', $name)
                : sprintf('<ns:%s>%s</ns:%s>', $name, htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES), $name);
        }

        $envNs = $soap12 ? self::ENV_NS_12 : self::ENV_NS_11;

        return sprintf(
            '<?xml version="1.0"?><env:Envelope xmlns:env="%s" xmlns:ns="%s" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><env:Body><ns:%s>%s</ns:%s></env:Body></env:Envelope>',
            $envNs,
            self::ENV_NS,
            $requestElement,
            $elements,
            $requestElement,
        );
    }

    /**
     * Fault code (mapped to Client/Server across both SOAP versions) and
     * message of the fault in the response, whatever envelope version it
     * uses: 1.1 carries faultcode/faultstring, 1.2 Code/Value + Reason/Text.
     *
     * @return array{0: string, 1: string}
     */
    private function assertFault(string $body): array
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($body), 'Fault responses must be valid XML.');
        $xpath = new \DOMXPath($document);

        $fault = $xpath->query('//*[local-name()="Fault"]')->item(0);
        self::assertNotNull($fault, "Expected a SOAP fault in:\n".$body);

        // PHP's SOAP extension and the controller emit fault code/value and
        // reason parts without predictable prefixes, so they are matched by
        // local name here: 1.1 carries faultcode/faultstring, 1.2 carries
        // Code/Value and Reason/Text.
        $codeNode = $xpath->query('./*[local-name()="faultcode"]', $fault)->item(0)
            ?? $xpath->query('./*[local-name()="Code"]/*[local-name()="Value"]', $fault)->item(0);
        $messageNode = $xpath->query('./*[local-name()="faultstring"]', $fault)->item(0)
            ?? $xpath->query('./*[local-name()="Reason"]/*[local-name()="Text"]', $fault)->item(0);

        $code = null !== $codeNode ? $codeNode->textContent : '';
        $message = null !== $messageNode ? $messageNode->textContent : '';

        $mapped = str_contains($code, 'Client') || str_contains($code, 'Sender') ? 'Client' : (str_contains($code, 'Server') || str_contains($code, 'Receiver') ? 'Server' : $code);

        return [$mapped, $message];
    }

    private function assertNoFault(string $body): void
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($body), "Expected a valid SOAP envelope in:\n".substr($body, 0, 500));
        $xpath = new \DOMXPath($document);
        self::assertSame(0, $xpath->query('//*[local-name()="Fault"]')->length, "Unexpected SOAP fault in:\n".substr($body, 0, 500));
    }

    private function orderElement(string $body): \DOMElement
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($body));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('ns', self::ENV_NS);

        $order = $xpath->query('//ns:order')->item(0);
        self::assertInstanceOf(\DOMElement::class, $order);

        return $order;
    }

    private function value(\DOMElement $order, string $element): string
    {
        $node = $order->getElementsByTagNameNS(self::ENV_NS, $element)->item(0);
        self::assertNotNull($node, sprintf('Element "%s" expected in the order element.', $element));

        return $node->textContent;
    }

    /**
     * The MySQL lexical form ("Y-m-d H:i:s") of an XSD dateTime value
     * serialized in a response ("Y-m-dTH:i:s").
     */
    private function storedDateTime(string $value): string
    {
        return str_replace('T', ' ', $value);
    }

    /**
     * @return array<string, int|float|string|null>
     */
    private function rowById(int $id): array
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT * FROM `%s` WHERE id = :id', self::TEST_TABLE),
            ['id' => $id],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function rowCount(): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM `%s`', self::TEST_TABLE));
    }

    private function useTestTable(): void
    {
        $_SERVER['ORDERS_TABLE'] = self::TEST_TABLE;
        $_ENV['ORDERS_TABLE'] = self::TEST_TABLE;
        putenv('ORDERS_TABLE='.self::TEST_TABLE);
    }

    private function useDefaultTable(): void
    {
        $_SERVER['ORDERS_TABLE'] = 'orders';
        $_ENV['ORDERS_TABLE'] = 'orders';
        putenv('ORDERS_TABLE=orders');
    }
}

/**
 * Records every replace() call the write sync makes and can be switched to
 * throw per call (like an unreachable Manticore), so tests observe and drive
 * the sync and the breaker through one shared stub instance.
 */
final class RecordingClient implements ManticoreClientInterface
{
    /**
     * Every replace() call: the table and the pushed rows.
     *
     * @var list<array{table: string, rows: list<array<string, int|float|string|null>>}>
     */
    public array $replaced = [];

    public bool $fail = false;

    public function search(string $table, string $query, int $limit, int $offset): array
    {
        return [];
    }

    public function tableStats(string $table): ?array
    {
        return null;
    }

    public function ensureTable(string $table): bool
    {
        return false;
    }

    public function replace(string $table, iterable $rows): void
    {
        $this->replaced[] = [
            'table' => $table,
            'rows' => array_values(\is_array($rows) ? $rows : iterator_to_array($rows)),
        ];

        if ($this->fail) {
            throw new ManticoreUnavailable('Manticore is unreachable: connection refused');
        }
    }

    public function clearTable(string $table): void
    {
    }
}

/**
 * A cache backend that fails on every read and write — the degraded
 * idempotency scenario (the SOAP response must never be affected).
 */
final class BrokenIdempotencyPool implements CacheItemPoolInterface, ResetInterface
{
    public function getItem(string $key): CacheItemInterface
    {
        throw new \RuntimeException('cache storage is broken');
    }

    public function getItems(array $keys = []): iterable
    {
        throw new \RuntimeException('cache storage is broken');
    }

    public function hasItem(string $key): bool
    {
        return false;
    }

    public function clear(): bool
    {
        return false;
    }

    public function deleteItem(string $key): bool
    {
        return false;
    }

    public function deleteItems(array $keys): bool
    {
        return false;
    }

    public function save(CacheItemInterface $item): bool
    {
        throw new \RuntimeException('cache storage is broken');
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return false;
    }

    public function commit(): bool
    {
        return false;
    }

    public function reset(): void
    {
    }
}
