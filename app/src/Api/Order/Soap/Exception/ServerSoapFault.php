<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Exception;

/**
 * A server fault ("Server"): the service failed internally; details must
 * not leak to the caller. Specialized server faults (e.g. the retryable
 * CreateOrder-in-progress fault) extend this class with their own message.
 */
class ServerSoapFault extends \RuntimeException implements SoapFault
{
    public const MESSAGE = 'Internal server error.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }

    public function faultCode(): string
    {
        return SoapFault::SERVER;
    }
}
