<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Recording;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Support\ValueFormatter;

/**
 * Receives every QueryExecuted event (via DB::listen) and hands it to the
 * recordings that are currently active. When nothing is recording it returns
 * straight away, so the listener costs next to nothing.
 *
 * Recordings are always started and stopped in pairs (with try/finally), so
 * the recorder is safe to keep as a singleton under Octane and queue workers.
 */
final class QueryRecorder
{
    /** @var array<int, Recording> */
    private array $active = [];

    /**
     * EXPLAIN results per distinct SQL while recordings are active, so an
     * N+1 loop is explained once, not once per row.
     *
     * @var array<string, list<string>>
     */
    private array $scanCache = [];

    public function __construct(
        private readonly Repository $config,
        private readonly OriginResolver $origins,
        private readonly ?TableScanDetector $scans = null,
    ) {}

    /**
     * @param  bool  $explain  Run table-scan detection (EXPLAIN) for this recording.
     * @param  float|null  $slowMs  Track queries at least this slow; null uses the config default.
     */
    public function start(bool $explain = false, ?float $slowMs = null): Recording
    {
        $limit = $this->option('max_recorded_queries', 1000);
        $slowMs ??= $this->defaultSlowMs();

        $recording = new Recording(is_numeric($limit) ? max(1, (int) $limit) : 1000, $explain, $slowMs);

        $this->active[spl_object_id($recording)] = $recording;

        return $recording;
    }

    /**
     * Drop every active recording. Called when Octane starts a new request,
     * so a recording left behind by a request that died half-way (a timeout
     * or fatal error that skipped `finally`) can't leak into the next one.
     */
    public function reset(): void
    {
        $this->active = [];
        $this->scanCache = [];
    }

    public function stop(Recording $recording): QueryReport
    {
        unset($this->active[spl_object_id($recording)]);

        if ($this->active === []) {
            $this->scanCache = [];
        }

        return $recording->report();
    }

    public function isRecording(): bool
    {
        return $this->active !== [];
    }

    public function record(QueryExecuted $event): void
    {
        if ($this->active === [] || ! $this->shouldRecord($event)) {
            return;
        }

        $redact = (bool) $this->option('redact_bindings', true);
        $normalized = QueryNormalizer::normalize($event->sql);

        $query = new RecordedQuery(
            // Redacted: keep only the shape, so values written straight into
            // the SQL (whereRaw, whereIntegerInRaw, interpolation) are dropped too.
            sql: $redact ? $normalized : $event->sql,
            normalizedSql: $normalized,
            sqlHash: hash('xxh128', $event->sql),
            bindingsHash: $bindingsHash = QueryNormalizer::hashBindings($event->bindings),
            valuesHash: QueryNormalizer::valuesHash($event->sql, $bindingsHash),
            bindings: $redact ? null : ValueFormatter::bindings($event->bindings),
            timeMs: (float) $event->time,
            connection: (string) $event->connectionName,
            origin: $this->option('track_origin', true) ? $this->origins->resolve() : null,
            scannedTables: $this->wantsExplain() ? $this->scannedTables($event) : [],
        );

        foreach ($this->active as $recording) {
            $recording->add($query);
        }
    }

    private function defaultSlowMs(): ?float
    {
        $slow = $this->option('defaults.slow_query_ms', null);

        return is_numeric($slow) && $slow > 0 ? (float) $slow : null;
    }

    private function wantsExplain(): bool
    {
        if ($this->scans === null) {
            return false;
        }

        foreach ($this->active as $recording) {
            if ($recording->explain) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function scannedTables(QueryExecuted $event): array
    {
        if ($this->scans === null || ! TableScanDetector::isExplainable($event->sql)) {
            return [];
        }

        return $this->scanCache[$event->connectionName."\0".$event->sql]
            ??= $this->scans->detect($event->connection, $event->sql, $event->bindings);
    }

    private function shouldRecord(QueryExecuted $event): bool
    {
        /** @var array<int, string> $connections */
        $connections = (array) $this->option('connections', []);

        if ($connections !== [] && ! in_array($event->connectionName, $connections, true)) {
            return false;
        }

        /** @var array<int, string> $ignore */
        $ignore = (array) $this->option('ignore', []);

        if ($ignore === []) {
            return true;
        }

        return ! Str::is(array_map(strtolower(...), $ignore), strtolower($event->sql));
    }

    private function option(string $key, mixed $default): mixed
    {
        return $this->config->get('query-budget.'.$key, $default);
    }
}
