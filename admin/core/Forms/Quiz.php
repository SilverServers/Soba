<?php

declare(strict_types=1);

namespace Cms\Forms;

/**
 * A FORM THAT IS A QUIZ (the form builder's Settings → Quiz).
 *
 * TWO KINDS. BY POINTS: each choice of a dropdown, radio buttons or
 * checkboxes carries points (the field's `points`, choice value => points),
 * a taker's score is the sum over the choices they picked, and their result
 * is the first whose range holds it. BY OUTCOME: each choice counts toward
 * one result (the field's `outcome`, choice value => the result's key), and
 * the result is the one counted most, the first in the list on a tie. A
 * field conditional logic hid counts nothing, as it is not kept.
 *
 * A RESULT has a key, kept while it is renamed or moved, a title, words and
 * an optional link, a path on this site or a web address; by points, the
 * lowest and the highest score it takes, either left open.
 *
 * WHERE IT SHOWS. In place of the thank-you message: after a send by script
 * (form.js, from the answer's `result`), on the page the form was sent from
 * after a send without (`?quiz=`, signed for the form: `carry()`,
 * `carried()`), and on the CMS's own Sent page. A form that goes on to a page
 * of its own after sending shows no thank-you message, and no result. The
 * owner's notification and the inbox show the score and the result, kept
 * with the submission (migration 182), and the confirmation to the taker
 * carries the result under its message (`Notify::confirm()`).
 *
 * A static copy's handler marks a quiz as the site does, for its
 * notification and its confirmation (`Export\Receiver\Handler`).
 */
final class Quiz
{
    /** The two kinds, as Settings → Quiz keeps them; '' is a form that is not a quiz. */
    public const KINDS = ['points', 'outcome'];

    /** The fields whose choices count: those a choice can carry a value for. */
    public const TYPES = ['select', 'radio', 'checkboxes'];

    /** The most results a quiz has. */
    public const MOST = 20;

    /** The points one choice can carry, and the scores a range can name. */
    private const POINTS = '/^-?\d{1,4}$/D';

    /** A result's key. */
    private const KEY = '/^[a-z0-9]{2,12}$/D';

    /** The form's kind: 'points', 'outcome', or '' when it is not a quiz. */
    public static function kind(array $form): string
    {
        $kind = (string) (self::settings($form)['quiz'] ?? '');

        return in_array($kind, self::KINDS, true) ? $kind : '';
    }

    /**
     * The form's results, in order, each whole.
     *
     * @return list<array{key: string, title: string, words: string, link: string, from: ?int, to: ?int}>
     */
    public static function results(array $form): array
    {
        $out = [];
        foreach ((array) (self::settings($form)['quiz_results'] ?? []) as $row) {
            if (!is_array($row) || preg_match(self::KEY, (string) ($row['key'] ?? '')) !== 1
                || trim((string) ($row['title'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'key'   => (string) $row['key'],
                'title' => trim((string) $row['title']),
                'words' => (string) ($row['words'] ?? ''),
                'link'  => (string) ($row['link'] ?? ''),
                'from'  => self::bound($row['from'] ?? null),
                'to'    => self::bound($row['to'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * One taker's mark: their score (by points; null by outcome) and their
     * result (null when none holds it). Null for a form that is not a quiz.
     *
     * @param list<array<string, mixed>> $fields  the expanded list (`Embed::expand()`)
     * @param array<string, mixed>       $answers as posted: text, or a list of it
     * @param array<string, mixed>       $kept    as kept: a name not in it was hidden
     * @return array{score: ?int, result: ?array{key: string, title: string, words: string, link: string, from: ?int, to: ?int}}|null
     */
    public static function mark(array $form, array $fields, array $answers, array $kept): ?array
    {
        $kind = self::kind($form);
        if ($kind === '') {
            return null;
        }
        $score = 0;
        $tally = [];
        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '' || !in_array((string) ($field['type'] ?? ''), self::TYPES, true) || !array_key_exists($name, $kept)) {
                continue;
            }
            $map    = is_array($field[$kind] ?? null) ? $field[$kind] : [];
            $picked = $answers[$name] ?? [];
            foreach (is_array($picked) ? $picked : [$picked] as $one) {
                if (!is_scalar($one) || !array_key_exists((string) $one, $map)) {
                    continue;
                }
                if ($kind === 'points') {
                    $score += (int) $map[(string) $one];
                } else {
                    $key         = (string) $map[(string) $one];
                    $tally[$key] = ($tally[$key] ?? 0) + 1;
                }
            }
        }

        $results = self::results($form);
        if ($kind === 'points') {
            foreach ($results as $r) {
                if (($r['from'] === null || $score >= $r['from']) && ($r['to'] === null || $score <= $r['to'])) {
                    return ['score' => $score, 'result' => $r];
                }
            }

            return ['score' => $score, 'result' => null];
        }
        // THE ONE COUNTED MOST, the first in the list on a tie; none when no
        // choice picked counts toward any.
        $best = null;
        $most = 0;
        foreach ($results as $r) {
            if (($tally[$r['key']] ?? 0) > $most) {
                $best = $r;
                $most = $tally[$r['key']];
            }
        }

        return ['score' => null, 'result' => $best];
    }

    // ----------------------------------------------------------------
    // Back to the page it was sent from, without JavaScript
    // ----------------------------------------------------------------

    /** The `quiz` mark for a result of this form: its key, signed for the form. */
    public static function carry(int $formId, string $key): string
    {
        return $key . '.' . substr(Guard::mac('quiz.' . $formId . '.' . $key), 0, 32);
    }

    /**
     * The result a page came back with (`?quiz=`), or null when there is
     * none, it is not this form's, or the form no longer has that result.
     */
    public static function carried(array $form, string $mark): ?array
    {
        $parts = explode('.', $mark, 2);
        if (count($parts) !== 2 || preg_match(self::KEY, $parts[0]) !== 1 || self::kind($form) === ''
            || !hash_equals(self::carry((int) ($form['id'] ?? 0), $parts[0]), $mark)) {
            return null;
        }
        foreach (self::results($form) as $r) {
            if ($r['key'] === $parts[0]) {
                return $r;
            }
        }

        return null;
    }

    // ----------------------------------------------------------------
    // Drawn
    // ----------------------------------------------------------------

    /**
     * A result in a page, escaped: its title, linked when it has a link, and
     * its words, a paragraph to each blank line. The thank-you's box holds it.
     *
     * @param array<string, mixed> $result
     */
    public static function html(array $result): string
    {
        $h     = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $title = $h((string) $result['title']);
        $link  = (string) ($result['link'] ?? '');
        $out   = '<p class="cms-form__result-title"><strong>'
               . ($link !== '' ? '<a href="' . $h($link) . '">' . $title . '</a>' : $title) . '</strong></p>';
        foreach (self::paragraphs((string) ($result['words'] ?? '')) as $p) {
            $out .= '<p class="cms-form__result-words">' . nl2br($h($p), false) . '</p>';
        }

        return $out;
    }

    /**
     * A result in an email: its title, its words and its link, a path made a
     * whole address on this site.
     *
     * @param array<string, mixed> $result
     */
    public static function text(array $result): string
    {
        $out  = (string) $result['title'];
        $words = trim((string) ($result['words'] ?? ''));
        if ($words !== '') {
            $out .= "\n\n" . $words;
        }
        $link = (string) ($result['link'] ?? '');
        if ($link !== '') {
            $out .= "\n\n" . (str_starts_with($link, '/') && defined('BASE_URL') ? rtrim((string) BASE_URL, '/') . $link : $link);
        }

        return $out;
    }

    /**
     * A result for a script (the answer's `result`, which form.js draws):
     * title, words and link, nothing else.
     *
     * @param array<string, mixed> $result
     * @return array{title: string, words: string, link: string}
     */
    public static function forScript(array $result): array
    {
        return ['title' => (string) $result['title'], 'words' => (string) ($result['words'] ?? ''), 'link' => (string) ($result['link'] ?? '')];
    }

    // ----------------------------------------------------------------
    // As the builder posts it
    // ----------------------------------------------------------------

    /**
     * Settings → Quiz as posted: its kind, and its results, each checked
     * while the form is a quiz. A row left empty is dropped; a new one is
     * given its key. What is wrong is said in `$errors`, a result by its
     * title.
     *
     * @param array<string, mixed> $post
     * @param list<string>         $errors
     * @return array{quiz: string, quiz_results: list<array<string, mixed>>}
     */
    public static function fromPost(array $post, array &$errors): array
    {
        $kind = in_array((string) ($post['quiz'] ?? ''), self::KINDS, true) ? (string) $post['quiz'] : '';
        $out  = [];
        $keys = [];
        foreach (is_array($post['quiz_results'] ?? null) ? $post['quiz_results'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $text  = static fn (string $k): string => is_scalar($row[$k] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $row[$k])) : '';
            $title = mb_substr($text('title'), 0, 200);
            $words = mb_substr($text('words'), 0, 2000);
            $link  = mb_substr($text('link'), 0, 2000);
            $from  = $text('from');
            $to    = $text('to');
            if ($title === '' && $words === '' && $link === '' && $from === '' && $to === '') {
                continue;
            }
            if ($kind !== '') {
                $name = $title !== '' ? 'The result "' . $title . '"' : 'A result';
                if ($title === '') {
                    $errors[] = 'Each result needs a title: one has words, a link or a score and no title.';
                }
                if ($link !== '' && !\Cms\SEO\Redirects::isAllowedTarget($link)) {
                    $errors[] = $name . "'s link is a page on this site, beginning with /, or a whole web address, beginning with https://.";
                }
                if ($kind === 'points') {
                    foreach (['from' => [$from, 'lowest'], 'to' => [$to, 'highest']] as [$typed, $which]) {
                        if ($typed !== '' && preg_match(self::POINTS, $typed) !== 1) {
                            $errors[] = $name . "'s " . $which . ' score is a whole number, or blank for none.';
                        }
                    }
                    if (preg_match(self::POINTS, $from) === 1 && preg_match(self::POINTS, $to) === 1 && (int) $from > (int) $to) {
                        $errors[] = $name . "'s lowest score is above its highest.";
                    }
                }
            }
            $key = is_scalar($row['key'] ?? null) ? (string) $row['key'] : '';
            if (preg_match(self::KEY, $key) !== 1 || isset($keys[$key])) {
                $key = self::newKey();
            }
            $keys[$key] = true;
            $out[] = [
                'key'   => $key,
                'title' => $title,
                'words' => $words,
                'link'  => $link,
                'from'  => preg_match(self::POINTS, $from) === 1 ? (string) (int) $from : '',
                'to'    => preg_match(self::POINTS, $to) === 1 ? (string) (int) $to : '',
            ];
        }
        if ($kind !== '' && count($out) > self::MOST) {
            $errors[] = 'A quiz has at most ' . self::MOST . ' results.';
        }
        if ($kind === 'outcome' && $out === []) {
            $errors[] = 'A quiz by outcome needs its results: each choice counts toward one of them.';
        }

        return ['quiz' => $kind, 'quiz_results' => $out];
    }

    /**
     * A field's points and outcomes as the builder posted them, for its own
     * choices only: a choice that is no longer one, a score of nothing and a
     * key that is not one are dropped.
     *
     * @param array<string, mixed> $field as posted
     * @return array{points?: array<string, int>, outcome?: array<string, string>}
     */
    public static function fieldMaps(array $field, string $type): array
    {
        if (!in_array($type, self::TYPES, true)) {
            return [];
        }
        $values  = array_map(static fn (array $p): string => $p['value'], FieldTypes::optionPairs((string) ($field['options'] ?? '')));
        $points  = [];
        $outcome = [];
        foreach (is_array($field['points'] ?? null) ? $field['points'] : [] as $value => $n) {
            $n = is_scalar($n) ? trim((string) $n) : '';
            if (in_array((string) $value, $values, true) && preg_match(self::POINTS, $n) === 1 && (int) $n !== 0) {
                $points[(string) $value] = (int) $n;
            }
        }
        foreach (is_array($field['outcome'] ?? null) ? $field['outcome'] : [] as $value => $key) {
            if (in_array((string) $value, $values, true) && is_string($key) && preg_match(self::KEY, $key) === 1) {
                $outcome[(string) $value] = $key;
            }
        }

        return array_filter(['points' => $points, 'outcome' => $outcome]);
    }

    // ----------------------------------------------------------------
    // Inside
    // ----------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function settings(array $form): array
    {
        return is_array($form['settings'] ?? null) ? $form['settings'] : [];
    }

    /** A range's end as kept: a whole number, or null for none. */
    private static function bound(mixed $v): ?int
    {
        $v = is_scalar($v) ? trim((string) $v) : '';

        return preg_match(self::POINTS, $v) === 1 ? (int) $v : null;
    }

    /** A new result's key. */
    public static function newKey(): string
    {
        return 'r' . bin2hex(random_bytes(4));
    }

    /** @return list<string> words split at blank lines */
    private static function paragraphs(string $words): array
    {
        $words = trim(str_replace(["\r\n", "\r"], "\n", $words));

        return $words === '' ? [] : array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', $words) ?: []),
            static fn (string $p): bool => $p !== ''));
    }
}
