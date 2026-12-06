<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * CreateOrder request DTO and SoapServer classmap target. The SOAP decoder
 * hydrates properties from the (schema-validated) XML with the types declared
 * in the WSDL: xsd:int/short/byte -> int, xsd:double -> float,
 * xsd:date -> ?StringableDateImmutable, xsd:dateTime ->
 * ?StringableDateTimeImmutable (decoded by the SoapServer typemap,
 * xsi:nil -> null), xsd:string -> string.
 *
 * Mandatory fields (NOT NULL without default) are non-nullable and carry no
 * default: the decoder only assigns elements present in the request, so an
 * omitted mandatory field stays uninitialized, which the validator reads as
 * null and Assert\NotNull rejects. Optional fields default to null
 * ("omitted": the DB default or NULL applies).
 *
 * The per-property constraints mirror the MySQL column contract as a second
 * line of defence behind the XSD schema gate: NotNull (required columns),
 * Length (varchar limits) and Range (integer column ranges). Numeric and
 * date columns carry no constraint: their value shapes are guaranteed by
 * the typed properties and the typemap decode (the typemap decodes the
 * non-finite xsd:double forms INF/-INF/NaN to null, like xsi:nil).
 */
final class CreateOrderRequest
{
    #[Assert\NotNull]
    #[Assert\Length(max: 32)]
    public string $hash;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $user_id = null;

    #[Assert\NotNull]
    #[Assert\Length(max: 64)]
    public string $token;

    #[Assert\Length(max: 10)]
    public ?string $number = null;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $status = null;

    #[Assert\Length(max: 100)]
    public ?string $email = null;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $vat_type = null;

    #[Assert\Length(max: 100)]
    public ?string $vat_number = null;

    #[Assert\Length(max: 50)]
    public ?string $tax_number = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $discount = null;

    public ?float $delivery = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $delivery_type = null;

    public ?StringableDateImmutable $delivery_time_min = null;

    public ?StringableDateImmutable $delivery_time_max = null;

    public ?StringableDateImmutable $delivery_time_confirm_min = null;

    public ?StringableDateImmutable $delivery_time_confirm_max = null;

    public ?StringableDateImmutable $delivery_time_fast_pay_min = null;

    public ?StringableDateImmutable $delivery_time_fast_pay_max = null;

    public ?StringableDateImmutable $delivery_old_time_min = null;

    public ?StringableDateImmutable $delivery_old_time_max = null;

    #[Assert\Length(max: 20)]
    public ?string $delivery_index = null;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $delivery_country = null;

    #[Assert\Length(max: 50)]
    public ?string $delivery_region = null;

    #[Assert\Length(max: 200)]
    public ?string $delivery_city = null;

    #[Assert\Length(max: 300)]
    public ?string $delivery_address = null;

    #[Assert\Length(max: 200)]
    public ?string $delivery_building = null;

    #[Assert\Length(max: 20)]
    public ?string $delivery_phone_code = null;

    #[Assert\Length(max: 20)]
    public ?string $delivery_phone = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $sex = null;

    #[Assert\Length(max: 255)]
    public ?string $client_name = null;

    #[Assert\Length(max: 255)]
    public ?string $client_surname = null;

    #[Assert\Length(max: 255)]
    public ?string $company_name = null;

    #[Assert\NotNull]
    #[Assert\Range(min: -32768, max: 32767)]
    public int $pay_type;

    public ?StringableDateTimeImmutable $pay_date_execution = null;

    public ?StringableDateTimeImmutable $offset_date = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $offset_reason = null;

    public ?StringableDateTimeImmutable $proposed_date = null;

    public ?StringableDateTimeImmutable $ship_date = null;

    #[Assert\Length(max: 50)]
    public ?string $tracking_number = null;

    #[Assert\Length(max: 20)]
    public ?string $manager_name = null;

    #[Assert\Length(max: 30)]
    public ?string $manager_email = null;

    #[Assert\Length(max: 20)]
    public ?string $manager_phone = null;

    #[Assert\Length(max: 50)]
    public ?string $carrier_name = null;

    #[Assert\Length(max: 255)]
    public ?string $carrier_contact_data = null;

    #[Assert\NotNull]
    #[Assert\Length(max: 5)]
    public string $locale;

    public ?float $cur_rate = null;

    #[Assert\Length(max: 3)]
    public ?string $currency = null;

    #[Assert\Length(max: 3)]
    public ?string $measure = null;

    #[Assert\NotNull]
    #[Assert\Length(max: 200)]
    public string $name;

    #[Assert\Length(max: 1000)]
    public ?string $description = null;

    public ?string $warehouse_data = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $step = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $address_equal = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $bank_transfer_requested = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $accept_pay = null;

    public ?StringableDateTimeImmutable $cancel_date = null;

    public ?float $weight_gross = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $product_review = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $mirror = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $process = null;

    public ?StringableDateTimeImmutable $fact_date = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $entrance_review = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $payment_euro = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $spec_price = null;

    #[Assert\Range(min: -128, max: 127)]
    public ?int $show_msg = null;

    public ?float $delivery_price_euro = null;

    #[Assert\Range(min: -2147483648, max: 2147483647)]
    public ?int $address_payer = null;

    public ?StringableDateTimeImmutable $sending_date = null;

    #[Assert\Range(min: -32768, max: 32767)]
    public ?int $delivery_calculate_type = null;

    public ?StringableDateImmutable $full_payment_date = null;

    public ?string $bank_details = null;

    #[Assert\Length(max: 30)]
    public ?string $delivery_apartment_office = null;

    /**
     * The validated insert row: every provided field stringified to its
     * stored lexical form (StringableDateImmutable casts to "Y-m-d",
     * StringableDateTimeImmutable to "Y-m-d H:i:s", scalars verbatim);
     * omitted (null) fields are absent so the DB default (NOT NULL with
     * default) or NULL (nullable) applies.
     *
     * @return array<string, string>
     */
    public function toRow(): array
    {
        $row = [];

        foreach (get_object_vars($this) as $column => $value) {
            if (null === $value) {
                continue;
            }

            $row[$column] = (string) $value;
        }

        return $row;
    }
}
