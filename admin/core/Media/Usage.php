<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Database\Database;
use Cms\Helpers\Places;
use Cms\Helpers\Url;
use Cms\Models\Media;
use Cms\Site\SettingsPages;
use Cms\Ui\AdminMenu;
use PDO;

/**
 * WHERE A LIBRARY FILE IS USED, said before it is deleted: each place that
 * shows it or links to it, named as the admin names it, and linked to the
 * screen that holds it for whoever may open that screen.
 *
 * By its id: an entry's or a page's featured image, an entry's sharing
 * image, a picture, file or gallery field's value (a repeater's cells too)
 * on an entry, a term or a site's settings page, a gallery's picture or a
 * picture's thumbnail in it, a product option's picture, a picture place,
 * the logos on Settings → Branding, the images on Settings → SEO, and a menu
 * item drawn as a logo. By its address: the text of a page, an entry, a
 * term or a gallery, a field's text, a settings page's, a form and a menu
 * item, where `/uploads/<its file>`, a smaller width of it, `/files/<id>` or
 * a site file's own path is written (the places a rename rewrites,
 * `Rename::STORES`). An earlier revision and a redirect are history, not
 * use, and are left out.
 *
 * Each place once, in that order; an entry or a page in the trash says so.
 */
final class Usage
{
    /** A field type whose value is a library file's id, or holds some. */
    private const PICTURE_TYPES = ['image', 'file'];

    /**
     * @return list<array{name: string, kind: string, href: string}>
     */
    public static function of(int $id): array
    {
        $file = Media::find($id);
        if ($file === null) {
            return [];
        }
        $places = [];
        $pdo    = Database::getInstance();

        // ── ENTRIES AND PAGES, by their featured image ──────────────────────
        self::rows($pdo, 'SELECT id FROM posts WHERE featured_image_id = ?', [$id], static function (array $r) use (&$places): void {
            self::entry((int) $r['id'], $places);
        });
        self::rows($pdo, 'SELECT id FROM pages WHERE featured_image_id = ?', [$id], static function (array $r) use (&$places): void {
            self::page((int) $r['id'], $places);
        });

        // ── A FIELD'S VALUE, on an entry, a term or a settings page ────────
        [$single, $many, $tables] = self::fieldKeys();
        $holds = static function (string $key, string $value) use ($id, $single, $many, $tables): bool {
            if (isset($single[$key])) {
                return trim($value) === (string) $id;
            }
            if (isset($many[$key])) {
                foreach ((array) json_decode($value, true) as $item) {
                    if (is_array($item) && (int) ($item['id'] ?? 0) === $id) {
                        return true;
                    }
                }
            }
            foreach ($tables[$key] ?? [] as $sub) {
                foreach ((array) json_decode($value, true) as $row) {
                    if (is_array($row) && trim((string) ($row[$sub] ?? '')) === (string) $id) {
                        return true;
                    }
                }
            }
            return false;
        };
        $keys = array_keys($single + $many + $tables);
        if ($keys !== []) {
            $in = implode(', ', array_fill(0, count($keys), '?'));
            self::rows($pdo, "SELECT post_id, meta_key, meta_value FROM post_meta WHERE meta_key IN ($in) AND meta_value LIKE ?",
                [...$keys, '%' . $id . '%'], static function (array $r) use (&$places, $holds): void {
                    if ($holds((string) $r['meta_key'], (string) $r['meta_value'])) {
                        self::entry((int) $r['post_id'], $places);
                    }
                });
            self::rows($pdo, "SELECT term_id, meta_key, meta_value FROM term_meta WHERE meta_key IN ($in) AND meta_value LIKE ?",
                [...$keys, '%' . $id . '%'], static function (array $r) use (&$places, $holds): void {
                    if ($holds((string) $r['meta_key'], (string) $r['meta_value'])) {
                        self::term((int) $r['term_id'], $places);
                    }
                });
        }
        // AN ENTRY'S SHARING IMAGE (`_og_image`).
        self::rows($pdo, "SELECT post_id FROM post_meta WHERE meta_key = '_og_image' AND meta_value = ?", [(string) $id],
            static function (array $r) use (&$places): void {
                self::entry((int) $r['post_id'], $places);
            });
        // A SETTINGS PAGE'S FIELD (`settings.{page}.{key}`, or `@{lang}` after it).
        self::rows($pdo, "SELECT option_key, option_value FROM options WHERE option_key LIKE 'settings.%' AND option_value LIKE ?",
            ['%' . $id . '%'], static function (array $r) use (&$places, $holds): void {
                if (preg_match('/^settings\.([a-z0-9][a-z0-9-]*)\.([^@]+)(?:@.*)?$/', (string) $r['option_key'], $m) === 1
                    && $holds($m[2], (string) $r['option_value'])) {
                    self::settingsPage($m[1], $places);
                }
            });

        // ── GALLERIES, PRODUCT OPTIONS, PLACES, SETTINGS AND MENUS ─────────
        self::rows($pdo, 'SELECT DISTINCT gallery_id FROM gallery_items WHERE attachment_id = ? OR thumb_attachment_id = ?', [$id, $id],
            static function (array $r) use (&$places): void {
                self::gallery((int) $r['gallery_id'], $places);
            });
        self::rows($pdo, 'SELECT DISTINCT post_id FROM product_variations WHERE image_id = ?', [$id], static function (array $r) use (&$places): void {
            self::entry((int) $r['post_id'], $places);
        });
        self::rows($pdo, "SELECT option_key FROM options WHERE option_key LIKE 'picture!_place!_%' ESCAPE '!' AND option_value = ? ORDER BY option_key", [(string) $id],
            static function (array $r) use (&$places): void {
                $place = Places::find(substr((string) $r['option_key'], strlen('picture_place_')));
                self::add($places, $place !== null ? (string) $place['name'] : substr((string) $r['option_key'], strlen('picture_place_')),
                    'Picture place', AdminMenu::admits('picture-places') ? Url::admin('picture-places') : '');
            });
        self::rows($pdo, "SELECT option_key FROM options WHERE option_key IN ('branding_logo_light', 'branding_logo_dark') AND option_value = ?",
            [(string) $id], static function (array $r) use (&$places): void {
                self::add($places, 'Branding', 'Settings', AdminMenu::admits('settings/branding') ? Url::admin('settings/branding') : '');
            });
        self::rows($pdo, "SELECT option_key FROM options WHERE option_key IN ('seo_og_image', 'seo_org_logo') AND option_value = ?",
            [(string) $id], static function (array $r) use (&$places): void {
                self::add($places, 'SEO', 'Settings', AdminMenu::admits('settings/seo') ? Url::admin('settings/seo') : '');
            });
        self::rows($pdo, "SELECT DISTINCT menu_id FROM menu_items WHERE settings LIKE ?", ['%"replace_logo"%'],
            static function (array $r) use (&$places, $pdo, $id): void {
                $items = $pdo->prepare('SELECT settings FROM menu_items WHERE menu_id = ?');
                $items->execute([(int) $r['menu_id']]);
                foreach ($items->fetchAll(PDO::FETCH_COLUMN) as $settings) {
                    $set = json_decode((string) $settings, true);
                    if (is_array($set) && (string) ($set['replace_type'] ?? '') === 'logo' && (int) ($set['replace_logo'] ?? 0) === $id) {
                        self::menu((int) $r['menu_id'], $places);
                        return;
                    }
                }
            });

        // ── ITS ADDRESS, written in text ───────────────────────────────────
        $addresses = self::addresses($file);
        if ($addresses !== []) {
            $written = static function (string $text) use ($addresses): bool {
                foreach ($addresses as $address) {
                    if (preg_match('~' . preg_quote($address, '~') . '(?![A-Za-z0-9._-])~', $text) === 1) {
                        return true;
                    }
                }
                return false;
            };
            $where = [];
            $args  = [];
            foreach ($addresses as $address) {
                $where[] = '%s LIKE ?';
                $args[]  = '%' . addcslashes($address, '%_\\') . '%';
            }
            $like = static fn (string $column): string => '(' . implode(' OR ', array_map(static fn (string $w): string => sprintf($w, $column), $where)) . ')';
            self::rows($pdo, 'SELECT id, content FROM pages WHERE ' . $like('content'), $args, static function (array $r) use (&$places, $written): void {
                if ($written((string) $r['content'])) {
                    self::page((int) $r['id'], $places);
                }
            });
            self::rows($pdo, 'SELECT id, content, excerpt FROM posts WHERE ' . $like('content') . ' OR ' . $like('excerpt'), [...$args, ...$args],
                static function (array $r) use (&$places, $written): void {
                    if ($written((string) $r['content']) || $written((string) $r['excerpt'])) {
                        self::entry((int) $r['id'], $places);
                    }
                });
            self::rows($pdo, 'SELECT post_id, meta_value FROM post_meta WHERE ' . $like('meta_value'), $args, static function (array $r) use (&$places, $written): void {
                if ($written((string) $r['meta_value'])) {
                    self::entry((int) $r['post_id'], $places);
                }
            });
            self::rows($pdo, 'SELECT id, description FROM terms WHERE ' . $like('description'), $args, static function (array $r) use (&$places, $written): void {
                if ($written((string) $r['description'])) {
                    self::term((int) $r['id'], $places);
                }
            });
            self::rows($pdo, 'SELECT term_id, meta_value FROM term_meta WHERE ' . $like('meta_value'), $args, static function (array $r) use (&$places, $written): void {
                if ($written((string) $r['meta_value'])) {
                    self::term((int) $r['term_id'], $places);
                }
            });
            self::rows($pdo, 'SELECT id, description FROM galleries WHERE ' . $like('description'), $args, static function (array $r) use (&$places, $written): void {
                if ($written((string) $r['description'])) {
                    self::gallery((int) $r['id'], $places);
                }
            });
            self::rows($pdo, "SELECT option_key, option_value FROM options WHERE option_key LIKE 'settings.%' AND " . $like('option_value'), $args,
                static function (array $r) use (&$places, $written): void {
                    if ($written((string) $r['option_value']) && preg_match('/^settings\.([a-z0-9][a-z0-9-]*)\./', (string) $r['option_key'], $m) === 1) {
                        self::settingsPage($m[1], $places);
                    }
                });
            self::rows($pdo, 'SELECT id, title, fields, settings FROM forms WHERE ' . $like('fields') . ' OR ' . $like('settings'), [...$args, ...$args],
                static function (array $r) use (&$places, $written): void {
                    if ($written((string) $r['fields']) || $written((string) $r['settings'])) {
                        self::add($places, (string) $r['title'], 'Form', AdminMenu::admits('forms/edit') ? Url::admin('forms/' . (int) $r['id'] . '/edit') : '');
                    }
                });
            self::rows($pdo, 'SELECT DISTINCT menu_id, url, settings FROM menu_items WHERE ' . $like('url') . ' OR ' . $like('settings'), [...$args, ...$args],
                static function (array $r) use (&$places, $written): void {
                    if ($written((string) $r['url']) || $written((string) $r['settings'])) {
                        self::menu((int) $r['menu_id'], $places);
                    }
                });
        }

        return array_values($places);
    }

    /**
     * IN WORDS, where a file is used: "It is used on About (Page) and Team
     * portraits (Gallery)." Empty for none.
     *
     * @param list<array{name: string, kind: string, href: string}> $places
     */
    public static function said(array $places): string
    {
        if ($places === []) {
            return '';
        }
        $named = array_map(static fn (array $p): string => $p['name'] . ' (' . $p['kind'] . ')', $places);
        $last  = array_pop($named);

        return 'It is used on ' . ($named === [] ? $last : implode(', ', $named) . ' and ' . $last) . '.';
    }

    /**
     * THE SAME, AS A DELETE'S QUESTION ENDS IT: "It is used on About (Page),
     * which loses it", or "…, which lose it" for several, with no stop, for
     * what follows. Empty for none.
     *
     * @param list<array{name: string, kind: string, href: string}> $places
     */
    public static function losing(array $places): string
    {
        $said = self::said($places);

        return $said === '' ? '' : substr($said, 0, -1) . (count($places) === 1 ? ', which loses it' : ', which lose it');
    }

    /**
     * The field keys whose values may hold a file's id: a picture or file
     * field's (the id itself), a gallery field's (its items' ids), and a
     * repeater's whose columns include a picture or file (those cells), from
     * every field group, of entries, terms and settings pages alike, and every
     * settings page's own fields.
     *
     * @return array{0: array<string, true>, 1: array<string, true>, 2: array<string, list<string>>}
     */
    private static function fieldKeys(): array
    {
        $single = $many = $tables = [];
        $take = static function (array $field) use (&$single, &$many, &$tables): void {
            $key  = (string) ($field['key'] ?? $field['field_key'] ?? '');
            $type = (string) ($field['type'] ?? $field['field_type'] ?? '');
            if ($key === '') {
                return;
            }
            if (in_array($type, self::PICTURE_TYPES, true)) {
                $single[$key] = true;
            } elseif ($type === 'gallery') {
                $many[$key] = true;
            } elseif ($type === 'repeater') {
                foreach ((array) ($field['sub_fields'] ?? []) as $sub) {
                    if (is_array($sub) && in_array((string) ($sub['type'] ?? ''), self::PICTURE_TYPES, true) && (string) ($sub['key'] ?? '') !== '') {
                        $tables[$key][] = (string) $sub['key'];
                    }
                }
            }
        };
        $rows = Database::getInstance()->query('SELECT field_key, field_type, settings FROM field_group_fields')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $settings = json_decode((string) ($row['settings'] ?? ''), true);
            $take(['key' => $row['field_key'], 'type' => $row['field_type'], 'sub_fields' => is_array($settings) ? ($settings['sub_fields'] ?? []) : []]);
        }
        foreach (array_keys(SettingsPages::all()) as $page) {
            foreach (SettingsPages::fields((string) $page) as $field) {
                if (is_array($field)) {
                    $take($field);
                }
            }
        }

        return [$single, $many, $tables];
    }

    /**
     * Each address the file is written at: its own in uploads/ and each
     * smaller width's, or, for a file the site already had, its own path;
     * and `/files/<id>`, where a private or members' file is served.
     *
     * @param array<string, mixed> $file
     * @return list<string>
     */
    private static function addresses(array $file): array
    {
        $out = ['/files/' . (int) $file['id']];
        if (Media::isSiteFile($file)) {
            $out[] = (string) $file['site_path'];
        } elseif (($file['visibility'] ?? 'public') === 'public' && (string) ($file['filename'] ?? '') !== '') {
            $out[] = '/uploads/' . $file['filename'];
            foreach (Sizes::of($file) as $size) {
                $name = basename((string) ($size['file'] ?? ''));
                if ($name !== '') {
                    $out[] = '/uploads/' . $name;
                }
            }
        }

        return array_values(array_unique(array_filter($out, static fn (string $a): bool => $a !== '' && $a !== '/')));
    }

    /** @param list<mixed> $args */
    private static function rows(PDO $pdo, string $sql, array $args, callable $each): void
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $each($row);
        }
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function add(array &$places, string $name, string $kind, string $href): void
    {
        $places[$kind . "\0" . $name . "\0" . $href] ??= ['name' => $name, 'kind' => $kind, 'href' => $href];
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function entry(int $id, array &$places): void
    {
        $stmt = Database::getInstance()->prepare('SELECT id, post_type, title, status, author_id FROM posts WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        $type = Registry::get((string) $row['post_type']);
        $name = (string) $row['title'] . ((string) $row['status'] === 'trash' ? ' (in the trash)' : '');
        self::add($places, $name, $type !== null ? (string) $type['label_single'] : 'Entry',
            $type !== null && Auth::canChange($row) ? Url::admin(trim((string) $type['admin_slug'], '/') . '/' . $id . '/edit') : '');
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function page(int $id, array &$places): void
    {
        $stmt = Database::getInstance()->prepare('SELECT id, title, status FROM pages WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            self::add($places, (string) $row['title'] . ((string) $row['status'] === 'trash' ? ' (in the trash)' : ''), 'Page',
                AdminMenu::admits('pages') ? Url::admin('pages/' . $id . '/edit') : '');
        }
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function term(int $id, array &$places): void
    {
        $stmt = Database::getInstance()->prepare('SELECT id, taxonomy_key, name FROM terms WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        $tax = TaxonomyRegistry::all()[(string) $row['taxonomy_key']] ?? null;
        self::add($places, (string) $row['name'], $tax !== null ? (string) $tax['label_single'] : 'Term',
            $tax !== null && Auth::hasRole('editor') ? Url::admin('taxonomies/' . trim((string) $tax['admin_slug'], '/') . '/terms/' . $id . '/edit') : '');
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function gallery(int $id, array &$places): void
    {
        $stmt = Database::getInstance()->prepare('SELECT id, title FROM galleries WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            self::add($places, (string) $row['title'], 'Gallery', AdminMenu::admits('galleries') ? Url::admin('galleries/' . $id . '/edit') : '');
        }
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function settingsPage(string $key, array &$places): void
    {
        $page = SettingsPages::get($key);
        if ($page !== null) {
            self::add($places, (string) $page['label'], 'Settings', Auth::hasRole((string) $page['role']) ? Url::admin('site-settings/' . $key) : '');
        }
    }

    /** @param array<string, array{name: string, kind: string, href: string}> $places */
    private static function menu(int $id, array &$places): void
    {
        $stmt = Database::getInstance()->prepare('SELECT id, name FROM menus WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            self::add($places, (string) $row['name'], 'Menu', AdminMenu::admits('appearance/menus') ? Url::admin('appearance/menus/' . $id . '/edit') : '');
        }
    }
}
