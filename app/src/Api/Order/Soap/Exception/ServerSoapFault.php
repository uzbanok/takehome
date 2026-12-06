<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Exception;

/**
 * A server fault ("Server"): the service failed internally; details must
 * not leak to the caller.
 */
final class ServerSoapFault extends \RuntimeException implements SoapFault
{
    public const MESSAGE = 'Internal server error.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function faultCode(): string
    {
        return SoapFault::SERVER;
    }
}
