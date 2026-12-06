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

    public function testWsdlAdvertisesBothSoapVersions(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/soap?wsdl');

        $body = (string) $client->getResponse()->getContent();
        $wsdl = simplexml_load_string($body);
        self::assertNotFalse($wsdl);
        $wsdl->registerXPathNamespace('w', 'http://schemas.xmlsoap.org/wsdl/');
        $wsdl->registerXPathNamespace('s11', 'http://schemas.xmlsoap.org/wsdl/soap/');
        $wsdl->registerXPathNamespace('s12', 'http://schemas.xmlsoap.org/wsdl/soap12/');

        $bindings = [];
        foreach ($wsdl->xpath('//w:binding') ?: [] as $binding) {
            self::assertInstanceOf(\SimpleXMLElement::class, $binding);
            $soap11 = count($binding->children('http://schemas.xmlsoap.org/wsdl/soap/'));
            $soap12 = count($binding->children('http://schemas.xmlsoap.org/wsdl/soap12/'));
            $bindings[] = 0 === $soap11 ? (0 === $soap12 ? null : 'soap12') : 'soap11';
        }
        self::assertSame(['soap11', 'soap12'], $bindings, 'The WSDL must advertise a SOAP 1.1 and a SOAP 1.2 binding.');
        self::assertCount(2, $wsdl->xpath('//w:service/w:port') ?: [], 'One port per SOAP version.');
    }

    public function testGetWithoutWsdlParameterIsNotFound(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/soap');

        self::assertResponseStatusCodeSame(404);
    }
}
