<?php

declare(strict_types=1);

namespace Cms\Database;

use PDO;

/**
 * An `ALTER TABLE`'s `IF NOT EXISTS` and `IF EXISTS` clauses, settled against
 * the schema before the statement is sent, so the server never sees one.
 *
 * MariaDB takes `ADD COLUMN IF NOT EXISTS` and its kin; MySQL has no such
 * clause and refuses the whole statement. A migration says IF NOT EXISTS where
 * a site may have made the same change itself, with the same names, and must
 * then change nothing that is already there. So `Migrator` asks this class
 * first, on every server alike: a clause whose column, key or foreign key is
 * already there (or, for a DROP, already gone) is left out, the others are
 * sent without the words, and a statement with nothing left is not sent.
 *
 * The clauses it settles:
 *
 *   ADD [COLUMN] IF NOT EXISTS name …
 *   ADD {KEY | INDEX | UNIQUE [KEY | INDEX] | FULLTEXT [KEY | INDEX]} IF NOT EXISTS name …
 *   ADD CONSTRAINT name FOREIGN KEY IF NOT EXISTS …
 *   DROP [COLUMN] IF EXISTS name
 *   DROP {INDEX | KEY} IF EXISTS name
 *   DROP FOREIGN KEY IF EXISTS name
 *
 * Any other IF clause leaves the statement exactly as written: MariaDB runs it
 * as it always has, and MySQL refuses it as before. The CMS's own migrations
 * use only the forms above.
 *
 * Names compare as the server compares them, without regard to case.
 */
final class IfExists
{
    /** A bare or `back-quoted` name. */
    private const NAME = '(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)';

    /**
     * The statement to send, or null when there is nothing left to do.
     */
    public static function settle(PDO $pdo, string $statement): ?string
    {
        $parsed = self::parse($statement);
        if ($parsed === null) {
            return $statement;
        }

        $kept = [];
        foreach ($parsed['clauses'] as $clause) {
            if ($clause['kind'] === null) {
                $kept[] = $clause['text'];
                continue;
            }
            $there = self::exists($pdo, $clause['kind'], $parsed['table'], $clause['name']);
            if ($there !== $clause['adds']) {
                $kept[] = $clause['sql'];
            }
        }
        if ($kept === []) {
            return null;
        }

        return 'ALTER TABLE ' . $parsed['head'] . "\n    " . implode(",\n    ", $kept);
    }

    /**
     * An ALTER TABLE that has an IF clause this class settles, taken apart; or
     * null for any other statement, one with no IF clause, or one with an IF
     * clause it does not settle (sent as written).
     *
     * @return array{head: string, table: string, clauses: list<array{text: string, kind: ?string, name: string, adds: bool, sql: string}>}|null
     */
    public static function parse(string $statement): ?array
    {
        if (preg_match('/^\s*ALTER\s+TABLE\s+' . self::NAME . '\s+(.*)$/is', $statement, $m) !== 1) {
            return null;
        }
        $clauses = [];
        $settles = false;
        foreach (self::split($m[2]) as $text) {
            $clause = self::clause($text);
            if ($clause === null) {
                if (preg_match('/\bIF\s+(?:NOT\s+)?EXISTS\b/i', self::blankQuotes($text)) === 1) {
                    return null;
                }
                $clause = ['text' => $text, 'kind' => null, 'name' => '', 'adds' => false, 'sql' => $text];
            } else {
                $settles = true;
            }
            $clauses[] = $clause;
        }

        return $settles ? ['head' => $m[1], 'table' => self::unquote($m[1]), 'clauses' => $clauses] : null;
    }

    /**
     * One clause this class settles, or null.
     *
     * @return array{text: string, kind: string, name: string, adds: bool, sql: string}|null
     */
    private static function clause(string $text): ?array
    {
        $n     = self::NAME;
        $forms = [
            // An index before a column: `ADD KEY IF …` must not read as a column called KEY.
            ['index',  true,  '/^ADD\s+((?:UNIQUE|FULLTEXT)(?:\s+(?:KEY|INDEX))?|KEY|INDEX)\s+IF\s+NOT\s+EXISTS\s+' . $n . '(.*)$/is',
                static fn (array $m): string => 'ADD ' . self::words($m[1]) . ' ' . $m[2] . $m[3]],
            ['foreign', true, '/^ADD\s+CONSTRAINT\s+' . $n . '\s+FOREIGN\s+KEY\s+IF\s+NOT\s+EXISTS(.*)$/is',
                static fn (array $m): string => 'ADD CONSTRAINT ' . $m[1] . ' FOREIGN KEY' . $m[2]],
            ['column', true,  '/^ADD\s+(?:COLUMN\s+)?IF\s+NOT\s+EXISTS\s+' . $n . '(\s.*)$/is',
                static fn (array $m): string => 'ADD COLUMN ' . $m[1] . $m[2]],
            ['index',  false, '/^DROP\s+(?:INDEX|KEY)\s+IF\s+EXISTS\s+' . $n . '$/is',
                static fn (array $m): string => 'DROP INDEX ' . $m[1]],
            ['foreign', false, '/^DROP\s+FOREIGN\s+KEY\s+IF\s+EXISTS\s+' . $n . '$/is',
                static fn (array $m): string => 'DROP FOREIGN KEY ' . $m[1]],
            ['column', false, '/^DROP\s+(?:COLUMN\s+)?IF\s+EXISTS\s+' . $n . '$/is',
                static fn (array $m): string => 'DROP COLUMN ' . $m[1]],
        ];
        foreach ($forms as [$kind, $adds, $pattern, $sql]) {
            if (preg_match($pattern, $text, $m) === 1) {
                $name = $kind === 'index' && $adds ? $m[2] : $m[1];
                return ['text' => $text, 'kind' => $kind, 'name' => self::unquote($name), 'adds' => $adds, 'sql' => $sql($m)];
            }
        }

        return null;
    }

    /** Is the column, index or foreign key there now? */
    private static function exists(PDO $pdo, string $kind, string $table, string $name): bool
    {
        $sql = match ($kind) {
            'column'  => 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            'index'   => 'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            'foreign' => "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                          WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
        };
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$table]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $there) {
            if (strcasecmp((string) $there, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The clauses of an ALTER TABLE, split at the commas outside brackets and
     * quotes. `SqlScript` has already taken the comments out.
     *
     * @return list<string>
     */
    private static function split(string $body): array
    {
        $parts  = [];
        $depth  = 0;
        $start  = 0;
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            $c = $body[$i];
            if ($c === "'" || $c === '"' || $c === '`') {
                $i = self::quoteEnd($body, $i);
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = trim(substr($body, $start, $i - $start));
                $start   = $i + 1;
            }
        }
        $parts[] = trim(substr($body, $start));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function quoteEnd(string $text, int $start): int
    {
        $quote  = $text[$start];
        $length = strlen($text);
        for ($j = $start + 1; $j < $length; $j++) {
            if ($text[$j] === '\\' && $quote !== '`') {
                $j++;
            } elseif ($text[$j] === $quote) {
                if (($text[$j + 1] ?? '') !== $quote) {
                    return $j;
                }
                $j++;
            }
        }

        return $length - 1;
    }

    /** The text with every quoted string emptied, so words inside one are not read as SQL. */
    private static function blankQuotes(string $text): string
    {
        return (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"/s', "''", $text);
    }

    private static function unquote(string $name): string
    {
        return str_starts_with($name, '`') ? str_replace('``', '`', substr($name, 1, -1)) : $name;
    }

    private static function words(string $words): string
    {
        return (string) preg_replace('/\s+/', ' ', strtoupper($words));
    }
}
