<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Idempotency;

use App\Api\Order\Soap\Dto\CreateOrderRequest;

/**
 * Derives the CreateOrder idempotency fingerprint: a SHA-256 hash over the
 * canonicalized request data — the decoded field map as the handler receives
 * it after the schema gate and DTO validation (CreateOrderRequest::toRow():
 * every provided field stringified to its stored lexical form, omitted
 * fields absent), sorted by key so the map order is stable. Cosmetic
 * transport differences (leading/trailing document whitespace, XML
 * formatting and indentation, element attribute order, SOAP 1.1 vs 1.2
 * envelope) never change the decoded fields, so they map to the same
 * fingerprint; any differing field value maps to a different one. Fingerprinting
 * runs after validation: invalid requests fault before any fingerprint or
 * idempotency state exists.
 */
final class CreateOrderFingerprinter
{
    public function fingerprint(CreateOrderRequest $request): string
    {
        $fields = $request->toRow();
        ksort($fields, \SORT_STRING);

        return hash('sha256', (string) json_encode($fields, \JSON_THROW_ON_ERROR));
    }
}
