<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Map;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\OrderData;
use App\Api\Order\Soap\Dto\UpdateOrderRequest;

/**
 * SoapServer classmap: WSDL complexType name => PHP class. Request wrappers
 * decode into the DTOs; `Order` decodes/serializes as OrderData. The XSD
 * date types are decoded/serialized by the typemap in TypeMap.
 */
final class ClassMap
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
