<?php

declare(strict_types=1);

namespace App\Api\Order\Controller;

use App\Api\Order\Soap\Exception\ClientSoapFault;
use App\Api\Order\Soap\Exception\ServerSoapFault;
use App\Api\Order\Soap\Exception\SoapFault;
use App\Api\Order\Soap\Map\ClassMap;
use App\Api\Order\Soap\Map\TypeMap;
use App\Api\Order\Soap\OrderSoapHandler;
use App\Api\Order\Soap\Validator\SoapSchemaValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OrdersSoapController
{
    private const WSDL_CONTENT_TYPE = 'text/xml';
    private const SOAP11_CONTENT_TYPE = 'text/xml; charset=UTF-8';
    private const SOAP12_CONTENT_TYPE = 'application/soap+xml; charset=UTF-8';

    private const SOAP_ENVELOPE_NS_11 = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const SOAP_ENVELOPE_NS_12 = 'http://www.w3.org/2003/05/soap-envelope';

    public function __construct(
        #[Autowire('%kernel.project_dir%/src/Api/Order/Soap/orders.wsdl')]
        private readonly string $wsdlPath,
        private readonly SoapSchemaValidator $schemaValidator,
        private readonly OrderSoapHandler $handler,
    ) {
    }

    #[Route('/api/orders/soap', name: 'api_orders_soap_wsdl', methods: ['GET'])]
    public function wsdl(Request $request): Response
    {
        if (!$request->query->has('wsdl')) {
            throw new NotFoundHttpException('The WSDL document is served via /api/orders/soap?wsdl.');
        }

        return new Response(
            (string) file_get_contents($this->wsdlPath),
            Response::HTTP_OK,
            ['Content-Type' => self::WSDL_CONTENT_TYPE],
        );
    }

    /**
     * Runs the SOAP service. The request element is validated against the
     * XSD schema extracted from the WSDL before the SoapServer processes it
     * (schema violations never reach the decoder). Both SOAP versions are
     * served: the envelope namespace selects the SoapServer version, so the
     * response (and every fault) answers in the request's envelope version.
     * The typemap decodes xsd:date/xsd:dateTime request elements to
     * DateTimeImmutable and serializes date values of the response back to
     * their XSD lexical forms. SoapServer serializes handler results itself,
     * but swallows \SoapFault, so the handler raises faults as SoapFault
     * exceptions which propagate out of handle(): the controller renders the
     * fault envelope itself and maps the fault code to the HTTP status
     * (Server faults -> 500), and guards against malformed XML, which the
     * SOAP extension would otherwise answer fatally.
     */
    #[Route('/api/orders/soap', name: 'api_orders_soap', methods: ['POST'])]
    public function soap(Request $request): Response
    {
        $content = (string) $request->getContent();
        $envelopeNs = $this->envelopeNamespace($content);

        if (null === $envelopeNs) {
            return $this->faultResponse(self::SOAP_ENVELOPE_NS_11, SoapFault::CLIENT, 'Bad Request', Response::HTTP_OK);
        }

        $soap12 = self::SOAP_ENVELOPE_NS_12 === $envelopeNs;

        $violations = $this->schemaValidator->validate($content);
        if (null !== $violations) {
            return $this->faultResponse($envelopeNs, SoapFault::CLIENT, implode("\n", $violations), Response::HTTP_OK);
        }

        $server = new \SoapServer($this->wsdlPath, [
            'soap_version' => $soap12 ? \SOAP_1_2 : \SOAP_1_1,
            'classmap' => ClassMap::CLASSMAP,
            'typemap' => TypeMap::TYPEMAP,
        ]);
        $server->setObject($this->handler);

        ob_start();
        $status = Response::HTTP_OK;
        try {
            $server->handle($content);
            $body = (string) ob_get_clean();
        } catch (ServerSoapFault $fault) {
            ob_end_clean();
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
            $body = $this->faultXml($envelopeNs, $fault->faultCode(), $fault->getMessage());
        } catch (ClientSoapFault $fault) {
            ob_end_clean();
            $status = Response::HTTP_OK;
            $body = $this->faultXml($envelopeNs, $fault->faultCode(), $fault->getMessage());
        } catch (\TypeError) {
            ob_end_clean();
            $body = $this->faultXml($envelopeNs, SoapFault::CLIENT, 'Bad Request');
        } catch (\Throwable) {
            ob_end_clean();
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
            $body = $this->faultXml($envelopeNs, SoapFault::SERVER, ServerSoapFault::MESSAGE);
        }

        return new Response(
            $body,
            $status,
            ['Content-Type' => $soap12 ? self::SOAP12_CONTENT_TYPE : self::SOAP11_CONTENT_TYPE],
        );
    }

    /**
     * The envelope namespace of the request (SOAP 1.1 or 1.2), or null when
     * the content is not a parseable SOAP envelope.
     */
    private function envelopeNamespace(string $content): ?string
    {
        if ('' === trim($content)) {
            return null;
        }

        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        try {
            if (!$document->loadXML($content, LIBXML_NONET)) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
        }

        $root = $document->documentElement;

        return null !== $root && 'Envelope' === $root->localName
            && \in_array($root->namespaceURI, [self::SOAP_ENVELOPE_NS_11, self::SOAP_ENVELOPE_NS_12], true)
                ? $root->namespaceURI
                : null;
    }

    private function faultResponse(string $envelopeNs, string $code, string $message, int $status): Response
    {
        return new Response(
            $this->faultXml($envelopeNs, $code, $message),
            $status,
            ['Content-Type' => self::SOAP_ENVELOPE_NS_12 === $envelopeNs ? self::SOAP12_CONTENT_TYPE : self::SOAP11_CONTENT_TYPE],
        );
    }

    /**
     * Fault envelope matching the request's SOAP version: 1.1 uses
     * faultcode/faultstring, 1.2 uses Code/Value (Client/Server mapped to
     * Sender/Receiver, like the SOAP extension does) with Reason/Text.
     */
    private function faultXml(string $envelopeNs, string $code, string $message): string
    {
        $message = htmlspecialchars($message, ENT_XML1 | ENT_NOQUOTES);

        if (self::SOAP_ENVELOPE_NS_12 === $envelopeNs) {
            $value = 'Server' === $code ? 'Receiver' : 'Sender';

            return <<<XML
                <?xml version="1.0" encoding="UTF-8"?>
                <env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"><env:Body><env:Fault><env:Code><env:Value>env:$value</env:Value></env:Code><env:Reason><env:Text xml:lang="en">$message</env:Text></env:Reason></env:Fault></env:Body></env:Envelope>
                XML;
        }

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Body><SOAP-ENV:Fault><faultcode>SOAP-ENV:$code</faultcode><faultstring>$message</faultstring></SOAP-ENV:Fault></SOAP-ENV:Body></SOAP-ENV:Envelope>
            XML;
    }
}
