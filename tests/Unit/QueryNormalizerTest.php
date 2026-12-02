<?php

declare(strict_types=1);

use QueryBudgetGuard\Recording\QueryNormalizer;

it('replaces literals and collapses IN lists so similar queries share a shape', function (string $a, string $b): void {
    expect(QueryNormalizer::normalize($a))->toBe(QueryNormalizer::normalize($b));
})->with([
    'eager-load integer IN lists' => [
        'select * from "comments" where "post_id" in (1, 2, 3)',
        'select * from "comments" where "post_id" in (4, 5)',
    ],
    'placeholder IN lists' => [
        'select * from users where id in (?, ?, ?)',
        'select * from users where id in (?)',
    ],
    'string literals, including escaped quotes' => [
        "select * from users where name = 'O''Brien'",
        "select * from users where name = 'Smith'",
    ],
    'whitespace differences' => [
        "select *\n  from users\twhere id = ?",
        'select * from users where id = ?',
    ],
]);

it('keeps digits that belong to identifiers', function (): void {
    expect(QueryNormalizer::normalize('select * from "table2" where "col_1" = 5'))
        ->toBe('select * from "table2" where "col_1" = ?');
});

it('does not run regexes over huge SQL', function (): void {
    $sql = 'insert into logs values '.str_repeat("('x'), ", 5_000);

    expect(QueryNormalizer::normalize($sql))->toStartWith('[long query, ')->not->toContain("'x'");
});

it('hashes equal bindings equally and different bindings differently', function (): void {
    $date = new DateTimeImmutable('2026-01-01 10:00:00');

    expect(QueryNormalizer::hashBindings([1, 'a', $date]))
        ->toBe(QueryNormalizer::hashBindings([1, 'a', new DateTimeImmutable('2026-01-01 10:00:00')]))
        ->not->toBe(QueryNormalizer::hashBindings([2, 'a', $date]));
});

it('hashes enums, stringables and unknown objects without failing', function (): void {
    expect(QueryNormalizer::hashBindings([
        QueryBudgetGuard\Analysis\ViolationType::NPlusOne,
        str('hello'),
        new stdClass,
        null,
        true,
    ]))->toBeString()->toHaveLength(32);
});
