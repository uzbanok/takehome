<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Idempotency;

use App\Api\Order\Soap\Exception\ServerSoapFault;

/**
 * A retryable Server fault: a duplicate CreateOrder gave up waiting for the
 * identical in-flight request (lock wait timeout = the idempotency TTL).
 * Nothing was inserted by this request; the client may retry — by then the
 * original response is cached and replayed (or a fresh create runs when the
 * first attempt failed).
 */
final class CreateOrderInProgressFault extends ServerSoapFault
{
    public const MESSAGE = 'Duplicate order creation is already in progress, please retry shortly.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
