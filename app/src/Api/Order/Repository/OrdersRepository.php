<?php

declare(strict_types=1);

namespace App\Api\Order\Repository;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * DBAL persistence for the externally-owned `orders` table (no ORM). The
 * table name resolves from the ORDERS_TABLE env var (default "orders") so
 * functional tests can point the repository at a dedicated test table and
 * never touch the real one. Server-managed columns are owned here: an `id`,
 * `create_date` or `update_date` passed among the row values is silently
 * stripped, `create_date` is set at insert and never updated, `update_date`
 * is refreshed on every successful update (the update's $id argument
 * carries the row identifier).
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
     * default applied to omitted columns. Server-managed columns passed in
     * the row are silently overwritten: they are stripped before the write,
     * so no caller value can reach `id`, `create_date` or `update_date`.
     *
     * @param array<string, string> $row validated contract columns
     *
     * @return array<string, int|float|string|null>
     */
    public function insert(array $row): array
    {
        unset($row['id'], $row['create_date'], $row['update_date']);

        $columns = $this->contractColumns($row, allowEmpty: false);
        $columns[] = 'create_date';

        $placeholders = implode(', ', array_map(static fn (string $column): string => ':'.$column, $columns));
        $quoted = implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns));
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $this->table, $quoted, $placeholders);

        $params = [];
        foreach ($columns as $column) {
            $params[$column] = 'create_date' === $column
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
            sprintf('SELECT * FROM `%s` WHERE `id` = :id', $this->table),
            ['id' => $id],
        );

        return false === $row ? null : $row;
    }

    /**
     * Replaces every contract column of the row (full replacement: all
     * contract columns enter the SET clause, explicit nulls included for
     * nullable columns) plus the refreshed `update_date`; `create_date` is
     * never touched. Server-managed columns passed in the patch (`id`,
     * `create_date`, `update_date`) are silently overwritten: they are
     * stripped before the write, the row identifier comes from the $id
     * argument, `update_date` is set server-side and `create_date` keeps
     * its stored value. Returns the resulting row, or null when the id
     * vanished between the caller's existence check and this write.
     *
     * @param array<string, string|null> $patch validated contract columns
     *
     * @return array<string, int|float|string|null>|null
     */
    public function update(int $id, array $patch): ?array
    {
        unset($patch['id'], $patch['create_date'], $patch['update_date']);

        $columns = $this->contractColumns($patch, allowEmpty: true);
        $columns[] = 'update_date';

        $assignments = implode(', ', array_map(
            static fn (string $column): string => sprintf('`%s` = :%s', $column, $column),
            $columns,
        ));
        $sql = sprintf('UPDATE `%s` SET %s WHERE `id` = :id', $this->table, $assignments);

        $params = ['id' => $id];
        foreach ($columns as $column) {
            $params[$column] = 'update_date' === $column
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
     * The columns of a request DTO row/patch map: the keys are the request
     * DTO's own properties, i.e. always real contract columns. Nullable-
     * column nulls pass through on update. Column names are interpolated
     * into the SQL, so anything outside the identifier pattern is rejected
     * outright.
     *
     * @param array<string, string|null> $row
     *
     * @return list<string>
     */
    private function contractColumns(array $row, bool $allowEmpty): array
    {
        $columns = array_keys($row);

        foreach ($columns as $column) {
            if (1 !== preg_match(self::IDENTIFIER_PATTERN, $column)) {
                throw new \InvalidArgumentException(sprintf('Invalid order column identifier "%s".', $column));
            }
        }

        if (!$allowEmpty && [] === $columns) {
            throw new \InvalidArgumentException('An order requires at least one contract column.');
        }

        return $columns;
    }
}
