<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Functional tests for the WSDL document served at GET /api/orders/soap?wsdl.
 * No database access — the endpoint only serves the committed contract file.
 */
final class OrdersSoapControllerTest extends WebTestCase
{
    public function testWsdlIsServedAsXml(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/soap?wsdl');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/xml', (string) $client->getResponse()->headers->get('Content-Type'));
    }

    public function testWsdlIsValidXmlDescribingBothOperations(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/soap?wsdl');

        $body = (string) $client->getResponse()->getContent();
        $wsdl = simplexml_load_string($body);
        self::assertNotFalse($wsdl, 'The served document must be valid XML.');
        $wsdl->registerXPathNamespace('w', 'http://schemas.xmlsoap.org/wsdl/');

        $operations = [];
        foreach ($wsdl->xpath('//w:portType/w:operation') ?: [] as $operation) {
            $operations[] = (string) $operation['name'];
        }
        self::assertSame(['CreateOrder', 'UpdateOrder'], $operations);
    }

    public function testGetWithoutWsdlParameterIsNotFound(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/soap');

        self::assertResponseStatusCodeSame(404);
    }
}
