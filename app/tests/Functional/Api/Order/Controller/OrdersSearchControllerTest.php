<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Controller;

use App\Api\Order\Search\ManticoreClientInterface;
use App\Api\Order\Search\ManticoreUnavailable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Functional tests for GET /api/orders/search with a container-overridden
 * Manticore client stub: hits are fed by the stub, while the full order rows
 * come from the real orders table (verified against ground-truth SELECTs on
 * the same connection, so nothing here writes to the database).
 */
final class OrdersSearchControllerTest extends WebTestCase
{
    public function testSearchReturnsFullRowsWithScoreInRelevanceOrder(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        [$idA, $idB] = $this->twoRealIds($connection);
        $groundTruth = $this->groundTruthRows($connection, [$idA, $idB]);

        $this->overrideManticore($client, [
            ['id' => $idA, 'weight' => 3000],
            ['id' => $idB, 'weight' => 1200],
        ]);
        $client->request('GET', '/api/orders/search?q=jane&limit=5&offset=0');

        self::assertResponseIsSuccessful();
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(
            [$groundTruth[$idA] + ['score' => 3000], $groundTruth[$idB] + ['score' => 1200]],
            $this->decodedBody($client),
        );
    }

    public function testVanishedIdsAreDroppedWithoutBreakingOrder(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        [$idA] = $this->twoRealIds($connection);
        $groundTruth = $this->groundTruthRows($connection, [$idA]);

        $this->overrideManticore($client, [
            ['id' => 2147483647, 'weight' => 4000],
            ['id' => $idA, 'weight' => 100],
        ]);
        $client->request('GET', '/api/orders/search?q=whatever');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [$groundTruth[$idA] + ['score' => 100]],
            $this->decodedBody($client),
        );
    }

    public function testPaginationDefaultsAreAppliedAndPassedThrough(): void
    {
        $client = self::createClient();
        // Several requests share one kernel so the container override survives.
        $client->disableReboot();
        $calls = [];
        $manticore = self::createStub(ManticoreClientInterface::class);
        $manticore->method('search')->willReturnCallback(
            static function (string $table, string $query, int $limit, int $offset) use (&$calls): array {
                $calls[] = [$query, $limit, $offset];

                return [];
            },
        );
        $client->getContainer()->set(ManticoreClientInterface::class, $manticore);

        $client->request('GET', '/api/orders/search?q=jane');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/orders/search?q=jane&limit=5&offset=10');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/orders/search?q=jane&limit=100');
        self::assertResponseIsSuccessful();

        self::assertSame([
            ['jane', 20, 0],
            ['jane', 5, 10],
            ['jane', 100, 0],
        ], $calls);
    }

    #[DataProvider('invalidQueryProvider')]
    public function testInvalidQueriesReturn400WithErrorKey(string $query): void
    {
        $client = self::createClient();
        $this->overrideManticore($client, []);

        $client->request('GET', '/api/orders/search'.$query);

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertNotSame('', $this->decodedError($client));
    }

    public static function invalidQueryProvider(): \Generator
    {
        yield 'missing q' => [''];
        yield 'empty q' => ['?q='];
        yield 'whitespace q' => ['?q=%20%20'];
        yield 'limit zero' => ['?q=x&limit=0'];
        yield 'limit above maximum' => ['?q=x&limit=101'];
        yield 'limit negative' => ['?q=x&limit=-1'];
        yield 'limit fraction' => ['?q=x&limit=1.5'];
        yield 'limit garbage' => ['?q=x&limit=abc'];
        yield 'limit empty' => ['?q=x&limit='];
        yield 'offset negative' => ['?q=x&offset=-1'];
        yield 'offset fraction' => ['?q=x&offset=0.5'];
        yield 'offset garbage' => ['?q=x&offset=xyz'];
        yield 'offset empty' => ['?q=x&offset='];
        yield 'q as array' => ['?q[]=x'];
    }

    public function testUnreachableManticoreReturns503WithErrorKey(): void
    {
        $client = self::createClient();
        $manticore = self::createStub(ManticoreClientInterface::class);
        $manticore->method('search')->willThrowException(
            new ManticoreUnavailable('Manticore is unreachable: connection refused'),
        );
        $client->getContainer()->set(ManticoreClientInterface::class, $manticore);

        $client->request('GET', '/api/orders/search?q=jane');

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->decodedError($client);
        self::assertStringContainsStringIgnoringCase('unavailable', $error);
    }

    public function testPostMethodIsNotAllowed(): void
    {
        $client = self::createClient();
        $this->overrideManticore($client, []);

        $client->request('POST', '/api/orders/search?q=x');

        self::assertResponseStatusCodeSame(405);
    }

    /**
     * Feeds the endpoint a scripted hit list by replacing the container's
     * Manticore client with a stub; the kernel must not reboot between
     * requests or the override would be lost, so rebooting is disabled.
     *
     * @param list<array{id: int, weight: int}> $hits
     */
    private function overrideManticore(KernelBrowser $client, array $hits): void
    {
        $client->disableReboot();
        $manticore = self::createStub(ManticoreClientInterface::class);
        $manticore->method('search')->willReturn($hits);
        $client->getContainer()->set(ManticoreClientInterface::class, $manticore);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function twoRealIds(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative('SELECT id FROM orders ORDER BY id ASC LIMIT 2');
        self::assertCount(2, $rows, 'The orders table is expected to hold at least two rows.');

        return [(int) $rows[0]['id'], (int) $rows[1]['id']];
    }

    /**
     * @param list<int> $ids
     * @param array<int, array<string, int|float|string|null>> $groundTruth
     *
     * @return array<int, array<string, int|float|string|null>>
     */
    private function groundTruthRows(Connection $connection, array $ids): array
    {
        $placeholders = implode(', ', array_fill(0, \count($ids), '?'));
        $rows = $connection->fetchAllAssociative(
            sprintf('SELECT * FROM orders WHERE id IN (%s)', $placeholders),
            $ids,
        );
        self::assertCount(\count($ids), $rows, 'Ground-truth rows must exist.');

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        return $byId;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodedBody(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsList($decoded);

        return $decoded;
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
