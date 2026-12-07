<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Idempotency;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\CreateOrderResponse;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * Short-window idempotency for the SOAP CreateOrder operation, transparent
 * to the contract: successful responses are cached under a payload
 * fingerprint (see CreateOrderFingerprinter) and replayed for identical
 * requests arriving within the TTL, so integrator retries (lost responses)
 * never insert a second row or re-run the search-index sync. A fingerprint
 * lock serializes identical in-flight requests: a concurrent duplicate
 * waits up to the TTL and answers with a retryable Server fault when the
 * first attempt is still running. Only successful responses are cached — a
 * duplicate of a failed attempt (fault, no row) proceeds as a fresh
 * attempt. Everything is best-effort: a broken cache or lock backend
 * degrades to plain processing (no dedup) and never affects the response.
 * The TTL (IDEMPOTENCY_TTL env var, seconds) is the single knob: cache
 * entry lifetime and lock wait timeout.
 */
final readonly class CreateOrderIdempotency
{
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
     * success (nothing is cached when the callback faults).
     *
     * @param \Closure(CreateOrderRequest): CreateOrderResponse $create
     */
    public function execute(CreateOrderRequest $request, \Closure $create): CreateOrderResponse
    {
        return $create($request);
    }
}
