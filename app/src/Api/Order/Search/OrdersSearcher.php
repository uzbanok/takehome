<?php

declare(strict_types=1);

namespace App\Api\Order\Search;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Combines Manticore relevance ranking with the orders table: the search
 * engine resolves matching ids, the full rows are read back from the orders
 * table by id, and every hit leaves with its "score" attached in relevance
 * order. Ids that vanished from the orders table between indexing and the
 * query are dropped.
 */
final readonly class OrdersSearcher
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_]+$/';

    public function __construct(
        private readonly ManticoreClientInterface $manticore,
        private readonly Connection $connection,
        #[Autowire('%env(string:ORDERS_TABLE)%')] private readonly string $ordersTable,
        #[Autowire('%env(string:MANTICORE_TABLE)%')] private readonly string $manticoreTable,
    ) {
        if (1 !== preg_match(self::IDENTIFIER_PATTERN, $this->ordersTable)) {
            throw new \InvalidArgumentException(sprintf('Invalid ORDERS_TABLE identifier "%s".', $this->ordersTable));
        }
    }

    /**
     * @return list<array<string, int|float|string|null>> every hit is a full
     *                                                    order row (all columns, verbatim column names) plus "score"
     */
    public function search(string $query, int $limit, int $offset): array
    {
        $hits = $this->manticore->search($this->manticoreTable, $query, $limit, $offset);
        if ([] === $hits) {
            return [];
        }

        $ids = array_map(static fn (array $hit): int => $hit['id'], $hits);
        $placeholders = implode(', ', array_fill(0, \count($ids), '?'));
        $rows = $this->connection->fetchAllAssociative(
            sprintf('SELECT * FROM `%s` WHERE `id` IN (%s)', $this->ordersTable, $placeholders),
            $ids,
        );

        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[(int) $row['id']] = $row;
        }

        $results = [];
        foreach ($hits as $hit) {
            $row = $rowsById[$hit['id']] ?? null;
            if (null === $row) {
                continue;
            }
            $row['score'] = $hit['weight'];
            $results[] = $row;
        }

        return $results;
    }
}
