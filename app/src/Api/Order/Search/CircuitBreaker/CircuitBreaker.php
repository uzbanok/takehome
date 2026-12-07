<?php

declare(strict_types=1);

namespace App\Api\Order\Search\CircuitBreaker;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Persistent Circuit Breaker guarding the best-effort SOAP write sync into
 * Manticore (OrderSearchIndexer only — the search endpoint and the setup
 * command never touch it). After the configured number of consecutive sync
 * failures the circuit opens: sync attempts are then skipped immediately,
 * without any network call, until the cooldown elapses — exactly one
 * half-open trial is granted after that, and its success closes the circuit
 * while its failure re-opens it for another full cooldown.
 *
 * The state machine lives in a cache pool, so it is shared by every worker
 * and survives across requests and processes; a missing or malformed cache
 * entry is read as a fresh closed circuit.
 *
 * A granted trial that never records an outcome (e.g. the process dies in
 * between) leaves the circuit half-open: further trials are refused until
 * the breaker state is reset (clearing the cache or a full re-index — the
 * documented ops procedure for missed updates anyway).
 */
final class CircuitBreaker
{
    /** The single cache entry holding the state machine, exposed for tests. */
    public const CACHE_KEY = 'manticore_sync_state';

    private const CLOSED = 'closed';
    private const OPEN = 'open';
    private const HALF_OPEN = 'half_open';

    /**
     * @param int $failureThreshold consecutive failures that open the circuit
     *                              (at least 1, CIRCUIT_BREAKER_FAILURE_THRESHOLD)
     * @param int $cooldownSeconds  seconds an open circuit waits before the
     *                              half-open trial (not negative,
     *                              CIRCUIT_BREAKER_COOLDOWN_SECONDS)
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        #[Autowire('%env(int:CIRCUIT_BREAKER_FAILURE_THRESHOLD)%')] private readonly int $failureThreshold,
        #[Autowire('%env(int:CIRCUIT_BREAKER_COOLDOWN_SECONDS)%')] private readonly int $cooldownSeconds,
    ) {
        if ($failureThreshold < 1) {
            throw new \InvalidArgumentException(sprintf('The circuit breaker failure threshold must be at least 1, got %d.', $failureThreshold));
        }

        if ($cooldownSeconds < 0) {
            throw new \InvalidArgumentException(sprintf('The circuit breaker cooldown must not be negative, got %d.', $cooldownSeconds));
        }
    }

    /**
     * Whether a sync attempt may be made: closed circuits always allow one,
     * an open circuit allows only its single half-open trial once the
     * cooldown has elapsed, and a half-open circuit refuses everything while
     * its granted trial is still unrecorded.
     */
    public function allowAttempt(): bool
    {
        $state = $this->load();

        return match ($state['status']) {
            self::CLOSED => true,
            self::HALF_OPEN => false,
            self::OPEN => $this->grantTrial($state),
            // Unreachable through load(): unknown statuses are read as closed.
            default => true,
        };
    }

    /**
     * Records a successful sync: the failure count resets and the circuit
     * closes (a half-open trial that succeeded is included).
     */
    public function recordSuccess(): void
    {
        $this->save(self::freshState());
    }

    /**
     * Records a failed sync: the failure count grows, and reaching the
     * threshold — or failing a half-open trial — opens the circuit for a
     * full cooldown.
     */
    public function recordFailure(): void
    {
        $state = $this->load();
        ++$state['failures'];

        if (self::HALF_OPEN === $state['status'] || $state['failures'] >= $this->failureThreshold) {
            $state['status'] = self::OPEN;
            $state['opened_at'] = $this->now();
        }

        $this->save($state);
    }

    /**
     * The cooldown check and the open → half-open flip of an open circuit.
     * A malformed open state without a timestamp grants the trial instead of
     * blocking forever.
     *
     * @param array{status: string, failures: int, opened_at: int|null} $state
     */
    private function grantTrial(array $state): bool
    {
        $openedAt = $state['opened_at'];

        if (null !== $openedAt && $this->now() < $openedAt + $this->cooldownSeconds) {
            return false;
        }

        $state['status'] = self::HALF_OPEN;
        $this->save($state);

        return true;
    }

    /**
     * @return array{status: string, failures: int, opened_at: int|null}
     */
    private function load(): array
    {
        $state = $this->pool->getItem(self::CACHE_KEY)->get();

        if (!\is_array($state)
            || !\in_array($state['status'] ?? null, [self::CLOSED, self::OPEN, self::HALF_OPEN], true)
            || !\is_int($state['failures'] ?? null)
        ) {
            return self::freshState();
        }

        return [
            'status' => $state['status'],
            'failures' => $state['failures'],
            'opened_at' => \is_int($state['opened_at'] ?? null) ? $state['opened_at'] : null,
        ];
    }

    /**
     * @param array{status: string, failures: int, opened_at: int|null} $state
     */
    private function save(array $state): void
    {
        $item = $this->pool->getItem(self::CACHE_KEY);
        $item->set($state);
        $this->pool->save($item);
    }

    /**
     * @return array{status: string, failures: int, opened_at: int|null}
     */
    private static function freshState(): array
    {
        return ['status' => self::CLOSED, 'failures' => 0, 'opened_at' => null];
    }

    private function now(): int
    {
        return time();
    }
}
