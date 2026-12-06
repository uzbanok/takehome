<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Order\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Read-only functional tests against the real database from DATABASE_URL.
 * The expected row is fetched with a ground-truth SELECT on the same
 * connection, so nothing here writes to the database.
 */
final class OrderGetControllerTest extends WebTestCase
{
    public function testGetOneReturnsEveryColumnVerbatim(): void
    {
        $client = self::createClient();
        $connection = $this->connection();
        $groundTruth = $this->groundTruthRow($connection);

        $client->request('GET', '/api/orders/'.$groundTruth['id']);

        self::assertResponseIsSuccessful();
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertJsonStringEqualsJsonString(
            (string) json_encode($groundTruth),
            (string) $client->getResponse()->getContent(),
        );
        self::assertSame($groundTruth, $this->decodedBody($client));
    }

    #[DataProvider('missingIdProvider')]
    public function testMissingOrderReturns404WithErrorKey(string $id): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/'.$id);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertNotSame('', $this->decodedError($client));
    }

    public static function missingIdProvider(): \Generator
    {
        yield 'plain missing id' => ['999999999'];
        yield 'max int' => ['9223372036854775807'];
        yield 'max int plus one overflows' => ['9223372036854775808'];
        yield 'twenty digit id overflows int' => ['99999999999999999999'];
    }

    #[DataProvider('nonIntegerIdProvider')]
    public function testNonIntegerIdDoesNotMatchRoute(string $id): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/orders/'.$id);

        self::assertResponseStatusCodeSame(404);
    }

    public static function nonIntegerIdProvider(): \Generator
    {
        yield 'letters' => ['abc'];
        yield 'fraction' => ['1.5'];
        yield 'leading sign' => ['-1'];
        yield 'empty id' => [''];
    }

    public function testPostMethodIsNotAllowed(): void
    {
        $client = self::createClient();
        $id = $this->groundTruthRow($this->connection())['id'];

        $client->request('POST', '/api/orders/'.$id);

        self::assertResponseStatusCodeSame(405);
    }

    /**
     * Smallest existing order with all its columns — a stable ground truth
     * row for the verbatim-equality assertions.
     *
     * @return array<string, int|float|string|null>
     */
    private function groundTruthRow(Connection $connection): array
    {
        $row = $connection->fetchAssociative(
            'SELECT * FROM orders ORDER BY id ASC LIMIT 1',
        );
        self::assertIsArray($row, 'The orders table is expected to hold data.');
        self::assertArrayHasKey('id', $row);

        return $row;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedBody(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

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
