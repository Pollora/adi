<?php

declare(strict_types=1);

/*
 * The statements the budget ledger writes, applied to arrays. It checks the ledger's
 * bookkeeping; that MySQL serialises two reservations is checked against a real database.
 */

if (! class_exists('wpdb')) {
    class wpdb
    {
        public string $prefix = 'wp_';

        public string $last_error = '';

        /** @var array<string, array{spent: int, reserved: int}> */
        public array $envelopes = [];

        /** @var array<string, array<string, mixed>> */
        public array $reservations = [];

        /** @var list<string> Errors to answer with, one per statement that contains the key. */
        public array $failures = [];

        /** @var list<string> Errors for the next reads of a reservation. */
        public array $readFailures = [];

        public bool $tablesMissing = false;

        /** @var array{0: array<string, array{spent: int, reserved: int}>, 1: array<string, array<string, mixed>>}|null */
        private ?array $snapshot = null;

        public function prepare(string $statement, string|int ...$values): string
        {
            return (string) json_encode([$statement, $values]);
        }

        public function query(string $prepared): int|false
        {
            [$statement, $values] = json_decode($prepared, true) ?? [$prepared, []];
            // As the real one does: each query starts without an error.
            $this->last_error = '';

            if ($this->failures !== [] && str_starts_with($statement, 'UPDATE')) {
                $this->last_error = array_shift($this->failures);

                return false;
            }

            if ($statement === 'START TRANSACTION') {
                $this->snapshot = [$this->envelopes, $this->reservations];
            } elseif ($statement === 'ROLLBACK') {
                [$this->envelopes, $this->reservations] = $this->snapshot ?? [$this->envelopes, $this->reservations];
            } elseif (str_starts_with($statement, 'INSERT IGNORE')) {
                $this->envelopes[$values[1]] ??= ['spent' => 0, 'reserved' => 0];
            } elseif (str_starts_with($statement, 'INSERT INTO')) {
                [, $id, , $envelopes, $amount, $expires] = $values;
                $this->reservations[$id] = ['envelopes' => $envelopes, 'amount' => $amount, 'debited' => null, 'released' => 0, 'expires_at' => $expires];
            } elseif (str_contains($statement, 'SET spent = spent +')) {
                [, $cost, $held, $envelope] = $values;
                $this->envelopes[$envelope]['spent'] += $cost;
                $this->envelopes[$envelope]['reserved'] -= min($this->envelopes[$envelope]['reserved'], $held);
            } elseif (str_contains($statement, 'reserved = reserved + %d') && str_contains($statement, '<=')) {
                [, $amount, $envelope, , $cap] = $values;

                if ($this->envelopes[$envelope]['spent'] + $this->envelopes[$envelope]['reserved'] + $amount > $cap) {
                    return 0;
                }

                $this->envelopes[$envelope]['reserved'] += $amount;
            } elseif (str_contains($statement, 'reserved = reserved + %d')) {
                $this->envelopes[$values[2]]['reserved'] += $values[1];
            } elseif (str_contains($statement, 'reserved - LEAST')) {
                $this->envelopes[$values[2]]['reserved'] -= min($this->envelopes[$values[2]]['reserved'], $values[1]);
            } elseif (str_contains($statement, 'SET debited')) {
                $this->reservations[$values[2]]['debited'] = $values[1];
            } elseif (str_contains($statement, 'SET released')) {
                $this->reservations[$values[1]]['released'] = 1;
            }

            return 1;
        }

        public function get_var(string $prepared): int|string|null
        {
            [$statement, $values] = json_decode($prepared, true);
            $this->last_error = '';

            if (str_starts_with($statement, 'SHOW TABLES')) {
                return $this->tablesMissing ? null : stripslashes($values[0]);
            }

            return $this->envelopes[$values[1]]['spent'] + $this->envelopes[$values[1]]['reserved'];
        }

        /**
         * @return array<string, mixed>|null
         */
        public function get_row(string $prepared, string $output): ?array
        {
            [, $values] = json_decode($prepared, true);
            $this->last_error = (string) array_shift($this->readFailures);

            return $this->last_error === '' ? $this->reservations[$values[1]] ?? null : null;
        }

        /**
         * @return list<string>
         */
        public function get_col(string $prepared): array
        {
            [, $values] = json_decode($prepared, true);
            $this->last_error = '';
            $expired = array_filter($this->reservations, static fn (array $row): bool => $row['released'] === 0 && $row['expires_at'] <= $values[1]);

            return array_slice(array_keys($expired), 0, $values[2]);
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%');
        }

        public function get_charset_collate(): string
        {
            return '';
        }
    }
}
