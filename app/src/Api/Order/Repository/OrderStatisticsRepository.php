<?php

declare(strict_types=1);

namespace App\Api\Order\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class OrderStatisticsRepository
{
    private const LEVEL_YEAR = 'year';
    private const LEVEL_MONTH = 'month';
    private const LEVEL_DAY = 'day';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Order counts grouped on create_date at the drill-down level resolved
     * from the optional filters: no year groups by year, a year groups by
     * month within that year, year + month groups by day within that month.
     * Periods are ordered newest first; the result is the limit/offset slice.
     *
     * @return list<array<string, int>> items always carry "year" and "count",
     *                                  plus "month" and "day" as the level requires
     */
    public function findGroupedCounts(?int $year, ?int $month, int $limit, int $offset): array
    {
        $level = $this->resolveLevel($year, $month);

        $sql = match ($level) {
            self::LEVEL_YEAR => 'SELECT YEAR(create_date) AS year, COUNT(*) AS count FROM orders',
            self::LEVEL_MONTH => 'SELECT YEAR(create_date) AS year, MONTH(create_date) AS month, COUNT(*) AS count FROM orders',
            self::LEVEL_DAY => 'SELECT YEAR(create_date) AS year, MONTH(create_date) AS month, DAY(create_date) AS day, COUNT(*) AS count FROM orders',
        }.$this->whereSql($year)
            .' GROUP BY '.implode(', ', $this->levelExpressions($level))
            .' ORDER BY '.implode(' DESC, ', $this->levelExpressions($level)).' DESC'
            .' LIMIT :limit OFFSET :offset';

        [$params, $types] = $this->rangeParameters($year, $month);
        $params['limit'] = $limit;
        $params['offset'] = $offset;
        $types['limit'] = ParameterType::INTEGER;
        $types['offset'] = ParameterType::INTEGER;

        $items = [];
        foreach ($this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative() as $row) {
            $item = ['year' => (int) $row['year']];
            if (self::LEVEL_YEAR !== $level) {
                $item['month'] = (int) $row['month'];
            }
            if (self::LEVEL_DAY === $level) {
                $item['day'] = (int) $row['day'];
            }
            $item['count'] = (int) $row['count'];
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Number of groups (not orders) at the drill-down level for the same
     * filters — the total that pagination meta reports.
     */
    public function countGroups(?int $year, ?int $month): int
    {
        $level = $this->resolveLevel($year, $month);

        $sql = match ($level) {
            self::LEVEL_YEAR => 'SELECT COUNT(DISTINCT YEAR(create_date)) AS total FROM orders',
            self::LEVEL_MONTH => 'SELECT COUNT(DISTINCT MONTH(create_date)) AS total FROM orders',
            self::LEVEL_DAY => 'SELECT COUNT(DISTINCT DAY(create_date)) AS total FROM orders',
        }.$this->whereSql($year);

        [$params, $types] = $this->rangeParameters($year, $month);
        $row = $this->connection->fetchAssociative($sql, $params, $types);
        \assert(\is_array($row));

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Sargable half-open range on the create_date column (indexable),
     * never YEAR(create_date) = ...; bounds are computed in PHP.
     *
     * @return array{0: array<string, string>, 1: array<string, ParameterType>}
     */
    private function rangeParameters(?int $year, ?int $month): array
    {
        if (null === $year) {
            return [[], []];
        }

        $start = null !== $month
            ? new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month))
            : new \DateTimeImmutable(sprintf('%04d-01-01', $year));
        $end = null !== $month ? $start->modify('+1 month') : $start->modify('+1 year');

        return [
            ['from' => $start->format('Y-m-d H:i:s'), 'to' => $end->format('Y-m-d H:i:s')],
            ['from' => ParameterType::STRING, 'to' => ParameterType::STRING],
        ];
    }

    private function whereSql(?int $year): string
    {
        return null === $year ? '' : ' WHERE create_date >= :from AND create_date < :to';
    }

    /**
     * @param self::LEVEL_YEAR|self::LEVEL_MONTH|self::LEVEL_DAY $level
     *
     * @return list<string>
     */
    private function levelExpressions(string $level): array
    {
        return match ($level) {
            self::LEVEL_YEAR => ['YEAR(create_date)'],
            self::LEVEL_MONTH => ['YEAR(create_date)', 'MONTH(create_date)'],
            self::LEVEL_DAY => ['YEAR(create_date)', 'MONTH(create_date)', 'DAY(create_date)'],
        };
    }

    /**
     * @return self::LEVEL_YEAR|self::LEVEL_MONTH|self::LEVEL_DAY
     */
    private function resolveLevel(?int $year, ?int $month): string
    {
        if (null !== $month) {
            return self::LEVEL_DAY;
        }

        if (null !== $year) {
            return self::LEVEL_MONTH;
        }

        return self::LEVEL_YEAR;
    }
}
