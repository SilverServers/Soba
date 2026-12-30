<?php

declare(strict_types=1);

namespace Cms\Ui;

/**
 * AN ADMIN THEME AS THE SITE'S FILE: the builder's model, used by Settings →
 * Admin themes and by `admin/bin/admin-theme.php`, the same code for both.
 *
 * A theme is its colours and its logos, kept as one stylesheet,
 * `www/site/admin-themes/<key>.css`, which every account may then choose by
 * its name (`Theme::all()`). This reads one into a definition a screen can
 * edit, writes a definition back as that stylesheet, starts a new theme as a
 * copy of any other, and deletes one. Every theme can be changed and deleted,
 * the four the CMS ships included: one of those, changed, is saved under its
 * own key as the site's version of it, and deleted, is marked as gone
 * (`Theme::markRemoved()`) until it is put back. The one in use is never
 * deleted, so a site always has a theme. The definition:
 *
 *   name            its Name: line
 *   logo, logo_dark library pictures (ids) for light and dark backgrounds,
 *                   0 for Settings → Branding's own
 *   logo_place      how the top bar shows it: a key of PLACES
 *   signin_place    how the sign-in page shows it: a key of PLACES
 *   logo_height     the top bar's logo, in px
 *   root, nav, rail every colour token of the page, the top bar and the
 *                   sidebar (TOKENS, CHROME)
 *
 * A THEME IS ITS COLOURS AND ITS LOGOS, and those are all its fields. The rest
 * of a stylesheet is kept as it was found and never set here:
 *
 *   *_extra         other declarations in those blocks: a typeface, the
 *                   width of the bar's lower edge
 *   rules           every other rule
 *   notes           its header comment's other lines
 *   --shadow        the shadow under menus and dialogs
 *
 * and whether the page, the top bar and the sidebar are light or dark is
 * worked out from each one's background (`filled()`): the colour says it, so
 * nobody is asked.
 *
 * A theme written by hand reads the same way: its blocks become the fields,
 * and everything else is kept, so saving it on the screen changes only what
 * was changed there.
 *
 * DESIGN-LINT: RAW-HEX-OK — this class writes a theme's colours, as Theme
 * reads them: a colour here is the theme's own, not one painted by the admin.
 */
final class ThemeFile
{
    /**
     * Every token a theme's `:root[data-theme]` block defines, with its name
     * on the screen. One without a name is no field (`isField()`): light or
     * dark and the tint of a date picker's glyph follow from the background,
     * and a shadow is kept as the stylesheet had it.
     */
    public const TOKENS = [
        '--bg' => 'Page background', '--surface' => 'Cards and panels', '--surface-2' => 'Raised, selected and fields',
        '--border' => 'Borders', '--border-strong' => 'Strong borders and field edges',
        '--ink' => 'Text', '--ink-2' => 'Secondary text', '--ink-3' => 'Muted text', '--ink-disabled' => 'Disabled text',
        '--accent' => 'Accent: buttons and links', '--accent-strong' => 'Accent, pressed', '--accent-soft' => 'Accent tint',
        '--ink-on-strong' => 'Text on the accent', '--focus' => 'Focus ring', '--hover' => 'Hover', '--active' => 'Pressed',
        '--danger' => 'Danger', '--danger-soft' => 'Danger tint', '--warning' => 'Warning', '--warning-soft' => 'Warning tint',
        '--surface-hero' => 'Title bands', '--ink-hero' => 'Text on title bands',
        '--surface-inset' => 'Inset panels', '--ink-inset' => 'Text on inset panels',
        '--shadow' => '', '--color-scheme' => '', '--picker-invert' => '',
    ];

    /** Every token a top bar or sidebar block sets again, with its name on the screen, or none for one that is no field. */
    public const CHROME = [
        '--bg' => 'Background', '--surface' => 'Its own surface', '--surface-2' => 'The row you are on, raised items',
        '--ink' => 'Text', '--ink-2' => 'Secondary text', '--ink-3' => 'Muted text and glyphs', '--ink-disabled' => 'Disabled text',
        '--border' => 'Edges and dividers', '--border-strong' => 'Strong edges',
        '--hover' => 'Hover', '--active' => 'Pressed', '--color-scheme' => '', '--picker-invert' => '',
    ];

    /**
     * The top bar's own names where they differ from the sidebar's: the bar
     * and its Find box are painted with its --surface (nav.css, core.css), so
     * that is its Background, and its --bg, which paints nothing there, is no
     * field: it is written the same, as each theme the CMS ships has it.
     */
    public const BAR = ['--bg' => '', '--surface' => 'Background'];

    /**
     * The sidebar's accent, the one a bar paints on every page: the icon of
     * the row you are on, and the link you are on in the drawer on a phone.
     * Carton's is cream, since its page's ink would vanish on its ink sidebar;
     * a sidebar block that leaves it out, as Tuxedo's does, has the page's.
     */
    public const RAIL = ['--accent' => 'The icon of the row you are on'];

    /**
     * A theme's fields that are no colour: its name, its logos (pictures in
     * the library, by id), where a logo stands on the top bar and the sign-in
     * page, and how tall it is on the bar. With the colours (`isField()`),
     * these are every field a theme has, on the screen and at a terminal.
     */
    public const FIELDS = ['name', 'logo', 'logo_dark', 'logo_place', 'signin_place', 'logo_height'];

    /** The fields among them that are numbers: a picture's id, a height in px. */
    public const NUMBERS = ['logo', 'logo_dark', 'logo_height'];

    /**
     * The tokens of a part's block with their names on the screen: `root` is
     * the page's, `nav` the top bar's, `rail` the sidebar's.
     *
     * @return array<string, string>
     */
    public static function names(string $part): array
    {
        return match ($part) {
            'root'  => self::TOKENS,
            'nav'   => self::BAR + self::CHROME,
            'rail'  => self::CHROME + self::RAIL,
            default => [],
        };
    }

    /**
     * Whether a token of a part's block is a field, set on the screen and at
     * a terminal: one with a name there. Each is a colour, and nothing else
     * is a field.
     */
    public static function isField(string $part, string $token): bool
    {
        return (self::names($part)[$token] ?? '') !== '';
    }

    /** The page tokens a top bar or sidebar of its own may leave out, the page's showing through. */
    public const ROOT_ONLY = ['--ink-on-strong'];

    /** The places a sidebar block covers, as Tuxedo's does: the rail, the sidebar, an entry's side column, the drawer on a phone. */
    public const SIDEBAR = ['.nav-rail', '.sb', '.entity-rail-col', '.nav-drawer'];

    /** How a logo is shown, on the top bar or the sign-in page. */
    public const PLACES = ['logo-and-name' => 'Logo and name', 'logo' => 'Logo alone', 'name' => 'Name alone'];

    /** Where the rules a theme keeps as written begin, in a file the builder wrote. */
    public const MARKER = '/* ── Rules of its own: kept as written when the theme is saved ── */';

    /** The namespace an SVG names: an address in form only, never fetched. */
    public const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    /** A `data:` address in `url()`, quoted or not: a picture drawn in one, as Carton's select chevrons are, loads nothing. */
    public const DATA_ADDRESS = '/url\(\s*(?:"data:(?:[^"\\\\]|\\\\.)*"|\'data:(?:[^\'\\\\]|\\\\.)*\'|data:[^)\s"\']*)\s*\)/is';

    /** A theme's key: its file name, plain enough for an attribute and a path. */
    private const KEY = '/^[a-z0-9][a-z0-9-]{0,40}$/';

    /** The header lines the builder writes and reads, by their labels. */
    private const LINES = ['Name', 'Logo', 'Logo on dark', 'Logo placement', 'Sign-in placement', 'Logo height'];

    public static function dir(): string
    {
        return PUBLIC_PATH . '/' . Theme::SITE_DIR;
    }

    public static function path(string $key): string
    {
        return self::dir() . '/' . $key . '.css';
    }

    /** Whether a key can be a theme's: lower-case letters, digits and dashes. */
    public static function isKey(string $key): bool
    {
        return preg_match(self::KEY, $key) === 1;
    }

    /** Whether the site has a stylesheet of its own by this key: a theme of its own, or its version of a shipped one. */
    public static function exists(string $key): bool
    {
        return self::isKey($key) && is_file(self::path($key));
    }

    /** A key for a new theme from its name: its words, lower case, joined by dashes, made unique and never a shipped theme's. */
    public static function keyFor(string $name): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $base = substr($base !== '' ? $base : 'theme', 0, 36);
        $key  = in_array($base, Theme::SHIPPED, true) ? $base . '-2' : $base;
        for ($n = 2; is_file(self::path($key)) || in_array($key, Theme::SHIPPED, true); $n++) {
            $key = $base . '-' . $n;
        }
        return $key;
    }

    /**
     * A theme's definition, for any theme the site has: from its stylesheet
     * in the site's folder, or, for one still as the CMS ships it, from its
     * shipped blocks. Null for a key that names no theme here.
     *
     * @return array<string, mixed>|null
     */
    public static function load(string $key): ?array
    {
        if (!self::isKey($key) || !Theme::has($key)) {
            return null;
        }
        return self::exists($key)
            ? self::parse($key, (string) file_get_contents(self::path($key)))
            : self::shipped($key, false);
    }

    /**
     * A stylesheet read into a definition. Its header's lines are fields and
     * its other lines notes; its page, top bar and sidebar blocks are the
     * colour fields, any other declaration in them kept as an extra; every
     * other rule is kept as written. Under a shipped theme's key, a token the
     * stylesheet leaves out is that theme's as shipped.
     *
     * @return array<string, mixed>
     */
    public static function parse(string $key, string $css): array
    {
        $head  = self::header($css);
        $def   = self::blank($key);
        $def['name']         = $head['Name'] !== '' ? mb_substr($head['Name'], 0, 60) : ucwords(str_replace('-', ' ', $key));
        $def['logo']         = max(0, (int) $head['Logo']);
        $def['logo_dark']    = max(0, (int) $head['Logo on dark']);
        $def['logo_place']   = self::placeKey($head['Logo placement'], 'logo-and-name');
        $def['signin_place'] = self::placeKey($head['Sign-in placement'], 'logo');
        $def['logo_height']  = $head['Logo height'] !== '' ? max(16, min(64, (int) $head['Logo height'])) : 28;
        $def['notes']        = $head['notes'];

        $rules = [];
        $rootSel = ':root[data-theme="' . $key . '"]';
        $rail = array_map(static fn (string $s): string => $rootSel . ' ' . $s, self::SIDEBAR);
        sort($rail);
        foreach (self::chunks(self::withoutHeader($css)) as $chunk) {
            $sel = $chunk['selector'];
            $list = array_map('trim', explode(',', $sel));
            sort($list);
            // A BLOCK WRITTEN AS TWO RULES IS ONE BLOCK: the later rule's
            // tokens win, as a browser reads them, and what else either holds
            // is kept, so no declaration is lost on the way through.
            $part = $sel === $rootSel ? 'root' : ($sel === $rootSel . ' .nav-top' ? 'nav' : ($list === $rail ? 'rail' : ''));
            if ($part !== '') {
                [$tokens, $extra] = self::declarations($chunk['body'], array_keys(self::names($part)));
                if ($part === 'root') {
                    [, $extra] = self::takeOut($extra, '--brand-mark-h');
                }
                $def[$part] = $tokens + $def[$part];
                $def[$part . '_extra'] = trim($def[$part . '_extra'] . "\n" . $extra);
            } elseif (trim(str_replace(self::MARKER, '', $chunk['text'])) !== '') {
                $rules[] = trim(str_replace(self::MARKER, '', $chunk['text']));
            }
        }
        $def['rules'] = implode("\n\n", $rules);
        if (in_array($key, Theme::SHIPPED, true)) {
            $as = self::shipped($key, false);
            foreach (['root', 'nav', 'rail'] as $part) {
                $def[$part] += $as[$part];
            }
        }
        return self::filled($def);
    }

    /**
     * The stylesheet a definition makes: its header, its page block, its top
     * bar and sidebar blocks, and then its rules of its own, as they were.
     *
     * @param array<string, mixed> $def
     */
    public static function css(string $key, array $def): string
    {
        $def = self::filled($def);
        $sel = ':root[data-theme="' . $key . '"]';
        $lines = ['Name: ' . self::oneLine((string) $def['name'])];
        if ($def['logo'] > 0) {
            $lines[] = 'Logo: ' . $def['logo'];
        }
        if ($def['logo_dark'] > 0) {
            $lines[] = 'Logo on dark: ' . $def['logo_dark'];
        }
        $lines[] = 'Logo placement: ' . strtolower(self::PLACES[$def['logo_place']]);
        $lines[] = 'Sign-in placement: ' . strtolower(self::PLACES[$def['signin_place']]);
        $lines[] = 'Logo height: ' . $def['logo_height'];
        $notes = trim(str_replace('*/', '* /', (string) $def['notes']));
        $out  = "/* " . implode("\n   ", $lines) . "\n\n"
            . "   Saved by Settings → Admin themes (or admin/bin/admin-theme.php), which writes the\n"
            . "   blocks above \"Rules of its own\" and keeps every rule after it as written."
            . ($notes !== '' ? "\n\n   " . str_replace("\n", "\n   ", $notes) : '') . " */\n";

        $root = $def['root'];
        $out .= $sel . " {\n" . self::block($root)
            . '  --brand-mark-h: ' . $def['logo_height'] . "px;\n"
            . self::extra((string) $def['root_extra']) . "}\n";

        $nav = $def['nav'];
        $nav['--bg'] = (string) ($nav['--surface'] ?? $nav['--bg'] ?? '');
        $out .= $sel . " .nav-top {\n" . self::block($nav) . self::extra((string) $def['nav_extra']) . "}\n";

        $rail = $def['rail'];
        $out .= implode(",\n", array_map(static fn (string $s): string => $sel . ' ' . $s, self::SIDEBAR)) . " {\n"
            . self::block($rail) . self::extra((string) $def['rail_extra']) . "}\n";

        $out .= "\n" . self::MARKER . "\n";
        $rules = trim((string) $def['rules']);
        return $out . ($rules !== '' ? $rules . "\n" : '');
    }

    /**
     * Why a definition cannot be saved under a key, or []: a key that is not
     * plain, a name, each colour one a stylesheet takes and no more, the logos
     * pictures anyone may see, and then the stylesheet it makes, measured as
     * every theme is (`problems()`).
     *
     * @param array<string, mixed> $def
     * @return list<string>
     */
    public static function refusals(string $key, array $def, bool $measure = true): array
    {
        $out = [];
        if (!self::isKey($key)) {
            $out[] = 'Its key must be lower-case letters, digits and dashes.';
        }
        if (trim((string) ($def['name'] ?? '')) === '') {
            $out[] = 'Give the theme a name.';
        }
        foreach (['root' => 'The page\'s', 'nav' => 'The top bar\'s', 'rail' => 'The sidebar\'s'] as $part => $whose) {
            foreach ((array) ($def[$part] ?? []) as $token => $value) {
                if (!self::isField($part, (string) $token)) {
                    continue;
                }
                $value = trim((string) $value);
                if (!self::isColour($value)) {
                    $out[] = $whose . ' ' . lcfirst(self::names($part)[$token]) . ' is not a colour it can take: "' . mb_substr($value, 0, 40) . '".';
                }
            }
        }
        foreach (['root_extra', 'nav_extra', 'rail_extra'] as $part) {
            if (preg_match('/[{}]/', (string) ($def[$part] ?? '')) === 1) {
                $out[] = 'A block\'s own declarations may not open or close a rule.';
            }
        }
        foreach (['logo' => 'The logo', 'logo_dark' => 'The logo for dark backgrounds'] as $field => $what) {
            $problem = Branding::pictureProblem((int) ($def[$field] ?? 0));
            if ($problem !== null) {
                $out[] = $what . ': ' . lcfirst($problem);
            }
        }
        if ($out !== []) {
            return $out;
        }
        return self::problems($key, self::css($key, $def), $measure);
    }

    /**
     * Save a definition as the site's stylesheet for this key, written whole
     * and then moved into place, so a page never reads half a file. Under a
     * shipped theme's key it is the site's version of that theme.
     *
     * @param array<string, mixed> $def
     * @return list<string> why it was not saved, or []
     */
    public static function save(string $key, array $def, bool $measure = true): array
    {
        $problems = self::refusals($key, $def, $measure);
        if ($problems !== []) {
            return $problems;
        }
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['The folder for the site\'s own themes, www/' . Theme::SITE_DIR . '/, could not be made.'];
        }
        $tmp = $dir . '/.' . $key . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, self::css($key, $def)) === false || !@rename($tmp, self::path($key))) {
            @unlink($tmp);
            return ['The theme could not be written to www/' . Theme::SITE_DIR . '/' . $key . '.css: the web server may not write there.'];
        }
        @chmod(self::path($key), 0664);
        Theme::reset();
        return [];
    }

    /**
     * A new theme of the site's own, a copy of `$from` (any theme the site
     * has) under a new name and key: its colours and logos, and whatever
     * else its stylesheet held, under the new key.
     *
     * @return list<string> why it was not made, or []
     */
    public static function create(string $key, string $name, string $from): array
    {
        if (!self::isKey($key) || in_array($key, Theme::SHIPPED, true)) {
            return ['Its key must be lower-case letters, digits and dashes, and not one the CMS ships.'];
        }
        if (self::exists($key)) {
            return ['A theme with the key "' . $key . '" is already the site\'s; choose another name.'];
        }
        $def = self::load($from);
        if ($def === null) {
            return ['There is no theme "' . $from . '" to start from.'];
        }
        // WHAT A SHIPPED THEME HOLDS BESIDES ITS FIELDS is in the sheet the
        // CMS ships, under its key: the copy takes all of it (`asShipped()`),
        // then whatever the site added, which a browser would read after it.
        if (in_array($from, Theme::SHIPPED, true)) {
            $as = self::asShipped($from);
            $def['rules'] = trim($as['rules'] . "\n\n" . $def['rules']);
            foreach (['root', 'nav', 'rail'] as $part) {
                $def[$part . '_extra'] = trim($as[$part . '_extra'] . "\n" . $def[$part . '_extra']);
            }
        }
        $def['name']  = $name;
        $def['rules'] = str_replace('data-theme="' . $from . '"', 'data-theme="' . $key . '"', (string) $def['rules']);
        // A COPY IS MADE AS IT IS: its text is measured when it is first
        // saved, so one whose text would not read can still be the start of
        // one whose text does.
        return self::save($key, $def, false);
    }

    /**
     * Delete a theme, any but the one in use: the site's stylesheet for it is
     * removed, and one the CMS ships is marked as gone, so it is no longer a
     * theme here until it is put back. An account that wore it wears the one
     * in use. Null when done, else why not.
     */
    public static function delete(string $key): ?string
    {
        if (!self::isKey($key) || !Theme::has($key)) {
            return 'There is no such theme.';
        }
        if ($key === Theme::defaultKey()) {
            return 'That is the theme in use, and a site always keeps one. Use another theme first, then delete it.';
        }
        $shipped = in_array($key, Theme::SHIPPED, true);
        if ($shipped) {
            try {
                Theme::markRemoved($key, true);
            } catch (\Throwable $e) {
                error_log('CMS admin themes: ' . $key . ' was not deleted, because ' . $e->getMessage());
                return 'The theme could not be deleted: the site\'s settings could not be written.';
            }
        }
        if (self::exists($key) && !@unlink(self::path($key))) {
            if ($shipped) {
                Theme::markRemoved($key, false);
            }
            Theme::reset();
            return 'The theme\'s file could not be removed: the web server may not write in www/' . Theme::SITE_DIR . '/.';
        }
        Theme::reset();
        return null;
    }

    /**
     * Put back a shipped theme the site deleted, as the CMS ships it. Null
     * when done, else why not.
     */
    public static function putBack(string $key): ?string
    {
        if (!in_array($key, Theme::removed(), true)) {
            return 'There is no deleted theme by that name to put back.';
        }
        Theme::markRemoved($key, false);
        Theme::reset();
        return null;
    }

    /**
     * Why a theme's stylesheet is not ready, or [] when it is: as
     * `admin-theme.php check` says, and the builder before it saves.
     *
     * @return list<string>
     */
    public static function problems(string $key, string $css, bool $measure = true): array
    {
        $out = [];
        if (preg_match(self::KEY, $key) !== 1) {
            $out[] = 'Its file name must be its key: lower-case letters, digits and dashes, ending .css.';
        }
        if (Theme::read($key, $css) === null) {
            $out[] = "It has no :root[data-theme=\"{$key}\"] block.";
            return $out;
        }

        // Read as a browser would: comments gone, escapes decoded. Between the
        // two, each data: address loses the SVG namespace, the one place it may
        // stand, and anything else in it is checked as the rest of the file is.
        $flat = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        $flat = (string) preg_replace_callback(self::DATA_ADDRESS, static fn (array $m): string => str_replace(self::SVG_NAMESPACE, '', $m[0]), $flat);
        $flat = (string) preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})\s?/', static fn (array $m): string => (string) mb_chr((int) hexdec($m[1])), $flat);
        $flat = strtolower((string) preg_replace('/\\\\(.)/su', '$1', $flat));
        if (str_contains($flat, '@import')) {
            $out[] = 'It uses @import: everything it needs must be in the file, or beside it.';
        }
        if (str_contains($flat, '://') || preg_match('#(\(|["\'\s,])//#', $flat) === 1) {
            $out[] = 'An address in it is another site\'s: a font or picture must be a file beside it, named by a relative path.';
        }

        // UNDER A SHIPPED THEME'S KEY the stylesheet is the site's version of
        // that theme: what it leaves out is the theme's as shipped, in its page
        // block and in its top bar's and sidebar's.
        $as    = in_array($key, Theme::SHIPPED, true) ? Theme::shippedTokens($key) : ['root' => [], 'nav' => null, 'rail' => null];
        $rules = self::rules($css);
        $root  = (self::blockOf($rules, ':root[data-theme="' . $key . '"]') ?? []) + ($as['root'] ?? []);
        $tokens = array_values(array_diff(array_keys(self::TOKENS), self::ROOT_ONLY));
        $missing = array_values(array_diff($tokens, array_keys($root)));
        if ($missing !== []) {
            $out[] = 'Its :root block leaves out ' . implode(', ', $missing) . '; each would be the default theme\'s.';
        }

        // A TOP BAR OR SIDEBAR OF ITS OWN, as Tuxedo's: each block sets every
        // token Tuxedo's does, or the page's light ones show through in it (a
        // selected row's --surface-2 behind the sidebar's light ink), and a
        // sidebar block covers all four places. A theme with neither, as Pearl,
        // has the page's colours there.
        $scoped = static fn (string $selector): ?array => self::blockOf($rules, ':root[data-theme="' . $key . '"] ' . $selector);
        $places = array_combine(self::SIDEBAR, array_map($scoped, self::SIDEBAR));
        $found  = array_filter($places, static fn (?array $props): bool => $props !== null);
        if ($found !== [] && count($found) < count(self::SIDEBAR) && $as['rail'] === null) {
            $out[] = 'Its sidebar block leaves out ' . implode(', ', array_keys(array_diff_key($places, $found)))
                . ': the sidebar\'s block covers ' . implode(', ', self::SIDEBAR) . ', as Tuxedo\'s does.';
        }
        $over   = static fn (?array $own, ?array $under): ?array => $own === null && $under === null ? null : ($own ?? []) + ($under ?? []);
        $chrome = ['the top bar' => $over($scoped('.nav-top'), $as['nav']), 'the sidebar' => $over($found === [] ? null : reset($found), $as['rail'])];
        foreach ($chrome as $where => $props) {
            $missing = $props === null ? [] : array_values(array_diff(array_keys(self::CHROME), array_keys($props)));
            if ($missing !== []) {
                $out[] = ucfirst($where) . "'s block leaves out " . implode(', ', $missing) . "; each would be the page's.";
            }
        }

        $pairs = [
            ['root', '--ink', '--bg', 'the ink on the page'],
            ['root', '--ink', '--surface', 'the ink on a card'],
            ['root', '--ink-2', '--surface', 'the second ink on a card'],
            ['root', '--ink-hero', '--surface-hero', "the hero's ink on its background"],
            ['root', '--ink-inset', '--surface-inset', "the inset's ink on its background"],
            ['root', '--ink-on-strong', '--accent-solid', "a primary button's text on the button"],
        ];
        foreach ($chrome as $where => $props) {
            if ($props !== null) {
                // The bar is painted with its --surface (nav.css), the sidebar with its --bg (shell.css).
                $pairs[] = [$where, '--ink', $where === 'the top bar' ? '--surface' : '--bg', "{$where}'s ink on its background"];
                $pairs[] = [$where, '--ink', '--surface-2', "{$where}'s ink on a selected row"];
            }
        }
        // A BUTTON IS ITS THEME'S SOLID COLOUR where it has one, else its accent.
        $colour = static fn (array $of, string $token): string => $token === '--accent-solid'
            ? (Theme::solid($of)[$token] ?? (string) ($of['--accent'] ?? ''))
            : (string) ($of[$token] ?? '');
        foreach ($measure ? $pairs : [] as [$scope, $fg, $bg, $what]) {
            // A primary button's text is white (`tokens-base.css`) unless the theme sets its own.
            $props = ($scope === 'root' ? $root : ($chrome[$scope] ?? []) + $root) + ['--ink-on-strong' => '#ffffff'];
            $a = $colour($props, $fg);
            $b = $colour($props, $bg);
            $ratio = Theme::contrast($a, $b);
            if ($ratio === null) {
                $out[] = "To measure {$what}, {$fg} and " . ($bg === '--accent-solid' ? '--accent' : $bg) . ' must be #hex colours.';
            } elseif ($ratio < 4.5) {
                $out[] = sprintf('%s is %.1f:1; text needs 4.5:1.', ucfirst($what), $ratio);
            }
        }
        return $out;
    }

    /**
     * What text would not read in a definition, or []: the measures alone, for
     * the editor to say before the theme is saved.
     *
     * @param array<string, mixed> $def
     * @return list<string>
     */
    public static function unreadable(string $key, array $def): array
    {
        $css = self::css($key, $def);
        return array_values(array_diff(self::problems($key, $css), self::problems($key, $css, false)));
    }

    /**
     * Each rule's selectors and custom properties, comments removed.
     *
     * @return list<array{selectors: list<string>, props: array<string, string>}>
     */
    public static function rules(string $css): array
    {
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $found, PREG_SET_ORDER);
        $rules = [];
        foreach ($found as $rule) {
            preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/i', $rule[2] . ';', $props, PREG_SET_ORDER);
            $map = [];
            foreach ($props as $p) {
                $map[strtolower($p[1])] = trim($p[2]);
            }
            $rules[] = [
                'selectors' => array_map(static fn (string $s): string => (string) preg_replace('/\s+/', ' ', trim($s)), explode(',', $rule[1])),
                'props'     => $map,
            ];
        }
        return $rules;
    }

    /** @return array<string, string>|null the properties of the first rule naming `$selector` */
    public static function blockOf(array $rules, string $selector): ?array
    {
        foreach ($rules as $rule) {
            if (in_array($selector, $rule['selectors'], true)) {
                return $rule['props'];
            }
        }
        return null;
    }

    /**
     * What a stylesheet's header says of its logos and their placement, for
     * `Theme::read()`: library ids, 0 for none, and keys of PLACES.
     *
     * @return array{logo: int, logo_dark: int, logo_place: string, signin_place: string}
     */
    public static function said(string $css): array
    {
        $h = self::header($css);
        return [
            'logo'         => max(0, (int) $h['Logo']),
            'logo_dark'    => max(0, (int) $h['Logo on dark']),
            'logo_place'   => self::placeKey($h['Logo placement'], 'logo-and-name'),
            'signin_place' => self::placeKey($h['Sign-in placement'], 'logo'),
        ];
    }

    /**
     * What a definition paints a button with (`Theme::solid()`): the pair in
     * its own page block, or, under the key of a theme the CMS ships, that
     * theme's; null for one that is its accent's.
     *
     * @param array<string, mixed> $def
     * @return array{'--accent-solid': ?string, '--accent-solid-hover': ?string}
     */
    public static function solid(string $key, array $def): array
    {
        [$own] = self::declarations((string) ($def['root_extra'] ?? ''), Theme::SOLID);
        $under = in_array($key, Theme::SHIPPED, true) ? array_intersect_key(Theme::shippedTokens($key)['root'], array_flip(Theme::SOLID)) : [];

        return Theme::solid($own + $under + (array) $def['root']);
    }

    /**
     * The ground a logo stands on in a theme, which the editor paints the
     * tile under that logo's picker with: the top bar's background or the
     * page's, the first of them that is light, or dark with `$dark`. '' when
     * the theme has no such ground.
     *
     * @param array<string, mixed> $def
     */
    public static function ground(array $def, bool $dark): string
    {
        foreach ([(string) ($def['nav']['--surface'] ?? ''), (string) ($def['root']['--bg'] ?? '')] as $colour) {
            if (Theme::contrast($colour, '#000000') !== null && Theme::isDark($colour) === $dark) {
                return $colour;
            }
        }
        return '';
    }

    /** A #rrggbb for a colour box from a colour field: a hex as it is, rgb()/rgba() without its alpha, else black. */
    public static function pickable(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^#([0-9a-f]{3})$/i', $v, $m) === 1) {
            return '#' . strtolower($m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2]);
        }
        if (preg_match('/^#([0-9a-f]{6})/i', $v, $m) === 1) {
            return '#' . strtolower($m[1]);
        }
        if (preg_match('/^rgba?\(\s*(\d+)[,\s]+(\d+)[,\s]+(\d+)/i', $v, $m) === 1) {
            return sprintf('#%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }
        return '#000000';
    }

    /** Whether a value is a colour a stylesheet takes, and nothing more: #hex, rgb(), rgba(), hsl(), hsla() or transparent. */
    public static function isColour(string $v): bool
    {
        return preg_match('/^(#[0-9a-fA-F]{3,8}|(rgb|hsl)a?\(\s*[0-9.%,\s\/deg+-]+\)|transparent)$/i', trim($v)) === 1;
    }

    /**
     * A theme the CMS ships, whole: its fields, and everything else its own
     * sheet holds under its key. Written out (`css()`), it is the theme
     * again, which is what a copy of it starts as.
     *
     * @return array<string, mixed>
     */
    public static function asShipped(string $key): array
    {
        return self::shipped($key, true);
    }

    /**
     * A shipped theme's definition as the CMS ships it: its tokens, and, with
     * `$rules`, every rule of its own in the token sheet, still scoped to its
     * key, and what its blocks declare besides their fields. Without them it
     * is what the site's version of the theme starts from: the shipped sheet
     * goes on applying beneath it.
     *
     * @return array<string, mixed>
     */
    private static function shipped(string $key, bool $rules): array
    {
        $t   = Theme::shippedTokens($key);
        $def = self::blank($key);
        $def['name'] = (string) Theme::get($key)['label'];
        foreach (array_keys(self::TOKENS) as $token) {
            if (isset($t['root'][$token])) {
                $def['root'][$token] = (string) $t['root'][$token];
            }
        }
        foreach (['nav', 'rail'] as $part) {
            foreach (array_keys(self::names($part)) as $token) {
                $value = $t[$part][$token] ?? $t['root'][$token] ?? null;
                if ($value !== null) {
                    $def[$part][$token] = (string) $value;
                }
            }
        }
        // WITH ITS RULES, EVERYTHING THE THEME'S OWN SHEET HOLDS UNDER ITS KEY,
        // so a copy is the theme whole: each rule of its own, and whatever
        // its page, top bar and sidebar blocks declare besides their fields
        // (Carton's top bar has an accent and a lower edge of its own). A
        // block written as two rules is read as one.
        $sheet = PUBLIC_PATH . '/admin/assets/css/tokens/signature-styles.css';
        $own   = [];
        if ($rules && is_file($sheet)) {
            $sel  = ':root[data-theme="' . $key . '"]';
            $rail = array_map(static fn (string $s): string => $sel . ' ' . $s, self::SIDEBAR);
            sort($rail);
            foreach (self::chunks((string) file_get_contents($sheet)) as $chunk) {
                $list = array_map('trim', explode(',', $chunk['selector']));
                $mine = $chunk['selector'] !== '' && array_filter($list, static fn (string $s): bool => !str_starts_with($s, $sel)) === [];
                $sorted = $list;
                sort($sorted);
                $part = $chunk['selector'] === $sel ? 'root' : ($chunk['selector'] === $sel . ' .nav-top' ? 'nav' : ($sorted === $rail ? 'rail' : ''));
                if ($part !== '') {
                    [, $extra] = self::declarations($chunk['body'], array_keys(self::names($part)));
                    $def[$part . '_extra'] = trim($def[$part . '_extra'] . "\n" . $extra);
                } elseif ($mine) {
                    $own[] = trim((string) preg_replace('/^\s*(\/\*.*?\*\/\s*)+/s', '', $chunk['text']));
                }
            }
        }
        $def['rules'] = implode("\n", $own);
        return self::filled($def);
    }

    /** @return array<string, mixed> */
    private static function blank(string $key): array
    {
        return [
            'key' => $key, 'name' => '', 'logo' => 0, 'logo_dark' => 0,
            'logo_place' => 'logo-and-name', 'signin_place' => 'logo', 'logo_height' => 28,
            'root' => [], 'nav' => [], 'rail' => [],
            'root_extra' => '', 'nav_extra' => '', 'rail_extra' => '', 'rules' => '', 'notes' => '',
        ];
    }

    /**
     * Every field present: a token the theme does not set takes Tuxedo's, and
     * its top bar and sidebar the page's.
     *
     * @param array<string, mixed> $def
     * @return array<string, mixed>
     */
    private static function filled(array $def): array
    {
        $def += self::blank((string) ($def['key'] ?? ''));
        $base = Theme::shippedTokens('tuxedo')['root'];
        $root = (array) $def['root'];
        foreach (array_keys(self::TOKENS) as $token) {
            if (!isset($root[$token]) || $root[$token] === '') {
                $root[$token] = (string) ($base[$token] ?? ($token === '--ink-on-strong' ? '#ffffff' : ''));
            }
        }
        $def['root'] = $root;
        foreach (['nav', 'rail'] as $part) {
            $chrome = (array) $def[$part];
            foreach (array_keys(self::names($part)) as $token) {
                if (!isset($chrome[$token]) || $chrome[$token] === '') {
                    $chrome[$token] = (string) $root[$token];
                }
            }
            $def[$part] = $chrome;
        }
        // LIGHT OR DARK IS WORKED OUT, each block's from the colour it is
        // painted with: the bar's is its --surface (nav.css), the page's and
        // the sidebar's their --bg. A background that is no #hex colour
        // leaves what the block said, and light where it said nothing.
        foreach (['root' => '--bg', 'nav' => '--surface', 'rail' => '--bg'] as $part => $background) {
            $block = (array) $def[$part];
            $colour = (string) ($block[$background] ?? '');
            if (Theme::contrast($colour, '#000000') !== null) {
                $block['--color-scheme'] = Theme::isDark($colour) ? 'dark' : 'light';
            } elseif (!in_array($block['--color-scheme'] ?? '', ['light', 'dark'], true)) {
                $block['--color-scheme'] = 'light';
            }
            $block['--picker-invert'] = $block['--color-scheme'] === 'dark' ? '0.6' : '0';
            $def[$part] = $block;
        }
        $def['logo_place'] = isset(self::PLACES[(string) $def['logo_place']]) ? (string) $def['logo_place'] : 'logo-and-name';
        $def['signin_place'] = isset(self::PLACES[(string) $def['signin_place']]) ? (string) $def['signin_place'] : 'logo';
        $def['logo_height'] = max(16, min(64, (int) $def['logo_height']));
        return $def;
    }

    /**
     * A stylesheet's header: the comments it opens with, however many it is
     * written as, when the first names the theme. A line written in a comment
     * of its own under the name is a line of the header as much as one inside
     * it, so neither is lost when the builder writes the file again.
     */
    private const HEADER = '/^\s*\/\*(.*?)\*\/((?:\s*\/\*.*?\*\/)*)/s';

    /**
     * The header's lines: each known label's value, and the rest as notes.
     *
     * @return array<string, string>
     */
    private static function header(string $css): array
    {
        $out = array_fill_keys(self::LINES, '') + ['notes' => ''];
        if (preg_match(self::HEADER, $css, $m) !== 1 || !str_contains($m[1], 'Name:')) {
            return $out;
        }
        preg_match_all('/\/\*(.*?)\*\//s', $m[2], $more);
        $notes = [];
        foreach (explode("\n", implode("\n", array_merge([$m[1]], $more[1]))) as $line) {
            $line = trim($line, " \t*");
            $hit = false;
            foreach (self::LINES as $label) {
                if (preg_match('/^' . preg_quote($label, '/') . ':\s*(.*)$/', $line, $lm) === 1) {
                    $out[$label] = trim($lm[1]);
                    $hit = true;
                    break;
                }
            }
            if (!$hit && !str_starts_with($line, 'Saved by Settings') && !str_starts_with($line, 'blocks above "Rules of its own"')) {
                $notes[] = $line;
            }
        }
        $out['notes'] = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $notes)));
        return $out;
    }

    private static function withoutHeader(string $css): string
    {
        if (preg_match(self::HEADER, $css, $m) === 1 && str_contains($m[1], 'Name:')) {
            return substr($css, strlen($m[0]));
        }
        return $css;
    }

    /**
     * The stylesheet's top-level pieces, in order: each rule, an @-rule with
     * its nested block whole, with the comments and space before it.
     *
     * @return list<array{text: string, selector: string, body: string}>
     */
    private static function chunks(string $css): array
    {
        $out = [];
        $n = strlen($css);
        $start = 0;
        $depth = 0;
        $open = -1;
        for ($i = 0; $i < $n; $i++) {
            $c = $css[$i];
            if ($c === '/' && $i + 1 < $n && $css[$i + 1] === '*') {
                $end = strpos($css, '*/', $i + 2);
                $i = $end === false ? $n : $end + 1;
                continue;
            }
            if ($c === '"' || $c === "'") {
                for ($i++; $i < $n && $css[$i] !== $c; $i++) {
                    if ($css[$i] === '\\') {
                        $i++;
                    }
                }
                continue;
            }
            if ($c === '{') {
                if ($depth === 0) {
                    $open = $i;
                }
                $depth++;
            } elseif ($c === '}' && $depth > 0) {
                $depth--;
                if ($depth === 0) {
                    $head = (string) preg_replace('/\/\*.*?\*\//s', '', substr($css, $start, $open - $start));
                    $out[] = [
                        'text'     => substr($css, $start, $i + 1 - $start),
                        'selector' => trim((string) preg_replace('/\s+/', ' ', $head)),
                        'body'     => substr($css, $open + 1, $i - $open - 1),
                    ];
                    $start = $i + 1;
                }
            }
        }
        if (trim(substr($css, $start)) !== '') {
            $out[] = ['text' => substr($css, $start), 'selector' => '', 'body' => ''];
        }
        return $out;
    }

    /**
     * A block's declarations: the ones named, and the rest kept as written.
     *
     * @param list<string> $names
     * @return array{0: array<string, string>, 1: string}
     */
    private static function declarations(string $body, array $names): array
    {
        $body = (string) preg_replace('/\/\*.*?\*\//s', '', $body);
        $known = [];
        $rest = [];
        foreach (self::split($body) as $decl) {
            if (preg_match('/^\s*([a-z0-9_-]+)\s*:\s*(.+?)\s*$/is', $decl, $m) !== 1) {
                continue;
            }
            $name = strtolower($m[1]);
            if (in_array($name, $names, true)) {
                $known[$name] = trim($m[2]);
            } else {
                $rest[] = $name . ': ' . trim($m[2]) . ';';
            }
        }
        return [$known, implode("\n", $rest)];
    }

    /** A block's declarations split at the semicolons outside brackets and quotes. */
    private static function split(string $body): array
    {
        $out = [];
        $cur = '';
        $depth = 0;
        $quote = '';
        for ($i = 0, $n = strlen($body); $i < $n; $i++) {
            $c = $body[$i];
            if ($quote !== '') {
                $cur .= $c;
                if ($c === '\\' && $i + 1 < $n) {
                    $cur .= $body[++$i];
                } elseif ($c === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($c === ';' && $depth === 0) {
                $out[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        if (trim($cur) !== '') {
            $out[] = $cur;
        }
        return $out;
    }

    /** @return array{0: ?string, 1: string} one declaration's value taken out of kept-as-written lines */
    private static function takeOut(string $extra, string $name): array
    {
        $value = null;
        $keep = [];
        foreach (explode("\n", $extra) as $line) {
            if (preg_match('/^\s*' . preg_quote($name, '/') . '\s*:\s*(.*?);?\s*$/i', $line, $m) === 1) {
                $value = trim($m[1]);
                continue;
            }
            if (trim($line) !== '') {
                $keep[] = $line;
            }
        }
        return [$value, implode("\n", $keep)];
    }

    private static function placeKey(string $said, string $default): string
    {
        foreach (self::PLACES as $key => $label) {
            if (strtolower($said) === strtolower($label) || strtolower($said) === $key) {
                return $key;
            }
        }
        return $default;
    }

    /** @param array<string, string> $props */
    private static function block(array $props): string
    {
        $out = '';
        foreach ($props as $name => $value) {
            $out .= '  ' . $name . ': ' . trim((string) $value) . ";\n";
        }
        return $out;
    }

    private static function extra(string $extra): string
    {
        $extra = trim($extra);
        return $extra === '' ? '' : '  ' . str_replace("\n", "\n  ", $extra) . "\n";
    }

    private static function oneLine(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace(['*/', '/*'], '', $s)));
    }
}
