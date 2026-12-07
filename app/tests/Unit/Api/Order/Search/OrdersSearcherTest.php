<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Search;

use App\Api\Order\Search\ManticoreClientInterface;
use App\Api\Order\Search\OrdersSearcher;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the search service against a stubbed Manticore client and
 * an in-memory DBAL spy: ordering, score attachment and vanished-id
 * filtering are asserted without a live Manticore or database.
 */
final class OrdersSearcherTest extends TestCase
{
    public function testAttachesScoreAndKeepsRelevanceOrder(): void
    {
        $rows = [
            22 => ['id' => 22, 'hash' => 'h22', 'client_name' => 'First'],
            7 => ['id' => 7, 'hash' => 'h07', 'client_name' => 'Second'],
        ];
        $searcher = $this->searcher(
            hits: [['id' => 22, 'weight' => 2500], ['id' => 7, 'weight' => 1200]],
            rowsById: $rows,
            executedSql: $sql,
            boundIds: $ids,
        );

        $results = $searcher->search('first', 10, 0);

        self::assertSame([
            ['id' => 22, 'hash' => 'h22', 'client_name' => 'First', 'score' => 2500],
            ['id' => 7, 'hash' => 'h07', 'client_name' => 'Second', 'score' => 1200],
        ], $results);
        self::assertSame('SELECT * FROM `orders` WHERE `id` IN (?, ?)', $sql);
        self::assertSame([22, 7], $ids);
    }

    public function testDropsIdsVanishedBetweenIndexAndQuery(): void
    {
        $searcher = $this->searcher(
            hits: [['id' => 22, 'weight' => 2500], ['id' => 99, 'weight' => 2400], ['id' => 7, 'weight' => 10]],
            rowsById: [
                7 => ['id' => 7, 'hash' => 'h07'],
                22 => ['id' => 22, 'hash' => 'h22'],
            ],
        );

        $results = $searcher->search('gone', 10, 0);

        self::assertSame([
            ['id' => 22, 'hash' => 'h22', 'score' => 2500],
            ['id' => 7, 'hash' => 'h07', 'score' => 10],
        ], $results);
    }

    public function testEmptyHitListSkipsDatabase(): void
    {
        $connection = self::createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAllAssociative');
        $searcher = $this->searcher(hits: [], rowsById: [], connection: $connection);

        self::assertSame([], $searcher->search('nothing', 10, 0));
    }

    public function testPassesPaginationToManticore(): void
    {
        $manticore = self::createMock(ManticoreClientInterface::class);
        $manticore->expects(self::once())
            ->method('search')
            ->with('orders', 'jane', 5, 10)
            ->willReturn([]);
        $searcher = $this->searcher(hits: [], rowsById: [], manticore: $manticore);

        self::assertSame([], $searcher->search('jane', 5, 10));
    }

    public function testSingleHitUsesSinglePlaceholder(): void
    {
        $searcher = $this->searcher(
            hits: [['id' => 42, 'weight' => 999]],
            rowsById: [42 => ['id' => 42, 'hash' => 'h42']],
            executedSql: $sql,
        );

        $results = $searcher->search('x', 1, 0);

        self::assertSame('SELECT * FROM `orders` WHERE `id` IN (?)', $sql);
        self::assertSame([['id' => 42, 'hash' => 'h42', 'score' => 999]], $results);
    }

    /**
     * @param list<array{id: int, weight: int}>          $hits
     * @param array<int, array<string, int|string>>      $rowsById
     * @param (ManticoreClientInterface&MockObject)|null $manticore
     * @param (Connection&MockObject)|null               $connection
     * @param list<int>|null                             $boundIds
     */
    private function searcher(
        array $hits,
        array $rowsById,
        ?ManticoreClientInterface $manticore = null,
        ?Connection $connection = null,
        ?string &$executedSql = null,
        ?array &$boundIds = null,
    ): OrdersSearcher {
        $manticore ??= self::createStub(ManticoreClientInterface::class);
        $stub = $manticore->method('search');
        $stub->willReturn($hits);

        $connection ??= self::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            /**
             * @param list<int> $params
             *
             * @return list<array<string, int|string>>
             */
            function (string $sql, array $params = []) use ($rowsById, &$executedSql, &$boundIds): array {
                $executedSql = $sql;
                $boundIds = $params;

                return array_values(array_filter(
                    $rowsById,
                    static fn (array $row): bool => \in_array($row['id'], $params, true),
                ));
            },
        );

        return new OrdersSearcher($manticore, $connection, 'orders', 'orders');
    }
}
