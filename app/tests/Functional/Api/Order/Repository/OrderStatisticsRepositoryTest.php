<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Repository;

use App\Api\Order\Repository\OrderStatisticsRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Read-only functional tests against the real database from DATABASE_URL.
 * Ground truth is computed with DATE_FORMAT() grouping and YEAR()/MONTH()
 * predicates — deliberately different SQL than the implementation's sargable
 * ranges and YEAR()/MONTH()/DAY() grouping — so the comparison is meaningful.
 * Nothing in these tests writes to the database.
 */
final class OrderStatisticsRepositoryTest extends KernelTestCase
{
    private Connection $connection;
    private OrderStatisticsRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->repository = new OrderStatisticsRepository($connection);
    }

    public function testYearLevelMatchesGroundTruth(): void
    {
        $groundTruth = $this->groundTruthYears();
        self::assertNotEmpty($groundTruth, 'The orders table is expected to hold data.');

        $groups = $this->repository->findGroupedCounts(null, null, 1000, 0);

        self::assertSame($groundTruth, $groups);
    }

    public function testMonthLevelMatchesGroundTruth(): void
    {
        $year = $this->groundTruthYears()[0]['year'];
        $groundTruth = $this->groundTruthMonths($year);
        self::assertNotEmpty($groundTruth);

        $groups = $this->repository->findGroupedCounts($year, null, 1000, 0);

        self::assertSame($groundTruth, $groups);
    }

    public function testDayLevelMatchesGroundTruth(): void
    {
        [$year, $month] = $this->latestPopulatedPeriod();
        $groundTruth = $this->groundTruthDays($year, $month);
        self::assertNotEmpty($groundTruth);

        $groups = $this->repository->findGroupedCounts($year, $month, 1000, 0);

        self::assertSame($groundTruth, $groups);
    }

    public function testGroupCountsMatchGroundTruth(): void
    {
        [$year, $month] = $this->latestPopulatedPeriod();

        self::assertSame(\count($this->groundTruthYears()), $this->repository->countGroups(null, null));
        self::assertSame(\count($this->groundTruthMonths($year)), $this->repository->countGroups($year, null));
        self::assertSame(\count($this->groundTruthDays($year, $month)), $this->repository->countGroups($year, $month));
    }

    public function testPagingSlicesMatchGroundTruth(): void
    {
        $groundTruth = $this->groundTruthYears();
        self::assertGreaterThanOrEqual(2, \count($groundTruth), 'Expected multiple years for paging checks.');

        self::assertSame(
            \array_slice($groundTruth, 0, 2),
            $this->repository->findGroupedCounts(null, null, 2, 0),
        );
        self::assertSame(
            \array_slice($groundTruth, 2, 2),
            $this->repository->findGroupedCounts(null, null, 2, 2),
        );
        self::assertSame(
            [],
            $this->repository->findGroupedCounts(null, null, 2, 99),
        );
    }

    public function testPagingSlicesMatchGroundTruthOnMonthLevel(): void
    {
        $year = $this->groundTruthYears()[0]['year'];
        $groundTruth = $this->groundTruthMonths($year);
        self::assertGreaterThanOrEqual(2, \count($groundTruth), 'Expected multiple months for paging checks.');

        self::assertSame(
            \array_slice($groundTruth, 1, 2),
            $this->repository->findGroupedCounts($year, null, 2, 1),
        );
    }

    public function testCountsSumUpToRangeTotals(): void
    {
        $year = $this->groundTruthYears()[0]['year'];
        [$year, $month] = $this->latestPopulatedPeriod();

        $totalOrders = $this->scalarInt('SELECT COUNT(*) AS total FROM orders');
        $yearOrders = $this->scalarInt(
            'SELECT COUNT(*) AS total FROM orders WHERE YEAR(create_date) = '.$year,
        );
        $monthOrders = $this->scalarInt(
            'SELECT COUNT(*) AS total FROM orders WHERE YEAR(create_date) = '.$year
            .' AND MONTH(create_date) = '.$month,
        );

        $yearSum = array_sum(array_column($this->repository->findGroupedCounts(null, null, 1000, 0), 'count'));
        $monthSum = array_sum(array_column($this->repository->findGroupedCounts($year, null, 1000, 0), 'count'));
        $daySum = array_sum(array_column($this->repository->findGroupedCounts($year, $month, 1000, 0), 'count'));

        self::assertSame($totalOrders, $yearSum, 'Year-level range leaks orders.');
        self::assertSame($yearOrders, $monthSum, 'Month-level range leaks orders.');
        self::assertSame($monthOrders, $daySum, 'Day-level range leaks orders.');
    }

    public function testEmptyPeriodsReturnNoGroups(): void
    {
        self::assertSame([], $this->repository->findGroupedCounts(1999, null, 100, 0));
        self::assertSame(0, $this->repository->countGroups(1999, null));
        self::assertSame([], $this->repository->findGroupedCounts(1999, 12, 100, 0));
        self::assertSame(0, $this->repository->countGroups(1999, 12));
    }

    public function testLatestOrderIsIncludedAtEveryLevel(): void
    {
        $latest = $this->connection->fetchAssociative('SELECT MAX(create_date) AS moment FROM orders');
        self::assertIsArray($latest);
        self::assertNotEmpty($latest['moment']);
        $moment = new \DateTimeImmutable((string) $latest['moment']);
        $year = (int) $moment->format('Y');
        $month = (int) $moment->format('n');
        $day = (int) $moment->format('j');

        $years = array_column($this->repository->findGroupedCounts(null, null, 1000, 0), 'year');
        self::assertContains($year, $years);

        $months = array_column($this->repository->findGroupedCounts($year, null, 1000, 0), 'month');
        self::assertContains($month, $months);

        $days = array_column($this->repository->findGroupedCounts($year, $month, 1000, 0), 'day');
        self::assertContains($day, $days);
    }

    /**
     * @return list<array{year: int, count: int}>
     */
    private function groundTruthYears(): array
    {
        return $this->groupedGroundTruth(
            "DATE_FORMAT(create_date, '%Y')",
            '',
            [],
            'year',
        );
    }

    /**
     * @return list<array{year: int, month: int, count: int}>
     */
    private function groundTruthMonths(int $year): array
    {
        /** @var list<array{year: int, month: int, count: int}> */
        return $this->groupedGroundTruth(
            "DATE_FORMAT(create_date, '%m')",
            ' WHERE YEAR(create_date) = '.$year,
            ['year' => $year],
            'month',
        );
    }

    /**
     * @return list<array{year: int, month: int, day: int, count: int}>
     */
    private function groundTruthDays(int $year, int $month): array
    {
        /** @var list<array{year: int, month: int, day: int, count: int}> */
        return $this->groupedGroundTruth(
            "DATE_FORMAT(create_date, '%d')",
            ' WHERE YEAR(create_date) = '.$year.' AND MONTH(create_date) = '.$month,
            ['year' => $year, 'month' => $month],
            'day',
        );
    }

    /**
     * @param array<string, int> $extra
     *
     * @return list<array<string, int>>
     */
    private function groupedGroundTruth(
        string $groupExpression,
        string $where,
        array $extra,
        string $periodKey,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.$groupExpression.' AS period, COUNT(*) AS count FROM orders'.$where
            .' GROUP BY '.$groupExpression,
        );

        $groups = [];
        foreach ($rows as $row) {
            $group = $extra;
            $group[$periodKey] = (int) $row['period'];
            $group['count'] = (int) $row['count'];
            $groups[] = $group;
        }

        usort($groups, static fn (array $a, array $b) => $b[$periodKey] <=> $a[$periodKey]);

        return $groups;
    }

    /**
     * Year and month of the newest order — always populated on this table.
     *
     * @return array{int, int}
     */
    private function latestPopulatedPeriod(): array
    {
        $year = $this->groundTruthYears()[0]['year'];
        $months = $this->groundTruthMonths($year);
        self::assertNotEmpty($months, "Expected orders in year $year.");

        return [$year, $months[0]['month']];
    }

    private function scalarInt(string $sql): int
    {
        $row = $this->connection->fetchAssociative($sql);
        self::assertIsArray($row);
        self::assertArrayHasKey('total', $row);

        return (int) $row['total'];
    }
}
