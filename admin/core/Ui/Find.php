<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Database\Database;
use Cms\Helpers\Url;
use PDO;

/**
 * FIND ANYTHING BY ITS NAME, from the top bar: a person knows what they want
 * by its name, an event, a page, a setting, rather than by its type or the
 * screen it is on, and each list searches its own type alone.
 *
 * What the account may open, and nothing else:
 *   screens  the admin's own, as the account's column names them
 *            (`AdminMenu::sidebarSpec()`), so a screen it would be turned
 *            away from is never offered, and a site's arranged column
 *            (`Site\Column`) names them in its own words
 *   entries  of every type, by title; an author's own alone, as
 *            `Auth::canChange()` lets an author change only theirs
 *   pages    by title, for whoever opens Pages
 *   terms    by name, for an editor and up, who edit them
 *   settings each section of each screen of settings, and of one's own
 *            account, by its heading, a setting in it or another word for it
 *            (`SettingsSections`), opened at that section
 * each with its kind, an entry's its type's name, best first: a name that is
 * what was typed, then one that starts with it, then one with a word that does,
 * then the rest, then a setting found by another word for it, and last a phrase
 * of Settings → Site text: "password" is where passwords are set, before the
 * label a visitor reads over the box. A screen's name is its own without its
 * group's, and it comes before anything else that fits as well:
 * "email" is Settings › Email first, and then what each screen has of that name.
 */
final class Find
{
    /** The most a search offers. */
    public const LIMIT = 12;

    /** What a phrase of Site text has added to its rank, so that every other row comes before it. */
    private const PHRASE = 5;

    /** What a search needs before it looks. */
    public const MIN = 2;

    /**
     * What the signed-in account may open whose name holds `$q`, best first.
     *
     * @return list<array{name: string, kind: string, href: string}>
     */
    public static function results(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < self::MIN || !Auth::check()) {
            return [];
        }
        $rows  = self::column();
        $found = [...self::screens($q, $rows), ...self::entries($q), ...self::pages($q), ...self::terms($q), ...self::settings($q, $rows)];
        foreach ($found as $i => $row) {
            $found[$i]['rank'] = $row['rank'] ?? self::rank($row['name'], $q);
            $found[$i]['at']   = $i;
        }
        usort($found, static fn (array $a, array $b): int => [$a['rank'], $a['at']] <=> [$b['rank'], $b['at']]);

        return array_map(static fn (array $r): array => ['name' => $r['name'], 'kind' => $r['kind'], 'href' => $r['href']],
            array_slice($found, 0, self::LIMIT));
    }

    /** 0 when the name is `$q`, 1 when it starts with it, 2 when a word of it does, 3 when it holds it elsewhere. */
    private static function rank(string $name, string $q): int
    {
        $name = mb_strtolower($name);
        $q    = mb_strtolower($q);

        return match (true) {
            $name === $q                                                              => 0,
            str_starts_with($name, $q)                                                => 1,
            preg_match('/(?:^|[\s\p{P}])' . preg_quote($q, '/') . '/u', $name) === 1 => 2,
            default                                                                   => 3,
        };
    }

    /**
     * The rows of the account's column, each once, by where it leads: a row in
     * a group by the group and the row ("Settings › Words").
     *
     * @return array<string, string>  href => what the column calls it
     */
    private static function column(): array
    {
        $out = [];
        // A ROW THE COLUMN'S ARRANGEMENT HIDES IS STILL FOUND (`ColumnArrangement`).
        foreach ((array) (AdminMenu::sidebarSpec('/admin/find', true)['nav'] ?? []) as $section) {
            $group = (string) ($section['label'] ?? '');
            foreach ((array) ($section['items'] ?? []) as $item) {
                $label = (string) ($item['full'] ?? $item['label'] ?? '');
                $name  = $group !== '' && $group !== $label && !str_contains($label, $group) ? $group . ' › ' . $label : $label;
                $href  = (string) ($item['href'] ?? '');
                if ($href !== '') {
                    $out[$href] ??= $name;
                }
            }
        }

        return $out;
    }

    /**
     * The admin's own screens as the account's column names them.
     *
     * @param array<string, string> $rows  `column()`
     * @return list<array{name: string, kind: string, href: string, rank: int}>
     */
    private static function screens(string $q, array $rows): array
    {
        $out = [];
        foreach ($rows as $href => $name) {
            if (mb_stripos($name, $q) !== false) {
                $parts = explode(' › ', $name);
                $own   = end($parts);
                $out[] = ['name' => $name, 'kind' => 'Screen', 'href' => $href,
                          'rank' => mb_stripos($own, $q) !== false ? self::rank($own, $q) : 2];
            }
        }

        return $out;
    }

    /**
     * The sections of the screens of settings the account may open, and of its
     * own account (`SettingsSections`): one row for each that has the words,
     * by its heading, else by the setting in it that does, else, last of all,
     * by another word people have for it. A phrase of the site's comes after
     * whatever else fits. Its kind is the screen it is on, and a setting's the
     * section too.
     *
     * @param array<string, string> $rows  `column()`
     * @return list<array{name: string, kind: string, href: string, rank: int}>
     */
    private static function settings(string $q, array $rows): array
    {
        $at = [];
        foreach ($rows as $href => $name) {
            $at[AdminMenu::pathOf((string) parse_url($href, PHP_URL_PATH))] ??= $name;
        }
        $out = [];
        foreach (SettingsSections::all($at) as $section) {
            $name = null;
            $rank = 4;
            if (mb_stripos($section['title'], $q) !== false) {
                $name = $section['title'];
                $rank = self::rank($name, $q);
            } else {
                foreach ($section['settings'] as $setting) {
                    if (mb_stripos($setting, $q) !== false && self::rank($setting, $q) < $rank) {
                        $name = $setting;
                        $rank = self::rank($setting, $q);
                    }
                }
                if ($name === null && mb_stripos(' ' . $section['words'], ' ' . $q) !== false) {
                    $name = $section['title'];
                }
            }
            if ($name !== null) {
                $out[] = ['name' => $name, 'kind' => $section['screen'] . (in_array($section['title'], [$name, $section['screen']], true) ? '' : ' › ' . $section['title']),
                          'href' => isset($section['each']) && $name !== $section['title'] ? $section['each'] . rawurlencode($name) : $section['href'], 'rank' => $rank + (isset($section['each']) ? self::PHRASE : 0)];
            }
        }

        return $out;
    }

    /**
     * Entries of every registered type by title, those an author may change
     * alone for an author (`Auth::canChange()`), each named by its type.
     *
     * @return list<array{name: string, kind: string, href: string}>
     */
    private static function entries(string $q): array
    {
        $types = Registry::all();
        if ($types === []) {
            return [];
        }
        $keys   = array_keys($types);
        $params = array_merge([self::like($q)], array_map('strval', $keys));
        $mine   = '';
        if (!Auth::hasRole('editor')) {
            $mine     = ' AND author_id = ?';
            $params[] = (int) (Auth::user()['id'] ?? 0);
        }
        $stmt = Database::getInstance()->prepare(
            "SELECT id, post_type, title FROM posts
              WHERE title LIKE ? ESCAPE '!' AND status <> 'trash'
                AND post_type IN (" . implode(', ', array_fill(0, count($keys), '?')) . ")$mine
           ORDER BY updated_at DESC, id DESC LIMIT " . (self::LIMIT * 2)
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $type  = $types[(string) $row['post_type']] ?? null;
            if ($type === null) {
                continue;
            }
            $out[] = ['name' => (string) $row['title'], 'kind' => (string) $type['label_single'],
                      'href' => Url::admin(trim((string) $type['admin_slug'], '/') . '/' . (int) $row['id'] . '/edit')];
        }

        return $out;
    }

    /**
     * Pages by title, for whoever opens Pages (`AdminMenu::admits('pages')`).
     *
     * @return list<array{name: string, kind: string, href: string}>
     */
    private static function pages(string $q): array
    {
        if (!AdminMenu::admits('pages')) {
            return [];
        }
        $stmt = Database::getInstance()->prepare(
            "SELECT id, title FROM pages WHERE title LIKE ? ESCAPE '!' AND status <> 'trash' ORDER BY updated_at DESC, id DESC LIMIT " . self::LIMIT
        );
        $stmt->execute([self::like($q)]);

        return array_map(static fn (array $row): array => ['name' => (string) $row['title'], 'kind' => 'Page',
            'href' => Url::admin('pages/' . (int) $row['id'] . '/edit')], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Terms by name, of every registered taxonomy, for an editor and up, whose
     * the terms screens are; each named by its taxonomy.
     *
     * @return list<array{name: string, kind: string, href: string}>
     */
    private static function terms(string $q): array
    {
        $taxonomies = TaxonomyRegistry::all();
        if (!Auth::hasRole('editor') || $taxonomies === []) {
            return [];
        }
        $keys = array_keys($taxonomies);
        $stmt = Database::getInstance()->prepare(
            "SELECT id, taxonomy_key, name FROM terms WHERE name LIKE ? ESCAPE '!'
                AND taxonomy_key IN (" . implode(', ', array_fill(0, count($keys), '?')) . ")
           ORDER BY name ASC LIMIT " . self::LIMIT
        );
        $stmt->execute(array_merge([self::like($q)], array_map('strval', $keys)));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tax   = $taxonomies[(string) $row['taxonomy_key']];
            $out[] = ['name' => (string) $row['name'], 'kind' => (string) $tax['label_single'],
                      'href' => Url::admin('taxonomies/' . trim((string) $tax['admin_slug'], '/') . '/terms/' . (int) $row['id'] . '/edit')];
        }

        return $out;
    }

    /** `%q%` for LIKE, its own % and _ taken as typed. */
    private static function like(string $q): string
    {
        return '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
}
