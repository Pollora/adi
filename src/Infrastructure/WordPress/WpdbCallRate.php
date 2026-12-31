<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use Pollora\Adi\Domain\Port\CallRate;
use wpdb;

/**
 * Calls per clock minute, of each agent and of the site, counted in the database so
 * that every process shares them.
 */
final class WpdbCallRate implements CallRate
{
    public const int PER_AGENT = 30;

    public const int PER_SITE = 60;

    /** @var Closure(): int */
    private readonly Closure $now;

    private readonly LedgerSchema $schema;

    /**
     * @param  int|null  $perAgent  Calls an agent may make in a minute; no cap when null.
     * @param  int|null  $perSite  Calls all agents may make in a minute; no cap when null.
     * @param  (Closure(): int)|null  $now  The clock, as a Unix time.
     */
    public function __construct(
        private readonly wpdb $database,
        private readonly ?int $perAgent = self::PER_AGENT,
        private readonly ?int $perSite = self::PER_SITE,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? time(...);
        $this->schema = new LedgerSchema($database);
    }

    /**
     * {@inheritDoc}
     *
     * @throws BudgetLedgerException
     */
    public function take(string $agentId): int
    {
        $now = ($this->now)();
        $minute = intdiv($now, 60);
        $agent = "agent:{$agentId}:{$minute}";

        if (! $this->count($agent, $this->perAgent, $minute)) {
            return 60 - $now % 60;
        }

        if (! $this->count("site:{$minute}", $this->perSite, $minute)) {
            // Not made: it must not count against the agent either.
            if ($this->perAgent !== null) {
                $this->write('UPDATE %i SET calls = calls - 1 WHERE bucket = %s AND calls > 0', $this->schema->rates(), $agent);
            }

            return 60 - $now % 60;
        }

        return 0;
    }

    /**
     * @throws BudgetLedgerException
     */
    private function count(string $bucket, ?int $cap, int $minute): bool
    {
        if ($cap === null) {
            return true;
        }

        if ($this->write('INSERT IGNORE INTO %i (bucket, minute) VALUES (%s, %d)', $this->schema->rates(), $bucket, $minute) === 1) {
            $this->write('DELETE FROM %i WHERE minute < %d', $this->schema->rates(), $minute - 1);
        }

        return $this->write('UPDATE %i SET calls = calls + 1 WHERE bucket = %s AND calls < %d', $this->schema->rates(), $bucket, $cap) === 1;
    }

    /**
     * @param  literal-string  $statement
     * @return int Rows changed.
     *
     * @throws BudgetLedgerException
     */
    private function write(string $statement, string|int ...$values): int
    {
        $result = $this->database->query((string) $this->database->prepare($statement, ...$values));

        if ($result === false) {
            throw BudgetLedgerException::writeFailed($this->database->last_error);
        }

        return (int) $result;
    }
}
