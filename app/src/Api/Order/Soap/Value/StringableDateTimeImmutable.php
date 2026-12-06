<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Value;

/**
 * A \DateTimeImmutable carrying its MySQL DATETIME stored lexical form:
 * string-casting the value yields exactly the "Y-m-d H:i:s" form the orders
 * table stores, so request DTOs stringify their columns without a shared
 * mapping helper. The SoapServer typemap decodes xsd:dateTime to this class.
 */
class StringableDateTimeImmutable extends \DateTimeImmutable implements \Stringable
{
    public function __toString(): string
    {
        return $this->format('Y-m-d H:i:s');
    }
}
