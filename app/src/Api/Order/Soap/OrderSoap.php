<?php

declare(strict_types=1);

namespace App\Api\Order\Soap;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\OrderData;
use App\Api\Order\Soap\Dto\UpdateOrderRequest;

/**
 * SoapServer classmap: WSDL complexType name => PHP class. Request wrappers
 * decode into the DTOs; `Order` decodes/serializes as OrderData.
 */
final class OrderSoap
{
    public const CLASSMAP = [
        'CreateOrderRequest' => CreateOrderRequest::class,
        'UpdateOrderRequest' => UpdateOrderRequest::class,
        'Order' => OrderData::class,
    ];

    private function __construct()
    {
    }
}
