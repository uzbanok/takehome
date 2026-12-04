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
 * success envelopes, the row effects, and every fault path: collected
 * validation violations (Client), unknown id (Client), database errors
 * (Server + HTTP 500) and malformed XML (Client).
 */
final class OrdersSoapEndpointTest extends WebTestCase
{
    private const TEST_TABLE = 'orders_soap_create_test';

    private const ENV_NS = 'urn:app:orders:soap:v1';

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
        self::assertSame('2024-01-31 10:20:30', $this->value($order, 'pay_date_execution'));
        self::assertSame('1', $this->value($order, 'status'), 'Omitted NOT NULL DEFAULT columns come back with the DB default.');
        self::assertNotEmpty($this->value($order, 'create_date'));

        $row = $this->rowById((int) $this->value($order, 'id'));
        self::assertSame('a1', $row['hash']);
        self::assertSame(42, $row['user_id']);
        self::assertSame(9.5, $row['delivery']);
        self::assertSame(1, $row['status']);
        self::assertSame('client@example.com', $row['email']);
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

    public function testCreateOrderReportsEveryViolationTogether(): void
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
        self::assertStringContainsString('must be an integer', $message);
        self::assertStringContainsString('must be a date', $message);
        self::assertSame(0, $this->rowCount());
    }

    public function testUpdateOrderChangesOnlyProvidedFieldsAndRefreshesUpdateDate(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('UpdateOrderRequest', [
            'id' => (string) $seeded['id'],
            'email' => 'new@example.com',
            'delivery_time_min' => '2024-02-29',
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        self::assertSame((string) $seeded['id'], $this->value($order, 'id'));
        self::assertSame('new@example.com', $this->value($order, 'email'));
        self::assertSame('2024-02-29', $this->value($order, 'delivery_time_min'));
        self::assertSame('2', $this->value($order, 'status'), 'Omitted fields keep their values.');
        self::assertSame('A-10', $this->value($order, 'number'));
        self::assertSame($seeded['create_date'], $this->value($order, 'create_date'), 'create_date is untouched by update.');
        self::assertNotSame('', $this->value($order, 'update_date'), 'update_date is refreshed by the server.');
        self::assertNotSame($seeded['update_date'], $this->value($order, 'update_date'));

        $row = $this->rowById($seeded['id']);
        self::assertSame('new@example.com', $row['email']);
        self::assertSame('2024-02-29', $row['delivery_time_min']);
        self::assertSame(2, $row['status']);
        self::assertSame('Order 1', $row['name']);
        self::assertSame($seeded['create_date'], $row['create_date']);
        self::assertIsString($row['update_date']);
    }

    public function testUpdateOrderExplicitNullClearsNullableColumn(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('UpdateOrderRequest', [
            'id' => (string) $seeded['id'],
            'email' => null,
        ]));

        self::assertResponseStatusCodeSame(200);
        $this->assertNoFault($client->getResponse()->getContent());

        $order = $this->orderElement($client->getResponse()->getContent());
        $email = $order->getElementsByTagNameNS(self::ENV_NS, 'email')->item(0);
        self::assertNotNull($email);
        self::assertSame('true', $email->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'), 'Cleared nullable columns come back as xsi:nil.');

        self::assertNull($this->rowById($seeded['id'])['email']);
        self::assertSame('A-10', $this->rowById($seeded['id'])['number'], 'Omitted fields stay unchanged.');
    }

    public function testUpdateOrderUnknownIdYieldsNotFoundFaultWithoutChanges(): void
    {
        $client = $this->soapClient();
        $seeded = $this->seedOrder();

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('UpdateOrderRequest', [
            'id' => '999999',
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

        $client->request('POST', '/api/orders/soap', [], [], ['CONTENT_TYPE' => 'text/xml; charset=UTF-8'], $this->envelope('UpdateOrderRequest', [
            'id' => (string) $seeded['id'],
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
     * @param array<string, string|null> $fields
     */
    private function envelope(string $requestElement, array $fields): string
    {
        $elements = '';
        foreach ($fields as $name => $value) {
            $elements .= null === $value
                ? sprintf('<ns:%s xsi:nil="true"/>', $name)
                : sprintf('<ns:%s>%s</ns:%s>', $name, htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES), $name);
        }

        return sprintf(
            '<?xml version="1.0"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns="%s" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><SOAP-ENV:Body><ns:%s>%s</ns:%s></SOAP-ENV:Body></SOAP-ENV:Envelope>',
            self::ENV_NS,
            $requestElement,
            $elements,
            $requestElement,
        );
    }

    /**
     * @return array{0: string, 1: string} faultcode (without prefix) and faultstring
     */
    private function assertFault(string $body): array
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($body), 'Fault responses must be valid XML.');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('env', 'http://schemas.xmlsoap.org/soap/envelope/');

        $fault = $xpath->query('//env:Fault')->item(0);
        self::assertNotNull($fault, "Expected a SOAP fault in:\n".$body);

        // PHP's SOAP extension emits faultcode/faultstring without a prefix
        // (no namespace), so they are matched by local name here.
        $codeNode = $xpath->query('./*[local-name()="faultcode"]', $fault)->item(0);
        $messageNode = $xpath->query('./*[local-name()="faultstring"]', $fault)->item(0);
        $code = null !== $codeNode ? $codeNode->textContent : '';
        $message = null !== $messageNode ? $messageNode->textContent : '';

        return [str_contains($code, 'Client') ? 'Client' : (str_contains($code, 'Server') ? 'Server' : $code), $message];
    }

    private function assertNoFault(string $body): void
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($body), "Expected a valid SOAP envelope in:\n".substr($body, 0, 500));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('env', 'http://schemas.xmlsoap.org/soap/envelope/');
        self::assertSame(0, $xpath->query('//env:Fault')->length, "Unexpected SOAP fault in:\n".substr($body, 0, 500));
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
