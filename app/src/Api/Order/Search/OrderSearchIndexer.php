<?php

declare(strict_types=1);

namespace App\Api\Order\Search;

use App\Api\Order\Search\CircuitBreaker\CircuitBreaker;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Best-effort single-row sync of a stored order into the Manticore index,
 * called by the SOAP handler after every successful DB write so created and
 * updated orders are searchable immediately. The CircuitBreaker wraps only
 * this call: with the circuit open the sync is skipped entirely (no network
 * call, no added latency); every sync failure — unreachable Manticore,
 * timeout, non-2xx, malformed payload (ManticoreUnavailable, itself a
 * RuntimeException subclass) or a rejected bulk write (RuntimeException) —
 * is recorded on the breaker, logged and swallowed, so the SOAP response is
 * never affected. Missed updates stay lost for the index until the manual
 * app:manticore:setup full re-index.
 */
final readonly class OrderSearchIndexer
{
    public function __construct(
        private readonly ManticoreClientInterface $manticore,
        private readonly CircuitBreaker $breaker,
        #[Autowire('%env(string:MANTICORE_TABLE)%')] private readonly string $manticoreTable,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Pushes one stored order row (as returned by OrdersRepository) into the
     * Manticore table. Never throws.
     *
     * @param array<string, int|float|string|null> $row
     */
    public function index(array $row): void
    {
        if (!$this->breaker->allowAttempt()) {
            return;
        }

        try {
            $this->manticore->replace($this->manticoreTable, [$row]);
            $this->breaker->recordSuccess();
        } catch (\RuntimeException $exception) {
            $this->breaker->recordFailure();
            $this->logger->warning(
                sprintf('Manticore sync of order %s failed: %s', (string) ($row['id'] ?? '?'), $exception->getMessage()),
                ['exception' => $exception],
            );
        }
    }
}
