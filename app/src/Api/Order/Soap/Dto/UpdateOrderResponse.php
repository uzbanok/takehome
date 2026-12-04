<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

/**
 * UpdateOrder response wrapper (WSDL element UpdateOrderResponse,
 * SoapServer classmap/serialization target).
 */
final class UpdateOrderResponse
{
    public function __construct(
        public readonly OrderData $order,
    ) {
    }
}
