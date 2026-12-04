<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Repository;

use App\Api\Order\Repository\OrdersRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Functional tests against a dedicated test table with the same schema as
 * the real `orders` table (created/dropped per test). The repository under
 * test is bound to the test table name directly, so nothing here ever writes
 * to the real `orders` table.
 */
final class OrdersRepositoryTest extends KernelTestCase
{
    private const TEST_TABLE = 'orders_soap_create_test';

    private Connection $connection;
    private OrdersRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement(self::ddl());
        $this->repository = new OrdersRepository($this->connection, self::TEST_TABLE);
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS `'.self::TEST_TABLE.'`');
        self::ensureKernelShutdown();
    }

    public function testInsertStoresProvidedValuesAndServerCreateDate(): void
    {
        $stored = $this->repository->insert($this->fullRow());

        self::assertGreaterThan(0, $stored['id']);
        self::assertSame('a1', $stored['hash']);
        self::assertSame(42, $stored['user_id']);
        self::assertSame('tok', $stored['token']);
        self::assertSame('A-10', $stored['number']);
        self::assertSame(2, $stored['status']);
        self::assertSame('client@example.com', $stored['email']);
        self::assertSame(1, $stored['vat_type']);
        self::assertSame('DE123', $stored['vat_number']);
        self::assertSame('TX1', $stored['tax_number']);
        self::assertSame(10, $stored['discount']);
        self::assertSame(9.5, $stored['delivery']);
        self::assertSame(1, $stored['delivery_type']);
        self::assertSame('2024-01-31', $stored['delivery_time_min']);
        self::assertSame('2024-02-05', $stored['delivery_time_max']);
        self::assertSame('2024-01-30', $stored['delivery_time_confirm_min']);
        self::assertSame('2024-02-04', $stored['delivery_time_confirm_max']);
        self::assertSame('2024-01-29', $stored['delivery_time_fast_pay_min']);
        self::assertSame('2024-01-30', $stored['delivery_time_fast_pay_max']);
        self::assertSame('2024-01-28', $stored['delivery_old_time_min']);
        self::assertSame('2024-01-27', $stored['delivery_old_time_max']);
        self::assertSame('10115', $stored['delivery_index']);
        self::assertSame(3, $stored['delivery_country']);
        self::assertSame('BR', $stored['delivery_region']);
        self::assertSame('Berlin', $stored['delivery_city']);
        self::assertSame('Str 1', $stored['delivery_address']);
        self::assertSame('B', $stored['delivery_building']);
        self::assertSame('+49', $stored['delivery_phone_code']);
        self::assertSame('123456', $stored['delivery_phone']);
        self::assertSame(1, $stored['sex']);
        self::assertSame('Jane', $stored['client_name']);
        self::assertSame('Doe', $stored['client_surname']);
        self::assertSame('ACME', $stored['company_name']);
        self::assertSame(2, $stored['pay_type']);
        self::assertSame('2024-01-31 10:20:30', $stored['pay_date_execution']);
        self::assertSame('2024-02-01 09:00:00', $stored['offset_date']);
        self::assertSame(2, $stored['offset_reason']);
        self::assertSame('2024-02-10 00:00:00', $stored['proposed_date']);
        self::assertSame('2024-02-08 08:30:00', $stored['ship_date']);
        self::assertSame('TRK123', $stored['tracking_number']);
        self::assertSame('Max', $stored['manager_name']);
        self::assertSame('m@x.co', $stored['manager_email']);
        self::assertSame('555', $stored['manager_phone']);
        self::assertSame('DHL', $stored['carrier_name']);
        self::assertSame('d@h.l', $stored['carrier_contact_data']);
        self::assertSame('en', $stored['locale']);
        self::assertSame(1.08, $stored['cur_rate']);
        self::assertSame('USD', $stored['currency']);
        self::assertSame('m2', $stored['measure']);
        self::assertSame('Order 1', $stored['name']);
        self::assertSame('Test', $stored['description']);
        self::assertSame('WH data', $stored['warehouse_data']);
        self::assertSame(2, $stored['step']);
        self::assertSame(0, $stored['address_equal']);
        self::assertSame(1, $stored['bank_transfer_requested']);
        self::assertSame(1, $stored['accept_pay']);
        self::assertSame('2024-02-02 12:00:00', $stored['cancel_date']);
        self::assertSame(2.5, $stored['weight_gross']);
        self::assertSame(1, $stored['product_review']);
        self::assertSame(3, $stored['mirror']);
        self::assertSame(1, $stored['process']);
        self::assertSame('2024-02-09 07:00:00', $stored['fact_date']);
        self::assertSame(1, $stored['entrance_review']);
        self::assertSame(1, $stored['payment_euro']);
        self::assertSame(0, $stored['spec_price']);
        self::assertSame(1, $stored['show_msg']);
        self::assertSame(12.75, $stored['delivery_price_euro']);
        self::assertSame(7, $stored['address_payer']);
        self::assertSame('2024-02-07 06:00:00', $stored['sending_date']);
        self::assertSame(1, $stored['delivery_calculate_type']);
        self::assertSame('2024-03-01', $stored['full_payment_date']);
        self::assertSame('IBAN', $stored['bank_details']);
        self::assertSame('Ofc 4', $stored['delivery_apartment_office']);
        self::assertSame(null, $stored['update_date']);
        self::assertIsString($stored['create_date']);
        self::assertLessThanOrEqual(5, abs(time() - strtotime($stored['create_date'])));
    }

    public function testInsertWithMandatoryOnlyAppliesDbDefaultsAndNulls(): void
    {
        $stored = $this->repository->insert([
            'hash' => 'min',
            'token' => 'tok',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'Minimal',
        ]);

        self::assertSame(1, $stored['status']);
        self::assertSame(0, $stored['vat_type']);
        self::assertSame(0, $stored['delivery_type']);
        self::assertSame(1.0, $stored['cur_rate']);
        self::assertSame('EUR', $stored['currency']);
        self::assertSame('m', $stored['measure']);
        self::assertSame(1, $stored['step']);
        self::assertSame(1, $stored['address_equal']);
        self::assertSame(0, $stored['payment_euro']);
        self::assertSame(0, $stored['delivery_calculate_type']);

        self::assertNull($stored['user_id']);
        self::assertNull($stored['number']);
        self::assertNull($stored['email']);
        self::assertNull($stored['delivery_time_min']);
        self::assertNull($stored['pay_date_execution']);
        self::assertNull($stored['warehouse_data']);
        self::assertNull($stored['update_date']);
    }

    public function testInsertCreatesIndependentRows(): void
    {
        $first = $this->repository->insert($this->fullRow());
        $second = $this->repository->insert($this->fullRow());

        self::assertGreaterThan($first['id'], $second['id']);
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM `%s`', self::TEST_TABLE)),
        );
    }

    public function testFindByIdReturnsNullForUnknownId(): void
    {
        self::assertNull($this->repository->findById(999999));
    }

    public function testUpdateChangesOnlyProvidedColumns(): void
    {
        $before = $this->repository->insert($this->fullRow());
        $id = $before['id'];

        $after = $this->repository->update($id, ['email' => 'new@example.com', 'status' => '5']);

        self::assertNotNull($after);
        self::assertSame('new@example.com', $after['email']);
        self::assertSame(5, $after['status']);
        self::assertSame($before['hash'], $after['hash']);
        self::assertSame($before['user_id'], $after['user_id']);
        self::assertSame($before['delivery'], $after['delivery']);
        self::assertSame($before['client_name'], $after['client_name']);
        self::assertSame($before['pay_type'], $after['pay_type']);
        self::assertSame($before['ship_date'], $after['ship_date']);
        self::assertSame($before['name'], $after['name']);
        self::assertSame($before['currency'], $after['currency']);
        self::assertSame($before['full_payment_date'], $after['full_payment_date']);
        self::assertSame($before['create_date'], $after['create_date'], 'create_date is never touched by update.');
    }

    public function testUpdateExplicitNullClearsNullableColumn(): void
    {
        $before = $this->repository->insert($this->fullRow());

        $after = $this->repository->update($before['id'], ['email' => null, 'delivery_time_min' => null]);

        self::assertNotNull($after);
        self::assertNull($after['email']);
        self::assertNull($after['delivery_time_min']);
        self::assertSame($before['number'], $after['number']);
    }

    public function testUpdateRefreshesUpdateDateEvenForIdenticalValues(): void
    {
        $before = $this->repository->insert($this->fullRow());
        $this->connection->executeStatement(
            sprintf('UPDATE `%s` SET `update_date` = :d WHERE `id` = :id', self::TEST_TABLE),
            ['d' => '2000-01-01 00:00:00', 'id' => $before['id']],
        );

        $after = $this->repository->update($before['id'], ['email' => $before['email']]);

        self::assertNotNull($after);
        self::assertIsString($after['update_date']);
        self::assertGreaterThan('2000-01-01 00:00:00', $after['update_date']);
        self::assertSame($before['create_date'], $after['create_date']);
    }

    public function testUpdateEmptyPatchStillRefreshesUpdateDate(): void
    {
        $before = $this->repository->insert($this->fullRow());

        $after = $this->repository->update($before['id'], []);

        self::assertNotNull($after);
        self::assertIsString($after['update_date']);
        self::assertLessThanOrEqual(5, abs(time() - strtotime($after['update_date'])));
        self::assertSame($before['email'], $after['email']);
    }

    public function testUpdateDropsColumnsOutsideTheContractWhitelist(): void
    {
        $before = $this->repository->insert($this->fullRow());

        $after = $this->repository->update($before['id'], [
            'email' => 'still@example.com',
            'evil' => 'injected',
            'id' => '777',
            'create_date' => '1999-01-01 00:00:00',
        ]);

        self::assertNotNull($after);
        self::assertSame('still@example.com', $after['email']);
        self::assertSame($before['id'], $after['id'], 'id is server-managed and cannot be patched.');
        self::assertSame($before['create_date'], $after['create_date'], 'create_date is server-managed and cannot be patched.');
        self::assertSame($before['name'], $after['name']);
    }

    public function testUpdateReturnsNullForUnknownId(): void
    {
        self::assertNull($this->repository->update(999999, ['email' => 'nope@example.com']));
        self::assertNull($this->repository->findById(999999));
    }

    /**
     * @return array<string, string>
     */
    private function fullRow(): array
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
            'pay_date_execution' => '2024-01-31 10:20:30',
            'offset_date' => '2024-02-01 09:00:00',
            'offset_reason' => '2',
            'proposed_date' => '2024-02-10 00:00:00',
            'ship_date' => '2024-02-08 08:30:00',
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
            'cancel_date' => '2024-02-02 12:00:00',
            'weight_gross' => '2.5',
            'product_review' => '1',
            'mirror' => '3',
            'process' => '1',
            'fact_date' => '2024-02-09 07:00:00',
            'entrance_review' => '1',
            'payment_euro' => '1',
            'spec_price' => '0',
            'show_msg' => '1',
            'delivery_price_euro' => '12.75',
            'address_payer' => '7',
            'sending_date' => '2024-02-07 06:00:00',
            'delivery_calculate_type' => '1',
            'full_payment_date' => '2024-03-01',
            'bank_details' => 'IBAN',
            'delivery_apartment_office' => 'Ofc 4',
        ];
    }

    private static function ddl(): string
    {
        return str_replace('__TABLE__', self::TEST_TABLE, <<<'SQL'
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
            SQL);
    }
}
