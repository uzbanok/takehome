<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Controller;

use App\Api\Order\Repository\OrdersRepository;
use App\Tests\Fixtures\OrdersTestSchema;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
 */
final class OrdersSoapEndpointTest extends WebTestCase
{
    private const TEST_TABLE = 'orders_soap_create_test';

    private const ENV_NS = 'urn:app:orders:soap:v1';

    private const ENV_NS_11 = 'http://schemas.xmlsoap.org/soap/envelope/';

    private const ENV_NS_12 = 'http://www.w3.org/2003/05/soap-envelope';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->useTestTable();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `'.self::TEST_TABLE.'`');
        }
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

    public function testCreateOrderIsNotDeduplicated(): void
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
        $firstId = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $envelope);
        self::assertNoFault($client->getResponse()->getContent());
        $secondId = (int) $this->value($this->orderElement($client->getResponse()->getContent()), 'id');

        self::assertGreaterThan($firstId, $secondId);
        self::assertSame(2, $this->rowCount());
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

    /**
     * Boots the kernel with ORDERS_TABLE bound to the dedicated test table
     * and creates it.
     */
    private function soapClient(): KernelBrowser
    {
        $this->useTestTable();
        $client = self::createClient();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement(OrdersTestSchema::ddl(self::TEST_TABLE));

        return $client;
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
