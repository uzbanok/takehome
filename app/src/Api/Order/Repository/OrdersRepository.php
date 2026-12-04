<?php

declare(strict_types=1);

namespace App\Api\Order\Repository;

use App\Api\Order\Soap\OrderContract;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * DBAL persistence for the externally-owned `orders` table (no ORM). The
 * table name resolves from the ORDERS_TABLE env var (default "orders") so
 * functional tests can point the repository at a dedicated test table and
 * never touch the real one. Server-managed columns are owned here:
 * `create_date` is set at insert and never updated, `update_date` is
 * refreshed on every successful update.
 */
final readonly class OrdersRepository
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_]+$/';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%env(string:ORDERS_TABLE)%')]
        private readonly string $table,
    ) {
        if (1 !== preg_match(self::IDENTIFIER_PATTERN, $this->table)) {
            throw new \InvalidArgumentException(sprintf('Invalid ORDERS_TABLE identifier "%s".', $this->table));
        }
    }

    /**
     * Inserts a new row (no deduplication) with the server-set `create_date`
     * and returns the stored row including the generated id and every DB
     * default applied to omitted columns.
     *
     * @param array<string, string> $row validated contract columns
     *
     * @return array<string, int|float|string|null>
     */
    public function insert(array $row): array
    {
        $columns = $this->contractColumns($row, allowEmpty: false);
        $columns[] = OrderContract::CREATE_DATE;

        $placeholders = implode(', ', array_map(static fn (string $column): string => ':'.$column, $columns));
        $quoted = implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns));
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $this->table, $quoted, $placeholders);

        $params = [];
        foreach ($columns as $column) {
            $params[$column] = OrderContract::CREATE_DATE === $column
                ? (new \DateTimeImmutable())->format('Y-m-d H:i:s')
                : $row[$column];
        }

        $this->connection->executeStatement($sql, $params);

        $id = (int) $this->connection->lastInsertId();
        $stored = $this->findById($id);
        if (null === $stored) {
            throw new \RuntimeException(sprintf('Inserted order %d cannot be read back.', $id));
        }

        return $stored;
    }

    /**
     * @return array<string, int|float|string|null>|null
     */
    public function findById(int $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT * FROM `%s` WHERE `%s` = :id', $this->table, OrderContract::ID),
            ['id' => $id],
        );

        return false === $row ? null : $row;
    }

    /**
     * Patches the row: only provided contract columns enter the SET clause
     * (explicit nulls included for nullable columns) plus the refreshed
     * `update_date`; `create_date` is never touched. Returns the resulting
     * row, or null when the id vanished between the caller's existence check
     * and this write.
     *
     * @param array<string, string|null> $patch validated contract columns
     *
     * @return array<string, int|float|string|null>|null
     */
    public function update(int $id, array $patch): ?array
    {
        $columns = $this->contractColumns($patch, allowEmpty: true);
        $columns[] = OrderContract::UPDATE_DATE;

        $assignments = implode(', ', array_map(
            static fn (string $column): string => sprintf('`%s` = :%s', $column, $column),
            $columns,
        ));
        $sql = sprintf('UPDATE `%s` SET %s WHERE `%s` = :%s', $this->table, $assignments, OrderContract::ID, OrderContract::ID);

        $params = [OrderContract::ID => $id];
        foreach ($columns as $column) {
            $params[$column] = OrderContract::UPDATE_DATE === $column
                ? (new \DateTimeImmutable())->format('Y-m-d H:i:s')
                : $patch[$column];
        }

        $this->connection->executeStatement($sql, $params);

        // Not rowCount(): MySQL reports changed rows, so a patch that sets
        // identical values affects 0 rows on an existing order — existence
        // is decided by the read-back instead.
        return $this->findById($id);
    }

    /**
     * Filters arbitrary input down to the fixed contract whitelist, dropping
     * unknown keys; nullable-column nulls pass through.
     *
     * @param array<string, string|null> $row
     *
     * @return list<string>
     */
    private function contractColumns(array $row, bool $allowEmpty): array
    {
        $columns = [];
        foreach (OrderContract::FIELDS as $column => $spec) {
            if (\array_key_exists($column, $row)) {
                $columns[] = $column;
            }
        }

        if (!$allowEmpty && [] === $columns) {
            throw new \InvalidArgumentException('An order requires at least one contract column.');
        }

        return $columns;
    }
}
