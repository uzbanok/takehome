<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

/**
 * Schema and sample data for the dedicated orders test table — column-for-
 * column identical to the live `orders` table captured in
 * docs/features/orders-soap-create/schema.md. Every SOAP write test runs
 * against a table created from this fixture and never touches the real one.
 */
final class OrdersTestSchema
{
    private function __construct()
    {
    }

    public static function ddl(string $table): string
    {
        return strtr(self::DDL, ['__TABLE__' => $table]);
    }

    /**
     * XSD lexical values for every contract column, as the SOAP requests carry
     * them (lexical strings).
     *
     * @return array<string, string>
     */
    public static function fullRow(): array
    {
        return [
            'hash' => 'a1',
            'user_id' => '42',
            'token' => 'tok',
            'number' => 'A-10',
            'status' => '2',
            'email' => 'client@example.com',
            'vat_type' => '1',
            'vat_number' => 'DE123',
            'tax_number' => 'TX1',
            'discount' => '10',
            'delivery' => '9.5',
            'delivery_type' => '1',
            'delivery_time_min' => '2024-01-31',
            'delivery_time_max' => '2024-02-05',
            'delivery_time_confirm_min' => '2024-01-30',
            'delivery_time_confirm_max' => '2024-02-04',
            'delivery_time_fast_pay_min' => '2024-01-29',
            'delivery_time_fast_pay_max' => '2024-01-30',
            'delivery_old_time_min' => '2024-01-28',
            'delivery_old_time_max' => '2024-01-27',
            'delivery_index' => '10115',
            'delivery_country' => '3',
            'delivery_region' => 'BR',
            'delivery_city' => 'Berlin',
            'delivery_address' => 'Str 1',
            'delivery_building' => 'B',
            'delivery_phone_code' => '+49',
            'delivery_phone' => '123456',
            'sex' => '1',
            'client_name' => 'Jane',
            'client_surname' => 'Doe',
            'company_name' => 'ACME',
            'pay_type' => '2',
            'pay_date_execution' => '2024-01-31T10:20:30',
            'offset_date' => '2024-02-01T09:00:00',
            'offset_reason' => '2',
            'proposed_date' => '2024-02-10T00:00:00',
            'ship_date' => '2024-02-08T08:30:00',
            'tracking_number' => 'TRK123',
            'manager_name' => 'Max',
            'manager_email' => 'm@x.co',
            'manager_phone' => '555',
            'carrier_name' => 'DHL',
            'carrier_contact_data' => 'd@h.l',
            'locale' => 'en',
            'cur_rate' => '1.08',
            'currency' => 'USD',
            'measure' => 'm2',
            'name' => 'Order 1',
            'description' => 'Test',
            'warehouse_data' => 'WH data',
            'step' => '2',
            'address_equal' => '0',
            'bank_transfer_requested' => '1',
            'accept_pay' => '1',
            'cancel_date' => '2024-02-02T12:00:00',
            'weight_gross' => '2.5',
            'product_review' => '1',
            'mirror' => '3',
            'process' => '1',
            'fact_date' => '2024-02-09T07:00:00',
            'entrance_review' => '1',
            'payment_euro' => '1',
            'spec_price' => '0',
            'show_msg' => '1',
            'delivery_price_euro' => '12.75',
            'address_payer' => '7',
            'sending_date' => '2024-02-07T06:00:00',
            'delivery_calculate_type' => '1',
            'full_payment_date' => '2024-03-01',
            'bank_details' => 'IBAN',
            'delivery_apartment_office' => 'Ofc 4',
        ];
    }

    private const DDL = <<<'SQL'
        CREATE TABLE `__TABLE__` (
          `id` int NOT NULL AUTO_INCREMENT,
          `hash` varchar(32) NOT NULL,
          `user_id` int DEFAULT NULL,
          `token` varchar(64) NOT NULL,
          `number` varchar(10) DEFAULT NULL,
          `status` int NOT NULL DEFAULT '1',
          `email` varchar(100) DEFAULT NULL,
          `vat_type` int NOT NULL DEFAULT '0',
          `vat_number` varchar(100) DEFAULT NULL,
          `tax_number` varchar(50) DEFAULT NULL,
          `discount` smallint DEFAULT NULL,
          `delivery` double DEFAULT NULL,
          `delivery_type` smallint NOT NULL DEFAULT '0',
          `delivery_time_min` date DEFAULT NULL,
          `delivery_time_max` date DEFAULT NULL,
          `delivery_time_confirm_min` date DEFAULT NULL,
          `delivery_time_confirm_max` date DEFAULT NULL,
          `delivery_time_fast_pay_min` date DEFAULT NULL,
          `delivery_time_fast_pay_max` date DEFAULT NULL,
          `delivery_old_time_min` date DEFAULT NULL,
          `delivery_old_time_max` date DEFAULT NULL,
          `delivery_index` varchar(20) DEFAULT NULL,
          `delivery_country` int DEFAULT NULL,
          `delivery_region` varchar(50) DEFAULT NULL,
          `delivery_city` varchar(200) DEFAULT NULL,
          `delivery_address` varchar(300) DEFAULT NULL,
          `delivery_building` varchar(200) DEFAULT NULL,
          `delivery_phone_code` varchar(20) DEFAULT NULL,
          `delivery_phone` varchar(20) DEFAULT NULL,
          `sex` smallint DEFAULT NULL,
          `client_name` varchar(255) DEFAULT NULL,
          `client_surname` varchar(255) DEFAULT NULL,
          `company_name` varchar(255) DEFAULT NULL,
          `pay_type` smallint NOT NULL,
          `pay_date_execution` datetime DEFAULT NULL,
          `offset_date` datetime DEFAULT NULL,
          `offset_reason` smallint DEFAULT NULL,
          `proposed_date` datetime DEFAULT NULL,
          `ship_date` datetime DEFAULT NULL,
          `tracking_number` varchar(50) DEFAULT NULL,
          `manager_name` varchar(20) DEFAULT NULL,
          `manager_email` varchar(30) DEFAULT NULL,
          `manager_phone` varchar(20) DEFAULT NULL,
          `carrier_name` varchar(50) DEFAULT NULL,
          `carrier_contact_data` varchar(255) DEFAULT NULL,
          `locale` varchar(5) NOT NULL,
          `cur_rate` double DEFAULT '1',
          `currency` varchar(3) NOT NULL DEFAULT 'EUR',
          `measure` varchar(3) NOT NULL DEFAULT 'm',
          `name` varchar(200) NOT NULL,
          `description` varchar(1000) DEFAULT NULL,
          `create_date` datetime NOT NULL,
          `update_date` datetime DEFAULT NULL,
          `warehouse_data` longtext,
          `step` smallint NOT NULL DEFAULT '1',
          `address_equal` tinyint(1) DEFAULT '1',
          `bank_transfer_requested` tinyint(1) DEFAULT NULL,
          `accept_pay` tinyint(1) DEFAULT NULL,
          `cancel_date` datetime DEFAULT NULL,
          `weight_gross` double DEFAULT NULL,
          `product_review` tinyint(1) DEFAULT NULL,
          `mirror` smallint DEFAULT NULL,
          `process` tinyint(1) DEFAULT NULL,
          `fact_date` datetime DEFAULT NULL,
          `entrance_review` smallint DEFAULT NULL,
          `payment_euro` tinyint(1) DEFAULT '0',
          `spec_price` tinyint(1) DEFAULT NULL,
          `show_msg` tinyint(1) DEFAULT NULL,
          `delivery_price_euro` double DEFAULT NULL,
          `address_payer` int DEFAULT NULL,
          `sending_date` datetime DEFAULT NULL,
          `delivery_calculate_type` smallint DEFAULT '0',
          `full_payment_date` date DEFAULT NULL,
          `bank_details` longtext,
          `delivery_apartment_office` varchar(30) DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `IDX_delivery_country` (`delivery_country`),
          KEY `IDX_user_id` (`user_id`),
          KEY `IDX_create_date` (`create_date`),
          KEY `IDX_create_date_status` (`create_date`,`status`),
          KEY `IDX_hash` (`hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;
}
