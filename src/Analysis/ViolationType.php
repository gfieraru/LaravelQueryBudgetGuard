<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Analysis;

enum ViolationType: string
{
    case TooManyQueries = 'too_many_queries';
    case DuplicateQueries = 'duplicate_queries';
    case NPlusOne = 'n_plus_one';
    case SlowQueries = 'slow_queries';
    case TableScans = 'table_scans';

    /**
     * Short label for badges and headings.
     */
    public function label(): string
    {
        return match ($this) {
            self::TooManyQueries => 'Too many queries',
            self::DuplicateQueries => 'Duplicate queries',
            self::NPlusOne => 'N+1 queries',
            self::SlowQueries => 'Slow queries',
            self::TableScans => 'Full table scans',
        };
    }

    /**
     * The usual way to fix it, in one sentence.
     */
    public function fix(): string
    {
        return match ($this) {
            self::TooManyQueries => 'Eager load relationships, batch lookups with `whereIn()`, or cache data that rarely changes.',
            self::DuplicateQueries => 'Keep the result in a variable, use `once()`, or cache it for the request instead of asking twice.',
            self::NPlusOne => 'Eager load the relationship before the loop with `->with(\'relation\')` or `->load(\'relation\')`.',
            self::SlowQueries => 'Check the query plan with `EXPLAIN`, add an index for the WHERE / ORDER BY columns, or select fewer rows.',
            self::TableScans => 'Add an index on the column used in the WHERE clause, e.g. `$table->index(\'email\')` in a migration.',
        };
    }
}
