<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Idempotency;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\CreateOrderResponse;
use App\Api\Order\Soap\Dto\OrderData;
use App\Api\Order\Soap\Exception\ServerSoapFault;
use App\Api\Order\Soap\Idempotency\CreateOrderFingerprinter;
use App\Api\Order\Soap\Idempotency\CreateOrderIdempotency;
use App\Api\Order\Soap\Idempotency\CreateOrderInProgressFault;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * The CreateOrder idempotency service: an in-memory pool plus a real
 * filesystem lock (FlockStore in a temp dir) for the happy paths, and
 * purpose-built broken stub stores/pools for the degraded paths. Covers
 * replay of duplicates within the TTL, fresh processing on a miss, faults
 * storing nothing (a duplicate proceeds fresh), different fingerprints not
 * interfering, lock release on every path, the wait-timeout Server fault,
 * and graceful degradation when the cache or lock backend fails.
 */
final class CreateOrderIdempotencyTest extends TestCase
{
    private string $lockDir;

    protected function setUp(): void
    {
        $this->lockDir = sys_get_temp_dir().'/idempotency-test-'.uniqid('', true);
        mkdir($this->lockDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->lockDir.'/*.lock') ?: [] as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->lockDir);
    }

    public function testDuplicateWithinTtlReplaysTheOriginalResponse(): void
    {
        $pool = new ArrayAdapter();
        $service = $this->service($pool);
        $request = $this->request();
        $calls = 0;

        $first = $service->execute($request, $this->create(function () use (&$calls): void { ++$calls; }));
        $second = $service->execute($request, $this->create(function () use (&$calls): void { ++$calls; }));

        self::assertSame(1, $calls, 'The create callback runs exactly once for a duplicate payload.');
        self::assertEquals($first, $second, 'The exact original response data is replayed.');
        self::assertSame($first->order->id, $second->order->id, 'The replay carries the original order id.');
        self::assertTrue($pool->getItem((new CreateOrderFingerprinter())->fingerprint($request))->isHit());
    }

    public function testMissRunsTheCallbackAndStoresTheResponse(): void
    {
        $pool = new ArrayAdapter();
        $service = $this->service($pool);
        $request = $this->request();
        $response = $this->response(7);
        $calls = 0;

        $result = $service->execute($request, function () use (&$calls, $response): CreateOrderResponse {
            ++$calls;

            return $response;
        });

        self::assertSame(1, $calls);
        self::assertSame($response, $result);

        $cached = $pool->getItem((new CreateOrderFingerprinter())->fingerprint($request));
        self::assertTrue($cached->isHit(), 'The response is cached under the fingerprint.');
        self::assertEquals($response, $cached->get());
    }

    public function testDifferentPayloadsDoNotInterfere(): void
    {
        $pool = new ArrayAdapter();
        $service = $this->service($pool);
        $calls = 0;
        $create = $this->create(function () use (&$calls): void { ++$calls; });

        $first = $service->execute($this->request(), $create);
        $other = $this->request();
        $other->name = 'Different order';
        $second = $service->execute($other, $create);

        self::assertSame(2, $calls, 'A differing payload creates independently.');
        self::assertNotEquals($first, $second);
        self::assertSame(2, $this->hits($pool), 'Each fingerprint holds its own entry.');
    }

    public function testFaultStoresNothingAndDuplicateProceedsFresh(): void
    {
        $pool = new ArrayAdapter();
        $service = $this->service($pool);
        $request = $this->request();
        $calls = 0;

        try {
            $service->execute($request, function () use (&$calls): CreateOrderResponse {
                ++$calls;
                throw new \RuntimeException('database is down');
            });
            self::fail('The callback fault must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('database is down', $exception->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertSame(0, $this->hits($pool), 'A failed attempt stores nothing.');

        $response = $this->response(9);
        $result = $service->execute($request, function () use (&$calls, $response): CreateOrderResponse {
            ++$calls;

            return $response;
        });

        self::assertSame(2, $calls, 'The duplicate runs as a fresh attempt.');
        self::assertSame($response, $result, 'The fresh attempt succeeds normally.');
        self::assertEquals($response, $pool->getItem((new CreateOrderFingerprinter())->fingerprint($request))->get());
    }

    public function testLockIsReleasedAfterSuccessAndAfterFault(): void
    {
        $store = new FlockStore($this->lockDir);
        $factory = new LockFactory($store);
        $service = new CreateOrderIdempotency(new CreateOrderFingerprinter(), new ArrayAdapter(), $factory, 2);
        $request = $this->request();
        $key = 'create_order_idempotency_'.(new CreateOrderFingerprinter())->fingerprint($request);

        $service->execute($request, $this->create());
        $probe = $factory->createLock($key, 2);
        self::assertTrue($probe->acquire(false), 'The lock is free again after a successful create.');
        $probe->release();

        try {
            $service->execute($request, static function (): CreateOrderResponse {
                throw new \RuntimeException('fault');
            });
            self::fail('The callback fault must propagate.');
        } catch (\RuntimeException) {
        }

        $probe = $factory->createLock($key, 2);
        self::assertTrue($probe->acquire(false), 'The lock is free again after a faulted create.');
        $probe->release();
    }

    public function testWaitTimeoutSurfacesTheRetryableServerFault(): void
    {
        $service = new CreateOrderIdempotency(
            new CreateOrderFingerprinter(),
            new ArrayAdapter(),
            new LockFactory(new ContendedStore()),
            1,
        );
        $calls = 0;
        $started = microtime(true);

        try {
            $service->execute($this->request(), $this->create(function () use (&$calls): void { ++$calls; }));
            self::fail('The wait timeout must surface the in-progress fault.');
        } catch (CreateOrderInProgressFault $fault) {
            self::assertSame(CreateOrderInProgressFault::MESSAGE, $fault->getMessage());
            self::assertSame('Server', $fault->faultCode(), 'The fault is a retryable Server fault.');
            self::assertInstanceOf(ServerSoapFault::class, $fault);
        }

        $elapsed = microtime(true) - $started;
        self::assertSame(0, $calls, 'The waiting duplicate never runs the create callback.');
        self::assertGreaterThanOrEqual(0.9, $elapsed, 'The duplicate waits for the TTL before giving up.');
        self::assertLessThan(3.0, $elapsed, 'The duplicate gives up right after the TTL.');
    }

    public function testLockBackendFailureDegradesToPlainProcessing(): void
    {
        $pool = new ArrayAdapter();
        $service = new CreateOrderIdempotency(
            new CreateOrderFingerprinter(),
            $pool,
            new LockFactory(new BrokenStore()),
            2,
        );
        $calls = 0;
        $create = $this->create(function () use (&$calls): void { ++$calls; });

        $first = $service->execute($this->request(), $create);
        $second = $service->execute($this->request(), $create);

        self::assertSame(2, $calls, 'A broken lock backend processes every request without dedup.');
        self::assertNotEquals($first, $second);
        self::assertSame(0, $this->hits($pool), 'Degraded requests do not write idempotency state.');
    }

    public function testCacheBackendFailureDegradesToPlainProcessing(): void
    {
        $service = new CreateOrderIdempotency(
            new CreateOrderFingerprinter(),
            new BrokenPool(),
            new LockFactory(new FlockStore($this->lockDir)),
            2,
        );
        $calls = 0;
        $create = $this->create(function () use (&$calls): void { ++$calls; });

        $first = $service->execute($this->request(), $create);
        $second = $service->execute($this->request(), $create);

        self::assertSame(2, $calls, 'A broken cache backend cannot replay, so every request creates.');
        self::assertNotEquals($first, $second);
    }

    public function testTtlGovernsTheCacheEntryLifetime(): void
    {
        $pool = new ArrayAdapter();
        $service = $this->service($pool, ttl: 1);
        $request = $this->request();
        $calls = 0;
        $create = $this->create(function () use (&$calls): void { ++$calls; });

        $service->execute($request, $create);
        self::assertSame(1, $calls);

        usleep(1_100_000);

        $service->execute($request, $create);
        self::assertSame(2, $calls, 'After the TTL the same payload is treated as a fresh create.');
    }

    public function testNonPositiveTtlIsRejected(): void
    {
        foreach ([0, -1] as $ttl) {
            try {
                $this->service(new ArrayAdapter(), ttl: $ttl);
                self::fail(sprintf('A TTL of %d must be rejected.', $ttl));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('at least 1 second', $exception->getMessage());
            }
        }
    }

    /**
     * The service under test with a real filesystem lock in the temp dir.
     */
    private function service(CacheItemPoolInterface $pool, int $ttl = 2): CreateOrderIdempotency
    {
        return new CreateOrderIdempotency(
            new CreateOrderFingerprinter(),
            $pool,
            new LockFactory(new FlockStore($this->lockDir)),
            $ttl,
        );
    }

    /**
     * A create callback wrapping a counting probe. Like a real insert, every
     * fresh create yields a new order id; replays (which skip the callback)
     * carry the original one.
     */
    private function create(?\Closure $probe = null): \Closure
    {
        $nextId = 0;

        return function (CreateOrderRequest $request) use ($probe, &$nextId): CreateOrderResponse {
            if (null !== $probe) {
                $probe();
            }

            return $this->response(++$nextId);
        };
    }

    private function request(): CreateOrderRequest
    {
        $request = new CreateOrderRequest();
        $request->hash = 'idem';
        $request->token = 'tok';
        $request->pay_type = 1;
        $request->locale = 'en';
        $request->name = 'Idempotent order';

        return $request;
    }

    private function response(int $id): CreateOrderResponse
    {
        return new CreateOrderResponse(OrderData::fromRow([
            'id' => $id,
            'hash' => 'idem',
            'token' => 'tok',
            'pay_type' => 1,
            'locale' => 'en',
            'name' => 'Idempotent order',
            'create_date' => '2024-01-31 10:20:30',
            'update_date' => null,
        ]));
    }

    /**
     * The number of live entries in the pool (replays and stores go through
     * fingerprint keys only, so every hit is idempotency state).
     */
    private function hits(ArrayAdapter $pool): int
    {
        $hits = 0;
        foreach (array_keys((array) $pool->getValues()) as $key) {
            $pool->getItem((string) $key)->isHit() && ++$hits;
        }

        return $hits;
    }
}

/**
 * A store whose save() always reports the lock as held by someone else —
 * the persistent-contention scenario behind the wait timeout.
 */
final class ContendedStore implements PersistingStoreInterface
{
    use LoggerAwareTrait;

    public function save(Key $key): void
    {
        throw new LockConflictedException();
    }

    public function delete(Key $key): void
    {
    }

    public function exists(Key $key): bool
    {
        return false;
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
    }
}

/**
 * A store whose backend is broken: every save fails with a storage error,
 * which Lock::acquire surfaces as LockAcquiringException.
 */
final class BrokenStore implements PersistingStoreInterface
{
    use LoggerAwareTrait;

    public function save(Key $key): void
    {
        throw new \RuntimeException('lock storage is broken');
    }

    public function delete(Key $key): void
    {
    }

    public function exists(Key $key): bool
    {
        return false;
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
    }
}

/**
 * A cache backend that fails on every read and write.
 */
final class BrokenPool implements CacheItemPoolInterface
{
    public function getItem(string $key): CacheItemInterface
    {
        throw new \RuntimeException('cache storage is broken');
    }

    /**
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        throw new \RuntimeException('cache storage is broken');
    }

    public function hasItem(string $key): bool
    {
        return false;
    }

    public function clear(): bool
    {
        return false;
    }

    public function deleteItem(string $key): bool
    {
        return false;
    }

    public function deleteItems(array $keys): bool
    {
        return false;
    }

    public function save(CacheItemInterface $item): bool
    {
        throw new \RuntimeException('cache storage is broken');
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return false;
    }

    public function commit(): bool
    {
        return false;
    }
}
