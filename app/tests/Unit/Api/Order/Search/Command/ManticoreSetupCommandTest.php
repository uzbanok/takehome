<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Search\Command;

use App\Api\Order\Search\Command\ManticoreSetupCommand;
use App\Api\Order\Search\ManticoreClientInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Unit tests for the setup command's decision branches, with a stubbed
 * Manticore client and a stubbed DBAL connection (no live Manticore, no DB).
 */
final class ManticoreSetupCommandTest extends TestCase
{
    private const ORDERS_SQL = 'SELECT COUNT(*) AS cnt, MAX(id) AS max_id FROM `orders`';
    private const ROWS_SQL = 'SELECT * FROM `orders`';

    public function testMissingTableIsCreatedAndFullyIndexed(): void
    {
        $rows = $this->rows(3);
        $command = $this->command(
            manticoreStats: null,
            ensureTableCreated: true,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $rows,
            replaced: $replaced,
            cleared: $cleared,
            settledStats: ['count' => 3, 'maxId' => 9],
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Created Manticore table "orders".', $tester->getDisplay());
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
        self::assertSame([], $cleared, 'A freshly created table holds no stale documents.');
    }

    public function testEmptyTableWithEmptyOrdersIsSkipped(): void
    {
        $command = $this->command(
            manticoreStats: ['count' => 0, 'maxId' => 0],
            ensureTableCreated: false,
            dbStats: ['count' => 0, 'maxId' => 0],
            dbRows: [],
            replaced: $replaced,
            cleared: $cleared,
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Skipped re-index', $tester->getDisplay());
        self::assertSame([], $replaced, 'Nothing to index must not push any batch.');
        self::assertSame([], $cleared);
    }

    public function testCountMismatchTriggersClearAndFullReindex(): void
    {
        $rows = $this->rows(3);
        $command = $this->command(
            manticoreStats: ['count' => 2, 'maxId' => 9],
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $rows,
            replaced: $replaced,
            cleared: $cleared,
            settledStats: ['count' => 3, 'maxId' => 9],
        );

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Cleared Manticore table "orders" for a full re-index.', $tester->getDisplay());
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertStringNotContainsString('Skipped', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
        self::assertSame(['orders'], $cleared);
    }

    public function testMaxIdMismatchWithMatchingCountTriggersFullReindex(): void
    {
        $rows = $this->rows(3);
        $command = $this->command(
            manticoreStats: ['count' => 3, 'maxId' => 8],
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $rows,
            replaced: $replaced,
            cleared: $cleared,
            settledStats: ['count' => 3, 'maxId' => 9],
        );

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
        self::assertSame(['orders'], $cleared);
    }

    public function testMatchingStatsAreANoOp(): void
    {
        $command = $this->command(
            manticoreStats: ['count' => 3, 'maxId' => 9],
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $this->rows(3),
            replaced: $replaced,
            cleared: $cleared,
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Skipped re-index: Manticore table "orders" holds 3 documents (max id 9), matching 3 orders.', $tester->getDisplay());
        self::assertStringNotContainsString('Re-indexed', $tester->getDisplay());
        self::assertSame([], $replaced);
        self::assertSame([], $cleared);
    }

    public function testVanishedTableAfterEnsureIsStillIndexed(): void
    {
        $rows = $this->rows(3);
        $command = $this->command(
            manticoreStats: null,
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $rows,
            replaced: $replaced,
            cleared: $cleared,
            settledStats: ['count' => 3, 'maxId' => 9],
        );

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
        self::assertSame([], $cleared, 'A missing table must not be truncated.');
    }

    public function testUnsettledStatsAfterReindexEmitWarning(): void
    {
        $rows = $this->rows(3);
        // settledStats left null: every verification read keeps reporting the
        // stale stats, so the command must warn instead of claiming success.
        $command = $this->command(
            manticoreStats: ['count' => 2, 'maxId' => 9],
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $rows,
            replaced: $replaced,
            cleared: $cleared,
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertStringContainsString('run the command again', $tester->getDisplay());
    }

    public function testInvalidTableIdentifierIsRejected(): void
    {
        $manticore = self::createStub(ManticoreClientInterface::class);
        $connection = $this->connection(['count' => 0, 'maxId' => 0], []);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid MANTICORE_TABLE identifier');

        new ManticoreSetupCommand($manticore, $connection, 'orders', 'bad-name');
    }

    /**
     * @param array{count: int, maxId: int}|null    $manticoreStats
     * @param array{count: int, maxId: int}         $dbStats
     * @param list<array<string, int|string>>       $dbRows
     * @param list<list<array<string, int|string>>> $replaced
     * @param list<string>                          $cleared
     * @param array{count: int, maxId: int}|null    $settledStats   stats reported by every verification read (null: never settle)
     *
     * @param-out list<list<array<string, int|string>>> $replaced
     * @param-out list<string>                          $cleared
     */
    private function command(
        ?array $manticoreStats,
        bool $ensureTableCreated,
        array $dbStats,
        array $dbRows,
        &$replaced,
        &$cleared,
        ?array $settledStats = null,
    ): ManticoreSetupCommand {
        $replaced = [];
        $cleared = [];

        $manticore = self::createStub(ManticoreClientInterface::class);
        $manticore->method('ensureTable')->willReturn($ensureTableCreated);
        // Read #1 drives the re-index decision; every later read verifies the
        // re-index settled. Without settled stats the lag never resolves.
        $decisionRead = true;
        $manticore->method('tableStats')->willReturnCallback(
            static function () use (&$decisionRead, $manticoreStats, $settledStats): ?array {
                if ($decisionRead) {
                    $decisionRead = false;

                    return $manticoreStats;
                }

                return $settledStats ?? $manticoreStats;
            },
        );
        $manticore->method('replace')->willReturnCallback(
            function (string $table, iterable $rows) use (&$replaced): void {
                $replaced[] = \is_array($rows) ? $rows : iterator_to_array($rows);
            },
        );
        $manticore->method('clearTable')->willReturnCallback(
            function (string $table) use (&$cleared): void {
                $cleared[] = $table;
            },
        );

        return new ManticoreSetupCommand(
            $manticore,
            $this->connection($dbStats, $dbRows),
            'orders',
            'orders',
        );
    }

    /**
     * @param array{count: int, maxId: int}   $stats
     * @param list<array<string, int|string>> $rows
     *
     * @return Connection&\PHPUnit\Framework\MockObject\Stub
     */
    private function connection(array $stats, array $rows): Connection
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturnMap([
            [self::ORDERS_SQL, [], [], ['cnt' => $stats['count'], 'max_id' => $stats['maxId']]],
        ]);

        $result = self::createStub(Result::class);
        $result->method('iterateAssociative')->willReturnCallback(
            static fn (): \Generator => yield from $rows,
        );
        $connection->method('executeQuery')->willReturnMap([
            [self::ROWS_SQL, [], [], $result],
        ]);

        return $connection;
    }

    /**
     * @return list<array<string, int|string>>
     */
    private function rows(int $count): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; ++$i) {
            $rows[] = ['id' => $i * 3, 'hash' => 'h'.$i];
        }

        return $rows;
    }
}
