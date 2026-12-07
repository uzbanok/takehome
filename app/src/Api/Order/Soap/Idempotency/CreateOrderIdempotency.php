<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Idempotency;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\CreateOrderResponse;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Short-window idempotency for the SOAP CreateOrder operation, transparent
 * to the contract: successful responses are cached under a payload
 * fingerprint (see CreateOrderFingerprinter) and replayed for identical
 * requests arriving within the TTL, so integrator retries (lost responses)
 * never insert a second row or re-run the search-index sync. A fingerprint
 * lock serializes identical in-flight requests: a concurrent duplicate
 * waits up to the TTL and answers with a retryable Server fault
 * (CreateOrderInProgressFault) when the first attempt is still running.
 * Only successful responses are cached — a duplicate of a failed attempt
 * (fault, no row) proceeds as a fresh attempt. The lock is released on
 * every path (finally) and flock locks die with the process anyway.
 *
 * Everything is best-effort: a broken cache or lock backend degrades to
 * plain processing (no dedup) and never affects the response — the create
 * callback runs exactly as it would without idempotency. The TTL
 * (IDEMPOTENCY_TTL env var, seconds) is the single knob: cache entry
 * lifetime and lock wait timeout.
 */
final readonly class CreateOrderIdempotency
{
    /** Prefix namespacing the lock keys away from other filesystem lock users. */
    private const LOCK_PREFIX = 'create_order_idempotency_';

    /** Sleep between non-blocking acquire attempts while waiting for a duplicate. */
    private const LOCK_RETRY_MICROSECONDS = 50_000;

    public function __construct(
        private readonly CreateOrderFingerprinter $fingerprinter,
        private readonly CacheItemPoolInterface $pool,
        private readonly LockFactory $lockFactory,
        #[Autowire('%env(default:app.create_order_idempotency.default_ttl:int:IDEMPOTENCY_TTL)%')] private readonly int $ttl,
    ) {
        if ($ttl < 1) {
            throw new \InvalidArgumentException(sprintf('The idempotency TTL must be at least 1 second, got %d.', $ttl));
        }
    }

    /**
     * Replays the cached original response for a duplicate payload within
     * the TTL, or runs the create callback and caches its response on
     * success (nothing is cached when the callback faults — a duplicate
     * then proceeds as a fresh attempt).
     *
     * @param \Closure(CreateOrderRequest): CreateOrderResponse $create
     */
    public function execute(CreateOrderRequest $request, \Closure $create): CreateOrderResponse
    {
        $fingerprint = $this->fingerprinter->fingerprint($request);

        $lock = $this->acquire($fingerprint);
        if (null === $lock) {
            // Degraded: no usable lock backend — process without dedup.
            return $create($request);
        }

        try {
            $replay = $this->replay($fingerprint);
            if (null !== $replay) {
                return $replay;
            }

            $response = $create($request);
            $this->store($fingerprint, $response);

            return $response;
        } finally {
            $this->release($lock);
        }
    }

    /**
     * Acquires the fingerprint lock, waiting up to the TTL for an identical
     * in-flight request. Returns the acquired lock, or null when the lock
     * backend itself fails (degrade). Throws a CreateOrderInProgressFault
     * when the wait times out — the duplicate may retry later.
     */
    private function acquire(string $fingerprint): ?LockInterface
    {
        try {
            $lock = $this->lockFactory->createLock(self::LOCK_PREFIX.$fingerprint, $this->ttl);
        } catch (\Throwable) {
            return null;
        }

        $deadline = microtime(true) + $this->ttl;
        while (true) {
            try {
                if ($lock->acquire(false)) {
                    return $lock;
                }
            } catch (LockConflictedException) {
                // Held by someone else right now: keep waiting below.
            } catch (\Throwable) {
                return null;
            }

            if (microtime(true) >= $deadline) {
                throw new CreateOrderInProgressFault();
            }

            usleep(min(self::LOCK_RETRY_MICROSECONDS, max(1_000, (int) (($deadline - microtime(true)) * 1e6))));
        }
    }

    /**
     * The cached original response for the fingerprint, or null on a miss —
     * a backend failure reads as a miss (degrade), as does a stale entry
     * that does not deserialize into a response.
     */
    private function replay(string $fingerprint): ?CreateOrderResponse
    {
        try {
            $response = $this->pool->getItem($fingerprint)->get();
        } catch (\Throwable) {
            return null;
        }

        return $response instanceof CreateOrderResponse ? $response : null;
    }

    /**
     * Caches the response for the TTL so duplicates within the window are
     * replayed. Best-effort: a failing backend is swallowed — duplicates
     * then re-create, exactly like an expired entry.
     */
    private function store(string $fingerprint, CreateOrderResponse $response): void
    {
        try {
            $item = $this->pool->getItem($fingerprint);
            $item->set($response);
            $item->expiresAfter($this->ttl);
            $this->pool->save($item);
        } catch (\Throwable) {
            // no-op
        }
    }

    /**
     * Best-effort release: a failing backend is swallowed — the flock dies
     * with the process anyway and the key carries the TTL.
     */
    private function release(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (\Throwable) {
            // no-op
        }
    }
}
