<?php

declare(strict_types=1);

namespace Cms\Ui;

/**
 * The admin's themes, and which one a page wears.
 *
 * THE CMS SHIPS FOUR (`SHIPPED`): Carton, the one in use until a site says
 * otherwise, ink chrome over paper pages with cream panels; Tuxedo; and
 * Midnight and Pearl, Tuxedo's full-dark and full-light versions
 * (`tokens/signature-styles.css`). A site adds its own as one stylesheet in
 * `www/site/admin-themes/<key>.css`, the site's folder, which no package ships
 * and no update touches. Nothing registers it: the file is the theme.
 *
 * EVERY THEME IS THE SITE'S TO CHANGE OR DELETE, the four included. A
 * stylesheet in the site's folder under one of their keys is the site's
 * version of that theme: it loads after the CMS's own, so what it sets wins
 * and the rest stays as shipped. One the site deleted is listed in the option
 * `admin_themes_removed` and is no longer a theme here until it is put back.
 * The one in use (`defaultKey()`) cannot be deleted, so a site always has one.
 *
 * A SITE'S THEME is written the way Tuxedo's blocks are: a
 * `:root[data-theme="<key>"]` block with the full set of tokens, and, for
 * chrome of its own, a block scoped to `.nav-top` and one to the sidebar
 * (`.nav-rail`, `.sb`, `.entity-rail-col`, `.nav-drawer`), each with the full
 * set Tuxedo's have. A comment line `Name: <name>` names it; without one it
 * is named after its file. Whether it is light or dark, and the three colours
 * the first-paint skeleton needs, are read from its own blocks, so there is
 * nothing to keep in step with them. `php admin/bin/admin-theme.php check
 * <file>` checks a new one.
 *
 * WHICH A SITE OFFERS (`offered()`): every one, Carton first, unless
 * config.php names them — `'admin_themes' => ['clientname', 'tuxedo']` —
 * when it is those, in that order.
 *
 * THE ONE IN USE (`defaultKey()`): the theme Settings → Admin themes names
 * (the option `admin_theme`) while the site offers it, else the first offered.
 *
 * WHO WEARS WHICH: a user's own choice (`users.theme_preset`, migration 006),
 * set on their account; the pages at the sign-in address wear the one
 * Settings → Branding names (`Branding::signInTheme()`). Anything else, or a
 * theme no longer there or no longer offered, is the one in use.
 *
 * `data-theme` and `data-radius` are two independent attributes on `<html>`,
 * and BOTH MUST BE SERVER-RENDERED: if JavaScript stamps them after load,
 * every navigation paints the default for a frame and then swaps.
 *
 * CORNERS (`CORNERS`): an account's own too, set beside its admin theme
 * (`users.radius_pref`, migration 037, NULL for Square). Square is `classic`;
 * Rounded is `modern`, which rounds every surface, control and floater, each
 * by its own tier (tokens-base.css). NO THEME NAMES CORNERS: a theme is its
 * colours and its logos, so an account that has not chosen is Square under
 * every theme, and so are the pages at the sign-in address, where nobody is
 * signed in. A `Corners:` line in a stylesheet is a note like any other.
 *
 * DESIGN-LINT: RAW-HEX-OK — this class IS the theme colour vocabulary. The
 * shipped themes' first-paint colours are declared here and mirrored by the
 * token sheet; a colour here is the source, not an invention.
 */
final class Theme
{
    /**
     * FLAT IS THE DEFAULT, for an account that has not chosen and for the
     * pages at the sign-in address. `classic` zeroes every tier, floaters
     * included.
     */
    public const DEFAULT_RADIUS = 'classic';

    /** The radius axis. Both values are legal on every theme. */
    public const RADII = ['modern', 'classic'];

    /** The corners an account may choose, by their names on its page: Square, the default, first. */
    public const CORNERS = ['classic' => 'Square', 'modern' => 'Rounded'];

    /** Where a site keeps its own admin themes, under its web root. */
    public const SITE_DIR = 'site/admin-themes';

    /**
     * The themes the CMS ships, by key, Carton first: a stylesheet of the
     * site's under one of these keys is the site's version of that theme.
     */
    public const SHIPPED = ['carton', 'tuxedo', 'midnight', 'pearl'];

    /** The option naming the theme in use: a theme's key, or absent for the first offered. */
    public const IN_USE_KEY = 'admin_theme';

    /** The option listing the shipped themes the site deleted: a JSON list of their keys. */
    public const REMOVED_KEY = 'admin_themes_removed';

    /** What a theme paints a button with where that is not its accent: at rest, and under the pointer. */
    public const SOLID = ['--accent-solid', '--accent-solid-hover'];

    /** A site theme's key: its file name, plain enough for an attribute and a path. */
    private const KEY = '/^[a-z0-9][a-z0-9-]{0,40}$/';

    /** @var list<array<string, mixed>>|null */
    private static ?array $site = null;

    /** @var list<string>|null config.php's 'admin_themes', once read */
    private static ?array $named = null;

    /** @var array{in_use: string, removed: list<string>}|null the site's two options, once read */
    private static ?array $kept = null;

    /** @var array<string, array{root: array<string, string>, nav: array<string, string>|null, rail: array<string, string>|null}> each theme's tokens, once read */
    private static array $tokens = [];

    /**
     * Every theme a page may wear: the ones the CMS ships that the site has
     * kept, Carton first, each as the site changed it when it has, then the
     * site's own. A site always has one: with every theme gone, the four the
     * CMS ships are there again.
     *
     * `bg` is the theme's `--bg`; `chrome` the top bar's and the sidebar's
     * backgrounds. All three are painted by the first-paint skeleton in
     * head.php, so the blank frame before the stylesheets parse already shows
     * the admin's structure in its colours. `href` is the stylesheet of a
     * site's own theme, or of its version of a shipped one; null for a theme
     * as the CMS ships it.
     *
     * @return list<array{key:string,label:string,kind:string,bg:string,chrome:array{nav:string,rail:string},href:?string,logo:int,logo_dark:int,logo_place:string,signin_place:string}>
     */
    public static function all(): array
    {
        $site    = self::site();
        $own     = array_column($site, null, 'key');
        $removed = self::kept()['removed'];
        $out     = [];
        foreach (self::shippedRows() as $row) {
            if (isset($own[$row['key']])) {
                $out[] = $own[$row['key']];
            } elseif (!in_array($row['key'], $removed, true)) {
                $out[] = $row;
            }
        }
        foreach ($site as $row) {
            if (!in_array($row['key'], self::SHIPPED, true)) {
                $out[] = $row;
            }
        }

        return $out !== [] ? $out : self::shippedRows();
    }

    /**
     * The four the CMS ships, as it ships them.
     *
     * @return list<array{key:string,label:string,kind:string,bg:string,chrome:array{nav:string,rail:string},href:?string,logo:int,logo_dark:int,logo_place:string,signin_place:string}>
     */
    private static function shippedRows(): array
    {
        $as = ['href' => null, 'logo' => 0, 'logo_dark' => 0, 'logo_place' => 'logo-and-name', 'signin_place' => 'logo'];

        return [
            ['key' => 'carton',   'label' => 'Carton',   'kind' => 'light', 'bg' => '#f6f1e8', 'chrome' => ['nav' => '#1d1b16', 'rail' => '#1d1b16']] + $as,
            ['key' => 'tuxedo',   'label' => 'Tuxedo',   'kind' => 'light', 'bg' => '#edf1f5', 'chrome' => ['nav' => '#0d1218', 'rail' => '#06090c']] + $as,
            ['key' => 'midnight', 'label' => 'Midnight', 'kind' => 'dark',  'bg' => '#06090c', 'chrome' => ['nav' => '#0d1218', 'rail' => '#06090c']] + $as,
            ['key' => 'pearl',    'label' => 'Pearl',    'kind' => 'light', 'bg' => '#edf1f5', 'chrome' => ['nav' => '#fafcfd', 'rail' => '#edf1f5']] + $as,
        ];
    }

    /** The shipped themes the site deleted, each one it can put back. */
    public static function removed(): array
    {
        $here = array_column(self::all(), 'key');
        return array_values(array_filter(self::kept()['removed'], static fn (string $key): bool => !in_array($key, $here, true)));
    }

    /** Whether a theme is one the site has: the only ones that can be opened, copied, used or deleted. */
    public static function has(string $key): bool
    {
        return in_array($key, array_column(self::all(), 'key'), true);
    }

    /** Whether the theme's stylesheet is the site's: a theme of its own, or its version of a shipped one. */
    public static function changedHere(string $key): bool
    {
        return self::has($key) && self::get($key)['href'] !== null;
    }

    /**
     * The themes this site offers, in its order: the ones config.php names
     * (`'admin_themes'`), passing over a key that names no theme, or, without
     * the key or with none that names one, every theme.
     *
     * @return list<array{key:string,label:string,kind:string,bg:string,chrome:array{nav:string,rail:string},href:?string,logo:int,logo_dark:int,logo_place:string,signin_place:string}>
     */
    public static function offered(): array
    {
        $all = self::all();
        $out = [];
        foreach (self::named() as $key) {
            foreach ($all as $t) {
                if ($t['key'] === $key && !in_array($t, $out, true)) {
                    $out[] = $t;
                }
            }
        }

        return $out !== [] ? $out : $all;
    }

    /**
     * The theme in use: what an account wears until it chooses one, and what
     * one that wore a theme since deleted wears. The one Settings → Admin
     * themes names while the site offers it, else the first the site offers.
     */
    public static function defaultKey(): string
    {
        $offered = self::offered();
        $chosen  = self::kept()['in_use'];
        foreach ($offered as $t) {
            if ($t['key'] === $chosen) {
                return $chosen;
            }
        }

        return (string) $offered[0]['key'];
    }

    /**
     * Make a theme the one in use. Null when done, else why not: only a theme
     * the site offers can be.
     */
    public static function useNow(string $key): ?string
    {
        if (!self::offers($key)) {
            return self::has($key)
                ? 'config.php\'s admin_themes does not offer that theme, so it cannot be the one in use.'
                : 'There is no such theme.';
        }
        \Cms\Models\Option::set(self::IN_USE_KEY, $key);
        self::$kept = null;

        return null;
    }

    /** Mark a shipped theme as deleted by the site, or put it back. */
    public static function markRemoved(string $key, bool $removed): void
    {
        if (!in_array($key, self::SHIPPED, true)) {
            return;
        }
        $list = array_values(array_diff(self::kept()['removed'], [$key]));
        if ($removed) {
            $list[] = $key;
        }
        if ($list === []) {
            \Cms\Models\Option::delete(self::REMOVED_KEY);
        } else {
            \Cms\Models\Option::set(self::REMOVED_KEY, (string) json_encode($list));
        }
        self::$kept = null;
    }

    /** Whether the site offers this theme: the only ones an account or the sign-in pages may wear. */
    public static function offers(string $key): bool
    {
        foreach (self::offered() as $t) {
            if ($t['key'] === $key) {
                return true;
            }
        }
        return false;
    }

    /** A theme's row, or the row of the one in use when the key names none. */
    public static function get(string $key): array
    {
        $all = array_column(self::all(), null, 'key');

        return $all[$key] ?? $all[self::defaultKey()];
    }

    /**
     * Which theme a signed-in user's pages wear: their own choice while the
     * site offers it, else the one in use.
     *
     * @param array<string, mixed>|null $user
     */
    public static function resolve(?array $user): string
    {
        $stored = (string) ($user['theme_preset'] ?? '');
        return self::offers($stored) ? $stored : self::defaultKey();
    }

    /**
     * Which corners a page wears: its viewer's own choice, else Square. The
     * theme has no say, and with nobody signed in the page is Square.
     *
     * @param array<string, mixed>|null $user
     */
    public static function resolveRadius(?array $user): string
    {
        $stored = (string) ($user['radius_pref'] ?? '');
        return in_array($stored, self::RADII, true) ? $stored : self::DEFAULT_RADIUS;
    }

    /**
     * The three colours the first-paint skeleton needs.
     *
     * @return array{page: string, nav: string, rail: string}
     */
    public static function paint(string $key): array
    {
        $t = self::get($key);
        return ['page' => $t['bg'], 'nav' => $t['chrome']['nav'], 'rail' => $t['chrome']['rail']];
    }

    /** `light` or `dark`: drives `color-scheme`, so native widgets match. */
    public static function scheme(string $key): string
    {
        return self::get($key)['kind'] === 'dark' ? 'dark' : 'light';
    }

    /** The address of a theme's stylesheet in the site's folder, or null for a theme as the CMS ships it. */
    public static function stylesheet(string $key): ?string
    {
        return self::get($key)['key'] === $key ? self::get($key)['href'] : null;
    }

    /**
     * WHAT A PAGE PRINTS AFTER A THEME'S OWN STYLESHEET so that its buttons
     * keep to its own accent, or '' when nothing needs saying. The site's
     * version of a green theme has the CMS's solid green beneath it, and a
     * copy of one has it in its own file: wherever a rule of the stylesheet
     * names another accent, for the page, the bar or any part of either, the
     * green is taken off again there, and the button is that accent's.
     */
    public static function ownAccent(string $key): string
    {
        $key  = (string) self::get($key)['key'];
        $file = (defined('PUBLIC_PATH') ? PUBLIC_PATH : '') . '/' . self::SITE_DIR . '/' . $key . '.css';

        return is_file($file) ? self::withoutGreen($key, (string) file_get_contents($file)) : '';
    }

    /** The rules `ownAccent()` gives for a stylesheet under a key; public for `admin/bin/admin-theme.php`'s self-test. */
    public static function withoutGreen(string $key, string $css): string
    {
        if (!isset(self::shippedTokens($key)['root']['--accent-solid']) && !str_contains($css, '--accent-solid')) {
            return '';
        }
        $out = '';
        foreach (ThemeFile::rules($css) as $rule) {
            $off      = self::greenOff($rule['props']);
            $selector = implode(', ', $rule['selectors']);
            if ($off !== [] && !str_contains($selector, '<')) {
                $out .= $selector . ' { ' . implode(' ', array_map(static fn (string $token): string => $token . ': initial;', $off)) . " }\n";
            }
        }

        return $out;
    }

    /**
     * What a theme paints a button with, at rest and under the pointer, given
     * its page's tokens: its solid colours, each null where it has none or
     * where the one it has is the CMS's green beside another accent, and the
     * button is the accent's.
     *
     * @param array<string, string> $tokens
     * @return array{'--accent-solid': ?string, '--accent-solid-hover': ?string}
     */
    public static function solid(array $tokens): array
    {
        $off = self::greenOff($tokens);
        $out = [];
        foreach (self::SOLID as $token) {
            $out[$token] = in_array($token, $off, true) ? null : ($tokens[$token] ?? null);
        }

        return $out;
    }

    /**
     * THE SOLID GREEN, what the CMS's green themes paint a button with and
     * anything else that has writing on it, since white does not read on their
     * accent; and the accent it belongs to, with its pressed tones, the light
     * themes' and the dark ones'. A site's own accent is its buttons' colour
     * too (`solid()`, `ownAccent()`). Read from the token sheet, the one place
     * these colours are written: each token's values across the themes the CMS
     * ships that have a solid colour.
     *
     * @return array<string, list<string>>
     */
    public static function green(): array
    {
        static $green = null;
        if ($green === null) {
            $green = array_fill_keys(['--accent', '--accent-strong', ...self::SOLID], []);
            foreach (self::SHIPPED as $key) {
                $root = self::shippedTokens($key)['root'];
                foreach (isset($root['--accent-solid']) ? array_keys($green) : [] as $token) {
                    $green[$token][] = (string) self::hex($root[$token] ?? '');
                }
            }
            $green = array_map(static fn (array $values): array => array_values(array_unique($values)), $green);
        }

        return $green;
    }

    /**
     * The solid colours a set of tokens takes off: the CMS's green, or one it
     * does not set, beside an accent that is not the CMS's. A solid colour of
     * its own always stands.
     *
     * @param array<string, string> $props
     * @return list<string>
     */
    private static function greenOff(array $props): array
    {
        $other  = static fn (string $token): bool => isset($props[$token]) && !in_array(self::hex($props[$token]), self::green()[$token], true);
        $accent = $other('--accent');
        $off    = [];
        foreach (['--accent-solid' => $accent, '--accent-solid-hover' => $accent || $other('--accent-strong')] as $token => $changed) {
            if ($changed && (!isset($props[$token]) || in_array(self::hex($props[$token]), self::green()[$token], true))) {
                $off[] = $token;
            }
        }

        return $off;
    }

    /** Forget the site's themes, its options and config.php's list read this request: after one is written. */
    public static function reset(): void
    {
        self::$site   = null;
        self::$named  = null;
        self::$kept   = null;
        self::$tokens = [];
    }

    /**
     * The site's two options, each read back checked: the key of the theme in
     * use ('' for none named) and the shipped themes it deleted. A page that
     * cannot reach the database, as the set-up pages cannot, has neither.
     *
     * @return array{in_use: string, removed: list<string>}
     */
    private static function kept(): array
    {
        if (self::$kept !== null) {
            return self::$kept;
        }
        $raw = [self::IN_USE_KEY => '', self::REMOVED_KEY => ''];
        try {
            $raw = \Cms\Models\Option::getMany($raw);
        } catch (\Throwable) {
            // As shipped: nothing named, nothing deleted.
        }
        $removed = json_decode((string) $raw[self::REMOVED_KEY], true);

        return self::$kept = [
            'in_use'  => (string) $raw[self::IN_USE_KEY],
            'removed' => is_array($removed) ? array_values(array_intersect(self::SHIPPED, $removed)) : [],
        ];
    }

    /** The two options as `kept()` gives them, set by a test; null reads them again. */
    public static function keep(?string $inUse, array $removed = []): void
    {
        self::$kept = $inUse === null ? null : ['in_use' => $inUse, 'removed' => array_values(array_intersect(self::SHIPPED, $removed))];
    }

    /**
     * A theme's tokens as its stylesheets set them, for the admin themes'
     * list and editor: the page's (`root`), over the base sheet's bare `:root`
     * every theme starts from; and its top bar's and its sidebar's blocks
     * (`nav`, `rail`), null for a theme without one of its own, whose chrome
     * wears the page's. A shipped theme's come from the token sheet the CMS
     * ships, with the site's version of it over them; a site's own from its
     * file. Read once a request. A key that names no theme reads the tokens of
     * the one in use.
     *
     * @return array{root: array<string, string>, nav: array<string, string>|null, rail: array<string, string>|null}
     */
    public static function tokens(string $key): array
    {
        $key = (string) self::get($key)['key'];
        if (isset(self::$tokens[$key])) {
            return self::$tokens[$key];
        }
        $file = (defined('PUBLIC_PATH') ? PUBLIC_PATH : '') . '/' . self::SITE_DIR . '/' . $key . '.css';
        $css  = is_file($file) ? (string) file_get_contents($file) : '';

        return self::$tokens[$key] = self::over(self::shippedTokens($key), self::fileTokens($key, $css));
    }

    /**
     * A theme's tokens as the CMS ships it, whatever the site has since made
     * of it; for a key the CMS does not ship, the base sheet's alone.
     *
     * @return array{root: array<string, string>, nav: array<string, string>|null, rail: array<string, string>|null}
     */
    public static function shippedTokens(string $key): array
    {
        $dir  = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';
        $read = static fn (string $path): string => is_file($path) ? (string) file_get_contents($path) : '';
        $base = self::fileTokens('', $read($dir . '/admin/assets/css/tokens-base.css'))['root'];
        if (!in_array($key, self::SHIPPED, true)) {
            return ['root' => $base, 'nav' => null, 'rail' => null];
        }

        return self::over(['root' => $base, 'nav' => null, 'rail' => null], self::fileTokens($key, $read($dir . '/admin/assets/css/tokens/signature-styles.css')));
    }

    /**
     * The three blocks a stylesheet sets for a key: its page block ('' reads
     * the bare `:root`), its top bar's and its sidebar's, each null when the
     * stylesheet has none.
     *
     * @return array{root: array<string, string>|null, nav: array<string, string>|null, rail: array<string, string>|null}
     */
    private static function fileTokens(string $key, string $css): array
    {
        // Comments out of the way first, so none is read as part of a selector.
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        if ($key === '') {
            return ['root' => self::block($css, ':root') ?? [], 'nav' => null, 'rail' => null];
        }

        return [
            'root' => self::block($css, ':root[data-theme="' . $key . '"]'),
            'nav'  => self::block($css, '.nav-top', $key),
            'rail' => self::block($css, '.sb', $key) ?? self::block($css, '.nav-rail', $key),
        ];
    }

    /**
     * One set of blocks over another: what the upper sets wins, the rest shows
     * through, and a block neither has stays null.
     *
     * @param array{root: array<string, string>|null, nav: array<string, string>|null, rail: array<string, string>|null} $under
     * @param array{root: array<string, string>|null, nav: array<string, string>|null, rail: array<string, string>|null} $over
     * @return array{root: array<string, string>, nav: array<string, string>|null, rail: array<string, string>|null}
     */
    private static function over(array $under, array $over): array
    {
        $out = [];
        foreach (['root', 'nav', 'rail'] as $part) {
            $out[$part] = $under[$part] === null && $over[$part] === null ? null : array_merge($under[$part] ?? [], $over[$part] ?? []);
        }
        $out['root'] ??= [];

        return $out;
    }

    /**
     * config.php's `'admin_themes'`: the keys it lists, or [] without it. A
     * value that is not a list of names counts as none.
     *
     * @return list<string>
     */
    public static function named(): array
    {
        if (self::$named === null) {
            $config = defined('ROOT_PATH') ? \Cms\Site\ConfigFile::read(ROOT_PATH . '/config/config.php') : null;
            $value  = is_array($config) ? ($config['admin_themes'] ?? []) : [];
            self::$named = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
        }

        return self::$named;
    }

    /** The list `named()` gives, set by a test; null reads config.php again. */
    public static function configure(?array $keys): void
    {
        self::$named = $keys === null ? null : array_values(array_filter($keys, 'is_string'));
    }

    /**
     * The site's own stylesheets: each `www/site/admin-themes/<key>.css` whose
     * key is plain and which holds its `:root[data-theme="<key>"]` block, a
     * theme of the site's own or its version of a shipped one. Sorted by name.
     *
     * @return list<array<string, mixed>>
     */
    private static function site(): array
    {
        if (self::$site !== null) {
            return self::$site;
        }
        $themes = [];
        $files  = defined('PUBLIC_PATH') ? (glob(PUBLIC_PATH . '/' . self::SITE_DIR . '/*.css') ?: []) : [];
        foreach ($files as $file) {
            $key = basename($file, '.css');
            if (preg_match(self::KEY, $key) !== 1 || !is_file($file) || filesize($file) > 512 * 1024) {
                continue;
            }
            $theme = self::read($key, (string) file_get_contents($file));
            if ($theme !== null) {
                $themes[] = $theme;
            }
        }
        usort($themes, static fn (array $a, array $b): int => strcasecmp((string) $a['label'], (string) $b['label']));

        return self::$site = $themes;
    }

    /**
     * A theme's row from its stylesheet in the site's folder, or null when it
     * has no `:root[data-theme="<key>"]` block. Under a shipped theme's key the
     * stylesheet is read over that theme as shipped, as a page applies it.
     * Public for `admin/bin/admin-theme.php`, which reads a file the same way
     * the admin will.
     *
     * @return array{key:string,label:string,kind:string,bg:string,chrome:array{nav:string,rail:string},href:string,logo:int,logo_dark:int,logo_place:string,signin_place:string}|null
     */
    public static function read(string $key, string $css): ?array
    {
        // ITS NAME from its comment line `Name: …`, then every comment out of
        // the way, so no comment is read as part of a selector.
        $name = preg_match('/^\s*(?:\/\*+|\*+)?\s*Name:\s*(.+?)\s*(?:\*\/)?\s*$/m', $css, $m) === 1 ? mb_substr(trim($m[1], " */"), 0, 60) : '';
        // ITS LOGOS AND WHERE THEY STAND, from its other comment lines.
        $said = ThemeFile::said($css);
        $own  = self::fileTokens($key, $css);
        // UNDER A SHIPPED THEME'S KEY the file is the site's changes to that
        // theme, which may be to its top bar or sidebar alone: the theme as
        // shipped is beneath whatever it holds. Any other file is a theme
        // only with a page block of its own.
        $shipped = in_array($key, self::SHIPPED, true);
        if ($own['root'] === null && !$shipped) {
            return null;
        }
        $t    = $shipped ? self::over(self::shippedTokens($key), $own) : $own;
        $root = $t['root'];
        $bg   = self::hex($root['--bg'] ?? '') ?? '#edf1f5';
        $nav  = $t['nav'];
        $rail = $t['rail'];

        return [
            'key'    => $key,
            'label'  => $name !== '' ? $name : ucwords(str_replace('-', ' ', $key)),
            'kind'   => trim((string) ($root['--color-scheme'] ?? '')) === 'dark' ? 'dark' : 'light',
            'bg'     => $bg,
            'chrome' => [
                // The bar is painted with its --surface (nav.css).
                'nav'  => self::hex($nav['--surface'] ?? $nav['--bg'] ?? '') ?? $bg,
                'rail' => self::hex($rail['--bg'] ?? '') ?? $bg,
            ],
            'href'   => \Cms\Helpers\Asset::site(self::SITE_DIR . '/' . $key . '.css'),
        ] + $said;
    }

    /**
     * The custom properties of the first rule whose selector list holds
     * `$selector` — scoped under the theme's `:root[data-theme]` when `$key`
     * is given — or null when there is none.
     *
     * @return array<string, string>|null
     */
    private static function block(string $css, string $selector, ?string $key = null): ?array
    {
        $want = $key === null ? $selector : ':root[data-theme="' . $key . '"] ' . $selector;
        if (preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER) === false) {
            return null;
        }
        foreach ($rules as $rule) {
            $selectors = array_map(static fn (string $s): string => (string) preg_replace('/\s+/', ' ', trim($s)), explode(',', $rule[1]));
            if (!in_array($want, $selectors, true)) {
                continue;
            }
            preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/i', $rule[2] . ';', $props, PREG_SET_ORDER);
            $out = [];
            foreach ($props as $p) {
                $out[strtolower($p[1])] = trim($p[2]);
            }
            return $out;
        }
        return null;
    }

    /**
     * Whether a colour is dark, so what sits on it should be light: its
     * relative luminance is below the point where white and black read
     * equally well on it. A value that is not a colour counts as light.
     */
    public static function isDark(string $colour): bool
    {
        $l = self::luminance($colour);
        return $l !== null && $l < 0.179;
    }

    /** The contrast ratio of two colours (WCAG 2), or null when either is not a `#hex` colour. */
    public static function contrast(string $a, string $b): ?float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        if ($la === null || $lb === null) {
            return null;
        }
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** WCAG 2's relative luminance of a `#hex` colour, or null. */
    private static function luminance(string $colour): ?float
    {
        $hex = self::hex($colour);
        if ($hex === null) {
            return null;
        }
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $c = array_map(static function (string $pair): float {
            $v = hexdec($pair) / 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    /** A `#rgb` or `#rrggbb` colour, lower-cased, or null. */
    private static function hex(string $value): ?string
    {
        $value = strtolower(trim($value));
        return preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $value) === 1 ? $value : null;
    }
}
