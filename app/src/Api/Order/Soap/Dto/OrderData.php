<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;

/**
 * The resulting stored order carried in CreateOrder/UpdateOrder responses
 * (WSDL type `Order`, SoapServer classmap target). Property types mirror the
 * MySQL columns: int/float columns decode back to PHP natives via DBAL,
 * date columns to StringableDateImmutable, dateTime columns to StringableDateTimeImmutable,
 * everything else is string or null. The SoapServer typemap serializes date
 * values back to their XSD lexical forms and nulls to xsi:nil.
 */
final class OrderData
{
    public function __construct(
        public readonly int $id,
        public readonly ?string $hash,
        public readonly ?int $user_id,
        public readonly ?string $token,
        public readonly ?string $number,
        public readonly ?int $status,
        public readonly ?string $email,
        public readonly ?int $vat_type,
        public readonly ?string $vat_number,
        public readonly ?string $tax_number,
        public readonly ?int $discount,
        public readonly ?float $delivery,
        public readonly ?int $delivery_type,
        public readonly ?StringableDateImmutable $delivery_time_min,
        public readonly ?StringableDateImmutable $delivery_time_max,
        public readonly ?StringableDateImmutable $delivery_time_confirm_min,
        public readonly ?StringableDateImmutable $delivery_time_confirm_max,
        public readonly ?StringableDateImmutable $delivery_time_fast_pay_min,
        public readonly ?StringableDateImmutable $delivery_time_fast_pay_max,
        public readonly ?StringableDateImmutable $delivery_old_time_min,
        public readonly ?StringableDateImmutable $delivery_old_time_max,
        public readonly ?string $delivery_index,
        public readonly ?int $delivery_country,
        public readonly ?string $delivery_region,
        public readonly ?string $delivery_city,
        public readonly ?string $delivery_address,
        public readonly ?string $delivery_building,
        public readonly ?string $delivery_phone_code,
        public readonly ?string $delivery_phone,
        public readonly ?int $sex,
        public readonly ?string $client_name,
        public readonly ?string $client_surname,
        public readonly ?string $company_name,
        public readonly ?int $pay_type,
        public readonly ?StringableDateTimeImmutable $pay_date_execution,
        public readonly ?StringableDateTimeImmutable $offset_date,
        public readonly ?int $offset_reason,
        public readonly ?StringableDateTimeImmutable $proposed_date,
        public readonly ?StringableDateTimeImmutable $ship_date,
        public readonly ?string $tracking_number,
        public readonly ?string $manager_name,
        public readonly ?string $manager_email,
        public readonly ?string $manager_phone,
        public readonly ?string $carrier_name,
        public readonly ?string $carrier_contact_data,
        public readonly ?string $locale,
        public readonly ?float $cur_rate,
        public readonly ?string $currency,
        public readonly ?string $measure,
        public readonly ?string $name,
        public readonly ?string $description,
        public readonly ?string $warehouse_data,
        public readonly ?int $step,
        public readonly ?int $address_equal,
        public readonly ?int $bank_transfer_requested,
        public readonly ?int $accept_pay,
        public readonly ?StringableDateTimeImmutable $cancel_date,
        public readonly ?float $weight_gross,
        public readonly ?int $product_review,
        public readonly ?int $mirror,
        public readonly ?int $process,
        public readonly ?StringableDateTimeImmutable $fact_date,
        public readonly ?int $entrance_review,
        public readonly ?int $payment_euro,
        public readonly ?int $spec_price,
        public readonly ?int $show_msg,
        public readonly ?float $delivery_price_euro,
        public readonly ?int $address_payer,
        public readonly ?StringableDateTimeImmutable $sending_date,
        public readonly ?int $delivery_calculate_type,
        public readonly ?StringableDateImmutable $full_payment_date,
        public readonly ?string $bank_details,
        public readonly ?string $delivery_apartment_office,
        public readonly StringableDateTimeImmutable $create_date,
        public readonly ?StringableDateTimeImmutable $update_date,
    ) {
    }

    /**
     * @param array<string, int|float|string|null> $row
     */
    public static function fromRow(array $row): self
    {
        /** @param mixed $value */
        $int = static fn (mixed $value): ?int => null === $value ? null : (int) $value;
        /** @param mixed $value */
        $float = static fn (mixed $value): ?float => null === $value ? null : (float) $value;
        /** @param mixed $value */
        $string = static fn (mixed $value): ?string => null === $value ? null : (string) $value;
        /** @param mixed $value */
        $date = static fn (mixed $value): ?StringableDateTimeImmutable => null === $value ? null : new StringableDateTimeImmutable((string) $value);
        /** @param mixed $value */
        $dateOnly = static fn (mixed $value): ?StringableDateImmutable => null === $value ? null : new StringableDateImmutable((string) $value);

        return new self(
            id: (int) $row['id'],
            hash: $string($row['hash'] ?? null),
            user_id: $int($row['user_id'] ?? null),
            token: $string($row['token'] ?? null),
            number: $string($row['number'] ?? null),
            status: $int($row['status'] ?? null),
            email: $string($row['email'] ?? null),
            vat_type: $int($row['vat_type'] ?? null),
            vat_number: $string($row['vat_number'] ?? null),
            tax_number: $string($row['tax_number'] ?? null),
            discount: $int($row['discount'] ?? null),
            delivery: $float($row['delivery'] ?? null),
            delivery_type: $int($row['delivery_type'] ?? null),
            delivery_time_min: $dateOnly($row['delivery_time_min'] ?? null),
            delivery_time_max: $dateOnly($row['delivery_time_max'] ?? null),
            delivery_time_confirm_min: $dateOnly($row['delivery_time_confirm_min'] ?? null),
            delivery_time_confirm_max: $dateOnly($row['delivery_time_confirm_max'] ?? null),
            delivery_time_fast_pay_min: $dateOnly($row['delivery_time_fast_pay_min'] ?? null),
            delivery_time_fast_pay_max: $dateOnly($row['delivery_time_fast_pay_max'] ?? null),
            delivery_old_time_min: $dateOnly($row['delivery_old_time_min'] ?? null),
            delivery_old_time_max: $dateOnly($row['delivery_old_time_max'] ?? null),
            delivery_index: $string($row['delivery_index'] ?? null),
            delivery_country: $int($row['delivery_country'] ?? null),
            delivery_region: $string($row['delivery_region'] ?? null),
            delivery_city: $string($row['delivery_city'] ?? null),
            delivery_address: $string($row['delivery_address'] ?? null),
            delivery_building: $string($row['delivery_building'] ?? null),
            delivery_phone_code: $string($row['delivery_phone_code'] ?? null),
            delivery_phone: $string($row['delivery_phone'] ?? null),
            sex: $int($row['sex'] ?? null),
            client_name: $string($row['client_name'] ?? null),
            client_surname: $string($row['client_surname'] ?? null),
            company_name: $string($row['company_name'] ?? null),
            pay_type: $int($row['pay_type'] ?? null),
            pay_date_execution: $date($row['pay_date_execution'] ?? null),
            offset_date: $date($row['offset_date'] ?? null),
            offset_reason: $int($row['offset_reason'] ?? null),
            proposed_date: $date($row['proposed_date'] ?? null),
            ship_date: $date($row['ship_date'] ?? null),
            tracking_number: $string($row['tracking_number'] ?? null),
            manager_name: $string($row['manager_name'] ?? null),
            manager_email: $string($row['manager_email'] ?? null),
            manager_phone: $string($row['manager_phone'] ?? null),
            carrier_name: $string($row['carrier_name'] ?? null),
            carrier_contact_data: $string($row['carrier_contact_data'] ?? null),
            locale: $string($row['locale'] ?? null),
            cur_rate: $float($row['cur_rate'] ?? null),
            currency: $string($row['currency'] ?? null),
            measure: $string($row['measure'] ?? null),
            name: $string($row['name'] ?? null),
            description: $string($row['description'] ?? null),
            warehouse_data: $string($row['warehouse_data'] ?? null),
            step: $int($row['step'] ?? null),
            address_equal: $int($row['address_equal'] ?? null),
            bank_transfer_requested: $int($row['bank_transfer_requested'] ?? null),
            accept_pay: $int($row['accept_pay'] ?? null),
            cancel_date: $date($row['cancel_date'] ?? null),
            weight_gross: $float($row['weight_gross'] ?? null),
            product_review: $int($row['product_review'] ?? null),
            mirror: $int($row['mirror'] ?? null),
            process: $int($row['process'] ?? null),
            fact_date: $date($row['fact_date'] ?? null),
            entrance_review: $int($row['entrance_review'] ?? null),
            payment_euro: $int($row['payment_euro'] ?? null),
            spec_price: $int($row['spec_price'] ?? null),
            show_msg: $int($row['show_msg'] ?? null),
            delivery_price_euro: $float($row['delivery_price_euro'] ?? null),
            address_payer: $int($row['address_payer'] ?? null),
            sending_date: $date($row['sending_date'] ?? null),
            delivery_calculate_type: $int($row['delivery_calculate_type'] ?? null),
            full_payment_date: $dateOnly($row['full_payment_date'] ?? null),
            bank_details: $string($row['bank_details'] ?? null),
            delivery_apartment_office: $string($row['delivery_apartment_office'] ?? null),
            create_date: new StringableDateTimeImmutable((string) $row['create_date']),
            update_date: $date($row['update_date'] ?? null),
        );
    }
}
