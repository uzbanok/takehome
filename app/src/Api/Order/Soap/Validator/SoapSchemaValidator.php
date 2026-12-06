<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Validator;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Validates a raw SOAP request against the XSD schema embedded in the WSDL,
 * before the request reaches the SoapServer. The schema node is extracted
 * from the WSDL document, carries over the WSDL root namespace declarations
 * (libxml needs the tns: prefix resolvable) and is compiled once per service
 * instance; the first element inside the SOAP Body (the operation wrapper,
 * e.g. CreateOrderRequest) is then validated as a standalone document. Every
 * schema violation is reported (no fail-fast) so callers can return them as
 * a single Client fault.
 */
final readonly class SoapSchemaValidator
{
    private const XSD_NS = 'http://www.w3.org/2001/XMLSchema';
    private const SOAP11_NS = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const SOAP12_NS = 'http://www.w3.org/2003/05/soap-envelope';
    private const XMLNS_NS = 'http://www.w3.org/2000/xmlns/';

    public function __construct(
        #[Autowire('%kernel.project_dir%/src/Api/Order/Soap/orders.wsdl')]
        private readonly string $wsdlPath,
    ) {
    }

    /**
     * @return list<string>|null null when the request element is schema-valid,
     *                           otherwise one message per collected violation
     */
    public function validate(string $content): ?array
    {
        $operation = $this->operationElement($content);

        if (null === $operation) {
            return ['The SOAP Body contains no request element.'];
        }

        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->appendChild($document->importNode($operation, true));

        libxml_use_internal_errors(true);

        try {
            if ($document->schemaValidateSource($this->schemaSource())) {
                return null;
            }

            $messages = array_values(array_filter(array_map(
                static fn (\LibXMLError $error): string => trim($error->message),
                libxml_get_errors(),
            )));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
        }

        return [] === $messages ? ['The request does not validate against the schema.'] : $messages;
    }

    /**
     * The request wrapper: the first element child of the SOAP Body
     * (either SOAP envelope version), with non-element nodes skipped.
     */
    private function operationElement(string $content): ?\DOMElement
    {
        if ('' === trim($content)) {
            return null;
        }

        $envelope = new \DOMDocument();

        if (!$envelope->loadXML($content, LIBXML_NONET)) {
            return null;
        }

        $body = $envelope->getElementsByTagNameNS(self::SOAP11_NS, 'Body')->item(0)
            ?? $envelope->getElementsByTagNameNS(self::SOAP12_NS, 'Body')->item(0);

        if (!$body instanceof \DOMElement) {
            return null;
        }

        foreach ($body->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                return $child;
            }
        }

        return null;
    }

    /**
     * The WSDL-embedded schema as a standalone XSD source. Namespace prefix
     * declarations from the wsdl:definitions root are injected into the
     * schema root tag, because the schema content refers to tns: types and
     * libxml only resolves prefixes declared in the extracted document.
     */
    private function schemaSource(): string
    {
        $document = new \DOMDocument();

        if (!$document->load($this->wsdlPath, LIBXML_NONET)) {
            throw new \RuntimeException(sprintf('The WSDL document "%s" cannot be parsed.', $this->wsdlPath));
        }

        $schema = $document->getElementsByTagNameNS(self::XSD_NS, 'schema')->item(0);

        if (!$schema instanceof \DOMElement) {
            throw new \RuntimeException(sprintf('The WSDL document "%s" contains no XSD schema.', $this->wsdlPath));
        }

        foreach ($this->rootNamespaceDeclarations($document) as $prefix => $uri) {
            if (!$schema->hasAttribute('xmlns:'.$prefix)) {
                $schema->setAttributeNS(self::XMLNS_NS, 'xmlns:'.$prefix, $uri);
            }
        }

        return (string) $document->saveXML($schema);
    }

    /**
     * xmlns:* declarations in scope at the wsdl:definitions root, collected
     * via the namespace::* XPath axis (namespace declarations are namespace
     * nodes, not attributes, so they are invisible to @*). The default
     * namespace and the implicit xml: namespace are skipped.
     *
     * @return array<string, string> prefix => namespace URI
     */
    private function rootNamespaceDeclarations(\DOMDocument $document): array
    {
        $namespaces = (new \DOMXPath($document))->query('namespace::*', $document->documentElement);

        if (false === $namespaces) {
            return [];
        }

        $map = [];
        /** @var \DOMNameSpaceNode $namespace */
        foreach ($namespaces as $namespace) {
            $name = (string) $namespace->nodeName;
            $prefix = str_starts_with($name, 'xmlns:') ? substr($name, 6) : $name;

            if ('' === $prefix || 'xmlns' === $prefix || 'xml' === $prefix) {
                continue;
            }

            $map[$prefix] = (string) $namespace->nodeValue;
        }

        return $map;
    }
}
