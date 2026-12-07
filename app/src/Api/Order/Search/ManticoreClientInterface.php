<?php

declare(strict_types=1);

namespace App\Api\Order\Search;

interface ManticoreClientInterface
{
    /**
     * Runs a prefix MATCH query against every indexed field and returns the
     * hits in relevance order (best first). An empty query yields no hits
     * without contacting Manticore.
     *
     * @return list<array{id: int, weight: int}>
     */
    public function search(string $table, string $query, int $limit, int $offset): array;

    /**
     * The document count and the maximum document id of the table, or null
     * when the table does not exist.
     *
     * @return array{count: int, maxId: int}|null
     */
    public function tableStats(string $table): ?array;

    /**
     * Creates the table (every search field as a full-text field with prefix
     * indexing) when it does not exist yet, and reports whether it was
     * created.
     */
    public function ensureTable(string $table): bool;

    /**
     * Replaces the given order rows in batches; every row carries its "id"
     * plus column values, and only the indexed full-text fields are stored.
     * Rows may stream (a generator): only the current batch is held in
     * memory.
     *
     * @param iterable<array<string, int|float|string|null>> $rows
     */
    public function replace(string $table, iterable $rows): void;

    /**
     * Removes every document from the table. A full re-index needs this:
     * replace alone never drops documents that vanished from the orders
     * table, which would leave the document count permanently mismatched.
     */
    public function clearTable(string $table): void;
}
