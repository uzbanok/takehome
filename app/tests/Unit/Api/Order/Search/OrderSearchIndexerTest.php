<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Search;

use App\Api\Order\Search\CircuitBreaker\CircuitBreaker;
use App\Api\Order\Search\ManticoreClientInterface;
use App\Api\Order\Search\ManticoreUnavailable;
use App\Api\Order\Search\OrderSearchIndexer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The sync service over a real breaker and a recording client stub: a closed
 * circuit pushes the stored row into the configured table, an open circuit
 * skips the client entirely, every replace failure (ManticoreUnavailable or
 * plain RuntimeException) is swallowed and recorded on the breaker, and the
 * half-open trial resumes syncing on success while a failed trial keeps the
 * circuit open for another cooldown.
 */
final class OrderSearchIndexerTest extends TestCase
{
    private const TABLE = 'orders';

    public function testClosedCircuitPushesTheStoredRowIntoTheTable(): void
    {
        $client = new RecordingClient();
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker(new ArrayAdapter(), 3, 30), self::TABLE, new NullLogger());
        $row = self::storedRow();

        $indexer->index($row);

        self::assertSame(1, $client->calls);
        self::assertSame(self::TABLE, $client->table);
        self::assertSame([$row], $client->rows, 'The full stored row is handed to the client verbatim.');
    }

    public function testSuccessfulSyncRecordsSuccessOnTheBreaker(): void
    {
        $pool = new ArrayAdapter();
        $indexer = new OrderSearchIndexer(new RecordingClient(), new CircuitBreaker($pool, 3, 30), self::TABLE, new NullLogger());

        $indexer->index(self::storedRow());

        self::assertSame(['status' => 'closed', 'failures' => 0, 'opened_at' => null], $this->state($pool));
    }

    public function testOpenCircuitSkipsTheClientCall(): void
    {
        $pool = new ArrayAdapter();
        $this->preload($pool, ['status' => 'open', 'failures' => 3, 'opened_at' => time() + 60]);
        $client = new RecordingClient();
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker($pool, 3, 30), self::TABLE, new NullLogger());

        $indexer->index(self::storedRow());

        self::assertSame(0, $client->calls, 'With the circuit open there is no network attempt at all.');
        self::assertSame(['status' => 'open', 'failures' => 3, 'opened_at' => time() + 60], $this->state($pool));
    }

    public function testManticoreUnavailableIsSwallowedAndRecorded(): void
    {
        $pool = new ArrayAdapter();
        $client = new RecordingClient();
        $client->failure = new ManticoreUnavailable('Manticore is unreachable: connection refused');
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker($pool, 3, 30), self::TABLE, new NullLogger());

        $indexer->index(self::storedRow());

        self::assertSame(1, $client->calls);
        self::assertSame(['status' => 'closed', 'failures' => 1, 'opened_at' => null], $this->state($pool));
    }

    public function testRuntimeExceptionIsSwallowedAndRecorded(): void
    {
        $pool = new ArrayAdapter();
        $client = new RecordingClient();
        $client->failure = new \RuntimeException('Manticore bulk replace into "orders" failed');
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker($pool, 3, 30), self::TABLE, new NullLogger());

        $indexer->index(self::storedRow());

        self::assertSame(1, $client->calls);
        self::assertSame(['status' => 'closed', 'failures' => 1, 'opened_at' => null], $this->state($pool));
    }

    public function testThreeFailuresOpenTheCircuitAndLaterSyncsSkipTheClient(): void
    {
        $pool = new ArrayAdapter();
        $client = new RecordingClient();
        $client->failure = new ManticoreUnavailable('Manticore is down');
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker($pool, 3, 30), self::TABLE, new NullLogger());

        for ($i = 0; 3 > $i; ++$i) {
            $indexer->index(self::storedRow());
        }
        self::assertSame(3, $client->calls);
        self::assertSame('open', $this->state($pool)['status']);

        $client->failure = null;
        $indexer->index(self::storedRow());
        self::assertSame(3, $client->calls, 'The fourth sync is skipped without any attempt.');
    }

    public function testTrialAfterCooldownSyncsAgainAndClosesTheCircuit(): void
    {
        $pool = new ArrayAdapter();
        $client = new RecordingClient();
        $client->failure = new ManticoreUnavailable('Manticore is down');
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker($pool, 3, 0), self::TABLE, new NullLogger());

        for ($i = 0; 3 > $i; ++$i) {
            $indexer->index(self::storedRow());
        }
        self::assertSame(3, $client->calls);

        $client->failure = null;
        $indexer->index(self::storedRow());
        self::assertSame(4, $client->calls, 'The half-open trial reaches the client.');
        self::assertSame(['status' => 'closed', 'failures' => 0, 'opened_at' => null], $this->state($pool));

        $indexer->index(self::storedRow());
        self::assertSame(5, $client->calls, 'Syncing resumes normally after a successful trial.');
    }

    public function testFailedTrialReOpensTheCircuitForAnotherCooldown(): void
    {
        $pool = new ArrayAdapter();
        $client = new RecordingClient();
        $client->failure = new ManticoreUnavailable('Manticore is down');
        $indexer = new OrderSearchIndexer($client, new CircuitBreaker($pool, 3, 0), self::TABLE, new NullLogger());

        for ($i = 0; 3 > $i; ++$i) {
            $indexer->index(self::storedRow());
        }
        $openedAt = $this->state($pool)['opened_at'];
        self::assertIsInt($openedAt);

        $indexer->index(self::storedRow());
        self::assertSame(4, $client->calls, 'The trial reaches the client.');
        $state = $this->state($pool);
        self::assertSame('open', $state['status'], 'The failed trial re-opens the circuit.');
        self::assertIsInt($state['opened_at']);
        self::assertGreaterThanOrEqual($openedAt, $state['opened_at'], 'A failed trial re-opens for a fresh cooldown.');

        $client->failure = null;
        $indexer->index(self::storedRow());
        self::assertSame(5, $client->calls, 'The new cooldown elapsed, so the next trial runs.');
        self::assertSame(['status' => 'closed', 'failures' => 0, 'opened_at' => null], $this->state($pool));
    }

    /**
     * @return array<string, int|float|string|null>
     */
    private static function storedRow(): array
    {
        return [
            'id' => 7,
            'hash' => 'a1',
            'number' => 'A-10',
            'status' => 2,
            'client_name' => 'Jane',
            'client_surname' => 'Doe',
            'company_name' => null,
            'manager_name' => null,
            'create_date' => '2024-01-31 10:20:30',
            'update_date' => null,
            'email' => 'client@example.com',
            'delivery' => 9.5,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function state(ArrayAdapter $pool): array
    {
        $state = $pool->getItem(CircuitBreaker::CACHE_KEY)->get();
        self::assertIsArray($state);

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function preload(ArrayAdapter $pool, array $state): void
    {
        $item = $pool->getItem(CircuitBreaker::CACHE_KEY);
        $item->set($state);
        $pool->save($item);
    }
}

/**
 * Records every replace() call and can be switched to throw per call, so
 * tests drive failures and successes through one shared instance.
 */
final class RecordingClient implements ManticoreClientInterface
{
    public int $calls = 0;

    public string $table = '';

    /** @var list<array<string, int|float|string|null>> */
    public array $rows = [];

    public ?\Throwable $failure = null;

    public function search(string $table, string $query, int $limit, int $offset): array
    {
        return [];
    }

    public function tableStats(string $table): ?array
    {
        return null;
    }

    public function ensureTable(string $table): bool
    {
        return false;
    }

    public function replace(string $table, iterable $rows): void
    {
        ++$this->calls;
        $this->table = $table;
        $this->rows = \is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);

        if (null !== $this->failure) {
            throw $this->failure;
        }
    }

    public function clearTable(string $table): void
    {
    }
}
