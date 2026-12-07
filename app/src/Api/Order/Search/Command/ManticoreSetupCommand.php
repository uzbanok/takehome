<?php

declare(strict_types=1);

namespace App\Api\Order\Search\Command;

use App\Api\Order\Search\ManticoreClientInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Idempotent setup for the Manticore orders index: creates the Manticore
 * table when missing and re-indexes the orders only when its document count
 * or max id differs from the orders table (COUNT(*) / MAX(id)); otherwise it
 * is a no-op. Run manually via bin/sf, never as part of a deploy flow.
 */
#[AsCommand(name: 'app:manticore:setup', description: 'Create the Manticore orders table if missing and re-index changed orders.')]
final class ManticoreSetupCommand extends Command
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_]+$/';

    public function __construct(
        private readonly ManticoreClientInterface $manticore,
        private readonly Connection $connection,
        #[Autowire('%env(string:ORDERS_TABLE)%')] private readonly string $ordersTable,
        #[Autowire('%env(string:MANTICORE_TABLE)%')] private readonly string $manticoreTable,
    ) {
        parent::__construct();

        foreach (['ORDERS_TABLE' => $this->ordersTable, 'MANTICORE_TABLE' => $this->manticoreTable] as $env => $table) {
            if (1 !== preg_match(self::IDENTIFIER_PATTERN, $table)) {
                throw new \InvalidArgumentException(sprintf('Invalid %s identifier "%s".', $env, $table));
            }
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ordersStats = $this->ordersStats();

        $created = $this->manticore->ensureTable($this->manticoreTable);
        if ($created) {
            $output->writeln(sprintf('Created Manticore table "%s".', $this->manticoreTable));
        }

        $manticoreStats = $this->manticore->tableStats($this->manticoreTable);

        $needsIndex = null === $manticoreStats
            || $manticoreStats['count'] !== $ordersStats['count']
            || $manticoreStats['maxId'] !== $ordersStats['maxId'];

        if (!$needsIndex) {
            $output->writeln(sprintf(
                'Skipped re-index: Manticore table "%s" holds %d documents (max id %d), matching %d orders.',
                $this->manticoreTable,
                $manticoreStats['count'],
                $manticoreStats['maxId'],
                $ordersStats['count'],
            ));

            return Command::SUCCESS;
        }

        // Replace never drops documents that vanished from the orders table,
        // so a changed index is cleared before the full re-push; otherwise
        // the counts would never converge back to a skip.
        if (null !== $manticoreStats && $manticoreStats['count'] > 0) {
            $this->manticore->clearTable($this->manticoreTable);
            $output->writeln(sprintf('Cleared Manticore table "%s" for a full re-index.', $this->manticoreTable));
        }

        // Stream rows: the orders table can be far larger than the PHP
        // memory limit, so only the client's current batch is held at once.
        $result = $this->connection->executeQuery(sprintf('SELECT * FROM `%s`', $this->ordersTable));
        $rows = (function () use ($result, &$counted): \Generator {
            foreach ($result->iterateAssociative() as $row) {
                ++$counted;
                yield $row;
            }
        })();
        $counted = 0;

        $this->manticore->replace($this->manticoreTable, $rows);

        // Manticore's counters can lag its bulk acks for a moment after a
        // large push; wait for the re-indexed document count to become
        // visible before reporting, so the next run is a verified no-op.
        $settled = false;
        for ($waited = 0; $waited < 5; ++$waited) {
            $stats = $this->manticore->tableStats($this->manticoreTable);
            if (null !== $stats
                && $stats['count'] === $ordersStats['count']
                && $stats['maxId'] === $ordersStats['maxId']) {
                $settled = true;
                break;
            }
            sleep(1);
        }

        $output->writeln(sprintf(
            'Re-indexed %d orders into Manticore table "%s" (count %d, max id %d).',
            $counted,
            $this->manticoreTable,
            $ordersStats['count'],
            $ordersStats['maxId'],
        ));

        if (!$settled) {
            $output->writeln('<comment>Warning: Manticore stats still differ after re-index; run the command again.</comment>');
        }

        return Command::SUCCESS;
    }

    /**
     * @return array{count: int, maxId: int}
     */
    private function ordersStats(): array
    {
        $row = $this->connection->fetchAssociative(sprintf(
            'SELECT COUNT(*) AS cnt, MAX(id) AS max_id FROM `%s`',
            $this->ordersTable,
        ));
        \assert(\is_array($row));

        return ['count' => (int) $row['cnt'], 'maxId' => (int) $row['max_id']];
    }
}
