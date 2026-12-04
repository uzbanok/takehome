<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

use App\Api\Order\Soap\OrderContract;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * UpdateOrder request DTO and SoapServer classmap target (partial patch).
 *
 * Properties have no default value on purpose: the SOAP decoder assigns only
 * the elements actually present in the request, so a property stays
 * "uninitialized" when omitted. That distinction carries the patch
 * semantics — an uninitialized property means "leave the column unchanged",
 * an explicit xsi:nil decodes to null and means "clear the column" (allowed
 * for nullable columns only). Omitted fields therefore never participate in
 * validation; provided values are checked by the shared contract rule set.
 */
#[Assert\Callback(callback: [OrderContract::class, 'validateUpdate'])]
final class UpdateOrderRequest
{
    public ?string $id;
    public ?string $hash;
    public ?string $user_id;
    public ?string $token;
    public ?string $number;
    public ?string $status;
    public ?string $email;
    public ?string $vat_type;
    public ?string $vat_number;
    public ?string $tax_number;
    public ?string $discount;
    public ?string $delivery;
    public ?string $delivery_type;
    public ?string $delivery_time_min;
    public ?string $delivery_time_max;
    public ?string $delivery_time_confirm_min;
    public ?string $delivery_time_confirm_max;
    public ?string $delivery_time_fast_pay_min;
    public ?string $delivery_time_fast_pay_max;
    public ?string $delivery_old_time_min;
    public ?string $delivery_old_time_max;
    public ?string $delivery_index;
    public ?string $delivery_country;
    public ?string $delivery_region;
    public ?string $delivery_city;
    public ?string $delivery_address;
    public ?string $delivery_building;
    public ?string $delivery_phone_code;
    public ?string $delivery_phone;
    public ?string $sex;
    public ?string $client_name;
    public ?string $client_surname;
    public ?string $company_name;
    public ?string $pay_type;
    public ?string $pay_date_execution;
    public ?string $offset_date;
    public ?string $offset_reason;
    public ?string $proposed_date;
    public ?string $ship_date;
    public ?string $tracking_number;
    public ?string $manager_name;
    public ?string $manager_email;
    public ?string $manager_phone;
    public ?string $carrier_name;
    public ?string $carrier_contact_data;
    public ?string $locale;
    public ?string $cur_rate;
    public ?string $currency;
    public ?string $measure;
    public ?string $name;
    public ?string $description;
    public ?string $warehouse_data;
    public ?string $step;
    public ?string $address_equal;
    public ?string $bank_transfer_requested;
    public ?string $accept_pay;
    public ?string $cancel_date;
    public ?string $weight_gross;
    public ?string $product_review;
    public ?string $mirror;
    public ?string $process;
    public ?string $fact_date;
    public ?string $entrance_review;
    public ?string $payment_euro;
    public ?string $spec_price;
    public ?string $show_msg;
    public ?string $delivery_price_euro;
    public ?string $address_payer;
    public ?string $sending_date;
    public ?string $delivery_calculate_type;
    public ?string $full_payment_date;
    public ?string $bank_details;
    public ?string $delivery_apartment_office;

    /**
     * Whether the field was provided in the request (value or explicit nil).
     * Uninitialized properties are omitted fields and stay untouched.
     */
    public function isProvided(string $field): bool
    {
        return \array_key_exists($field, get_object_vars($this));
    }

    /**
     * The validated patch map: provided fields only (column => value|null).
     * Values are normalized to their stored lexical form; explicit nulls are
     * kept (the repository must only receive nulls for nullable columns —
     * validation rejects them otherwise).
     *
     * @return array<string, string|null>
     */
    public function toPatch(): array
    {
        $patch = [];
        $values = get_object_vars($this);

        foreach (OrderContract::FIELDS as $field => $spec) {
            if (!\array_key_exists($field, $values)) {
                continue;
            }

            $value = $values[$field];
            $patch[$field] = \is_string($value) ? OrderContract::normalizeValue($spec, $value) : null;
        }

        return $patch;
    }

    public function id(): int
    {
        return (int) $this->id;
    }
}
