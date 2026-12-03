<?php

namespace Lookout\Console;

use Illuminate\Console\Command;
use Lookout\Services\Sources;

final class PruneSourcesCommand extends Command
{
    protected $signature = 'lookout:prune-sources';

    protected $description = 'Remove old OpenTelemetry spans from the Lookout monitoring database';

    public function handle(Sources $sources): int
    {
        if (! Sources::enabled()) {
            return self::SUCCESS;
        }

        $cutoff = now('UTC')->subDays(max(1, (int) config('lookout.sources.retention_days', 14)));
        if (Sources::hypertable($sources->connection())) {
            // Whole day chunks: no row deletes on compressed data, and the disk space comes back at once.
            $sources->connection()->select("select drop_chunks('lookout_spans', older_than => ?::timestamp)", [$cutoff->format('Y-m-d H:i:s')]);

            return self::SUCCESS;
        }

        $table = $sources->connection()->table('lookout_spans');
        $table->where('started_at', '<', $cutoff)->select('id')->chunkById(5000, function ($rows) use ($table): void {
            $table->getConnection()->table('lookout_spans')->whereIn('id', $rows->pluck('id'))->delete();
        });

        return self::SUCCESS;
    }
}
