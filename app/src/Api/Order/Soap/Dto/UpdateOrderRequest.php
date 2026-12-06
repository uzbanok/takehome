<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * UpdateOrder request DTO and SoapServer classmap target. Full replacement
 * (no partial patch): the WSDL requires every element (no minOccurs="0"), so
 * a schema-valid request carries id and every contract field — completeness
 * is enforced by the XSD schema gate, not by the DTO. Property types mirror
 * the WSDL XSD types (xsd:int/short/byte -> int, xsd:double -> float,
 * xsd:date -> ?StringableDateImmutable, xsd:dateTime ->
 * ?StringableDateTimeImmutable decoded by the SoapServer typemap with
 * xsi:nil -> null, xsd:string -> string).
 *
 * Properties have no default value on purpose: the SOAP decoder assigns only
 * the elements actually present in the request, so a property stays
 * "uninitialized" when the element is skipped — impossible for a
 * schema-valid request. An explicit xsi:nil decodes to null and means
 * "clear the column" — allowed for nullable columns only. Non-nullable
 * properties carry Assert\NotNull (an uninitialized one reads as null);
 * nullable properties carry no NotNull constraint so explicit nulls pass.
 * The remaining constraints mirror the MySQL column contract as a second
 * line of defence behind the schema gate: Length (varchar limits) and Range
 * (integer column ranges). Numeric and date columns carry no constraint:
 * their value shapes are guaranteed by the typed properties and the typemap
 * decode (the typemap decodes the non-finite xsd:double forms INF/-INF/NaN
 * to null, like xsi:nil).
 */
final class UpdateOrderRequest
{
    #[Assert\NotNull]
    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public int $id;

    #[Assert\NotNull]
    #[Assert\Length(max: 32)]
    public string $hash;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $user_id;

    #[Assert\NotNull]
    #[Assert\Length(max: 64)]
    public string $token;

    #[Assert\Length(max: 10)]
    public ?string $number;

    #[Assert\NotNull]
    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $status;

    #[Assert\Length(max: 100)]
    public ?string $email;

    #[Assert\NotNull]
    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $vat_type;

    #[Assert\Length(max: 100)]
    public ?string $vat_number;

    #[Assert\Length(max: 50)]
    public ?string $tax_number;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $discount;

    public ?float $delivery;

    #[Assert\NotNull]
    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $delivery_type;

    public ?StringableDateImmutable $delivery_time_min;

    public ?StringableDateImmutable $delivery_time_max;

    public ?StringableDateImmutable $delivery_time_confirm_min;

    public ?StringableDateImmutable $delivery_time_confirm_max;

    public ?StringableDateImmutable $delivery_time_fast_pay_min;

    public ?StringableDateImmutable $delivery_time_fast_pay_max;

    public ?StringableDateImmutable $delivery_old_time_min;

    public ?StringableDateImmutable $delivery_old_time_max;

    #[Assert\Length(max: 20)]
    public ?string $delivery_index;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $delivery_country;

    #[Assert\Length(max: 50)]
    public ?string $delivery_region;

    #[Assert\Length(max: 200)]
    public ?string $delivery_city;

    #[Assert\Length(max: 300)]
    public ?string $delivery_address;

    #[Assert\Length(max: 200)]
    public ?string $delivery_building;

    #[Assert\Length(max: 20)]
    public ?string $delivery_phone_code;

    #[Assert\Length(max: 20)]
    public ?string $delivery_phone;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $sex;

    #[Assert\Length(max: 255)]
    public ?string $client_name;

    #[Assert\Length(max: 255)]
    public ?string $client_surname;

    #[Assert\Length(max: 255)]
    public ?string $company_name;

    #[Assert\NotNull]
    #[Assert\Range(min: -32768, max: 32767)]
    public int $pay_type;

    public ?StringableDateTimeImmutable $pay_date_execution;

    public ?StringableDateTimeImmutable $offset_date;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $offset_reason;

    public ?StringableDateTimeImmutable $proposed_date;

    public ?StringableDateTimeImmutable $ship_date;

    #[Assert\Length(max: 50)]
    public ?string $tracking_number;

    #[Assert\Length(max: 20)]
    public ?string $manager_name;

    #[Assert\Length(max: 30)]
    public ?string $manager_email;

    #[Assert\Length(max: 20)]
    public ?string $manager_phone;

    #[Assert\Length(max: 50)]
    public ?string $carrier_name;

    #[Assert\Length(max: 255)]
    public ?string $carrier_contact_data;

    #[Assert\NotNull]
    #[Assert\Length(max: 5)]
    public string $locale;

    public ?float $cur_rate;

    #[Assert\NotNull]
    #[Assert\Length(max: 3)]
    public ?string $currency;

    #[Assert\NotNull]
    #[Assert\Length(max: 3)]
    public ?string $measure;

    #[Assert\NotNull]
    #[Assert\Length(max: 200)]
    public string $name;

    #[Assert\Length(max: 1000)]
    public ?string $description;

    public ?string $warehouse_data;

    #[Assert\NotNull]
    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $step;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $address_equal;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $bank_transfer_requested;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $accept_pay;

    public ?StringableDateTimeImmutable $cancel_date;

    public ?float $weight_gross;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $product_review;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $mirror;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $process;

    public ?StringableDateTimeImmutable $fact_date;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $entrance_review;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $payment_euro;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $spec_price;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $show_msg;

    public ?float $delivery_price_euro;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $address_payer;

    public ?StringableDateTimeImmutable $sending_date;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $delivery_calculate_type;

    public ?StringableDateImmutable $full_payment_date;

    public ?string $bank_details;

    #[Assert\Length(max: 30)]
    public ?string $delivery_apartment_office;

    /**
     * The validated full-replacement column map: every contract column
     * stringified to its stored lexical form (StringableDateImmutable casts
     * to "Y-m-d", StringableDateTimeImmutable to "Y-m-d H:i:s", scalars
     * verbatim). Explicit nulls are kept (the repository must only receive
     * nulls for nullable columns — validation rejects them otherwise).
     * `id` travels with the patch; the repository strips it — the WHERE
     * clause carries the row identifier.
     *
     * @return array<string, string|null>
     */
    public function toPatch(): array
    {
        $patch = [];

        foreach (get_object_vars($this) as $column => $value) {
            $patch[$column] = null === $value
                ? null
                : (string) $value;
        }

        return $patch;
    }

    public function id(): int
    {
        return $this->id;
    }
}
