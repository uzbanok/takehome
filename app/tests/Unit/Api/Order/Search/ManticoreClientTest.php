<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Search;

use App\Api\Order\Search\ManticoreClient;
use App\Api\Order\Search\ManticoreUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Unit tests for the Manticore HTTP client against a scripted fake of
 * Symfony's HttpClientInterface: request/response payloads are asserted
 * verbatim, failure modes are exercised without a running Manticore.
 */
final class ManticoreClientTest extends TestCase
{
    public function testSearchDecodesHitsInRelevanceOrder(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '{"took":1,"hits":{"total":2,"hits":['
            .'{"_id":"12","_score":2500,"_source":{}},'
            .'{"_id":7,"_score":123,"_source":{}}]}}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $hits = $client->search('orders', 'jac', 10, 0);

        self::assertSame([['id' => 12, 'weight' => 2500], ['id' => 7, 'weight' => 123]], $hits);
    }

    public function testSearchSendsPrefixMatchAgainstAllFields(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '{"took":0,"hits":{"hits":[]}}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $client->search('orders', 'jane', 5, 10);

        self::assertCount(1, $http->requests);
        ['method' => $method, 'url' => $url, 'options' => $options] = $http->requests[0];
        self::assertSame('POST', $method);
        self::assertSame('/search', $url);
        self::assertSame([
            'table' => 'orders',
            'query' => ['match' => ['*' => 'jane*']],
            'limit' => 5,
            'offset' => 10,
        ], $options['json']);
    }

    #[DataProvider('escapedQueryProvider')]
    public function testSearchEscapesQueryLanguageOperators(string $query, string $match): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '{"took":0,"hits":{"hits":[]}}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $client->search('orders', $query, 10, 0);

        self::assertSame($match, $http->requests[0]['options']['json']['query']['match']['*']);
    }

    public static function escapedQueryProvider(): \Generator
    {
        yield 'multi word query' => ['john doe', 'john* doe*'];
        yield 'parens' => ['(doe)', '\(doe\)*'];
        yield 'negation' => ['-doe', '\-doe*'];
        yield 'field operator' => ['@doe', '\@doe*'];
        yield 'proximity and quotes' => ['"a"~2', '\\"a\\"\\~2*'];
        yield 'date prefix' => ['2026-01', '2026\-01*'];
        yield 'mixed punctuation' => ['a&b/c^d$e=f!g|h(i)j\\k', 'a\&b\/c\^d\$e\=f\!g\|h\(i\)j\\\\k*'];
    }

    public function testSearchWithBlankQuerySkipsHttp(): void
    {
        $http = new FakeHttpClient();
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        self::assertSame([], $client->search('orders', '   ', 10, 0));
        self::assertSame([], $http->requests);
    }

    public function testTransportFailureThrowsUnavailable(): void
    {
        $http = new FakeHttpClient();
        $http->fail(new TransportException('connection refused'));
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        try {
            $client->search('orders', 'jac', 10, 0);
            self::fail('Expected ManticoreUnavailable.');
        } catch (ManticoreUnavailable $e) {
            self::assertStringContainsString('unreachable', $e->getMessage());
            self::assertStringContainsString('connection refused', $e->getMessage());
            self::assertSame(0, $e->getCode());
        }
    }

    public function testHttpErrorThrowsUnavailableWithResponseBody(): void
    {
        $http = new FakeHttpClient();
        $http->respond(500, '{"error":"unknown local table(s) \'orders\'.","total":0}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        try {
            $client->tableStats('orders');
            self::fail('Expected ManticoreUnavailable.');
        } catch (ManticoreUnavailable $e) {
            self::assertStringContainsString('HTTP 500', $e->getMessage());
            self::assertStringContainsString("unknown local table(s) 'orders'", $e->getMessage());
        }
    }

    public function testMalformedJsonThrowsUnavailable(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '<html>not json</html>');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $this->expectException(ManticoreUnavailable::class);
        $this->expectExceptionMessage('malformed JSON');

        $client->search('orders', 'jac', 10, 0);
    }

    public function testTableStatsReturnsNullWhenTableIsMissing(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '[{"columns":[{"Table":{"type":"string"}},{"Type":{"type":"string"}}],"data":[],"total":0,"error":"","warning":""}]');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        self::assertNull($client->tableStats('orders'));
    }

    public function testTableStatsDecodesCountAndMaxId(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '[{"columns":[],"data":[{"Table":"orders","Type":"rt"}],"total":1,"error":"","warning":""}]');
        $http->respond(200, '{"took":0,"hits":{"total":1,"hits":[{"_score":1,"_source":{"cnt":42,"max_id":99}}]}}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        self::assertSame(['count' => 42, 'maxId' => 99], $client->tableStats('orders'));

        self::assertSame('/sql', $http->requests[1]['url']);
        self::assertSame('SELECT COUNT(*) AS cnt, MAX(id) AS max_id FROM `orders`', $http->requests[1]['options']['body']);
    }

    public function testTableStatsOfEmptyTableDecodesNullMaxIdToZero(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '[{"columns":[],"data":[{"Table":"orders","Type":"rt"}],"total":1,"error":"","warning":""}]');
        $http->respond(200, '{"took":0,"hits":{"total":1,"hits":[{"_score":1,"_source":{"cnt":0,"max_id":null}}]}}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        self::assertSame(['count' => 0, 'maxId' => 0], $client->tableStats('orders'));
    }

    public function testEnsureTableCreatesMissingTableWithAllFieldsAndPrefixIndexing(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '[{"columns":[],"data":[],"total":0,"error":"","warning":""}]');
        $http->respond(200, '[{"total":0,"error":"","warning":""}]');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        self::assertTrue($client->ensureTable('orders'));

        $create = $http->requests[1];
        self::assertSame('/sql?mode=raw', $create['url']);
        self::assertStringStartsWith('CREATE TABLE `orders` (', $create['options']['body']);
        self::assertStringEndsWith("min_prefix_len='1'", $create['options']['body']);
        foreach (ManticoreClient::SEARCH_FIELDS as $field) {
            self::assertStringContainsString(sprintf('`%s` text', $field), $create['options']['body']);
        }
    }

    public function testEnsureTableKeepsExistingTableUntouched(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '[{"columns":[],"data":[{"Table":"orders","Type":"rt"}],"total":1,"error":"","warning":""}]');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        self::assertFalse($client->ensureTable('orders'));
        self::assertCount(1, $http->requests, 'No CREATE TABLE may be issued for an existing table.');
    }

    public function testReplaceSendsBatchedReplaceDocs(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '{"items":[],"errors":false,"error":""}');
        $http->respond(200, '{"items":[],"errors":false,"error":""}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $rows = [];
        for ($id = 1; $id <= 501; ++$id) {
            $rows[] = [
                'id' => $id,
                'hash' => 'h'.$id,
                'number' => 'N-'.$id,
                'client_name' => 'Jane',
                'client_surname' => null,
                'company_name' => 'ACME',
                'manager_name' => '',
                'create_date' => '2026-01-05 14:30:00',
                // extra columns are indexed-out
                'email' => 'ignored@example.com',
            ];
        }

        $client->replace('orders', $rows);

        self::assertCount(2, $http->requests);
        foreach ($http->requests as $index => $request) {
            self::assertSame('/bulk', $request['url']);
            self::assertSame('application/x-ndjson', $request['options']['headers']['Content-Type']);
        }
        $firstBatch = explode("\n", $http->requests[0]['options']['body']);
        $secondBatch = explode("\n", $http->requests[1]['options']['body']);
        self::assertCount(500, $firstBatch);
        self::assertCount(1, $secondBatch);

        $decoded = json_decode($firstBatch[0], true);
        self::assertSame([
            'replace' => ['table' => 'orders', 'id' => 1, 'doc' => [
                'hash' => 'h1',
                'number' => 'N-1',
                'client_name' => 'Jane',
                'client_surname' => '',
                'company_name' => 'ACME',
                'manager_name' => '',
                'create_date' => '2026-01-05 14:30:00',
            ]],
        ], $decoded);
        self::assertSame(501, json_decode($secondBatch[0], true)['replace']['id']);
    }

    public function testClearTableSendsTruncate(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '[{"total":0,"error":"","warning":""}]');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $client->clearTable('orders');

        self::assertCount(1, $http->requests);
        self::assertSame('/sql?mode=raw', $http->requests[0]['url']);
        self::assertSame('TRUNCATE TABLE `orders`', $http->requests[0]['options']['body']);
    }

    public function testReplaceSurfacesBulkWriteErrors(): void
    {
        $http = new FakeHttpClient();
        $http->respond(200, '{"items":[{"bulk":{"error":{"type":"bad","table":"orders"}}}],"errors":true,"error":"bad document"}');
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        try {
            $client->replace('orders', [['id' => 1, 'hash' => 'h']]);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString('unreachable', $e->getMessage());
            self::assertStringContainsString('bulk replace', $e->getMessage());
            self::assertStringContainsString('bad document', $e->getMessage());
        }
    }

    public function testReplaceTransportFailureThrowsUnavailable(): void
    {
        $http = new FakeHttpClient();
        $http->fail(new TransportException('timeout'));
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        $this->expectException(ManticoreUnavailable::class);

        $client->replace('orders', [['id' => 1, 'hash' => 'h']]);
    }

    #[DataProvider('invalidTableProvider')]
    public function testInvalidTableIdentifierIsRejectedWithoutHttp(string $table): void
    {
        $http = new FakeHttpClient();
        $client = new ManticoreClient($http, 'manticore.example', 9308);

        try {
            $client->tableStats($table);
            $client->ensureTable($table);
            $client->replace($table, []);
            $client->search($table, 'q', 1, 0);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($table, $e->getMessage());
        }
        self::assertSame([], $http->requests);
    }

    public static function invalidTableProvider(): \Generator
    {
        yield 'dashed name' => ['bad-name'];
        yield 'name with space' => ['bad name'];
        yield 'quoted injection' => ['orders`; DROP TABLE x'];
        yield 'empty name' => [''];
    }
}

/**
 * Scripted stand-in for Symfony's HttpClientInterface: tests queue responses
 * (status + body) or throwables, and the client's requests are recorded.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<array{status: int, body: string}|\Throwable> */
    private array $script = [];

    public function respond(int $status, string $body): void
    {
        $this->script[] = ['status' => $status, 'body' => $body];
    }

    public function fail(\Throwable $throwable): void
    {
        $this->script[] = $throwable;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        $next = array_shift($this->script);
        if (null === $next) {
            throw new \LogicException('No scripted HTTP response left.');
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return new FakeResponse($next['status'], $next['body']);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        throw new \LogicException('Streaming is not used by the client under test.');
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return $this;
    }
}

/**
 * A canned HTTP response for the fake client.
 */
final class FakeResponse implements ResponseInterface
{
    public function __construct(
        private readonly int $status,
        private readonly string $body,
    ) {
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getHeaders(bool $throw = true): array
    {
        return [];
    }

    public function getContent(bool $throw = true): string
    {
        return $this->body;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $throw = true): array
    {
        throw new \LogicException('toArray is not used by the client under test.');
    }

    public function cancel(): void
    {
    }

    public function getInfo(?string $type = null): mixed
    {
        return null;
    }
}
