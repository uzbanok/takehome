<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Read-only functional tests against the real database from DATABASE_URL.
 * Expected envelopes are built from ground-truth SELECT queries (DATE_FORMAT
 * grouping, YEAR()/MONTH() predicates) executed on the same connection, so
 * nothing here writes to the database.
 */
final class OrdersGroupedControllerTest extends WebTestCase
{
    public function testYearLevelMatchesGroundTruth(): void
    {
        $client = self::createClient();
        $groundTruth = $this->groundTruthYears($this->connection());
        self::assertNotEmpty($groundTruth, 'The orders table is expected to hold data.');

        $client->request('GET', '/api/orders/grouped');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertJsonStringEqualsJsonString(
            $this->envelope(1, 20, \count($groundTruth), 'year', $groundTruth),
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testMonthLevelMatchesGroundTruth(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        $year = $this->groundTruthYears($connection)[0]['year'];
        $groundTruth = $this->groundTruthMonths($connection, $year);
        self::assertNotEmpty($groundTruth);

        $client->request('GET', '/api/orders/grouped?year='.$year);

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $this->envelope(1, 20, \count($groundTruth), 'month', $groundTruth),
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testDayLevelMatchesGroundTruth(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        [$year, $month] = $this->periodWithMostDays($connection);
        $groundTruth = $this->groundTruthDays($connection, $year, $month);
        self::assertNotEmpty($groundTruth);

        $client->request('GET', "/api/orders/grouped?year=$year&month=$month");

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $this->envelope(1, 20, \count($groundTruth), 'day', \array_slice($groundTruth, 0, 20)),
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testSecondPageSlicesGroundTruth(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        [$year, $month] = $this->periodWithMostDays($connection);
        $groundTruth = $this->groundTruthDays($connection, $year, $month);
        self::assertGreaterThan(20, \count($groundTruth), 'Expected more than 20 days for page slicing.');
        $totalPages = (int) ceil(\count($groundTruth) / 20);

        $client->request('GET', "/api/orders/grouped?year=$year&month=$month&page=2");

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $this->envelope(2, 20, \count($groundTruth), 'day', \array_slice($groundTruth, 20, 20)),
            (string) $client->getResponse()->getContent(),
        );

        self::assertSame($totalPages, $this->decodedMeta($client)['totalPages']);
    }

    public function testPerPageAndPageSliceGroundTruth(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        [$year, $month] = $this->periodWithMostDays($connection);
        $groundTruth = $this->groundTruthDays($connection, $year, $month);
        self::assertGreaterThan(15, \count($groundTruth));

        $client->request('GET', "/api/orders/grouped?year=$year&month=$month&page=3&perPage=5");

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $this->envelope(3, 5, \count($groundTruth), 'day', \array_slice($groundTruth, 10, 5)),
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testPerPageBoundaryValuesAreAccepted(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        $year = $this->groundTruthYears($connection)[0]['year'];
        $groundTruth = $this->groundTruthMonths($connection, $year);

        $client->request('GET', '/api/orders/grouped?year='.$year.'&perPage=100');

        self::assertResponseIsSuccessful();
        self::assertSame($groundTruth, $this->decodedData($client));

        $client->request('GET', '/api/orders/grouped?year='.$year.'&perPage=1&page=2');

        self::assertResponseIsSuccessful();
        self::assertSame(\array_slice($groundTruth, 1, 1), $this->decodedData($client));
    }

    public function testPeriodWithoutOrdersYieldsEmptyEnvelope(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/grouped?year=1999');

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $this->envelope(1, 20, 0, 'month', []),
            (string) $client->getResponse()->getContent(),
        );

        $client->request('GET', '/api/orders/grouped?year=1999&month=12&page=5');

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $this->envelope(5, 20, 0, 'day', []),
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testHugePageNumberDoesNotCrash(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/grouped?page=100000000000000000001');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->decodedData($client));
    }

    public function testMonthWithoutYearReturns400(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/grouped?month=3');

        self::assertResponseStatusCodeSame(400);
        $error = $this->decodedError($client);
        self::assertStringContainsStringIgnoringCase('month', $error);
        self::assertStringContainsStringIgnoringCase('year', $error);
    }

    #[DataProvider('invalidQueryProvider')]
    public function testInvalidQueriesReturn400(string $query): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/grouped'.$query);

        self::assertResponseStatusCodeSame(400);
        self::assertNotSame('', $this->decodedError($client));
    }

    public static function invalidQueryProvider(): \Generator
    {
        yield 'page zero' => ['?page=0'];
        yield 'page negative' => ['?page=-1'];
        yield 'page fraction' => ['?page=1.5'];
        yield 'page garbage' => ['?page=abc'];
        yield 'page empty' => ['?page='];
        yield 'perPage zero' => ['?perPage=0'];
        yield 'perPage above maximum' => ['?perPage=101'];
        yield 'perPage garbage' => ['?perPage=abc'];
        yield 'perPage empty' => ['?perPage='];
        yield 'year below minimum' => ['?year=1979'];
        yield 'year above maximum' => ['?year=2101'];
        yield 'year four digits out of range' => ['?year=1000'];
        yield 'year above maximum old four digit' => ['?year=9999'];
        yield 'year fraction' => ['?year=2026.5'];
        yield 'year garbage' => ['?year=abc'];
        yield 'year empty' => ['?year='];
        yield 'month without year' => ['?month=3'];
        yield 'month zero' => ['?year=2026&month=0'];
        yield 'month above maximum' => ['?year=2026&month=13'];
        yield 'month garbage' => ['?year=2026&month=abc'];
        yield 'array parameter' => ['?year[]=2026'];
    }

    public function testPostMethodIsNotAllowed(): void
    {
        $client = self::createClient();

        $client->request('POST', '/api/orders/grouped');

        self::assertResponseStatusCodeSame(405);
    }

    /**
     * @param list<array<string, int>> $data
     */
    private function envelope(int $page, int $perPage, int $totalItems, string $groupBy, array $data): string
    {
        return (string) json_encode([
            'meta' => [
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => (int) ceil($totalItems / $perPage),
                'groupBy' => $groupBy,
            ],
            'data' => $data,
        ]);
    }

    /**
     * @return list<array{year: int, count: int}>
     */
    private function groundTruthYears(Connection $connection): array
    {
        /* @var list<array{year: int, count: int}> */
        return $this->groupedGroundTruth($connection, "DATE_FORMAT(create_date, '%Y')", '', [], 'year');
    }

    /**
     * @return list<array{year: int, month: int, count: int}>
     */
    private function groundTruthMonths(Connection $connection, int $year): array
    {
        /* @var list<array{year: int, month: int, count: int}> */
        return $this->groupedGroundTruth(
            $connection,
            "DATE_FORMAT(create_date, '%m')",
            ' WHERE YEAR(create_date) = '.$year,
            ['year' => $year],
            'month',
        );
    }

    /**
     * @return list<array{year: int, month: int, day: int, count: int}>
     */
    private function groundTruthDays(Connection $connection, int $year, int $month): array
    {
        /* @var list<array{year: int, month: int, day: int, count: int}> */
        return $this->groupedGroundTruth(
            $connection,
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
        Connection $connection,
        string $groupExpression,
        string $where,
        array $extra,
        string $periodKey,
    ): array {
        $rows = $connection->fetchAllAssociative(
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
     * Year/month with the most distinct populated days — a stable fixture for
     * day-level paging assertions.
     *
     * @return array{int, int}
     */
    private function periodWithMostDays(Connection $connection): array
    {
        $row = $connection->fetchAssociative(
            'SELECT YEAR(create_date) AS year, MONTH(create_date) AS month'
            .' FROM orders GROUP BY YEAR(create_date), MONTH(create_date)'
            .' ORDER BY COUNT(DISTINCT DAY(create_date)) DESC, YEAR(create_date) DESC, MONTH(create_date) DESC'
            .' LIMIT 1',
        );
        self::assertIsArray($row, 'Expected orders in the table.');
        $year = (int) $row['year'];
        $month = (int) $row['month'];
        $days = $this->groundTruthDays($connection, $year, $month);
        self::assertNotEmpty($days);

        return [$year, $month];
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedMeta(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['meta']);

        return $decoded['meta'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodedData(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data']);

        return $decoded['data'];
    }

    private function decodedError(KernelBrowser $client): string
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('error', $decoded);
        self::assertIsString($decoded['error']);

        return $decoded['error'];
    }
}
