<?php

declare(strict_types=1);

namespace App\Api\Order\Search;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HTTP client for the Manticore Search JSON API. Every failure to use
 * Manticore — connection refused, timeout, non-2xx reply, malformed payload —
 * is normalized into ManticoreUnavailable; a bulk reply that Manticore
 * accepted but where the writes themselves failed is a RuntimeException.
 */
final readonly class ManticoreClient implements ManticoreClientInterface
{
    /**
     * The order columns indexed as full-text fields, all matched by one
     * combined query.
     */
    public const SEARCH_FIELDS = ['hash', 'number', 'client_name', 'client_surname', 'company_name', 'manager_name', 'create_date'];

    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_]+$/';
    private const BATCH_SIZE = 500;
    private const REQUEST_TIMEOUT = 10.0;
    /** Manticore query language operators/characters that need backslash escaping. */
    private const MATCH_SPECIAL_PATTERN = '/[\\\\()|!@~"&\/^$=-]/';

    private const CREATE_TABLE_OPTIONS = "min_prefix_len='1'";

    private readonly HttpClientInterface $client;

    public function __construct(
        HttpClientInterface $httpClient,
        #[Autowire('%env(string:MANTICORE_HOST)%')] string $host,
        #[Autowire('%env(int:MANTICORE_PORT)%')] int $port,
    ) {
        $this->client = $httpClient->withOptions([
            'base_uri' => sprintf('http://%s:%d/', $host, $port),
            'timeout' => self::REQUEST_TIMEOUT,
        ]);
    }

    public function search(string $table, string $query, int $limit, int $offset): array
    {
        $terms = self::prefixTerms($query);
        if ([] === $terms) {
            return [];
        }

        $payload = $this->request('/search', ['json' => [
            'table' => $table,
            'query' => ['match' => ['*' => implode(' ', $terms)]],
            'limit' => $limit,
            'offset' => $offset,
        ]]);

        $envelope = $payload['hits'] ?? null;
        $rows = \is_array($envelope) ? ($envelope['hits'] ?? null) : null;

        $hits = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row)) {
                $hits[] = [
                    'id' => (int) ($row['_id'] ?? 0),
                    'weight' => (int) ($row['_score'] ?? 0),
                ];
            }
        }

        return $hits;
    }

    public function tableStats(string $table): ?array
    {
        $this->assertIdentifier($table);

        if (!$this->tableExists($table)) {
            return null;
        }

        $payload = $this->request('/sql', ['body' => sprintf(
            'SELECT COUNT(*) AS cnt, MAX(id) AS max_id FROM `%s`',
            $table,
        )]);

        $envelope = $payload['hits'] ?? null;
        $hits = \is_array($envelope) ? ($envelope['hits'] ?? null) : null;
        $source = \is_array($hits) ? ($hits[0]['_source'] ?? null) : null;

        return [
            'count' => (int) (\is_array($source) ? ($source['cnt'] ?? 0) : 0),
            'maxId' => (int) (\is_array($source) ? ($source['max_id'] ?? 0) : 0),
        ];
    }

    public function ensureTable(string $table): bool
    {
        $this->assertIdentifier($table);

        if ($this->tableExists($table)) {
            return false;
        }

        $columns = implode(', ', array_map(
            static fn (string $field): string => sprintf('`%s` text', $field),
            self::SEARCH_FIELDS,
        ));

        $this->request('/sql?mode=raw', ['body' => sprintf(
            'CREATE TABLE `%s` (%s) %s',
            $table,
            $columns,
            self::CREATE_TABLE_OPTIONS,
        )]);

        return true;
    }

    public function replace(string $table, iterable $rows): void
    {
        $this->assertIdentifier($table);

        $batch = [];
        foreach ($rows as $row) {
            \assert(\array_key_exists('id', $row));
            $batch[] = $row;
            if (self::BATCH_SIZE === \count($batch)) {
                $this->replaceBatch($table, $batch);
                $batch = [];
            }
        }

        if ([] !== $batch) {
            $this->replaceBatch($table, $batch);
        }
    }

    /**
     * @param list<array<string, int|float|string|null>> $batch
     */
    private function replaceBatch(string $table, array $batch): void
    {
        $lines = [];
        foreach ($batch as $row) {
            \assert(\array_key_exists('id', $row));
            $doc = [];
            foreach (self::SEARCH_FIELDS as $field) {
                $doc[$field] = (string) ($row[$field] ?? '');
            }
            $lines[] = json_encode([
                'replace' => ['table' => $table, 'id' => (int) $row['id'], 'doc' => $doc],
            ]);
        }

        $payload = $this->request('/bulk', [
            'headers' => ['Content-Type' => 'application/x-ndjson'],
            'body' => implode("\n", $lines),
        ]);

        if (!empty($payload['errors'])) {
            throw new \RuntimeException(sprintf('Manticore bulk replace into "%s" failed: %s', $table, (string) ($payload['error'] ?? 'unknown error')));
        }
    }

    public function clearTable(string $table): void
    {
        $this->assertIdentifier($table);

        $this->request('/sql?mode=raw', ['body' => sprintf('TRUNCATE TABLE `%s`', $table)]);
    }

    /**
     * Splits the query on whitespace into escaped prefix terms (`term*`), so
     * one query string matches every indexed field with prefix semantics.
     *
     * @return list<string>
     */
    private static function prefixTerms(string $query): array
    {
        $terms = [];
        foreach (preg_split('/\s+/', trim($query)) ?: [] as $term) {
            if ('' !== $term) {
                $terms[] = self::escapeMatchTerm($term).'*';
            }
        }

        return $terms;
    }

    private static function escapeMatchTerm(string $term): string
    {
        return (string) preg_replace(self::MATCH_SPECIAL_PATTERN, '\\\\$0', $term);
    }

    private function tableExists(string $table): bool
    {
        // /sql?mode=raw answers with a JSON array of result sets; the SHOW
        // TABLES set is the first one: [{"columns": ..., "data": [...]}].
        $payload = $this->request('/sql?mode=raw', ['body' => 'SHOW TABLES']);

        $resultSet = $payload[0] ?? null;
        $rows = \is_array($resultSet) ? ($resultSet['data'] ?? null) : null;

        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row) && ($row['Table'] ?? null) === $table) {
                return true;
            }
        }

        return false;
    }

    private function assertIdentifier(string $table): void
    {
        if (1 !== preg_match(self::IDENTIFIER_PATTERN, $table)) {
            throw new \InvalidArgumentException(sprintf('Invalid Manticore table identifier "%s".', $table));
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<array-key, mixed> JSON object for JSON endpoints, JSON
     *                                 array of result sets for /sql?mode=raw
     */
    private function request(string $path, array $options): array
    {
        try {
            $response = $this->client->request('POST', $path, $options);
            $content = $response->getContent(false);
            $status = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new ManticoreUnavailable(sprintf('Manticore is unreachable: %s', $e->getMessage()), 0, $e);
        }

        if ($status < 200 || $status >= 300) {
            throw new ManticoreUnavailable(sprintf('Manticore request "%s" failed with HTTP %d: %s', $path, $status, mb_substr($content, 0, 300)));
        }

        $payload = json_decode($content, true);
        if (!\is_array($payload)) {
            throw new ManticoreUnavailable(sprintf('Manticore request "%s" returned malformed JSON.', $path));
        }

        return $payload;
    }
}
