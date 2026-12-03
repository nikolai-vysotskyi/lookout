<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lookout\Services\Sources;

/**
 * Spans repeat a few query shapes millions of times, so TimescaleDB's columnar compression stores them roughly 8x smaller
 * and drops whole day chunks on expiry. With the timescaledb extension, the table becomes a hypertable: the old table is
 * renamed to lookout_spans_legacy in an instant (ingest keeps going into the new one) and `lookout:backfill-spans` copies
 * its rows over later, so the deploy does not wait for a copy of the whole table. A hypertable's unique key must contain
 * its time column, so the span key gains started_at everywhere; a retried export repeats the span's start time.
 */
return new class extends Migration
{
    public function getConnection(): string
    {
        return Sources::connectionName();
    }

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        if ($connection->getDriverName() === 'pgsql' && $connection->table('pg_extension')->where('extname', 'timescaledb')->exists()) {
            $this->hypertable($connection);

            return;
        }

        Schema::connection($this->getConnection())->table('lookout_spans', function (Blueprint $table): void {
            $table->dropUnique(['source_id', 'trace_id', 'span_id']);
            $table->unique(['source_id', 'trace_id', 'span_id', 'started_at']);
        });
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection());
        if (! $connection->getSchemaBuilder()->hasTable('lookout_spans')) {
            return;
        }
        if (Sources::hypertable($connection)) {
            throw new RuntimeException('lookout_spans is a hypertable now; restore it from a backup to go back.');
        }

        Schema::connection($this->getConnection())->table('lookout_spans', function (Blueprint $table): void {
            $table->dropUnique(['source_id', 'trace_id', 'span_id', 'started_at']);
            $table->unique(['source_id', 'trace_id', 'span_id']);
        });
    }

    private function hypertable(Connection $connection): void
    {
        $connection->transaction(function () use ($connection): void {
            $connection->statement('alter table lookout_spans rename to lookout_spans_legacy');
            $connection->statement('alter sequence lookout_spans_id_seq rename to lookout_spans_legacy_id_seq');
            $connection->statement('alter table lookout_spans_legacy rename constraint lookout_spans_pkey to lookout_spans_legacy_pkey');
            // The backfill reads the legacy table by day; its other indexes only take disk space.
            $connection->statement('alter table lookout_spans_legacy drop constraint if exists lookout_spans_source_id_trace_id_span_id_unique');
            $connection->statement('drop index if exists lookout_spans_source_id_trace_id_span_id_unique');
            $connection->statement('drop index if exists lookout_spans_activity');
            $connection->statement('drop index if exists lookout_spans_query');
            $connection->statement('alter index lookout_spans_started_at_index rename to lookout_spans_legacy_started_at_index');

            $connection->statement(<<<'SQL'
                create table lookout_spans (
                    id bigserial not null,
                    source_id bigint not null references lookout_sources (id),
                    trace_id varchar(32) not null,
                    span_id varchar(16) not null,
                    started_at timestamp(6) not null,
                    duration_us bigint not null,
                    kind varchar(16) not null,
                    name varchar(128) not null,
                    query_fingerprint varchar(64),
                    query_text varchar(1000),
                    error boolean not null,
                    status_code smallint,
                    constraint lookout_spans_source_id_trace_id_span_id_started_at_unique unique (source_id, trace_id, span_id, started_at)
                )
                SQL);
            $connection->statement("select setval('lookout_spans_id_seq', coalesce((select max(id) from lookout_spans_legacy), 0) + 1, false)");
            $connection->statement("select create_hypertable('lookout_spans', by_range('started_at', interval '1 day'))");
            $connection->statement('create index lookout_spans_activity on lookout_spans (source_id, kind, started_at)');
            // One query's page on the uncompressed recent days; compressed days are ordered by fingerprint instead.
            $connection->statement('create index lookout_spans_query on lookout_spans (source_id, query_fingerprint, started_at)');
            $connection->statement("alter table lookout_spans set (timescaledb.compress, timescaledb.compress_segmentby = 'source_id, kind', timescaledb.compress_orderby = 'query_fingerprint, name, started_at')");
            $connection->statement("select add_compression_policy('lookout_spans', interval '1 day')");
        });
    }
};
