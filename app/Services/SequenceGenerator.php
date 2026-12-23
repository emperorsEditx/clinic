<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Generates gap-tolerant, collision-free document numbers from a counter row.
 * Should be called inside the caller's transaction so the number is rolled back with it.
 *
 * The counter is incremented with a single atomic UPDATE before it is read. That UPDATE takes the
 * row lock on MySQL and the database write lock on SQLite (where SELECT ... FOR UPDATE is a no-op),
 * so two writers can never read the same value on either driver. increment() quotes the column name,
 * which matters because LAST_VALUE is a reserved word in MySQL 8.
 */
class SequenceGenerator
{
    /** Retries when SQLite reports "database is locked" (only effective when not already nested). */
    private const ATTEMPTS = 3;

    public function next(string $name, string $period = 'all'): int
    {
        return DB::transaction(function () use ($name, $period) {
            $query = fn () => DB::table('document_sequences')->where('name', $name)->where('period', $period);

            $updated = $query()->increment('last_value', 1, ['updated_at' => now()]);

            if ($updated === 0) {
                DB::table('document_sequences')->insertOrIgnore([
                    'name' => $name, 'period' => $period, 'last_value' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $query()->increment('last_value', 1, ['updated_at' => now()]);
            }

            return (int) $query()->value('last_value');
        }, self::ATTEMPTS);
    }

    /** e.g. RX-2026-000123 */
    public function code(string $name, string $prefix, int $pad = 6): string
    {
        $year = now()->format('Y');

        return sprintf('%s-%s-%s', $prefix, $year, str_pad((string) $this->next($name, $year), $pad, '0', STR_PAD_LEFT));
    }

    /** Next queue number for a doctor on a day: 1, 2, 3... Numbers of cancelled or moved appointments are not reused. */
    public function dailyToken(int $doctorId, string $date): int
    {
        return $this->next('token-'.$doctorId, $date);
    }

    /**
     * Patient IDs follow the configurable format, e.g. "{PREFIX}-{YEAR}-{SEQ}" => PAT-2026-00001.
     * The counter resets yearly only when the format contains {YEAR}.
     */
    public function patientCode(): string
    {
        $format = (string) settings('patient_id_format', '{PREFIX}-{YEAR}-{SEQ}');
        $prefix = (string) settings('patient_id_prefix', 'PAT');
        $pad = max(1, min(10, (int) settings('patient_id_padding', 5)));
        $year = now()->format('Y');
        $period = str_contains($format, '{YEAR}') ? $year : 'all';

        if (! str_contains($format, '{SEQ}')) {
            $format .= '-{SEQ}';
        }

        $seq = $this->next('patient', $period);

        return strtr($format, [
            '{PREFIX}' => $prefix,
            '{YEAR}' => $year,
            '{YY}' => now()->format('y'),
            '{MONTH}' => now()->format('m'),
            '{SEQ}' => str_pad((string) $seq, $pad, '0', STR_PAD_LEFT),
        ]);
    }
}
