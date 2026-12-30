<?php

declare(strict_types=1);

namespace Cms\Site;

use Cms\Addons\Addons;
use Cms\Content\Translation;
use Cms\ContentType\Registry;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Database\Database;
use Cms\Helpers\Modules;
use Cms\Models\Option;

/**
 * SITE TEXT: every phrase a public page says that no page's content holds — a
 * list's "Older", the basket's button, a form's "Please fill this in", the
 * password gate, the days in opening hours — in the language of the page being
 * drawn (`Language`).
 *
 * ONE LIST, FROM THREE PLACES, read and changed the same way:
 *
 *   the CMS      `BuiltInWords::GROUPS`                        `Words::of('older')`
 *   the site     `admin/config/site-text.php`, which no        `Words::of('theme.join')`
 *                package ships and no update touches
 *   an add-on    `'site_text'` in its addon.php                `Words::of('notices.closed')`
 *
 * The site's file adds its theme's with one call, and an add-on's are the same
 * list under its own name:
 *
 *     \Cms\Site\Words::register('theme', [
 *         'Membership' => [
 *             'join' => ['Become a member', 'The button under every club', 'Devenir membre'],
 *         ],
 *     ]);
 *
 * Each phrase is [the English, where a visitor sees it, the French], the third
 * left out when there is none, or a list by language (['fr' => …, 'es' => …]).
 * A phrase from the site or an add-on is asked for with its source's name and a
 * dot, so it never meets one of the CMS's, in this release or a later one.
 *
 * WHAT A PAGE SAYS is the site's own wording for the page's language when it
 * has any, else the phrase in that language when it ships, else the English.
 * The wording is typed on Settings → Site text and kept by language
 * (`option()`), so a site that changes which language is its first keeps both.
 * A page in the second language also names each translated type and taxonomy as
 * it is named there (`typeLabel()`, `taxonomyLabel()`), its own name standing
 * in until then.
 *
 * What an email says is Settings → Email's (`Mail\Emails`). The admin is
 * English, and a date written there keeps PHP's names (`dateFormat()`).
 */
final class Words
{
    /** The option a language's wording is kept in, before the language: key => phrase, as JSON. */
    public const OPTION = 'site_text.';

    /** The source a site's own file registers its phrases under. */
    public const THEME = 'theme';

    /** The longest phrase kept. */
    public const LONGEST = 500;

    private const FILE   = '/config/site-text.php';
    private const SOURCE = '/^[a-z][a-z0-9-]{0,49}$/';
    private const KEY    = '/^[a-z0-9][a-z0-9_]{0,60}$/';

    /** @var array<string, array{0: string, 1: string, 2: array<string, string>}>|null key => [English, where, language => phrase] */
    private static ?array $index = null;

    /** @var array<string, array<string, list<string>>> source => group => its keys, in the order declared */
    private static array $added = [];

    private static bool $loaded = false;

    /** Set while `plainly()` runs. */
    private static bool $plain = false;

    /** @var array<string, array<string, string>> the wording kept for a language, read once while no option is written */
    private static array $kept = [];

    /** @var array<int, string> the site's language and its second's, read once while no option is written */
    private static array $tags = [];

    /** How many times an option had been written when the two above were read (`Option::writes()`). */
    private static int $asOf = 0;

    /**
     * A PHRASE IN THE LANGUAGE OF THE PAGE BEING DRAWN, with `{n}`, `{q}` or
     * any other name in braces filled from `$fill` (['n' => 3, 'q' => 'club']).
     * It is plain text: a template escapes it as it does any other.
     *
     * @param array<string, string|int> $fill
     */
    public static function of(string $key, array $fill = []): string
    {
        return self::fill(self::named(self::word($key, Language::drawn() !== '')), $fill);
    }

    /**
     * The same, escaped whole, as a template prints it.
     *
     * @param array<string, string|int> $fill
     */
    public static function say(string $key, array $fill = []): string
    {
        return htmlspecialchars(self::of($key, $fill), ENT_QUOTES, 'UTF-8');
    }

    /**
     * A PHRASE THE ADMIN AND AN EMAIL PRINT TOO — an order's status, a row of
     * its totals: the page's language where a visitor reads it, and the
     * English that ships anywhere else, which is what the admin is in.
     *
     * @param array<string, string|int> $fill
     */
    public static function label(string $key, array $fill = []): string
    {
        return Language::visiting() && !self::$plain ? self::of($key, $fill) : self::fill(self::about($key)[0], $fill);
    }

    /** What `$make` returns, with every `label()` in it the English that ships, as an email's rows are whoever's request sends it. */
    public static function plainly(callable $make): mixed
    {
        $was         = self::$plain;
        self::$plain = true;
        try {
            return $make();
        } finally {
            self::$plain = $was;
        }
    }

    /** Is a sentence being made for an email or a kept document, in the English that ships (`plainly()`)? */
    public static function plain(): bool
    {
        return self::$plain;
    }

    /**
     * A LIST IN WORDS, "1 month, 1 week and 2 days".
     *
     * @param list<string> $items
     */
    public static function listed(array $items): string
    {
        $last = (string) array_pop($items);

        return $items === [] ? $last : self::label('list_and', ['list' => implode(', ', $items), 'last' => $last]);
    }

    /** A DAY IN WORDS, "Mon, Jan 4", or "Monday, January 4" with `$long`, and its year when it is asked for. */
    public static function dayWords(\DateTimeInterface $at, bool $year = false, bool $long = false): string
    {
        return self::label($year ? 'date_words_year' : 'date_words', [
            'weekday' => self::label(($long ? 'day_' : 'dy_') . $at->format('w')),
            'month'   => self::label(($long ? 'month_' : 'mon_') . $at->format('n')),
            'day'     => $at->format('j'),
            'year'    => $at->format('Y'),
        ]);
    }

    /**
     * The same as HTML, for a phrase that holds a link or a number in its own
     * element: the phrase is escaped, then `$fill` put in as it is, so what is
     * filled in must be HTML that is already safe to print.
     *
     * @param array<string, string|int> $fill
     */
    public static function html(string $key, array $fill = []): string
    {
        return self::fill(htmlspecialchars(self::of($key), ENT_QUOTES, 'UTF-8'), $fill);
    }

    /**
     * A PHRASE THAT COUNTS: `$key . '_one'` for one, `$key . '_many'` for any
     * other number, `{n}` filled with it. French says none as it says one
     * ("0 article"); a language that counts in more ways than two has the
     * `_many` phrase for the rest.
     *
     * @param array<string, string|int> $fill
     */
    public static function many(string $key, int $n, array $fill = []): string
    {
        $one = $n === 1 || ($n === 0 && self::base(Language::current()) === 'fr');

        return self::of($key . ($one ? '_one' : '_many'), $fill + ['n' => $n]);
    }

    /** One phrase in the site's own language (false) or its second (true): the site's wording, else the one that ships. */
    public static function word(string $key, bool $second): string
    {
        $mine = self::owner($second)[$key] ?? '';
        if ($mine !== '') {
            return $mine;
        }
        $row = self::row($key);
        if ($row === null) {
            error_log('Site text: "' . $key . '" is not a phrase the CMS, the site or an active add-on has.');

            return '';
        }

        return $row[2][self::base(self::tag($second))] ?? $row[0];
    }

    /**
     * Add a source's phrases: group => key => [the English, where it is seen,
     * the French or a list by language]. The site's own are under 'theme'; an
     * add-on's are read from its addon.php. A row that is not one is said in
     * the log and left out, so a fault costs one phrase and never the page.
     *
     * @param array<mixed> $groups
     */
    public static function register(string $source, array $groups): void
    {
        self::index();
        [$rows, $problems] = self::rows($source, $groups);
        foreach ($problems as $problem) {
            error_log('Site text: ' . $problem);
        }
        foreach ($rows as $group => $phrases) {
            foreach ($phrases as $key => $row) {
                if (!isset(self::$index[$key])) {
                    self::$added[$source][$group][] = $key;
                }
                self::$index[$key] = $row;
            }
        }
    }

    /**
     * A source's phrases checked: the ones that are, by group, each under its
     * whole key, and what is wrong with the rest, in words.
     *
     * @param array<mixed> $groups
     * @return array{0: array<string, array<string, array{0: string, 1: string, 2: array<string, string>}>>, 1: list<string>}
     */
    public static function rows(string $source, array $groups): array
    {
        if (preg_match(self::SOURCE, $source) !== 1) {
            return [[], ['"' . $source . '" is not a name to add phrases under: lower-case letters, digits and hyphens.']];
        }
        $rows = $problems = [];
        foreach ($groups as $group => $phrases) {
            if (!is_string($group) || trim($group) === '' || !is_array($phrases)) {
                $problems[] = '"' . $source . '" has a group that is not a name and its phrases (\'Membership\' => [\'join\' => [\'Become a member\', \'Where it is seen\']]).';
                continue;
            }
            foreach ($phrases as $key => $row) {
                $row  = is_string($row) ? [$row] : $row;
                $more = is_array($row) ? ($row[2] ?? []) : [];
                $more = is_string($more) ? ['fr' => $more] : $more;
                if (!is_string($key) || preg_match(self::KEY, $key) !== 1) {
                    $problems[] = '"' . $source . '.' . $key . '" left out: a phrase\'s key is lower-case letters, digits and _.';
                    continue;
                }
                if (!is_array($row) || !is_string($row[0] ?? null) || trim($row[0]) === '' || !is_string($row[1] ?? '') || !is_array($more)) {
                    $problems[] = '"' . $source . '.' . $key . '" left out: it is not [the English, where it is seen, the French].';
                    continue;
                }
                $by = [];
                foreach ($more as $tag => $phrase) {
                    if (is_string($tag) && is_string($phrase) && trim($phrase) !== '') {
                        $by[self::base($tag)] = trim($phrase);
                    }
                }
                $rows[trim($group)][$source . '.' . $key] = [trim($row[0]), trim($row[1] ?? ''), $by];
            }
        }

        return [$rows, $problems];
    }

    /**
     * EVERY PHRASE THERE IS, as Settings → Site text shows them: a list of
     * sources, the CMS's, then the site's own, then each active add-on's, each
     * with its parts. A part is its name, its title where the parts of every
     * source are named together, and its keys by the heading they are under: a
     * part of the CMS's has several groups (`BuiltInWords::AREAS`), and a group
     * from anywhere else is a part of its own, under no heading. A part of the
     * CMS's whose module is off is left out, as its pages are.
     *
     * @return list<array{source: string, name: string, parts: list<array{name: string, title: string, groups: array<string, list<string>>}>}>
     */
    public static function sources(): array
    {
        self::load();
        $parts = [];
        foreach (BuiltInWords::AREAS as $area => [$module, $groups]) {
            if ($module === '' || Modules::enabled($module)) {
                $keys = [];
                foreach ($groups as $group) {
                    $keys[$group] = array_keys(BuiltInWords::GROUPS[$group]);
                }
                $parts[] = ['name' => $area, 'title' => $area, 'groups' => $keys];
            }
        }
        $out = [['source' => '', 'name' => 'Built in', 'parts' => $parts]];
        foreach (self::$added as $source => $groups) {
            $name  = $source === self::THEME ? 'This site’s theme' : 'Add-on: ' . (string) (Addons::loaded()[$source]['name'] ?? $source);
            $parts = [];
            foreach ($groups as $group => $keys) {
                $parts[] = ['name' => (string) $group, 'title' => $name . ', ' . $group, 'groups' => ['' => $keys]];
            }
            $out[] = ['source' => $source, 'name' => $name, 'parts' => $parts];
        }

        return $out;
    }

    /**
     * THE NAMES A PAGE IN THE SECOND LANGUAGE GIVES the types and taxonomies
     * that have pages there, for Settings → Site text: for each, the key its
     * name there is kept under and the key one of them is, each => what the
     * site calls it. Empty without a second language.
     *
     * @return list<array<string, string>>
     */
    public static function names(): array
    {
        $names = [];
        if (Language::second() === '') {
            return $names;
        }
        foreach (Registry::all() as $key => $type) {
            if (Translation::translates((string) $key) && Registry::hasPages((string) $key)) {
                $names[] = ['type:' . $key => (string) ($type['label'] ?? $key), 'type1:' . $key => (string) ($type['label_single'] ?? $type['label'] ?? $key)];
            }
        }
        foreach (TaxonomyRegistry::all() as $key => $taxonomy) {
            if (Translation::taxonomyTranslates((string) $key) && (string) ($taxonomy['public_slug'] ?? '') !== '') {
                $names[] = ['tax:' . $key => (string) ($taxonomy['label'] ?? $key), 'tax1:' . $key => (string) ($taxonomy['label_single'] ?? $taxonomy['label'] ?? $key)];
            }
        }

        return $names;
    }

    /** The English of a phrase, and where a visitor sees it; ['', ''] for one there is not. @return array{0: string, 1: string} */
    public static function about(string $key): array
    {
        $row = self::row($key);

        return [str_replace('{basket}', 'basket', $row[0] ?? ''), $row[1] ?? ''];
    }

    /** The phrase that ships for the site's own language (false) or its second (true): the English when it ships in no other. */
    public static function shipped(string $key, bool $second): string
    {
        $row = self::row($key);

        return $row === null ? '' : ($row[2][self::base(self::tag($second))] ?? $row[0]);
    }

    /** The same as Settings → Site text shows it, with the site's own name for its basket in it. */
    public static function shippedShown(string $key, bool $second): string
    {
        $phrase = self::shipped($key, $second);

        return str_contains($phrase, '{basket}') ? str_replace('{basket}', \Cms\Commerce\Words::basketInline($second), $phrase) : $phrase;
    }

    /**
     * The site's own wording for its language (false) or its second (true),
     * key => phrase, empty ones left out.
     *
     * @return array<string, string>
     */
    public static function owner(bool $second): array
    {
        $option = self::option($second);
        if ($option === '') {
            return [];
        }
        if (!isset(self::$kept[$option])) {
            $stored = json_decode((string) (Option::get($option, '') ?? ''), true);
            $words  = [];
            foreach (is_array($stored) ? $stored : [] as $key => $word) {
                if (is_string($key) && is_string($word) && trim($word) !== '') {
                    $words[$key] = trim($word);
                }
            }
            self::$kept[$option] = $words;
        }

        return self::$kept[$option];
    }

    /**
     * CHANGE THE SITE'S WORDING FOR A LANGUAGE: each phrase named, or a type's
     * or taxonomy's name in the second language (`type:`, `type1:`, `tax:`, `tax1:`),
     * with what was typed; an empty one goes back to the phrase that ships.
     * One that is not named keeps what it had, so two people changing
     * different phrases keep both, and an add-on's wording is there again when
     * the add-on is.
     *
     * @param array<mixed> $words
     */
    public static function save(bool $second, array $words): void
    {
        $option = self::option($second);
        if ($option === '') {
            return;
        }
        $keep = self::owner($second);
        foreach ($words as $key => $word) {
            $key  = (string) $key;
            $name = $second && preg_match('/^(type1?|tax1?):[a-z0-9_-]+$/', $key) === 1;
            if (!is_string($word) || (!$name && self::row($key) === null)) {
                continue;
            }
            $word = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $word)), 0, self::LONGEST);
            if ($word === '') {
                unset($keep[$key]);
            } else {
                $keep[$key] = $word;
            }
        }
        self::keep($option, $keep);
    }

    /** Take away the wording typed for a source's phrases, in every language it is kept in: a deleted add-on's go with it. */
    public static function forget(string $source): void
    {
        $kept = Database::getInstance()->query("SELECT option_key, option_value FROM options WHERE option_key LIKE 'site_text.%'")->fetchAll(\PDO::FETCH_KEY_PAIR);
        foreach ($kept as $option => $stored) {
            $words = json_decode((string) $stored, true);
            $words = is_array($words) ? $words : [];
            $left  = array_filter($words, static fn (string|int $key): bool => !str_starts_with((string) $key, $source . '.'), ARRAY_FILTER_USE_KEY);
            if (count($left) !== count($words)) {
                self::keep((string) $option, $left);
            }
        }
    }

    /** @param array<string|int, mixed> $words */
    private static function keep(string $option, array $words): void
    {
        Option::set($option, (string) json_encode((object) $words, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Where the wording for the site's own language (false) or its second
     * (true) is kept, '' when there is no second: `site_text.fr`. A site in
     * two kinds of one language keeps the second's under its whole tag.
     */
    public static function option(bool $second): string
    {
        $tag = self::tag($second);
        if ($tag === '') {
            return '';
        }
        $base = self::base($tag);

        return self::OPTION . ($second && $base === self::base(self::tag(false)) ? strtolower($tag) : $base);
    }

    /**
     * The site's own language (false) or its second (true, '' for none). A
     * page asks once a phrase, so it is read once, and again after any option
     * is written, as the wording is: a screen that changes either draws what
     * it changed.
     */
    private static function tag(bool $second): string
    {
        if (self::$asOf !== Option::writes()) {
            self::$asOf = Option::writes();
            self::$tags = self::$kept = [];
        }

        return self::$tags[(int) $second] ??= $second ? Language::second() : Language::own();
    }

    /** The language a tag names, without its place: `fr` for fr-CA. The two ways to write Chinese are two languages here. */
    private static function base(string $tag): string
    {
        $tag = strtolower($tag);

        return str_starts_with($tag, 'zh-') ? $tag : explode('-', $tag)[0];
    }

    /** `{basket}` in any phrase is what the site calls its basket, as the middle of a sentence writes it. */
    private static function named(string $phrase): string
    {
        return str_contains($phrase, '{basket}') ? str_replace('{basket}', \Cms\Commerce\Words::basketInline(), $phrase) : $phrase;
    }

    /** @param array<string, string|int> $fill */
    private static function fill(string $phrase, array $fill): string
    {
        $swap = [];
        foreach ($fill as $name => $value) {
            $swap['{' . $name . '}'] = (string) $value;
        }

        return $swap === [] ? $phrase : strtr($phrase, $swap);
    }

    /** @return array{0: string, 1: string, 2: array<string, string>}|null */
    private static function row(string $key): ?array
    {
        self::index();
        if (str_contains($key, '.')) {
            self::load();
        }

        return self::$index[$key] ?? null;
    }

    /** The CMS's own phrases, by key. */
    private static function index(): void
    {
        if (self::$index !== null) {
            return;
        }
        self::$index = [];
        foreach (BuiltInWords::GROUPS as $phrases) {
            foreach ($phrases as $key => [$english, $where, $french]) {
                self::$index[$key] = [$english, $where, ['fr' => $french]];
            }
        }
    }

    /**
     * The site's and the active add-ons', read once, the first time a page
     * asks for one of theirs or the whole list is asked for.
     */
    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        if (defined('ROOT_PATH')) {
            ConfigFile::read(ROOT_PATH . self::FILE);
        }
        foreach (Addons::loaded() as $name => $manifest) {
            if (($manifest['site_text'] ?? []) !== []) {
                self::register((string) $name, $manifest['site_text']);
            }
        }
    }

    /** A type's name as the page being drawn says it: in the second language, the owner's name for it there, else its own. */
    public static function typeLabel(array $type, bool $single = false): string
    {
        $own = (string) ($type[$single ? 'label_single' : 'label'] ?? '');
        if (Language::drawn() === '') {
            return $own;
        }
        $word = self::owner(true)[($single ? 'type1:' : 'type:') . (string) ($type['key'] ?? '')] ?? '';

        return $word !== '' ? $word : $own;
    }

    /** A taxonomy's name as the page being drawn says it, as `typeLabel()` does a type's: its key when it has no name. */
    public static function taxonomyLabel(array $taxonomy, bool $single = false): string
    {
        $own = (string) (($single ? $taxonomy['label_single'] ?? null : null) ?? $taxonomy['label'] ?? $taxonomy['key'] ?? '');
        if (Language::drawn() === '') {
            return $own;
        }
        $word = self::owner(true)[($single ? 'tax1:' : 'tax:') . (string) ($taxonomy['key'] ?? '')] ?? '';

        return $word !== '' ? $word : $own;
    }

    /** A day of the week (`monday` … `sunday`) as the page being drawn writes it. */
    public static function day(string $day): string
    {
        $n = array_search(strtolower($day), ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], true);

        return $n === false ? $day : self::of('day_' . $n);
    }

    /**
     * `$format`, for writing `$at` on a page a visitor reads, with the month's
     * and the day's names (F, M, l, D) in the page's language when they are
     * not PHP's own: the site's French, a second language's, or the owner's.
     * Unchanged anywhere else, so the admin and a site in English write dates
     * exactly as PHP does.
     */
    public static function dateFormat(string $format, \DateTimeInterface $at): string
    {
        if (!Language::visiting() || preg_match('/[FMlD]/', $format) !== 1) {
            return $format;
        }
        $names = [
            'F' => self::of('month_' . $at->format('n')),
            'M' => self::of('mon_' . $at->format('n')),
            'l' => self::of('day_' . $at->format('w')),
            'D' => self::of('dy_' . $at->format('w')),
        ];
        $out = '';
        for ($i = 0, $n = strlen($format); $i < $n; $i++) {
            $c = $format[$i];
            if ($c === '\\') {
                $out .= $c . ($format[$i + 1] ?? '');
                $i++;
            } elseif (isset($names[$c]) && $names[$c] !== $at->format($c) && $names[$c] !== '') {
                // Each byte escaped, so the name is written as it is.
                $out .= '\\' . implode('\\', str_split($names[$c]));
            } else {
                $out .= $c;
            }
        }

        return $out;
    }
}
