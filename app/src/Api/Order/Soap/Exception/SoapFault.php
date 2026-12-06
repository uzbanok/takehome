<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Exception;

/**
 * A SOAP fault raised by the handler: a client fault ("Client") for invalid
 * requests and a server fault ("Server") for infrastructure failures.
 *
 * Deliberately not a \SoapFault: PHP's SoapServer catches SoapFaults thrown
 * by the handler, serializes them into the response body and returns
 * normally, leaving the caller no way to tell which fault kind was emitted.
 * As plain exceptions these propagate out of SoapServer::handle(), so the
 * controller renders the version-specific fault envelope itself and maps
 * the fault code to the HTTP status.
 */
interface SoapFault
{
    public const CLIENT = 'Client';

    public const SERVER = 'Server';

    /**
     * The SOAP fault code ("Client" or "Server").
     */
    public function faultCode(): string;
}
