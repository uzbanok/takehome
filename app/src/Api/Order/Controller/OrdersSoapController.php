<?php

declare(strict_types=1);

namespace App\Api\Order\Controller;

use App\Api\Order\Soap\OrderSoap;
use App\Api\Order\Soap\OrderSoapHandler;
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
    private const SOAP_CONTENT_TYPE = 'text/xml; charset=UTF-8';

    private const SOAP_ENVELOPE_NS_11 = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const SOAP_ENVELOPE_NS_12 = 'http://www.w3.org/2003/05/soap-envelope';

    public function __construct(
        #[Autowire('%kernel.project_dir%/src/Api/Order/Soap/orders.wsdl')]
        private readonly string $wsdlPath,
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
     * Runs the SOAP service. SoapServer serializes handler results and
     * SoapFaults itself; the controller maps the handler-reported fault code
     * to the HTTP status (Server faults -> 500) and guards against malformed
     * XML, which the SOAP extension would otherwise answer fatally.
     */
    #[Route('/api/orders/soap', name: 'api_orders_soap', methods: ['POST'])]
    public function soap(Request $request): Response
    {
        $content = (string) $request->getContent();
        if (!$this->isSoapEnvelope($content)) {
            return $this->faultResponse('Client', 'Bad Request', Response::HTTP_OK);
        }

        $server = new \SoapServer($this->wsdlPath, [
            'soap_version' => SOAP_1_1,
            'classmap' => OrderSoap::CLASSMAP,
        ]);
        $server->setObject($this->handler);
        $this->handler->resetFaultCode();

        ob_start();
        try {
            $server->handle($content);
            $body = (string) ob_get_clean();
        } catch (\SoapFault $fault) {
            ob_end_clean();
            $body = $this->faultXml(
                \is_string($fault->faultcode) ? $fault->faultcode : 'Server',
                $fault->getMessage(),
            );
        } catch (\TypeError) {
            ob_end_clean();
            $body = $this->faultXml('Client', 'Bad Request');
        } catch (\Throwable) {
            ob_end_clean();
            $body = $this->faultXml('Server', 'Internal server error.');
        }

        return new Response(
            $body,
            'Server' === $this->handler->lastFaultCode() ? Response::HTTP_INTERNAL_SERVER_ERROR : Response::HTTP_OK,
            ['Content-Type' => self::SOAP_CONTENT_TYPE],
        );
    }

    private function isSoapEnvelope(string $content): bool
    {
        if ('' === $content) {
            return false;
        }

        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        try {
            if (!$document->loadXML($content, LIBXML_NONET)) {
                return false;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
        }

        $root = $document->documentElement;

        return null !== $root
            && 'Envelope' === $root->localName
            && \in_array($root->namespaceURI, [self::SOAP_ENVELOPE_NS_11, self::SOAP_ENVELOPE_NS_12], true);
    }

    private function faultResponse(string $code, string $message, int $status): Response
    {
        return new Response($this->faultXml($code, $message), $status, ['Content-Type' => self::SOAP_CONTENT_TYPE]);
    }

    private function faultXml(string $code, string $message): string
    {
        $message = htmlspecialchars($message, ENT_XML1 | ENT_NOQUOTES);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Body><SOAP-ENV:Fault><faultcode>SOAP-ENV:$code</faultcode><faultstring>$message</faultstring></SOAP-ENV:Fault></SOAP-ENV:Body></SOAP-ENV:Envelope>
            XML;
    }
}
