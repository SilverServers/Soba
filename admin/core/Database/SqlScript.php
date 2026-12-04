<?php

declare(strict_types=1);

namespace Cms\Database;

use RuntimeException;

/**
 * A `.sql` file as the statements in it, in order, so `Migrator` can run them
 * one at a time and settle each one's `IF [NOT] EXISTS` clauses (`IfExists`)
 * just before it runs, against the schema the statements before it left.
 *
 * Statements end at a `;` outside quotes and comments. Comments are left out:
 * `-- ` (two dashes and a space, as the server reads them), `#`, and `/* … *\/`.
 * A comment the server would run, `/*! … *\/` or `/*M! … *\/`, is kept as it is.
 * Quotes are '…', "…" and `…`, a doubled quote inside one, and a backslash
 * escape inside the first two.
 *
 * A quote or a block comment that never closes is refused: the file is not
 * what its author meant, and running the part before it would leave the
 * database half changed.
 */
final class SqlScript
{
    /** @return list<string> each statement trimmed, without its `;` */
    public static function statements(string $sql): array
    {
        $statements = [];
        $current    = '';
        $length     = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $c    = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($c === "'" || $c === '"' || $c === '`') {
                $end = self::quoteEnd($sql, $i);
                $current .= substr($sql, $i, $end - $i + 1);
                $i = $end;
                continue;
            }

            if ($c === '#' || ($c === '-' && $next === '-' && self::dashCommentAt($sql, $i))) {
                $newline = strpos($sql, "\n", $i);
                $i = $newline === false ? $length : $newline - 1;
                continue;
            }

            if ($c === '/' && $next === '*') {
                $close = strpos($sql, '*/', $i + 2);
                if ($close === false) {
                    throw new RuntimeException('A /* comment is never closed.');
                }
                $body = substr($sql, $i + 2, $close - $i - 2);
                // Run by the server, so kept; any other comment becomes a
                // space, so the words either side of it stay apart.
                $current .= str_starts_with($body, '!') || str_starts_with($body, 'M!')
                    ? substr($sql, $i, $close - $i + 2)
                    : ' ';
                $i = $close + 1;
                continue;
            }

            if ($c === ';') {
                self::keep($statements, $current);
                $current = '';
                continue;
            }

            $current .= $c;
        }
        self::keep($statements, $current);

        return $statements;
    }

    /** The offset of the quote that closes the one at `$start`. */
    private static function quoteEnd(string $sql, int $start): int
    {
        $quote  = $sql[$start];
        $length = strlen($sql);
        for ($j = $start + 1; $j < $length; $j++) {
            if ($sql[$j] === '\\' && $quote !== '`') {
                $j++;
                continue;
            }
            if ($sql[$j] === $quote) {
                if (($sql[$j + 1] ?? '') === $quote) {
                    $j++;
                    continue;
                }
                return $j;
            }
        }
        throw new RuntimeException('A ' . $quote . ' quote is never closed.');
    }

    /** `--` starts a comment only before a space, a control character or the end. */
    private static function dashCommentAt(string $sql, int $i): bool
    {
        $after = $sql[$i + 2] ?? '';

        return $after === '' || ord($after) <= 32;
    }

    /** @param list<string> $statements */
    private static function keep(array &$statements, string $statement): void
    {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
}
