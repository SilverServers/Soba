<?php

declare(strict_types=1);

namespace Cms\Documents;

use Cms\Site\Words;

/**
 * WHERE A DOCUMENT ASKS FOR INITIALS: a line of its own in the wording,
 * `[initials: Renter initials for the liability waiver]`, at the clause the
 * signer is to initial. The checkout and the counter ask the signer's initials
 * there, and the signed copy prints them there.
 *
 * A mark is wording, so adding one or changing its words is a new version of
 * the document, and a copy signed before keeps the wording it was signed at.
 * Marks are numbered from 1 in the order the wording has them, which the
 * version fixes, and posted as `doc[id][initials][n]`.
 */
final class Marks
{
    /** A whole mark, on a line of its own once the line is trimmed. */
    private const MARK = '/^\[initials:[ \t]*(.*?)[ \t]*\]$/iu';

    /** The longest a mark's words may be, in characters. */
    public const LONGEST = 190;

    /**
     * The wording in its parts, in order: text between the marks, and each
     * mark with its number and its words.
     *
     * @return list<array{text: string}|array{mark: int, label: string}>
     */
    public static function parts(string $wording): array
    {
        $parts = [];
        $text  = [];
        $n     = 0;
        foreach (explode("\n", str_replace("\r\n", "\n", $wording)) as $line) {
            if (preg_match(self::MARK, trim($line), $m) === 1 && $m[1] !== '') {
                if (trim(implode("\n", $text)) !== '') {
                    $parts[] = ['text' => trim(implode("\n", $text), "\n")];
                }
                $text    = [];
                $parts[] = ['mark' => ++$n, 'label' => $m[1]];
                continue;
            }
            $text[] = $line;
        }
        if (trim(implode("\n", $text)) !== '') {
            $parts[] = ['text' => trim(implode("\n", $text), "\n")];
        }

        return $parts;
    }

    /**
     * Each mark's words, by its number.
     *
     * @return array<int, string>
     */
    public static function labels(string $wording): array
    {
        $out = [];
        foreach (self::parts($wording) as $part) {
            if (isset($part['mark'])) {
                $out[$part['mark']] = $part['label'];
            }
        }

        return $out;
    }

    /**
     * What is wrong with the wording's marks, or null: a line that begins as
     * a mark and is not a whole one, a mark with no words, or one whose words
     * are too long. Each names its line.
     */
    public static function problem(string $wording): ?string
    {
        foreach (explode("\n", str_replace("\r\n", "\n", $wording)) as $i => $line) {
            $line = trim($line);
            if (stripos($line, '[initials') !== 0) {
                continue;
            }
            if (preg_match(self::MARK, $line, $m) !== 1 || $m[1] === '') {
                return 'Line ' . ($i + 1) . ' asks for initials as [initials: what they initial], on a line of its own.';
            }
            if (mb_strlen($m[1]) > self::LONGEST) {
                return 'Line ' . ($i + 1) . ' asks for initials in words longer than ' . self::LONGEST . ' characters.';
            }
        }

        return null;
    }

    /**
     * Initials as typed, kept as two to five letters in capitals with the
     * spaces and full stops a signer types between them taken out, or null
     * when they are not.
     */
    public static function initials(string $typed): ?string
    {
        $letters = (string) preg_replace('/[\s.]+/u', '', $typed);

        return preg_match('/^\p{L}{2,5}$/u', $letters) === 1 ? mb_strtoupper($letters) : null;
    }

    /**
     * WHAT A SIGNER TYPED IN EACH MARK, checked: each mark's words and its
     * initials, in order, or the fault of the first that is empty or not two
     * to five letters, naming it.
     *
     * @param array<mixed> $typed `doc[id][initials]` as posted
     * @return array{marks: list<array{label: string, initials: string}>, error: ?string, mark: ?int}
     */
    public static function read(string $wording, array $typed): array
    {
        $marks = [];
        foreach (self::labels($wording) as $n => $label) {
            $value = is_scalar($typed[$n] ?? null) ? trim((string) $typed[$n]) : '';
            if ($value === '') {
                return ['marks' => [], 'error' => Words::label('doc_initials_missing', ['what' => $label]), 'mark' => $n];
            }
            $kept = self::initials($value);
            if ($kept === null) {
                return ['marks' => [], 'error' => Words::label('doc_initials_wrong', ['what' => $label]), 'mark' => $n];
            }
            $marks[] = ['label' => $label, 'initials' => $kept];
        }

        return ['marks' => $marks, 'error' => null, 'mark' => null];
    }
}
