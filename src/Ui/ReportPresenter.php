<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Ui;

use QueryBudgetGuard\Analysis\QueryGroup;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Analysis\Violation;
use QueryBudgetGuard\Analysis\ViolationType;
use QueryBudgetGuard\Budget;

/**
 * Turns a report into plain arrays for the overlay and error page, so the
 * Blade views contain no logic. Every string here is escaped by Blade except
 * `sql_html`, which SqlHighlighter has already escaped.
 *
 * @internal
 *
 * @phpstan-type Group array{count: int, sql_html: string, origin: string|null, origin_full: string|null, values: list<string>, values_more: int, values_note: string|null, extras: list<string>}
 * @phpstan-type Issue array{type: string, tag: string, title: string, note: string|null, fix_html: string, groups: list<Group>, groups_more: int}
 * @phpstan-type Stat array{label: string, value: string, limit: string, state: string, state_label: string}
 * @phpstan-type QueryRow array{n: int, sql_html: string, time: string, width: int, origin: string|null, flags: list<array{key: string, label: string}>}
 * @phpstan-type View array{context: string, status: string, headline: string, subline: string, count: int, total_time: string, meter: array{percent: int, label: string, limit: string}|null, stats: list<Stat>, issues: list<Issue>, queries: list<QueryRow>, queries_hidden: int, redacted: bool, incomplete: bool}
 */
final class ReportPresenter
{
    private const TAGS = [
        'too_many_queries' => 'TOO MANY',
        'duplicate_queries' => 'DUPLICATE',
        'n_plus_one' => 'N+1',
        'slow_queries' => 'SLOW',
        'table_scans' => 'TABLE SCAN',
    ];

    /**
     * @param  list<Violation>  $violations
     * @return View
     */
    public static function present(
        QueryReport $report,
        Budget $budget,
        array $violations,
        ?string $context,
        int $maxQueriesListed = 200,
    ): array {
        $failed = [];

        foreach ($violations as $violation) {
            $failed[$violation->type->value] = true;
        }

        $status = match (true) {
            $violations !== [] => 'fail',
            $budget->maxQueries !== null && $budget->maxQueries > 0 && $report->count() >= 0.8 * $budget->maxQueries => 'warn',
            default => 'ok',
        };

        $problems = count($violations);

        return [
            'context' => $context ?? 'Query budget',
            'status' => $status,
            'headline' => match ($status) {
                'fail' => $problems === 1 ? '1 problem found' : "{$problems} problems found",
                'warn' => 'Close to the query budget',
                default => 'Within budget',
            },
            'subline' => sprintf(
                '%d %s · %s ms in the database',
                $report->count(),
                $report->count() === 1 ? 'query' : 'queries',
                self::ms($report->totalTimeMs()),
            ),
            'count' => $report->count(),
            'total_time' => self::ms($report->totalTimeMs()),
            'meter' => $budget->maxQueries === null ? null : [
                'percent' => $budget->maxQueries === 0 ? 100 : (int) min(100, round($report->count() / $budget->maxQueries * 100)),
                'label' => sprintf('%d of %d queries', $report->count(), $budget->maxQueries),
                'limit' => $report->count() > $budget->maxQueries
                    ? sprintf('%d over budget', $report->count() - $budget->maxQueries)
                    : sprintf('%d left', $budget->maxQueries - $report->count()),
            ],
            'stats' => self::stats($report, $budget, $failed, $status),
            'issues' => array_map(
                static fn (Violation $violation): array => self::issue($violation, $report, $violations),
                self::byPriority($violations),
            ),
            'queries' => self::queries($report, $budget, $maxQueriesListed),
            'queries_hidden' => max(0, $report->count() - min(count($report->queries()), $maxQueriesListed)),
            'redacted' => $report->queries() !== [] && $report->queries()[0]->bindings === null,
            'incomplete' => $report->analysisIncomplete(),
        ];
    }

    /**
     * @param  array<string, true>  $failed
     * @return list<Stat>
     */
    private static function stats(QueryReport $report, Budget $budget, array $failed, string $status): array
    {
        $state = static fn (bool $enabled, string $type): string => match (true) {
            ! $enabled => 'off',
            isset($failed[$type]) => 'fail',
            default => 'ok',
        };

        $nPlusOne = $budget->nPlusOneThreshold === null ? null : count($report->nPlusOne($budget->nPlusOneThreshold));
        $slow = $budget->slowQueryMs === null ? null : array_sum(array_map(
            static fn (QueryGroup $group): int => $group->count(),
            $report->slowQueries($budget->slowQueryMs),
        ));

        $stats = [
            self::stat(
                'Queries',
                (string) $report->count(),
                $budget->maxQueries === null ? 'no limit' : '/ '.$budget->maxQueries,
                $budget->maxQueries === null ? 'off' : (isset($failed['too_many_queries']) ? 'fail' : ($status === 'warn' ? 'warn' : 'ok')),
            ),
            self::stat(
                'Duplicates',
                (string) $report->duplicateCount(),
                $budget->maxDuplicates === null ? 'not checked' : '/ '.$budget->maxDuplicates,
                $state($budget->maxDuplicates !== null, 'duplicate_queries'),
            ),
            self::stat(
                'N+1',
                $nPlusOne === null ? '–' : (string) $nPlusOne,
                $budget->nPlusOneThreshold === null ? 'not checked' : 'at '.$budget->nPlusOneThreshold.'+ repeats',
                $state($nPlusOne !== null, 'n_plus_one'),
            ),
            self::stat(
                'Slow',
                $slow === null ? '–' : (string) $slow,
                $budget->slowQueryMs === null ? 'not checked' : '≥ '.self::ms($budget->slowQueryMs).' ms',
                $state($slow !== null, 'slow_queries'),
            ),
            self::stat(
                'Table scans',
                $budget->tableScans ? (string) count($report->tableScans()) : '–',
                $budget->tableScans ? 'via EXPLAIN' : 'not checked',
                $state($budget->tableScans, 'table_scans'),
            ),
            self::stat('DB time', self::ms($report->totalTimeMs()), 'ms', 'neutral'),
        ];

        return $stats;
    }

    /**
     * @return Stat
     */
    private static function stat(string $label, string $value, string $limit, string $state): array
    {
        return [
            'label' => $label,
            'value' => $value,
            'limit' => $limit,
            'state' => $state,
            'state_label' => match ($state) {
                'fail' => '✕ Over budget',
                'warn' => '! Getting close',
                'ok' => '✓ OK',
                'off' => 'Off',
                default => '',
            },
        ];
    }

    /**
     * Most actionable first: N+1 and duplicates usually explain the rest,
     * and "too many queries" is often just their consequence.
     *
     * @param  list<Violation>  $violations
     * @return list<Violation>
     */
    private static function byPriority(array $violations): array
    {
        $order = array_flip(['n_plus_one', 'duplicate_queries', 'table_scans', 'slow_queries', 'too_many_queries']);

        usort($violations, static fn (Violation $a, Violation $b): int => $order[$a->type->value] <=> $order[$b->type->value]);

        return $violations;
    }

    /**
     * @param  list<Violation>  $all
     * @return Issue
     */
    private static function issue(Violation $violation, QueryReport $report, array $all): array
    {
        $groups = $violation->groups;
        $note = null;

        // "Too many queries" has no offending group of its own. If N+1 caused
        // it, say how much fixing that saves; otherwise show the queries that
        // ran most often, which is where savings usually are.
        if ($violation->type === ViolationType::TooManyQueries) {
            $nPlusOne = array_values(array_filter($all, static fn (Violation $v): bool => $v->type === ViolationType::NPlusOne));

            if ($nPlusOne !== []) {
                $saved = array_sum(array_map(static fn (QueryGroup $g): int => $g->count() - 1, $nPlusOne[0]->groups));
                $groups = [];
                $note = sprintf(
                    'Fixing the N+1 %s above would save about %d %s, bringing this request to roughly %d.',
                    count($nPlusOne[0]->groups) === 1 ? 'problem' : 'problems',
                    $saved,
                    $saved === 1 ? 'query' : 'queries',
                    max(0, $report->count() - $saved),
                );
            } else {
                $groups = array_slice(array_values(array_filter($report->byShape(), static fn (QueryGroup $g): bool => $g->count() > 1)), 0, 3);
                $note = $groups === [] ? null : 'The queries that ran most often:';
            }
        }

        $shown = array_slice($groups, 0, 5);

        return [
            'type' => $violation->type->value,
            'tag' => self::TAGS[$violation->type->value],
            'title' => $violation->headline(),
            'note' => $note,
            'fix_html' => self::codeSpans($violation->type->fix()),
            'groups' => array_map(static fn (QueryGroup $group): array => self::group($violation, $group), $shown),
            'groups_more' => max(0, count($groups) - count($shown)),
        ];
    }

    /**
     * Escape text and turn `backticks` into <code>.
     */
    private static function codeSpans(string $text): string
    {
        return (string) preg_replace(
            '/`([^`]+)`/',
            '<code>$1</code>',
            htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }

    /**
     * Shorten long paths from the left so the file name and line number,
     * the useful part, always stay visible.
     */
    private static function origin(?string $origin): ?string
    {
        if ($origin === null || mb_strlen($origin) <= 64) {
            return $origin;
        }

        return '…'.mb_substr($origin, -63);
    }

    /**
     * @return Group
     */
    private static function group(Violation $violation, QueryGroup $group): array
    {
        $samples = $group->valueSamples(5);
        $extras = [];

        if ($violation->type === ViolationType::SlowQueries) {
            $extras[] = 'slowest '.self::ms($group->maxTimeMs()).' ms';
        }

        if ($group->scannedTables() !== []) {
            $extras[] = 'scans '.implode(', ', $group->scannedTables());
        }

        if ($group->count() > 1) {
            $extras[] = self::ms($group->totalTimeMs()).' ms total';
        }

        $distinct = $group->distinctBindings();

        return [
            'count' => $group->count(),
            'sql_html' => SqlHighlighter::highlight($group->sql()),
            'origin' => self::origin($group->origin()),
            'origin_full' => $group->origin(),
            'values' => $samples,
            'values_more' => $samples === [] ? 0 : max(0, $distinct - count($samples)),
            'values_note' => match (true) {
                $samples !== [] || $group->count() < 2 || $distinct < 2 => null,
                $group->valuesRedacted() => $group->distinctLabel().' different values · hidden by redact_bindings',
                default => $group->distinctLabel().' different values, written into the SQL itself',
            },
            'extras' => $extras,
        ];
    }

    /**
     * @return list<QueryRow>
     */
    private static function queries(QueryReport $report, Budget $budget, int $limit): array
    {
        $duplicates = self::keys($report->duplicates());
        $nPlusOne = $budget->nPlusOneThreshold === null ? [] : self::keys($report->nPlusOne($budget->nPlusOneThreshold));
        $slowest = max(0.001, $report->slowestMs());

        $rows = [];

        foreach (array_slice($report->queries(), 0, $limit) as $index => $query) {
            $flags = [];

            if (isset($nPlusOne[$query->shapeKey()])) {
                $flags[] = ['key' => 'n1', 'label' => 'N+1'];
            }

            if (isset($duplicates[$query->duplicateKey()])) {
                $flags[] = ['key' => 'dup', 'label' => 'DUP'];
            }

            if ($budget->slowQueryMs !== null && $query->timeMs >= $budget->slowQueryMs) {
                $flags[] = ['key' => 'slow', 'label' => 'SLOW'];
            }

            if ($query->scannedTables !== []) {
                $flags[] = ['key' => 'scan', 'label' => 'SCAN'];
            }

            $rows[] = [
                'n' => $index + 1,
                'sql_html' => SqlHighlighter::highlight($query->sql, 400),
                'time' => self::ms($query->timeMs).' ms',
                'width' => (int) max(2, round($query->timeMs / $slowest * 100)),
                'origin' => self::origin($query->origin),
                'flags' => $flags,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<QueryGroup>  $groups
     * @return array<string, true>
     */
    private static function keys(array $groups): array
    {
        return array_fill_keys(array_map(static fn (QueryGroup $group): string => $group->key, $groups), true);
    }

    private static function ms(float $ms): string
    {
        return $ms >= 100 ? number_format($ms, 0, '.', ',') : number_format($ms, $ms >= 10 ? 1 : 2, '.', ',');
    }
}
