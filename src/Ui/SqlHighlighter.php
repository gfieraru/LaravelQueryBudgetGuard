<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Ui;

/**
 * Escapes SQL for HTML and colours keywords, identifiers, strings,
 * numbers and placeholders.
 *
 * The SQL is HTML-escaped first and then highlighted in a single pass, so
 * nothing from the query can ever become markup.
 *
 * @internal
 */
final class SqlHighlighter
{
    private const KEYWORDS = 'select|from|where|and|or|not|in|is|null|as|on|join|left|right|inner|outer|cross|'
        .'order|group|by|having|limit|offset|insert|into|values|update|set|delete|distinct|exists|between|like|'
        .'union|all|case|when|then|else|end|asc|desc|count|sum|avg|min|max|with|returning|for|lock|share|true|false';

    public static function highlight(string $sql, int $maxLength = 2000): string
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim($sql));

        if (mb_strlen($sql) > $maxLength) {
            $sql = rtrim(mb_substr($sql, 0, $maxLength)).'…';
        }

        $escaped = htmlspecialchars($sql, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $pattern = '/(&quot;[^&]*?&quot;|`[^`]*`|\[[^\]]*\])'  // 1: identifiers
            .'|(&#039;.*?&#039;)'                              // 2: strings
            .'|\b('.self::KEYWORDS.')\b'                        // 3: keywords
            .'|(\?)'                                            // 4: placeholders
            .'|(?<![\w&#])(\d+(?:\.\d+)?)\b/i';                 // 5: numbers

        return (string) preg_replace_callback($pattern, static function (array $m): string {
            return match (true) {
                $m[1] !== null => '<span class="id">'.$m[1].'</span>',
                $m[2] !== null => '<span class="str">'.$m[2].'</span>',
                $m[3] !== null => '<span class="kw">'.$m[3].'</span>',
                $m[4] !== null => '<span class="ph">?</span>',
                $m[5] !== null => '<span class="num">'.$m[5].'</span>',
                default => (string) $m[0],
            };
        }, $escaped, -1, $count, PREG_UNMATCHED_AS_NULL);
    }
}
