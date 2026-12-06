<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Exception;

/**
 * A client fault ("Client"): the request is invalid (schema or contract
 * violations, unknown order).
 */
final class ClientSoapFault extends \RuntimeException implements SoapFault
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }

    public function faultCode(): string
    {
        return SoapFault::CLIENT;
    }
}
