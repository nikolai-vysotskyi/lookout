<?php

namespace Lookout\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Lookout\Services\Sources;

/**
 * Copies the spans kept in lookout_spans_legacy (renamed when lookout_spans became a hypertable) into the hypertable, one
 * day at a time from the newest, compressing each finished day, then drops the legacy table. Days past the retention are
 * skipped. A rerun after an interruption skips the days already copied.
 */
final class BackfillSpansCommand extends Command
{
    protected $signature = 'lookout:backfill-spans';

    protected $description = 'Move spans from the pre-compression table into the compressed lookout_spans hypertable';

    private const COLUMNS = 'source_id, trace_id, span_id, started_at, duration_us, kind, name, query_fingerprint, query_text, error, status_code';

    public function handle(Sources $sources): int
    {
        $connection = $sources->connection();
        if (! Sources::hypertable($connection) || ! $connection->getSchemaBuilder()->hasTable('lookout_spans_legacy')) {
            $this->info('Nothing to backfill.');

            return self::SUCCESS;
        }

        $range = $connection->selectOne('select min(started_at) as first, max(started_at) as last from lookout_spans_legacy');
        $cutoff = now('UTC')->subDays(max(1, (int) config('lookout.sources.retention_days', 14)))->startOfDay();
        $lastDay = $range->last === null ? null : Carbon::parse($range->last, 'UTC')->startOfDay();

        for ($day = $lastDay; $day !== null && $day->gte(Carbon::parse($range->first, 'UTC')->startOfDay()) && $day->gte($cutoff); $day = $day->copy()->subDay()) {
            $from = $day->format('Y-m-d H:i:s');
            $to = $day->copy()->addDay()->format('Y-m-d H:i:s');
            // A day's insert is one statement, so a day is copied whole or not at all. Only spans up to the switch are
            // compared: live spans after it would otherwise outnumber a partly filled switch day.
            $legacy = $connection->table('lookout_spans_legacy')->where('started_at', '>=', $from)->where('started_at', '<', $to)->count();
            $copied = $connection->table('lookout_spans')->where('started_at', '>=', $from)->where('started_at', '<', $to)
                ->where('started_at', '<=', $range->last)->count();
            if ($legacy === 0 || $copied >= $legacy) {
                continue;
            }

            $copied = $connection->affectingStatement(
                'insert into lookout_spans ('.self::COLUMNS.') select '.self::COLUMNS.' from lookout_spans_legacy '
                .'where started_at >= ? and started_at < ? on conflict (source_id, trace_id, span_id, started_at) do nothing',
                [$from, $to]
            );
            $connection->select("select compress_chunk(c, if_not_compressed => true) from show_chunks('lookout_spans', older_than => (now() at time zone 'UTC') - interval '1 day') c");
            $this->line(sprintf('%s: %d spans', $day->toDateString(), $copied));
        }

        $connection->statement('drop table lookout_spans_legacy');
        $this->info('Backfill finished, legacy table dropped.');

        return self::SUCCESS;
    }
}
