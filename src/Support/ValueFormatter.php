<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Support;

use BackedEnum;
use DateTimeInterface;
use Stringable;
use UnitEnum;

/**
 * Turns query binding values into short, readable strings for messages,
 * logs and the UI: 'ada@example.com', 42, null, 2026-01-01 10:00:00.
 *
 * Values are formatted when they are recorded, so no models, streams or
 * other large objects are kept in memory.
 *
 * @internal
 */
final class ValueFormatter
{
    public const MAX_LENGTH = 60;

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return list<string>
     */
    public static function bindings(array $bindings): array
    {
        return array_values(array_map(self::value(...), $bindings));
    }

    public static function value(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => self::quote($value),
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof BackedEnum => is_string($value->value) ? self::quote($value->value) : (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => self::quote((string) $value),
            is_array($value) => self::list($value),
            default => '<'.get_debug_type($value).'>',
        };
    }

    /**
     * @param  list<string>  $formatted
     */
    public static function tuple(array $formatted): string
    {
        return '('.implode(', ', $formatted).')';
    }

    /**
     * [1, 2, 3, … +7], at most five items and one level deep.
     *
     * @param  array<mixed>  $values
     */
    private static function list(array $values): string
    {
        $items = array_map(
            static fn (mixed $item): string => is_array($item) ? '[…]' : self::value($item),
            array_slice(array_values($values), 0, 5),
        );

        $more = count($values) - count($items);

        return '['.implode(', ', $items).($more > 0 ? ", … +{$more}" : '').']';
    }

    private static function quote(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            return '<binary '.strlen($value).' bytes>';
        }

        $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);

        if (mb_strlen($value) > self::MAX_LENGTH) {
            $value = mb_substr($value, 0, self::MAX_LENGTH).'…';
        }

        return "'".str_replace("'", "\\'", $value)."'";
    }
}
