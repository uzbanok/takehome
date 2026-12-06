<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Repository;

use App\Api\Order\Repository\OrdersRepository;
use App\Tests\Fixtures\OrdersTestSchema;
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
        $this->connection->executeStatement(OrdersTestSchema::ddl(self::TEST_TABLE));
        $this->repository = new OrdersRepository($this->connection, self::TEST_TABLE);
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS `'.self::TEST_TABLE.'`');
        self::ensureKernelShutdown();
    }

    public function testInsertStoresProvidedValuesAndServerCreateDate(): void
    {
        $stored = $this->repository->insert(OrdersTestSchema::fullRow());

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
        $first = $this->repository->insert(OrdersTestSchema::fullRow());
        $second = $this->repository->insert(OrdersTestSchema::fullRow());

        self::assertGreaterThan($first['id'], $second['id']);
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM `%s`', self::TEST_TABLE)),
        );
    }

    /**
     * Server-managed columns passed among the row values are silently
     * overwritten: no duplicate-column error, no caller value survives.
     */
    public function testInsertSilentlyOverwritesServerManagedColumns(): void
    {
        $stored = $this->repository->insert(array_merge(OrdersTestSchema::fullRow(), [
            'id' => '999',
            'create_date' => '1999-01-01 00:00:00',
            'update_date' => '1999-01-01 00:00:00',
        ]));

        self::assertGreaterThan(0, $stored['id']);
        self::assertNotSame(999, $stored['id']);
        self::assertLessThanOrEqual(5, abs(time() - strtotime((string) $stored['create_date'])), 'create_date is server-set.');
        self::assertNull($stored['update_date'], 'update_date stays NULL until the first update.');
    }

    public function testFindByIdReturnsNullForUnknownId(): void
    {
        self::assertNull($this->repository->findById(999999));
    }

    public function testUpdateChangesOnlyProvidedColumns(): void
    {
        $before = $this->repository->insert(OrdersTestSchema::fullRow());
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
        $before = $this->repository->insert(OrdersTestSchema::fullRow());

        $after = $this->repository->update($before['id'], ['email' => null, 'delivery_time_min' => null]);

        self::assertNotNull($after);
        self::assertNull($after['email']);
        self::assertNull($after['delivery_time_min']);
        self::assertSame($before['number'], $after['number']);
    }

    public function testUpdateRefreshesUpdateDateEvenForIdenticalValues(): void
    {
        $before = $this->repository->insert(OrdersTestSchema::fullRow());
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
        $before = $this->repository->insert(OrdersTestSchema::fullRow());

        $after = $this->repository->update($before['id'], []);

        self::assertNotNull($after);
        self::assertIsString($after['update_date']);
        self::assertLessThanOrEqual(5, abs(time() - strtotime($after['update_date'])));
        self::assertSame($before['email'], $after['email']);
    }

    /**
     * The repository takes patch keys at face value (they are the request
     * DTO's own properties); anything that is not a plain identifier is
     * rejected outright instead of reaching the SQL layer.
     */
    public function testUpdateRejectsColumnsOutsideTheIdentifierPattern(): void
    {
        $before = $this->repository->insert(OrdersTestSchema::fullRow());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid order column identifier');

        $this->repository->update($before['id'], [
            'email' => 'still@example.com',
            'evil; DROP TABLE orders' => 'injected',
        ]);
    }

    public function testUpdateReturnsNullForUnknownId(): void
    {
        self::assertNull($this->repository->update(999999, ['email' => 'nope@example.com']));
        self::assertNull($this->repository->findById(999999));
    }

    /**
     * The server-managed patch keys are silently overwritten: the $id
     * argument wins over a passed id, `update_date` is server-set and
     * `create_date` keeps its stored value.
     */
    public function testUpdateSilentlyOverwritesServerManagedColumns(): void
    {
        $before = $this->repository->insert(OrdersTestSchema::fullRow());

        $after = $this->repository->update((int) $before['id'], [
            'email' => 'new@example.com',
            'id' => '777',
            'create_date' => '1999-01-01 00:00:00',
            'update_date' => '1999-01-01 00:00:00',
        ]);

        self::assertNotNull($after);
        self::assertSame($before['id'], $after['id'], 'The $id argument wins over a passed id.');
        self::assertSame('new@example.com', $after['email']);
        self::assertSame($before['create_date'], $after['create_date'], 'create_date keeps its stored value.');
        self::assertGreaterThan('1999-01-01 00:00:00', $after['update_date'], 'update_date is server-set.');
    }
}
