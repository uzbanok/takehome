<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap;

use PHPUnit\Framework\TestCase;

/**
 * Verifies the committed WSDL is a parseable XML document that PHP's
 * SoapServer accepts, and that it describes the two required operations.
 */
final class OrdersWsdlTest extends TestCase
{
    private const WSDL_NS = 'http://schemas.xmlsoap.org/wsdl/';
    private const XSD_NS = 'http://www.w3.org/2001/XMLSchema';

    public function testWsdlParsesAsXml(): void
    {
        $wsdl = simplexml_load_string($this->wsdlXml());

        self::assertNotFalse($wsdl);
        self::assertSame('definitions', $wsdl->getName());
    }

    public function testWsdlDescribesBothOperations(): void
    {
        $wsdl = simplexml_load_string($this->wsdlXml());
        self::assertNotFalse($wsdl);
        $wsdl->registerXPathNamespace('w', self::WSDL_NS);

        $operations = [];
        foreach ($wsdl->xpath('//w:portType/w:operation') ?: [] as $operation) {
            $operations[] = (string) $operation['name'];
        }

        self::assertSame(['CreateOrder', 'UpdateOrder'], $operations);
    }

    public function testWsdlDeclaresRequestAndResponseElements(): void
    {
        $wsdl = simplexml_load_string($this->wsdlXml());
        self::assertNotFalse($wsdl);
        $wsdl->registerXPathNamespace('w', self::WSDL_NS);
        $wsdl->registerXPathNamespace('xsd', self::XSD_NS);

        $elementNames = [];
        foreach ($wsdl->xpath('//w:types/xsd:schema/xsd:element') ?: [] as $element) {
            $elementNames[] = (string) $element['name'];
        }

        self::assertSame(
            ['CreateOrderRequest', 'UpdateOrderRequest', 'CreateOrderResponse', 'UpdateOrderResponse'],
            $elementNames,
        );
    }

    public function testSoapServerCanBeInstantiatedWithWsdl(): void
    {
        $server = new \SoapServer($this->wsdlPath(), ['soap_version' => SOAP_1_1]);

        self::assertInstanceOf(\SoapServer::class, $server);
    }

    private function wsdlXml(): string
    {
        return (string) file_get_contents($this->wsdlPath());
    }

    private function wsdlPath(): string
    {
        return __DIR__.'/../../../../../src/Api/Order/Soap/orders.wsdl';
    }
}
