<?php

declare(strict_types=1);

namespace App\Api\Order\Soap;

use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Field contract for the SOAP CreateOrder/UpdateOrder operations, mirroring
 * docs/features/orders-soap-create/schema.md (the captured live schema is the
 * source of truth). The shared rule set validates both request DTOs: same
 * type rules for every operation, violations collected (no fail-fast), and
 * strict lexical formats — garbage is rejected, never coerced.
 */
final class OrderContract
{
    public const KIND_TEXT = 'text';
    public const KIND_INT = 'int';
    public const KIND_DOUBLE = 'double';
    public const KIND_DATE = 'date';
    public const KIND_DATETIME = 'datetime';

    /**
     * Server-managed columns: never accepted from clients. `id` is the row
     * identifier on update; `create_date` is set at insert and never touched
     * again; `update_date` is the modification-timestamp column, refreshed on
     * every successful update.
     */
    public const ID = 'id';
    public const CREATE_DATE = 'create_date';
    public const UPDATE_DATE = 'update_date';

    /**
     * Signed ranges of the MySQL integer types present in the schema.
     */
    public const RANGES = [
        'tinyint' => [-128, 127],
        'smallint' => [-32768, 32767],
        'int' => [-2147483648, 2147483647],
    ];

    /**
     * Contract columns in table order (id/create_date/update_date excluded).
     *
     * kind      — validation rule family (lexical format + range/length)
     * length    — varchar length limit (null = unbounded longtext)
     * range     — MySQL integer type for KIND_INT (key into RANGES)
     * nullable  — mirrors the DESCRIBE nullability: on update, an explicit
     *             null is only allowed for nullable columns
     * mandatory — NOT NULL without default: required on create
     *
     * @var array<string, array{kind: string, length?: int|null, range?: string, nullable: bool, mandatory?: bool}>
     */
    public const FIELDS = [
        'hash' => ['kind' => self::KIND_TEXT, 'length' => 32, 'nullable' => false, 'mandatory' => true],
        'user_id' => ['kind' => self::KIND_INT, 'range' => 'int', 'nullable' => true],
        'token' => ['kind' => self::KIND_TEXT, 'length' => 64, 'nullable' => false, 'mandatory' => true],
        'number' => ['kind' => self::KIND_TEXT, 'length' => 10, 'nullable' => true],
        'status' => ['kind' => self::KIND_INT, 'range' => 'int', 'nullable' => false],
        'email' => ['kind' => self::KIND_TEXT, 'length' => 100, 'nullable' => true],
        'vat_type' => ['kind' => self::KIND_INT, 'range' => 'int', 'nullable' => false],
        'vat_number' => ['kind' => self::KIND_TEXT, 'length' => 100, 'nullable' => true],
        'tax_number' => ['kind' => self::KIND_TEXT, 'length' => 50, 'nullable' => true],
        'discount' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => true],
        'delivery' => ['kind' => self::KIND_DOUBLE, 'nullable' => true],
        'delivery_type' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => false],
        'delivery_time_min' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_time_max' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_time_confirm_min' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_time_confirm_max' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_time_fast_pay_min' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_time_fast_pay_max' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_old_time_min' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_old_time_max' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'delivery_index' => ['kind' => self::KIND_TEXT, 'length' => 20, 'nullable' => true],
        'delivery_country' => ['kind' => self::KIND_INT, 'range' => 'int', 'nullable' => true],
        'delivery_region' => ['kind' => self::KIND_TEXT, 'length' => 50, 'nullable' => true],
        'delivery_city' => ['kind' => self::KIND_TEXT, 'length' => 200, 'nullable' => true],
        'delivery_address' => ['kind' => self::KIND_TEXT, 'length' => 300, 'nullable' => true],
        'delivery_building' => ['kind' => self::KIND_TEXT, 'length' => 200, 'nullable' => true],
        'delivery_phone_code' => ['kind' => self::KIND_TEXT, 'length' => 20, 'nullable' => true],
        'delivery_phone' => ['kind' => self::KIND_TEXT, 'length' => 20, 'nullable' => true],
        'sex' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => true],
        'client_name' => ['kind' => self::KIND_TEXT, 'length' => 255, 'nullable' => true],
        'client_surname' => ['kind' => self::KIND_TEXT, 'length' => 255, 'nullable' => true],
        'company_name' => ['kind' => self::KIND_TEXT, 'length' => 255, 'nullable' => true],
        'pay_type' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => false, 'mandatory' => true],
        'pay_date_execution' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'offset_date' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'offset_reason' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => true],
        'proposed_date' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'ship_date' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'tracking_number' => ['kind' => self::KIND_TEXT, 'length' => 50, 'nullable' => true],
        'manager_name' => ['kind' => self::KIND_TEXT, 'length' => 20, 'nullable' => true],
        'manager_email' => ['kind' => self::KIND_TEXT, 'length' => 30, 'nullable' => true],
        'manager_phone' => ['kind' => self::KIND_TEXT, 'length' => 20, 'nullable' => true],
        'carrier_name' => ['kind' => self::KIND_TEXT, 'length' => 50, 'nullable' => true],
        'carrier_contact_data' => ['kind' => self::KIND_TEXT, 'length' => 255, 'nullable' => true],
        'locale' => ['kind' => self::KIND_TEXT, 'length' => 5, 'nullable' => false, 'mandatory' => true],
        'cur_rate' => ['kind' => self::KIND_DOUBLE, 'nullable' => true],
        'currency' => ['kind' => self::KIND_TEXT, 'length' => 3, 'nullable' => false],
        'measure' => ['kind' => self::KIND_TEXT, 'length' => 3, 'nullable' => false],
        'name' => ['kind' => self::KIND_TEXT, 'length' => 200, 'nullable' => false, 'mandatory' => true],
        'description' => ['kind' => self::KIND_TEXT, 'length' => 1000, 'nullable' => true],
        'warehouse_data' => ['kind' => self::KIND_TEXT, 'length' => null, 'nullable' => true],
        'step' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => false],
        'address_equal' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'bank_transfer_requested' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'accept_pay' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'cancel_date' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'weight_gross' => ['kind' => self::KIND_DOUBLE, 'nullable' => true],
        'product_review' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'mirror' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => true],
        'process' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'fact_date' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'entrance_review' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => true],
        'payment_euro' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'spec_price' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'show_msg' => ['kind' => self::KIND_INT, 'range' => 'tinyint', 'nullable' => true],
        'delivery_price_euro' => ['kind' => self::KIND_DOUBLE, 'nullable' => true],
        'address_payer' => ['kind' => self::KIND_INT, 'range' => 'int', 'nullable' => true],
        'sending_date' => ['kind' => self::KIND_DATETIME, 'nullable' => true],
        'delivery_calculate_type' => ['kind' => self::KIND_INT, 'range' => 'smallint', 'nullable' => true],
        'full_payment_date' => ['kind' => self::KIND_DATE, 'nullable' => true],
        'bank_details' => ['kind' => self::KIND_TEXT, 'length' => null, 'nullable' => true],
        'delivery_apartment_office' => ['kind' => self::KIND_TEXT, 'length' => 30, 'nullable' => true],
    ];

    /**
     * Shared create validation: every contract field present with a value is
     * checked against its rule; a missing/null mandatory field is a violation
     * (null on an optional field means "omitted" — DB default or NULL).
     */
    public static function validateCreate(object $dto, ExecutionContextInterface $context): void
    {
        $values = get_object_vars($dto);

        foreach (self::FIELDS as $field => $spec) {
            $value = $values[$field] ?? null;

            if (!\is_string($value)) {
                if (!empty($spec['mandatory'])) {
                    self::violation($context, $field, sprintf('Field "%s" is required.', $field));
                }

                continue;
            }

            self::validateValue($context, $field, $spec, $value);
        }
    }

    /**
     * Shared update validation: `id` is mandatory; every provided patch value
     * is checked against its rule; an explicit null is only allowed for
     * nullable columns; omitted fields stay untouched (no violation).
     */
    public static function validateUpdate(object $dto, ExecutionContextInterface $context): void
    {
        $values = get_object_vars($dto);

        $id = $values[self::ID] ?? null;
        if (!\is_string($id) || !self::isIntegerLexeme($id)) {
            self::violation($context, self::ID, sprintf('Field "%s" is required and must be an integer.', self::ID));
        } elseif (!self::inRange(self::RANGES['int'], $id)) {
            self::violation($context, self::ID, sprintf('Field "%s" must be an integer between %d and %d.', self::ID, self::RANGES['int'][0], self::RANGES['int'][1]));
        }

        foreach (self::FIELDS as $field => $spec) {
            if (!\array_key_exists($field, $values)) {
                continue;
            }

            $value = $values[$field];

            if (null === $value) {
                if (!$spec['nullable']) {
                    self::violation($context, $field, sprintf('Field "%s" cannot be null.', $field));
                }

                continue;
            }

            if (!\is_string($value)) {
                self::violation($context, $field, sprintf('Field "%s" must be a scalar value.', $field));

                continue;
            }

            self::validateValue($context, $field, $spec, $value);
        }
    }

    /**
     * Normalizes a validated value to its stored lexical form: xsd:dateTime
     * inputs ("T" separator, optional fraction) become the MySQL
     * "Y-m-d H:i:s" form; everything else is stored as validated.
     *
     * @param array{kind: string, length?: int|null, range?: string, nullable: bool, mandatory?: bool} $spec
     */
    public static function normalizeValue(array $spec, string $value): string
    {
        if (self::KIND_DATETIME !== $spec['kind']) {
            return $value;
        }

        $value = str_replace('T', ' ', $value);

        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/', $value) ? preg_replace('/\.\d+$/', '', $value) : $value;
    }

    /**
     * @param array{kind: string, length?: int|null, range?: string, nullable: bool, mandatory?: bool} $spec
     */
    private static function validateValue(ExecutionContextInterface $context, string $field, array $spec, string $value): void
    {
        switch ($spec['kind']) {
            case self::KIND_INT:
                $range = self::RANGES[$spec['range']];
                if (!self::isIntegerLexeme($value) || !self::inRange($range, $value)) {
                    self::violation($context, $field, sprintf('Field "%s" must be an integer between %d and %d.', $field, $range[0], $range[1]));
                }
                break;
            case self::KIND_DOUBLE:
                if (!preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/', $value)) {
                    self::violation($context, $field, sprintf('Field "%s" must be a number.', $field));
                }
                break;
            case self::KIND_TEXT:
                if (null !== $spec['length'] && mb_strlen($value) > $spec['length']) {
                    self::violation($context, $field, sprintf('Field "%s" must be a string of at most %d characters.', $field, $spec['length']));
                }
                break;
            case self::KIND_DATE:
                if (!self::isCalendarDate($value)) {
                    self::violation($context, $field, sprintf('Field "%s" must be a date in YYYY-MM-DD format.', $field));
                }
                break;
            case self::KIND_DATETIME:
                if (!self::isCalendarDateTime($value)) {
                    self::violation($context, $field, sprintf('Field "%s" must be a date-time in YYYY-MM-DD HH:MM:SS format.', $field));
                }
                break;
        }
    }

    private static function violation(ExecutionContextInterface $context, string $field, string $message): void
    {
        $context->buildViolation($message)
            ->atPath($field)
            ->addViolation();
    }

    private static function isIntegerLexeme(string $value): bool
    {
        return 1 === preg_match('/^-?\d+$/', $value);
    }

    /**
     * @param array{int, int} $range
     */
    private static function inRange(array $range, string $value): bool
    {
        return (int) $value >= $range[0] && (int) $value <= $range[1];
    }

    /**
     * Strict YYYY-MM-DD: real calendar date (2024-02-30 rolls over when
     * parsed, so the round-trip check rejects it).
     */
    private static function isCalendarDate(string $value): bool
    {
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return false !== $date && $date->format('Y-m-d') === $value;
    }

    /**
     * Accepts the MySQL lexical form and the xsd:dateTime lexical form
     * ("T" separator, optional fraction); requires a real calendar date-time
     * via a round-trip check.
     */
    private static function isCalendarDateTime(string $value): bool
    {
        $value = str_replace('T', ' ', $value);

        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $value)) {
            return false;
        }

        $date = false === strpos($value, '.')
            ? \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value)
            : \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value);

        return false !== $date && $date->format('Y-m-d H:i:s') === substr($value, 0, 19);
    }
}
