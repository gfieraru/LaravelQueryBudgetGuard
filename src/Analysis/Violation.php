<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Analysis;

/**
 * One way a budget was broken, with the queries that caused it.
 */
final class Violation
{
    /**
     * @param  list<QueryGroup>  $groups
     */
    public function __construct(
        public readonly ViolationType $type,
        public readonly int|float $actual,
        public readonly int|float $limit,
        public readonly array $groups = [],
    ) {}

    public function headline(): string
    {
        return match ($this->type) {
            ViolationType::TooManyQueries => sprintf(
                'Too many queries: %d executed, budget is %d.',
                $this->actual,
                $this->limit,
            ),
            ViolationType::DuplicateQueries => sprintf(
                'Duplicate queries: %d repeated %s, budget is %d.',
                $this->actual,
                $this->actual === 1 ? 'execution' : 'executions',
                $this->limit,
            ),
            ViolationType::NPlusOne => sprintf(
                'Possible N+1: %d %s ran the same query once per item (threshold is %d).',
                $this->actual,
                $this->actual === 1 ? 'place' : 'places',
                $this->limit,
            ),
            ViolationType::SlowQueries => sprintf(
                'Slow queries: %d %s took %s ms or longer.',
                $this->actual,
                $this->actual === 1 ? 'query' : 'queries',
                self::number($this->limit),
            ),
            ViolationType::TableScans => sprintf(
                'Full table scans: %d %s read a whole table instead of using an index.',
                $this->actual,
                $this->actual === 1 ? 'query' : 'queries',
            ),
        };
    }

    /**
     * Human-readable lines describing the offending queries.
     *
     * @return list<string>
     */
    public function details(int $maxSqlLength = 500, int $maxGroups = 5): array
    {
        $lines = [];

        foreach (array_slice($this->groups, 0, $maxGroups) as $group) {
            $line = sprintf('%d× %s', $group->count(), self::shorten($group->sql(), $maxSqlLength));

            if ($group->origin() !== null) {
                $line .= '  ('.$group->origin().')';
            }

            $lines[] = $line;

            foreach ($this->notes($group) as $note) {
                $lines[] = '   '.$note;
            }
        }

        $hidden = count($this->groups) - $maxGroups;

        if ($hidden > 0) {
            $lines[] = sprintf('... and %d more.', $hidden);
        }

        return $lines;
    }

    /**
     * Extra facts about a group: values used, time taken, tables scanned.
     *
     * @return list<string>
     */
    public function notes(QueryGroup $group): array
    {
        $notes = [];

        if ($this->type === ViolationType::SlowQueries) {
            $notes[] = sprintf('slowest run: %s ms', self::number($group->maxTimeMs()));
        }

        if ($this->type === ViolationType::TableScans && $group->scannedTables() !== []) {
            $notes[] = 'scanned: '.implode(', ', $group->scannedTables());
        }

        $values = self::describeValues($group);

        if ($values !== null) {
            $notes[] = $values;
        }

        return $notes;
    }

    /**
     * "values: (1), (2), (3) +17 more", or a count when values are hidden.
     */
    public static function describeValues(QueryGroup $group): ?string
    {
        $distinct = $group->distinctBindings();
        $samples = $group->valueSamples();

        if ($samples !== []) {
            $more = $distinct - count($samples);
            $plus = $distinct >= QueryGroup::MAX_DISTINCT ? '+' : '';

            return 'values: '.implode(', ', $samples).($more > 0 ? " +{$more}{$plus} more" : '');
        }

        if ($group->count() > 1 && $distinct > 1) {
            return $group->valuesRedacted()
                ? sprintf('%s different values (hidden; set QUERY_BUDGET_REDACT_BINDINGS=false to show them)', $group->distinctLabel())
                : sprintf('%s different values, written into the SQL itself', $group->distinctLabel());
        }

        return null;
    }

    /**
     * @return array{type: string, label: string, actual: int|float, limit: int|float, fix: string, queries: list<array{sql: string, count: int, origin: string|null, connection: string, distinct_values: int, values: list<string>, max_time_ms: float, scanned_tables: list<string>}>}
     */
    public function toArray(int $maxSqlLength = 500): array
    {
        return [
            'type' => $this->type->value,
            'label' => $this->type->label(),
            'actual' => $this->actual,
            'limit' => $this->limit,
            'fix' => $this->type->fix(),
            'queries' => array_map(static fn (QueryGroup $group): array => [
                'sql' => self::shorten($group->sql(), $maxSqlLength),
                'count' => $group->count(),
                'origin' => $group->origin(),
                'connection' => $group->connection(),
                'distinct_values' => $group->distinctBindings(),
                'values' => $group->valueSamples(),
                'max_time_ms' => round($group->maxTimeMs(), 2),
                'scanned_tables' => $group->scannedTables(),
            ], $this->groups),
        ];
    }

    public static function shorten(string $sql, int $max): string
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim($sql));

        return mb_strlen($sql) > $max ? rtrim(mb_substr($sql, 0, max(1, $max))).'…' : $sql;
    }

    private static function number(int|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
