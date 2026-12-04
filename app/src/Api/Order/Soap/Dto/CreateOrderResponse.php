<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

/**
 * CreateOrder response wrapper (WSDL element CreateOrderResponse,
 * SoapServer classmap/serialization target).
 */
final class CreateOrderResponse
{
    public function __construct(
        public readonly OrderData $order,
    ) {
    }
}
