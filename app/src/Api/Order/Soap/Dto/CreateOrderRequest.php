<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Dto;

use App\Api\Order\Soap\OrderContract;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * CreateOrder request DTO and SoapServer classmap target. Values arrive as
 * decoded strings (the WSDL types numeric columns as xsd:string so that
 * validation sees the raw lexical form and rejects garbage instead of a
 * coerced 0); they are kept as ?string and validated by the shared contract
 * rule set. Omitted (null) optional fields take the DB default or NULL.
 *
 * @phpstan-type FieldSpec array{kind: string, length?: int|null, range?: string, nullable: bool, mandatory?: bool}
 */
#[Assert\Callback(callback: [OrderContract::class, 'validateCreate'])]
final class CreateOrderRequest
{
    public ?string $hash = null;
    public ?string $user_id = null;
    public ?string $token = null;
    public ?string $number = null;
    public ?string $status = null;
    public ?string $email = null;
    public ?string $vat_type = null;
    public ?string $vat_number = null;
    public ?string $tax_number = null;
    public ?string $discount = null;
    public ?string $delivery = null;
    public ?string $delivery_type = null;
    public ?string $delivery_time_min = null;
    public ?string $delivery_time_max = null;
    public ?string $delivery_time_confirm_min = null;
    public ?string $delivery_time_confirm_max = null;
    public ?string $delivery_time_fast_pay_min = null;
    public ?string $delivery_time_fast_pay_max = null;
    public ?string $delivery_old_time_min = null;
    public ?string $delivery_old_time_max = null;
    public ?string $delivery_index = null;
    public ?string $delivery_country = null;
    public ?string $delivery_region = null;
    public ?string $delivery_city = null;
    public ?string $delivery_address = null;
    public ?string $delivery_building = null;
    public ?string $delivery_phone_code = null;
    public ?string $delivery_phone = null;
    public ?string $sex = null;
    public ?string $client_name = null;
    public ?string $client_surname = null;
    public ?string $company_name = null;
    public ?string $pay_type = null;
    public ?string $pay_date_execution = null;
    public ?string $offset_date = null;
    public ?string $offset_reason = null;
    public ?string $proposed_date = null;
    public ?string $ship_date = null;
    public ?string $tracking_number = null;
    public ?string $manager_name = null;
    public ?string $manager_email = null;
    public ?string $manager_phone = null;
    public ?string $carrier_name = null;
    public ?string $carrier_contact_data = null;
    public ?string $locale = null;
    public ?string $cur_rate = null;
    public ?string $currency = null;
    public ?string $measure = null;
    public ?string $name = null;
    public ?string $description = null;
    public ?string $warehouse_data = null;
    public ?string $step = null;
    public ?string $address_equal = null;
    public ?string $bank_transfer_requested = null;
    public ?string $accept_pay = null;
    public ?string $cancel_date = null;
    public ?string $weight_gross = null;
    public ?string $product_review = null;
    public ?string $mirror = null;
    public ?string $process = null;
    public ?string $fact_date = null;
    public ?string $entrance_review = null;
    public ?string $payment_euro = null;
    public ?string $spec_price = null;
    public ?string $show_msg = null;
    public ?string $delivery_price_euro = null;
    public ?string $address_payer = null;
    public ?string $sending_date = null;
    public ?string $delivery_calculate_type = null;
    public ?string $full_payment_date = null;
    public ?string $bank_details = null;
    public ?string $delivery_apartment_office = null;

    /**
     * The validated insert row: every provided field mapped to its stored
     * lexical form; omitted fields are absent so the DB default (NOT NULL
     * with default) or NULL (nullable) applies.
     *
     * @return array<string, string>
     */
    public function toRow(): array
    {
        $row = [];
        $values = get_object_vars($this);

        foreach (OrderContract::FIELDS as $field => $spec) {
            $value = $values[$field] ?? null;

            if (\is_string($value)) {
                $row[$field] = OrderContract::normalizeValue($spec, $value);
            }
        }

        return $row;
    }
}
