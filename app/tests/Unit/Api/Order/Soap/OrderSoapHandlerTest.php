<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap;

use App\Api\Order\Repository\OrdersRepository;
use App\Api\Order\Search\CircuitBreaker\CircuitBreaker;
use App\Api\Order\Search\ManticoreClientInterface;
use App\Api\Order\Search\OrderSearchIndexer;
use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\UpdateOrderRequest;
use App\Api\Order\Soap\Exception\ClientSoapFault;
use App\Api\Order\Soap\Exception\ServerSoapFault;
use App\Api\Order\Soap\Idempotency\CreateOrderFingerprinter;
use App\Api\Order\Soap\Idempotency\CreateOrderIdempotency;
use App\Api\Order\Soap\OrderSoapHandler;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The SOAP handler behind the idempotency service: a CreateOrder miss
 * inserts, syncs the search index and returns the stored order; a duplicate
 * payload replays the original response without a second insert or sync; a
 * faulted create stores nothing and its duplicate runs as a fresh attempt;
 * invalid requests fault before any idempotency state exists; and
 * UpdateOrder keeps its pre-idempotency semantics (every request performs
 * the full replacement, no fingerprinting).
 */
final class OrderSoapHandlerTest extends TestCase
{
    private string $lockDir;

    private ArrayAdapter $pool;

    private Connection&MockObject $connection;

    private RecordingClient $manticore;

    private OrderSoapHandler $handler;

    protected function setUp(): void
    {
        $this->lockDir = sys_get_temp_dir().'/handler-test-'.uniqid('', true);
        mkdir($this->lockDir, 0o777, true);
        $this->pool = new ArrayAdapter();
        $this->connection = $this->createMock(Connection::class);
        $this->manticore = new RecordingClient();
        $this->handler = $this->makeHandler($this->passThroughValidator());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->lockDir.'/*.lock') ?: [] as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->lockDir);
    }

    public function testCreateOrderOnMissInsertsSyncsAndReturnsTheStoredOrder(): void
    {
        $this->connection->method('lastInsertId')->willReturn('5');
        $this->connection->method('fetchAssociative')->willReturn($this->storedRow(5));
        $statementCount = 0;
        $this->connection->method('executeStatement')->willReturnCallback(function () use (&$statementCount): int {
            ++$statementCount;

            return 1;
        });

        $response = $this->handler->CreateOrder($this->createRequest());

        self::assertSame(5, $response->order->id);
        self::assertSame('a1', $response->order->hash);
        self::assertSame(1, $statementCount, 'Exactly one insert ran.');
        self::assertCount(1, $this->manticore->replaced, 'Exactly one search-index sync ran.');
        self::assertTrue($this->pool->getItem((new CreateOrderFingerprinter())->fingerprint($this->createRequest()))->isHit());
    }

    public function testCreateOrderDuplicateReplaysWithoutSecondInsertOrSync(): void
    {
        $this->connection->method('lastInsertId')->willReturn('5');
        $this->connection->method('fetchAssociative')->willReturn($this->storedRow(5));
        $statementCount = 0;
        $this->connection->method('executeStatement')->willReturnCallback(function () use (&$statementCount): int {
            ++$statementCount;

            return 1;
        });

        $first = $this->handler->CreateOrder($this->createRequest());
        $second = $this->handler->CreateOrder($this->createRequest());

        self::assertSame(1, $statementCount, 'The duplicate inserts nothing.');
        self::assertCount(1, $this->manticore->replaced, 'The duplicate re-runs no search-index sync.');
        self::assertEquals($first, $second, 'The duplicate gets the original response back.');
        self::assertSame($first->order->id, $second->order->id);
    }

    public function testCreateOrderDuplicateAfterFaultIsAFreshAttempt(): void
    {
        $this->connection->method('lastInsertId')->willReturn('5');
        $this->connection->method('fetchAssociative')->willReturn($this->storedRow(5));
        // The first insert fails (nothing cached), the duplicate's fresh
        // insert succeeds.
        $this->connection->method('executeStatement')->willReturnOnConsecutiveCalls(
            $this->throwException(new \RuntimeException('insert failed')),
            1,
        );

        try {
            $this->handler->CreateOrder($this->createRequest());
            self::fail('A failed insert must raise the server fault.');
        } catch (ServerSoapFault) {
        }
        self::assertFalse($this->pool->getItem((new CreateOrderFingerprinter())->fingerprint($this->createRequest()))->isHit());

        $response = $this->handler->CreateOrder($this->createRequest());

        self::assertSame(5, $response->order->id, 'The duplicate ran as a fresh attempt.');
        self::assertCount(1, $this->manticore->replaced, 'The fresh attempt synced the index.');
        self::assertTrue($this->pool->getItem((new CreateOrderFingerprinter())->fingerprint($this->createRequest()))->isHit());
    }

    public function testCreateOrderInvalidRequestFaultsBeforeIdempotency(): void
    {
        $request = $this->createRequest();
        unset($request->name);

        $statementCount = 0;
        $this->connection->method('executeStatement')->willReturnCallback(function () use (&$statementCount): int {
            ++$statementCount;

            return 1;
        });

        $handler = $this->makeHandler($this->rejectingValidator('name'));

        try {
            $handler->CreateOrder($request);
            self::fail('An invalid request must raise the client fault.');
        } catch (ClientSoapFault $fault) {
            self::assertStringContainsString('name', $fault->getMessage());
        }

        self::assertSame(0, $statementCount, 'Nothing is written for an invalid request.');
        self::assertCount(0, $this->manticore->replaced);
        self::assertCount(0, (array) $this->pool->getValues(), 'No fingerprint state exists for an invalid request.');
    }

    public function testUpdateOrderPathIsUnaffectedByIdempotency(): void
    {
        $statementCount = 0;
        $this->connection->method('executeStatement')->willReturnCallback(function () use (&$statementCount): int {
            ++$statementCount;

            return 1;
        });
        $this->connection->method('fetchAssociative')->willReturn($this->storedRow(5));

        $first = $this->handler->UpdateOrder($this->updateRequest());
        $second = $this->handler->UpdateOrder($this->updateRequest());

        self::assertSame(2, $statementCount, 'Repeated identical updates each perform the replacement.');
        self::assertSame(5, $first->order->id);
        self::assertSame(5, $second->order->id);
        self::assertCount(2, $this->manticore->replaced, 'Every update syncs the index as before.');
        self::assertCount(0, (array) $this->pool->getValues(), 'UpdateOrder is never fingerprinted.');
    }

    /**
     * The handler under test: a real repository over the mock connection, a
     * real best-effort indexer over the recording client, and a real
     * idempotency service over the shared pool and a temp-dir flock store.
     */
    private function makeHandler(ValidatorInterface $validator): OrderSoapHandler
    {
        return new OrderSoapHandler(
            $validator,
            new OrdersRepository($this->connection, 'orders'),
            new OrderSearchIndexer($this->manticore, new CircuitBreaker(new ArrayAdapter(), 3, 30), 'orders', new NullLogger()),
            new CreateOrderIdempotency(
                new CreateOrderFingerprinter(),
                $this->pool,
                new LockFactory(new FlockStore($this->lockDir)),
                2,
            ),
        );
    }

    /**
     * A validator accepting every request (the DTOs are pre-validated in the
     * production flow; the invalid-request test swaps it for a rejecting one).
     */
    private function passThroughValidator(): ValidatorInterface
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());

        return $validator;
    }

    private function rejectingValidator(string $propertyPath): ValidatorInterface
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList([
            new ConstraintViolation('This value should not be null.', null, [], null, $propertyPath, null),
        ]));

        return $validator;
    }

    private function createRequest(): CreateOrderRequest
    {
        $request = new CreateOrderRequest();
        $request->hash = 'a1';
        $request->user_id = 42;
        $request->token = 'tok';
        $request->email = 'client@example.com';
        $request->pay_type = 1;
        $request->locale = 'en';
        $request->name = 'Idempotent order';

        return $request;
    }

    private function updateRequest(): UpdateOrderRequest
    {
        $request = new UpdateOrderRequest();
        $request->id = 5;
        $request->hash = 'a1';
        $request->token = 'tok';
        $request->pay_type = 1;
        $request->locale = 'en';
        $request->name = 'Idempotent order';

        return $request;
    }

    /**
     * @return array<string, int|float|string|null>
     */
    private function storedRow(int $id): array
    {
        return [
            'id' => $id,
            'hash' => 'a1',
            'user_id' => 42,
            'token' => 'tok',
            'email' => 'client@example.com',
            'pay_type' => 1,
            'locale' => 'en',
            'name' => 'Idempotent order',
            'create_date' => '2024-01-31 10:20:30',
            'update_date' => null,
        ];
    }
}

/**
 * Records every sync push and can be switched to fail, mirroring the
 * functional endpoint tests' stub.
 */
final class RecordingClient implements ManticoreClientInterface
{
    /** @var list<array{table: string, rows: list<array<string, int|float|string|null>>}> */
    public array $replaced = [];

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
        $this->replaced[] = ['table' => $table, 'rows' => array_values(\is_array($rows) ? $rows : iterator_to_array($rows))];
    }

    public function clearTable(string $table): void
    {
    }
}
