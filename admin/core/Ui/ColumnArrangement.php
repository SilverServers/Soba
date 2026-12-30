<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\Helpers\Modules;
use Cms\Models\Option;

/**
 * THE COLUMN AS A SITE'S ADMINISTRATOR ARRANGES IT, on Appearance → Admin
 * menu (`Controllers\Admin\ColumnController`), kept in the database
 * (`options.admin_menu`), so a backup and Settings export carry it and no
 * update touches it.
 *
 * One arrangement for everyone, and one of a role's own for any role given
 * one; a role with none of its own has everyone's, and with neither the
 * column is the CMS's own (`AdminMenu::ownSections()`), exactly as it is with
 * nothing saved. A site with admin/config/admin-menu.php (`Site\Column`) has
 * that file's column, whatever is saved here.
 *
 * AN ARRANGEMENT IS THE COLUMN AS A FLAT LIST, in the order drawn, as the
 * Menus screen keeps a menu: a heading starts a group that opens, the rows
 * after it at depth 1 are its rows, and a row at depth 0 is a row of its own
 * at the top level. Each row is one of the CMS's (`AdminMenu::catalogue()`),
 * by its id, with a label of the site's or null for its own, and hidden or
 * not; each heading is one of the CMS's groups by its key, or one the site
 * added (`h-1`, `h-2` …), with a label of the site's or null for its own.
 * A row or a heading may carry a mark the site chose (`icon`, one of the
 * CMS's own marks, `Icons::all()`), kept only when chosen: with none it wears
 * its own, so an arrangement saved before a mark could be chosen draws as it did.
 * Besides, which types + New offers and which count tiles the dashboard
 * shows, each by what is left out, so a type made later is offered and
 * counted.
 *
 * WHAT IS NEW SINCE IT WAS SAVED keeps its place: every row and group the
 * column had then is listed (`known`), and one it did not have, a screen a
 * later update adds or a type made since, is put where the CMS puts it
 * (`merged()`) and marked new on the editor. So an arrangement never loses or
 * hides what came after it.
 *
 * HIDING ONLY HIDES THE ROW: the screen keeps its address and its door, and
 * Find still finds it. A role still sees only the rows it may open.
 */
final class ColumnArrangement
{
    /** Where the arrangements are kept. */
    public const OPTION = 'admin_menu';

    /** The longest label a row or a heading takes. */
    public const LABEL_MAX = 60;

    /** The row that is always first and always shown: the way back is never hidden. */
    public const FIRST = 'dashboard';

    /** What + New offers besides the types, and the dashboard's tile besides theirs. */
    public const PAGE = 'page';

    /** @var array{everyone: ?array<string, mixed>, roles: array<string, array<string, mixed>>}|null read once a request */
    private static ?array $stored = null;

    /**
     * Every arrangement saved: everyone's, or null, and each role's own.
     *
     * @return array{everyone: ?array<string, mixed>, roles: array<string, array<string, mixed>>}
     */
    public static function stored(): array
    {
        if (self::$stored !== null) {
            return self::$stored;
        }
        $raw     = (string) Option::get(self::OPTION, '');
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        $roles   = [];
        foreach ((array) (is_array($decoded) ? ($decoded['roles'] ?? []) : []) as $role => $arrangement) {
            if (is_string($role) && isset(Auth::ROLE_LEVELS[$role]) && is_array($arrangement) && self::isOne($arrangement)) {
                $roles[$role] = self::byNow($arrangement);
            }
        }
        $everyone = is_array($decoded) && is_array($decoded['everyone'] ?? null) && self::isOne($decoded['everyone']) ? self::byNow($decoded['everyone']) : null;

        return self::$stored = ['everyone' => $everyone, 'roles' => $roles];
    }

    /**
     * An arrangement saved when some of the CMS's screens had other addresses,
     * by the ones they have now (`AdminMenu::screenNow()`). Several rows that
     * became one are one, where the first of them stood, shown if any of them
     * was; the label and the mark a person gave an old one go, since they
     * named less than the new one holds.
     *
     * @param array<string, mixed> $arrangement
     * @return array<string, mixed>
     */
    private static function byNow(array $arrangement): array
    {
        $now   = static fn (string $id): string => str_starts_with($id, 'screen:') ? 'screen:' . AdminMenu::screenNow(substr($id, strlen('screen:'))) : $id;
        $items = [];
        $moved = [];   // the row it is now => where it stands in $items
        foreach ((array) ($arrangement['items'] ?? []) as $item) {
            $was = is_array($item) && is_string($item['row'] ?? null) ? $item['row'] : null;
            if ($was === null || $now($was) === $was) {
                $items[] = $item;
                continue;
            }
            $id = $now($was);
            if (isset($moved[$id])) {
                $items[$moved[$id]]['hidden'] = $items[$moved[$id]]['hidden'] && !empty($item['hidden']);
                continue;
            }
            $moved[$id] = count($items);
            $items[]    = ['row' => $id, 'hidden' => !empty($item['hidden']), 'depth' => (int) ($item['depth'] ?? 0)];
        }
        $arrangement['items'] = $items;
        if (isset($arrangement['known'])) {
            $arrangement['known'] = array_values(array_unique(array_map($now, array_map('strval', (array) $arrangement['known']))));
        }

        return $arrangement;
    }

    /**
     * Keep everyone's arrangement (`$for` 'everyone') or a role's own, or
     * take it away with null.
     *
     * @param array<string, mixed>|null $arrangement
     */
    public static function put(string $for, ?array $arrangement): void
    {
        $stored = self::stored();
        if ($for === 'everyone') {
            $stored['everyone'] = $arrangement;
        } elseif (isset(Auth::ROLE_LEVELS[$for])) {
            if ($arrangement === null) {
                unset($stored['roles'][$for]);
            } else {
                $stored['roles'][$for] = $arrangement;
            }
        }
        Option::set(self::OPTION, $stored['everyone'] === null && $stored['roles'] === []
            ? null
            : json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        self::$stored = null;
    }

    /** Forget what was read this request: after a save, or a test. */
    public static function reset(): void
    {
        self::$stored = null;
    }

    /**
     * The arrangement a role's column is drawn from: its own, else
     * everyone's, else null for the CMS's own column. None while
     * admin/config/admin-menu.php is in charge (`Site\Column`).
     *
     * @return array<string, mixed>|null
     */
    public static function forRole(?string $role): ?array
    {
        if ($role === null || \Cms\Site\Column::rows() !== null) {
            return null;
        }
        $stored = self::stored();

        return $stored['roles'][$role] ?? $stored['everyone'];
    }

    /** Does + New offer this type (its key) or a page (`PAGE`) to an account of `$role`? */
    public static function offersNew(?string $role, string $key): bool
    {
        $arrangement = self::forRole($role);

        return $arrangement === null || !in_array($key, (array) ($arrangement['new_off'] ?? []), true);
    }

    /** Does the dashboard show this type's count tile (its key), or Pages' (`PAGE`), to an account of `$role`? */
    public static function showsTile(?string $role, string $key): bool
    {
        $arrangement = self::forRole($role);

        return $arrangement === null || !in_array($key, (array) ($arrangement['tiles_off'] ?? []), true);
    }

    /**
     * What + New and the dashboard's counts can offer: each type by its key
     * and label, then Pages when the pages module is on.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        $out = [];
        foreach (Registry::all() as $key => $type) {
            $out[(string) $key] = (string) $type['label'];
        }
        if (Modules::enabled('pages')) {
            $out[self::PAGE] = 'Pages';
        }

        return $out;
    }

    // ----------------------------------------------------------------
    // The list
    // ----------------------------------------------------------------

    /**
     * The CMS's own column as a list (`catalogue()`): its lead rows at the
     * top level, then each group's heading and its rows.
     *
     * @param array{lead: list<array<string, mixed>>, groups: list<array<string, mixed>>} $catalogue
     * @return list<array<string, mixed>>
     */
    public static function defaultItems(array $catalogue): array
    {
        $items = [];
        foreach ($catalogue['lead'] as $row) {
            $items[] = self::rowItem((string) $row['id'], 0);
        }
        foreach ($catalogue['groups'] as $group) {
            $items[] = ['heading' => (string) $group['id'], 'label' => null, 'name' => (string) $group['label']];
            foreach ($group['rows'] as $row) {
                $items[] = self::rowItem((string) $row['id'], 1);
            }
        }

        return $items;
    }

    /**
     * Every row's and group's id the column has now, for `known`.
     *
     * @param array{lead: list<array<string, mixed>>, groups: list<array<string, mixed>>} $catalogue
     * @return list<string>
     */
    public static function ids(array $catalogue): array
    {
        $ids = array_map(static fn (array $r): string => (string) $r['id'], $catalogue['lead']);
        foreach ($catalogue['groups'] as $group) {
            $ids[] = 'group:' . $group['id'];
            foreach ($group['rows'] as $row) {
                $ids[] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * An arrangement's list against the column as it is now: a row the column
     * no longer has is dropped, and one it has that the arrangement never
     * knew, with a group it never knew, is put where the CMS puts it and
     * marked `new`. The first row is always first and shown.
     *
     * @param array<string, mixed> $arrangement
     * @param array{lead: list<array<string, mixed>>, groups: list<array<string, mixed>>} $catalogue
     * @return list<array<string, mixed>>
     */
    public static function merged(array $arrangement, array $catalogue): array
    {
        $rows   = [];   // id => [group id or null, default predecessor id or null]
        $groups = [];   // id => [label, default predecessor group id or null]
        $before = null;
        foreach ($catalogue['lead'] as $row) {
            $rows[(string) $row['id']] = [null, $before];
            $before = (string) $row['id'];
        }
        $beforeGroup = null;
        foreach ($catalogue['groups'] as $group) {
            $groups[(string) $group['id']] = [(string) $group['label'], $beforeGroup];
            $beforeGroup = (string) $group['id'];
            $before      = null;
            foreach ($group['rows'] as $row) {
                $rows[(string) $row['id']] = [(string) $group['id'], $before];
                $before = (string) $row['id'];
            }
        }
        $known = array_fill_keys(array_map('strval', (array) ($arrangement['known'] ?? [])), true);

        // WHAT IT KEEPS: rows the column still has, once each, and its
        // headings, a group of the CMS's that is gone keeping its place under
        // the words it was saved with.
        $items = [];
        $seen  = [];
        foreach ((array) ($arrangement['items'] ?? []) as $item) {
            if (isset($item['heading'])) {
                $id = (string) $item['heading'];
                if (isset($seen['group:' . $id])) {
                    continue;
                }
                $seen['group:' . $id] = true;
                $items[] = ['heading' => $id, 'label' => $item['label'] ?? null,
                            'name' => $groups[$id][0] ?? (string) ($item['name'] ?? $item['label'] ?? $id)] + self::mark($item);
            } elseif (isset($item['row'], $rows[(string) $item['row']]) && !isset($seen[(string) $item['row']])) {
                $seen[(string) $item['row']] = true;
                $items[] = ['row' => (string) $item['row'], 'label' => $item['label'] ?? null,
                            'hidden' => !empty($item['hidden']), 'depth' => (int) ($item['depth'] ?? 0) === 1 ? 1 : 0] + self::mark($item);
            }
        }

        // WHAT CAME SINCE, in the CMS's order, each where the CMS puts it.
        foreach ($rows as $id => [$group, $predecessor]) {
            if (isset($seen[$id]) || isset($known[$id])) {
                continue;
            }
            $seen[$id] = true;
            $new       = self::rowItem($id, 0) + ['new' => true];
            if ($group === null) {
                $at = self::after($items, $predecessor, 0) ?? self::topEnd($items);
            } elseif (self::headingAt($items, $group) !== null) {
                $new['depth'] = 1;
                $at = self::after($items, $predecessor, 1, $group) ?? self::groupEnd($items, $group);
            } elseif (isset($known['group:' . $group])) {
                // ITS GROUP WAS TAKEN AWAY HERE: at the top level, after the top rows.
                $at = self::topEnd($items);
            } else {
                // A GROUP THAT IS NEW TOO: after the nearest group before it in
                // the CMS's order that the list has, else at the end.
                $seen['group:' . $group] = true;
                $after = $groups[$group][1];
                while ($after !== null && self::headingAt($items, $after) === null) {
                    $after = $groups[$after][1];
                }
                $at = $after !== null ? self::groupEnd($items, $after) : count($items);
                array_splice($items, $at, 0, [['heading' => $group, 'label' => null, 'name' => $groups[$group][0], 'new' => true]]);
                $at++;
                $new['depth'] = 1;
            }
            array_splice($items, $at, 0, [$new]);
        }

        // THE WAY BACK, first and shown.
        foreach ($items as $i => $item) {
            if (($item['row'] ?? '') === self::FIRST) {
                array_splice($items, $i, 1);
                array_unshift($items, ['row' => self::FIRST, 'label' => $item['label'], 'hidden' => false, 'depth' => 0] + self::mark($item) + (isset($item['new']) ? ['new' => true] : []));
                break;
            }
        }

        // A ROW IS UNDER A HEADING only straight after it or after another
        // row under it: one after a row at the top level is at the top level
        // too, as the editor's list draws it (`column-editor.js`).
        $under = false;
        foreach ($items as $i => $item) {
            if (isset($item['heading'])) {
                $under = true;
                continue;
            }
            if ($item['depth'] === 1 && !$under) {
                $items[$i]['depth'] = 0;
            }
            $under = $items[$i]['depth'] === 1;
        }

        return $items;
    }

    /**
     * What the editor posted, as an arrangement: its list read against the
     * column as it is now (each row one the column has, once; a heading one
     * of the CMS's groups or the site's own; a label trimmed and cut to
     * `LABEL_MAX`, blank for the row's own; a mark one of the CMS's own marks,
     * else none), and + New's and the counts'
     * choices as what they leave out.
     *
     * @param array<string, mixed> $catalogue
     * @param list<string> $newOn  the types (and `PAGE`) + New offers
     * @param list<string> $tilesOn the types (and `PAGE`) the counts show
     * @return array<string, mixed>
     */
    public static function fromPost(string $json, array $catalogue, array $newOn, array $tilesOn): array
    {
        $posted = json_decode($json, true);
        $items  = [];
        $own    = 0;
        foreach (is_array($posted) ? $posted : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['heading']) && is_string($item['heading'])) {
                $id = $item['heading'];
                if (preg_match('/^h-(\d{1,4})$/', $id, $m) === 1) {
                    $own = max($own, (int) $m[1]);
                    $label = self::label($item['label'] ?? null);
                    if ($label === null) {
                        continue;   // A HEADING OF THE SITE'S NEEDS ITS WORDS: none, and its rows join the one before.
                    }
                    $items[] = ['heading' => $id, 'label' => $label, 'name' => $label] + self::mark($item);
                    continue;
                }
                $items[] = ['heading' => $id, 'label' => self::label($item['label'] ?? null), 'name' => ''] + self::mark($item);
                continue;
            }
            if (isset($item['row']) && is_string($item['row'])) {
                $items[] = ['row' => $item['row'], 'label' => self::label($item['label'] ?? null),
                            'hidden' => !empty($item['hidden']), 'depth' => (int) ($item['depth'] ?? 0) === 1 ? 1 : 0] + self::mark($item);
            }
        }
        // Read back through `merged()`, so what is not one of the column's goes
        // and the first row is first; `known` is the column now, so nothing
        // posted is new afterwards.
        $known       = self::ids($catalogue);
        $arrangement = ['items' => $items, 'known' => $known];
        $items       = array_map(static function (array $i): array { unset($i['new']); return $i; }, self::merged($arrangement, $catalogue));
        // A heading of the CMS's posted under a key it does not have is
        // dropped, as `merged()` keeps one only by the words it was saved with.
        $groupIds = array_map(static fn (array $g): string => (string) $g['id'], $catalogue['groups']);
        $items    = array_values(array_filter($items, static fn (array $i): bool => !isset($i['heading'])
            || preg_match('/^h-\d{1,4}$/', (string) $i['heading']) === 1 || in_array($i['heading'], $groupIds, true)));

        $choices = array_keys(self::choices());

        return [
            'items'     => $items,
            'known'     => $known,
            'new_off'   => array_values(array_diff($choices, $newOn)),
            'tiles_off' => array_values(array_diff($choices, $tilesOn)),
        ];
    }

    /**
     * One of the CMS's headings put back as the CMS draws it: its own words
     * and mark, and its own rows, each where the CMS puts it in it, shown,
     * under its own label and mark, taken from wherever they had been moved. A row of another group
     * moved into it goes back to its own group, or to the top level when that
     * group is not in the list.
     *
     * @param list<array<string, mixed>> $items
     * @param array{lead: list<array<string, mixed>>, groups: list<array<string, mixed>>} $catalogue
     * @return list<array<string, mixed>>
     */
    public static function putBack(array $items, string $group, array $catalogue): array
    {
        $own   = null;
        $home  = [];
        foreach ($catalogue['groups'] as $g) {
            foreach ($g['rows'] as $row) {
                $home[(string) $row['id']] = (string) $g['id'];
            }
            if ((string) $g['id'] === $group) {
                $own = array_map(static fn (array $r): string => (string) $r['id'], $g['rows']);
            }
        }
        if ($own === null || self::headingAt($items, $group) === null) {
            return $items;
        }

        // Out of the list: its own rows, wherever they are, and anything else under it.
        $strays = [];
        $out    = [];
        $under  = null;
        foreach ($items as $item) {
            if (isset($item['heading'])) {
                $under = (string) $item['heading'];
                $out[] = $item['heading'] === $group ? ['heading' => $group, 'label' => null, 'name' => (string) ($item['name'] ?? '')] : $item;
                continue;
            }
            if (in_array($item['row'], $own, true)) {
                continue;
            }
            if ($under === $group && (int) $item['depth'] === 1) {
                $strays[] = $item;
                continue;
            }
            $out[] = $item;
        }
        // Its own, in the CMS's order, under it.
        $at = self::headingAt($out, $group) + 1;
        array_splice($out, $at, 0, array_map(static fn (string $id): array => self::rowItem($id, 1), $own));
        // A stray to its own group's end, or to the top level.
        foreach ($strays as $stray) {
            $its = $home[$stray['row']] ?? null;
            if ($its !== null && self::headingAt($out, $its) !== null) {
                array_splice($out, self::groupEnd($out, $its), 0, [$stray]);
            } else {
                $stray['depth'] = 0;
                array_splice($out, self::topEnd($out), 0, [$stray]);
            }
        }

        return $out;
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /** @return array{row: string, label: null, hidden: false, depth: int} */
    private static function rowItem(string $id, int $depth): array
    {
        return ['row' => $id, 'label' => null, 'hidden' => false, 'depth' => $depth];
    }

    /** A label as kept: trimmed, at most `LABEL_MAX`, or null for the thing's own. */
    private static function label(mixed $label): ?string
    {
        $label = is_string($label) ? trim((string) preg_replace('/\s+/u', ' ', $label)) : '';

        return $label === '' ? null : mb_substr($label, 0, self::LABEL_MAX);
    }

    /**
     * A mark as kept: `['icon' => slug]` for one of the CMS's own marks, the
     * set the Menus screen offers (`Icons::all()`), else nothing, for the
     * thing's own; a slug not in the set, never one or taken out by an
     * update, is its own mark again.
     *
     * @param array<string, mixed> $item
     * @return array{icon?: string}
     */
    private static function mark(array $item): array
    {
        $icon = $item['icon'] ?? null;

        return is_string($icon) && in_array($icon, Icons::all(), true) ? ['icon' => $icon] : [];
    }

    /** Is this an arrangement as kept: a list of items? */
    private static function isOne(array $arrangement): bool
    {
        return is_array($arrangement['items'] ?? null) && array_is_list($arrangement['items']);
    }

    /** Where a heading is in the list, or null. */
    private static function headingAt(array $items, string $group): ?int
    {
        foreach ($items as $i => $item) {
            if (($item['heading'] ?? null) === $group) {
                return $i;
            }
        }

        return null;
    }

    /** Where a group's rows end: the index after its last row at depth 1. */
    private static function groupEnd(array $items, string $group): int
    {
        $at = (int) self::headingAt($items, $group) + 1;
        while ($at < count($items) && !isset($items[$at]['heading']) && (int) $items[$at]['depth'] === 1) {
            $at++;
        }

        return $at;
    }

    /** Where the top rows end: the index of the first heading, or the end. */
    private static function topEnd(array $items): int
    {
        foreach ($items as $i => $item) {
            if (isset($item['heading'])) {
                return $i;
            }
        }

        return count($items);
    }

    /**
     * The index just after a row, when it is in the list at this depth (and,
     * at depth 1, under this group), else null.
     */
    private static function after(array $items, ?string $row, int $depth, ?string $group = null): ?int
    {
        if ($row === null) {
            return $depth === 1 && $group !== null ? (int) self::headingAt($items, $group) + 1 : null;
        }
        $under = null;
        foreach ($items as $i => $item) {
            if (isset($item['heading'])) {
                $under = (string) $item['heading'];
                continue;
            }
            if ($item['row'] === $row && (int) $item['depth'] === $depth && ($depth === 0 || $under === $group)) {
                return $i + 1;
            }
        }

        return null;
    }
}
