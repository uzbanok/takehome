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
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Created Manticore table "orders".', $tester->getDisplay());
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
    }

    public function testEmptyTableWithEmptyOrdersIsSkipped(): void
    {
        $command = $this->command(
            manticoreStats: ['count' => 0, 'maxId' => 0],
            ensureTableCreated: false,
            dbStats: ['count' => 0, 'maxId' => 0],
            dbRows: [],
            replaced: $replaced,
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Skipped re-index', $tester->getDisplay());
        self::assertSame([], $replaced, 'Nothing to index must not push any batch.');
    }

    public function testCountMismatchTriggersFullReindex(): void
    {
        $rows = $this->rows(3);
        $command = $this->command(
            manticoreStats: ['count' => 2, 'maxId' => 9],
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $rows,
            replaced: $replaced,
        );

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertStringNotContainsString('Skipped', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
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
        );

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
    }

    public function testMatchingStatsAreANoOp(): void
    {
        $command = $this->command(
            manticoreStats: ['count' => 3, 'maxId' => 9],
            ensureTableCreated: false,
            dbStats: ['count' => 3, 'maxId' => 9],
            dbRows: $this->rows(3),
            replaced: $replaced,
        );

        $tester = new CommandTester($command);
        $statusCode = $tester->execute([]);

        self::assertSame(0, $statusCode);
        self::assertStringContainsString('Skipped re-index: Manticore table "orders" holds 3 documents (max id 9), matching 3 orders.', $tester->getDisplay());
        self::assertStringNotContainsString('Re-indexed', $tester->getDisplay());
        self::assertSame([], $replaced);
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
        );

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Re-indexed 3 orders', $tester->getDisplay());
        self::assertSame([$rows], $replaced);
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
     *
     * @param-out list<list<array<string, int|string>>> $replaced
     */
    private function command(
        ?array $manticoreStats,
        bool $ensureTableCreated,
        array $dbStats,
        array $dbRows,
        &$replaced,
    ): ManticoreSetupCommand {
        $replaced = [];

        $manticore = self::createStub(ManticoreClientInterface::class);
        $manticore->method('ensureTable')->willReturn($ensureTableCreated);
        $manticore->method('tableStats')->willReturn($manticoreStats);
        $manticore->method('replace')->willReturnCallback(
            function (string $table, iterable $rows) use (&$replaced): void {
                $replaced[] = \is_array($rows) ? $rows : iterator_to_array($rows);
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
