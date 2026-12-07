<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Search\CircuitBreaker;

use App\Api\Order\Search\CircuitBreaker\CircuitBreaker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The full breaker state machine over a shared cache pool: closed circuits
 * allow attempts, consecutive failures past the threshold open it, open
 * circuits skip until the cooldown elapses and then grant exactly one
 * half-open trial whose outcome closes or re-opens the circuit, and the
 * state persists across breaker instances sharing the pool. Malformed cache
 * entries and timestamp-less open states are read defensively.
 */
final class CircuitBreakerTest extends TestCase
{
    public function testClosedCircuitAllowsAttempts(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), 3, 30);

        self::assertTrue($breaker->allowAttempt());
    }

    public function testFailuresBelowThresholdKeepTheCircuitClosed(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), 3, 30);

        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertTrue($breaker->allowAttempt(), 'Two failures stay under the threshold of three.');
    }

    public function testReachingTheThresholdOpensTheCircuit(): void
    {
        $pool = new ArrayAdapter();
        $breaker = new CircuitBreaker($pool, 3, 30);

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertFalse($breaker->allowAttempt(), 'Three consecutive failures open the circuit.');
        $state = $this->state($pool);
        self::assertSame('open', $state['status']);
        self::assertSame(3, $state['failures']);
        self::assertIsInt($state['opened_at'], 'Opening stamps the time the cooldown counts from.');
    }

    public function testSuccessResetsTheFailureCount(): void
    {
        $pool = new ArrayAdapter();
        $breaker = new CircuitBreaker($pool, 3, 30);

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertSame(['status' => 'closed', 'failures' => 2, 'opened_at' => null], $this->state($pool));
        self::assertTrue($breaker->allowAttempt(), 'A success resets the consecutive failure count.');
    }

    public function testOpenCircuitSkipsUntilCooldownElapses(): void
    {
        $pool = new ArrayAdapter();
        $this->preload($pool, ['status' => 'open', 'failures' => 3, 'opened_at' => time() + 60]);
        $breaker = new CircuitBreaker($pool, 3, 30);

        self::assertFalse($breaker->allowAttempt());
        self::assertSame('open', $this->state($pool)['status'], 'A refused attempt does not change the state.');
    }

    public function testCooldownElapsedGrantsExactlyOneHalfOpenTrial(): void
    {
        $pool = new ArrayAdapter();
        $this->preload($pool, ['status' => 'open', 'failures' => 3, 'opened_at' => time() - 31]);
        $breaker = new CircuitBreaker($pool, 3, 30);

        self::assertTrue($breaker->allowAttempt(), 'After the cooldown exactly one trial is granted.');
        self::assertSame('half_open', $this->state($pool)['status']);
        self::assertFalse($breaker->allowAttempt(), 'The trial is single: the next attempt is refused.');
    }

    public function testSuccessfulTrialClosesTheCircuit(): void
    {
        $pool = new ArrayAdapter();
        $this->preload($pool, ['status' => 'half_open', 'failures' => 3, 'opened_at' => time() - 31]);
        $breaker = new CircuitBreaker($pool, 3, 30);

        $breaker->recordSuccess();

        self::assertSame(['status' => 'closed', 'failures' => 0, 'opened_at' => null], $this->state($pool));
        self::assertTrue($breaker->allowAttempt(), 'A closed circuit allows attempts again.');
    }

    public function testFailedTrialReOpensForAFullCooldown(): void
    {
        $pool = new ArrayAdapter();
        $openedAt = time() - 31;
        $this->preload($pool, ['status' => 'half_open', 'failures' => 3, 'opened_at' => $openedAt]);
        $breaker = new CircuitBreaker($pool, 3, 30);

        $breaker->recordFailure();

        $state = $this->state($pool);
        self::assertSame('open', $state['status']);
        self::assertIsInt($state['opened_at']);
        self::assertGreaterThan($openedAt, $state['opened_at'], 'A failed trial restarts the full cooldown.');
        self::assertFalse($breaker->allowAttempt(), 'The restarted cooldown refuses the next attempt.');
    }

    public function testStatePersistsAcrossInstancesSharingThePool(): void
    {
        $pool = new ArrayAdapter();
        $first = new CircuitBreaker($pool, 3, 30);

        $first->recordFailure();
        $first->recordFailure();
        $first->recordFailure();

        $second = new CircuitBreaker($pool, 3, 30);
        self::assertFalse($second->allowAttempt(), 'A fresh breaker instance reads the persisted open state.');
    }

    public function testThresholdOfOneOpensOnTheFirstFailure(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), 1, 30);

        $breaker->recordFailure();

        self::assertFalse($breaker->allowAttempt());
    }

    public function testZeroCooldownGrantsTheTrialImmediately(): void
    {
        $breaker = new CircuitBreaker(new ArrayAdapter(), 3, 0);

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertTrue($breaker->allowAttempt(), 'A zero cooldown lets the trial happen right away.');
    }

    public function testMalformedCacheStateIsReadAsClosed(): void
    {
        $pool = new ArrayAdapter();
        $this->preload($pool, ['status' => 'nonsense', 'failures' => 'many']);
        $breaker = new CircuitBreaker($pool, 3, 30);

        self::assertTrue($breaker->allowAttempt(), 'Malformed state must not block syncs.');

        $breaker->recordFailure();
        self::assertSame(1, $this->state($pool)['failures'], 'Counting resumes from zero on malformed state.');
    }

    public function testOpenStateWithoutTimestampGrantsTheTrial(): void
    {
        $pool = new ArrayAdapter();
        $this->preload($pool, ['status' => 'open', 'failures' => 3, 'opened_at' => null]);
        $breaker = new CircuitBreaker($pool, 3, 30);

        self::assertTrue($breaker->allowAttempt(), 'A timestamp-less open state must not block forever.');
    }

    public function testRejectsNonPositiveThreshold(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('threshold');

        (new CircuitBreaker(new ArrayAdapter(), 0, 30))->allowAttempt();
    }

    public function testRejectsNegativeCooldown(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cooldown');

        (new CircuitBreaker(new ArrayAdapter(), 3, -1))->allowAttempt();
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

    /**
     * @return array<string, mixed>
     */
    private function state(ArrayAdapter $pool): array
    {
        $state = $pool->getItem(CircuitBreaker::CACHE_KEY)->get();
        self::assertIsArray($state);

        return $state;
    }
}
