<?php

declare(strict_types=1);

/**
 * admin-theme — a site's admin themes, from the command line.
 *
 *   php admin/bin/admin-theme.php list
 *   php admin/bin/admin-theme.php check www/site/admin-themes/<key>.css
 *   php admin/bin/admin-theme.php create <key> <name> [<from>]
 *   php admin/bin/admin-theme.php duplicate <from> <key> <name>
 *   php admin/bin/admin-theme.php show <key>
 *   php admin/bin/admin-theme.php set <key> <field> <value> [<field> <value> ...]
 *   php admin/bin/admin-theme.php use <key>
 *   php admin/bin/admin-theme.php delete <key>
 *   php admin/bin/admin-theme.php put-back <key>
 *   php admin/bin/admin-theme.php --self-test
 *
 * A site's own admin theme is one stylesheet in `www/site/admin-themes/`,
 * named for its key (`Ui\Theme`). It is written the way Tuxedo's block in
 * `www/admin/assets/css/tokens/signature-styles.css` is: a
 * `:root[data-theme="<key>"]` block with every token, blocks scoped to
 * `.nav-top` and to the sidebar (`.nav-rail`, `.sb`) for chrome of its own,
 * and a comment line `Name: <name>`. A file named for a theme the CMS ships
 * is the site's changes to that theme: it need hold only what it changes,
 * and the theme as shipped stays beneath it. A theme is its colours and its
 * logos, and those are all the builder sets: no typeface, no corners, no
 * sizes or effects, and no light or dark, which it works out from each
 * background. Whatever else a file written by hand holds is left as it is
 * found. No theme names corners: Square or Rounded is each account's own
 * choice, made on its page, and a `Corners:` line in a file does nothing,
 * which `check` says.
 *
 *   list   every theme, the CMS's and the site's own, which is in use, and
 *          which the site offers: all of them, or the ones config.php names
 *          in 'admin_themes'; then the shipped themes the site deleted
 *   check  whether a theme is ready: its file name is a plain key; it
 *          holds its `:root[data-theme]` block with
 *          every token Tuxedo's has; a top bar or sidebar block of its own
 *          sets every token Tuxedo's do, and a sidebar block covers the rail,
 *          the sidebar, an entry's side column and the drawer on a phone, as
 *          Tuxedo's does; nothing in it loads from another site (`@import`,
 *          or an address with a scheme or beginning `//`, save an SVG's
 *          namespace inside a `data:` address, which loads nothing); and its
 *          text reads on its backgrounds, at 4.5:1 (WCAG AA): the ink on the
 *          page and on a card, the second ink on a card, the hero's and the
 *          inset's, a primary button's text (`--ink-on-strong`, white unless
 *          the theme sets it) on the button, which is its solid colour or
 *          else its accent, and the ink of its top bar and sidebar on their
 *          own backgrounds and on a selected row
 *   create, duplicate, show, set, use, delete, put-back
 *          the admin theme builder's own work (Settings → Admin themes),
 *          through the same code (`Ui\ThemeFile`), on any theme, the ones
 *          the CMS ships included: a new theme is a copy of any theme, made
 *          as it is; `show` prints its fields as JSON and `set` takes the
 *          same names (USAGE lists them), checked as the screen checks them,
 *          so a refusal writes nothing; `use` makes a theme the one in use,
 *          which every account that has not chosen its own wears; `delete`
 *          removes any theme but the one in use, and accounts that wore it
 *          wear the one in use; `put-back` returns a shipped theme the site
 *          deleted, as shipped
 *
 * Exit status: 0 ready (or listed), 1 not ready, 2 bad usage.
 *
 * One of the operator scripts in admin/bin/ that ship in a package (listed in
 * admin/core/Update/ownership.php).
 */

use Cms\Ui\Theme;
use Cms\Ui\ThemeFile;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', dirname(__DIR__, 2) . '/www');
require ROOT_PATH . '/vendor/autoload.php';

// THE SITE'S DATABASE, which a theme's logos are checked against (pictures
// in its library): connected only when a command asks it, which check and
// the self-test never do, so they run on a copy with no site set up.
if (is_file(ROOT_PATH . '/config/config.php')) {
    \Cms\Database\Database::init(require ROOT_PATH . '/config/config.php');
}

const USAGE = "Usage:\n"
    . "  php admin/bin/admin-theme.php list                       every theme, and which the site offers\n"
    . "  php admin/bin/admin-theme.php check <file>               whether a site's own theme is ready\n"
    . "  php admin/bin/admin-theme.php create <key> <name> [<from>]   a new theme, a copy of <from> (default: the theme in use)\n"
    . "  php admin/bin/admin-theme.php duplicate <from> <key> <name>  the same, from any theme\n"
    . "  php admin/bin/admin-theme.php show <key>                 a theme's fields, as JSON\n"
    . "  php admin/bin/admin-theme.php set <key> <field> <value> [<field> <value> ...]\n"
    . "        fields: name, logo, logo_dark (library ids), logo_place, signin_place\n"
    . "        (logo-and-name|logo|name), logo_height (px), and any colour as root.--bg,\n"
    . "        nav.--surface (the top bar's background), rail.--bg (the sidebar's),\n"
    . "        rail.--surface-2, ... A theme has no other field.\n"
    . "  php admin/bin/admin-theme.php use <key>                  make a theme the one in use\n"
    . "  php admin/bin/admin-theme.php delete <key>               remove any theme but the one in use\n"
    . "  php admin/bin/admin-theme.php put-back <key>             return a shipped theme the site deleted\n";

/** The page's tokens, every one a theme's :root block sets (`Ui\ThemeFile`), as the self-test samples them. */
const TOKENS = ThemeFile::TOKENS;

/** Why a theme is not ready, or [] when it is (`Ui\ThemeFile::problems()`, which the builder also asks). */
function problems(string $key, string $css): array
{
    return ThemeFile::problems($key, $css);
}

/** Say a refusal's reasons and leave with 1, or go on. */
function refused(array $problems): void
{
    if ($problems === []) {
        return;
    }
    echo "NOT SAVED\n";
    foreach ($problems as $problem) {
        echo "  - {$problem}\n";
    }
    exit(1);
}

/** Tuxedo's blocks under another key, its accent the darker green its buttons need: a theme that is ready. */
function sample(string $key): string
{
    $chrome = " --ink: #f5f5f6; --ink-2: #b4bdc7; --ink-3: #8b95a3; --ink-disabled: #424b58;\n"
        . "  --border: #1a2230; --border-strong: #2a3340; --hover: rgba(255, 255, 255, 0.05); --active: rgba(255, 255, 255, 0.08);\n"
        . "  --color-scheme: dark; --picker-invert: 0.6;\n";

    return "/* Name: Self test */\n"
        . ":root[data-theme=\"{$key}\"] {\n"
        . "  --bg: #edf1f5; --surface: #fafcfd; --surface-2: #e1e6eb; --ink: #0c1219; --ink-2: #4a5360; --ink-3: #57636f;\n"
        . "  --ink-disabled: #bcc3cc; --border: #d6dbe1; --border-strong: #bcc4cc; --accent: #167a3e; --accent-strong: #11612f;\n"
        . "  --accent-soft: rgba(27, 148, 75, 0.10); --hover: rgba(0, 0, 0, 0.04); --active: rgba(0, 0, 0, 0.07);\n"
        . "  --focus: rgba(27, 148, 75, 0.45); --danger: #b73d3d; --danger-soft: rgba(183, 61, 61, 0.10); --warning: #a17a30;\n"
        . "  --warning-soft: rgba(161, 122, 48, 0.10); --shadow: 0 4px 12px rgba(0, 0, 0, 0.10); --color-scheme: light;\n"
        . "  --picker-invert: 0; --surface-hero: #0d1218; --ink-hero: #f5f5f6; --surface-inset: #fafcfd; --ink-inset: #0c1219;\n"
        . "}\n"
        . ":root[data-theme=\"{$key}\"] .nav-rail,\n:root[data-theme=\"{$key}\"] .sb,\n"
        . ":root[data-theme=\"{$key}\"] .entity-rail-col,\n:root[data-theme=\"{$key}\"] .nav-drawer {\n"
        . "  --bg: #06090c; --surface: #161c25; --surface-2: #1d2530;" . $chrome . "}\n"
        . ":root[data-theme=\"{$key}\"] .nav-top {\n"
        . "  --bg: #0d1218; --surface: #0d1218; --surface-2: #161c25;" . $chrome . "}\n";
}

/** A theme the CMS ships written out whole under another key, as a copy of it starts. */
function copyOf(string $from, string $key): string
{
    return str_replace('data-theme="' . $from . '"', 'data-theme="' . $key . '"', ThemeFile::css($from, ThemeFile::asShipped($from)));
}

/**
 * What `check` adds about a stylesheet's `Corners:` line, or '' when it has
 * none: no theme names corners, so the line does nothing.
 */
function cornersNote(string $css): string
{
    return preg_match('/^\s*(?:\/\*+|\*+)?\s*Corners\s*:/mi', $css) === 1
        ? "  Its Corners line does nothing: no theme names corners. Square or Rounded is each account's own choice, on its page.\n"
        : '';
}

/** `$css` with `$old`, which must be in it exactly once, made `$new`: a case whose change no longer applies fails, not passes. */
function swap(string $css, string $old, string $new): string
{
    if (substr_count($css, $old) !== 1) {
        fwrite(STDERR, "self-test: the sample does not hold '{$old}' exactly once\n");
        exit(1);
    }
    return str_replace($old, $new, $css);
}

$args = array_slice($argv, 1);

if ($args === ['--self-test']) {
    // EVERY RULE MUST BE ABLE TO FAIL: Tuxedo under another key is ready, and
    // each sabotage of it must be refused. The site's own settings (the theme
    // in use, the shipped themes it deleted) are set here and never read, so
    // the test says the same on every site and on a copy with none set up.
    Theme::keep('', []);
    $good = sample('selftest');
    $rounded = swap($good, "/* Name: Self test */\n", "/* Name: Self test\n   Corners: rounded */\n");
    $pageOnly = strstr($good, ':root[data-theme="selftest"] .nav-rail', true);
    if ($pageOnly === false) {
        fwrite(STDERR, "self-test: the sample has no sidebar block\n");
        exit(1);
    }
    // Carton's select chevron, as signature-styles.css draws it, in a site's
    // theme; and the same drawn unquoted, its quotes and spaces escaped.
    $chevron = ":root[data-theme=\"selftest\"] .select { background-image: url(\"data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg'"
        . " width='12' height='12' viewBox='0 0 12 12' fill='none' stroke='%235B544A' stroke-width='1.5'><path d='M3 5l3 3 3-3'/></svg>\"); }\n";
    $bare = ":root[data-theme=\"selftest\"] .select { background-image: url(data:image/svg+xml;utf8,%3Csvg%20xmlns=%27http://www.w3.org/2000/svg%27%3E"
        . "%3Cpath%20d=%27M3%205l3%203%203-3%27/%3E%3C/svg%3E); }\n";
    $cases = [
        'Tuxedo under another key is ready'           => ['selftest', $good, false],
        'dark button text on a pale accent is ready'  => ['selftest', swap($good, '--accent: #167a3e;', '--accent: #9fe0b8; --ink-on-strong: #0c1219;'), false],
        'no top bar or sidebar of its own, as Pearl, is ready' => ['selftest', $pageOnly, false],
        'a token left out'                            => ['selftest', swap($good, ' --ink-3: #57636f;', ''), true],
        'an @import'                                  => ['selftest', $good . "@import url(theme.css);\n", true],
        'a font from another site'                    => ['selftest', $good . "@font-face { src: url(https://fonts.example/x.woff2); }\n", true],
        'a font from another site, //'                => ['selftest', $good . "@font-face { src: url(//fonts.example/x.woff2); }\n", true],
        'a select\'s chevron drawn in a data: address, as Carton\'s, is ready' => ['selftest', $good . $chevron, false],
        'the same in single quotes is ready'          => ['selftest', $good . strtr($chevron, ['"' => "'", "'" => '"']), false],
        'the same unquoted is ready'                  => ['selftest', $good . $bare, false],
        'the SVG namespace as an address of its own'  => ['selftest', $good . "@font-face { src: url(" . ThemeFile::SVG_NAMESPACE . "); }\n", true],
        'another address inside a data: address'      => ['selftest', $good . str_replace('<path', "<image href='https://pictures.example/x.png'/><path", $chevron), true],
        'grey ink on the page'                        => ['selftest', swap($good, '--ink: #0c1219;', '--ink: #c0c4c8;'), true],
        'white on a pale accent'                      => ['selftest', swap($good, '--accent: #167a3e;', '--accent: #9fe0b8;'), true],
        'dark ink on the dark top bar'                => ['selftest', swap($good, "--bg: #0d1218; --surface: #0d1218; --surface-2: #161c25; --ink: #f5f5f6;",
                                                              "--bg: #0d1218; --surface: #0d1218; --surface-2: #161c25; --ink: #1a1f26;"), true],
        'a sidebar block without the whole set'       => ['selftest', swap($good, ' --surface-2: #1d2530;', ''), true],
        'a top bar block without the whole set'       => ['selftest', swap($good, ' --surface: #0d1218;', ''), true],
        'a sidebar block that leaves out the drawer'  => ['selftest', swap($good, ",\n:root[data-theme=\"selftest\"] .nav-drawer {", ' {'), true],
        'a pale selected row in the dark sidebar'     => ['selftest', swap($good, '--surface-2: #1d2530;', '--surface-2: #e1e6eb;'), true],
        'a shipped theme\'s key, every token set, is ready' => ['tuxedo', sample('tuxedo'), false],
        'a shipped theme\'s key with one colour changed is ready' => ['carton', ":root[data-theme=\"carton\"] { --accent: #2A2620; }\n", false],
        'a shipped theme\'s key with a top bar colour changed is ready' => ['carton', ":root[data-theme=\"carton\"] .nav-top { --ink-2: #C9C1B4; }\n", false],
        'a shipped theme\'s key with ink the page\'s colour' => ['carton', ":root[data-theme=\"carton\"] { --ink: #F6F1E8; }\n", true],
        'a shipped theme\'s key that loads from another site' => ['carton', ":root[data-theme=\"carton\"] { --accent: #2A2620; }\n@import url(https://themes.example/x.css);\n", true],
        'one colour alone under a key the CMS does not ship' => ['selftest', ":root[data-theme=\"selftest\"] { --accent: #167a3e; }\n", true],
        // A green theme's button is its solid green, on which white reads,
        // and the site's own accent once there is one.
        'Tuxedo with a border changed is ready'       => ['tuxedo', ":root[data-theme=\"tuxedo\"] { --border: #D0D6DD; }\n", false],
        'button text too pale for its green'          => ['tuxedo', ":root[data-theme=\"tuxedo\"] { --ink-on-strong: #C8E6D2; }\n", true],
        'white on an accent of the site\'s own under 4.5:1' => ['tuxedo', ":root[data-theme=\"tuxedo\"] { --accent: #1C9A4E; }\n", true],
        'the same with a solid colour of its own is ready' => ['tuxedo', ":root[data-theme=\"tuxedo\"] { --accent: #1C9A4E; --accent-solid: #0B6B33; }\n", false],
        'a last declaration without its semicolon is read' => ['tuxedo', ":root[data-theme=\"tuxedo\"] { --accent: #1C9A4E }\n", true],
        'a file name that is not a plain key'         => ['Self_Test', sample('Self_Test'), true],
        'a file name that is not its key'             => ['other', $good, true],
        'a colour that cannot be measured'            => ['selftest', swap($good, '--ink: #0c1219;', '--ink: var(--x);'), true],
        // A theme names no corners, so a line that does is a note: ready
        // whatever it says, and `check` says the line does nothing.
        'a Corners line beside its Name is ready'     => ['selftest', $rounded, false],
        'a Corners line with any word is ready'       => ['selftest', swap($good, "/* Name: Self test */\n", "/* Name: Self test */\n/* Corners: soft */\n"), false],
    ];
    foreach (Theme::SHIPPED as $key) {
        $cases[$key . ' as the CMS ships it is ready'] = [$key, '', false];
        $cases['a copy of ' . $key . ' is ready']      = ['selftest', copyOf($key, 'selftest'), false];
    }
    $wrong = 0;
    foreach ($cases as $case => [$key, $css, $refused]) {
        $got = problems($key, $css) !== [];
        if ($got !== $refused) {
            $wrong++;
            echo "  FAIL  {$case}: " . ($refused ? 'not refused' : 'refused: ' . implode(' ', problems($key, $css))) . "\n";
        }
    }

    // CORNERS ARE AN ACCOUNT'S OWN AND NO THEME NAMES THEM: a stylesheet
    // with a Corners line reads as the same theme without it, a page's
    // corners are worked out from its viewer alone, and the builder keeps
    // the line as the note it is.
    $corners = [
        'a theme with a Corners line reads as the same theme without it' => static fn (): bool =>
            Theme::read('selftest', $rounded) === Theme::read('selftest', $good) && !array_key_exists('corners', (array) Theme::read('selftest', $rounded)),
        'a page\'s corners are its viewer\'s own: Rounded once chosen, Square until then and with nobody signed in' => static fn (): bool =>
            [Theme::resolveRadius(['radius_pref' => 'modern']), Theme::resolveRadius(['radius_pref' => 'classic']), Theme::resolveRadius(['radius_pref' => null]),
                Theme::resolveRadius(['radius_pref' => 'rounded']), Theme::resolveRadius(null)] === ['modern', 'classic', 'classic', 'classic', 'classic'],
        'and nothing but the viewer is asked: no theme has a say' => static fn (): bool =>
            (new ReflectionMethod(Theme::class, 'resolveRadius'))->getNumberOfParameters() === 1
            && !method_exists(Theme::class, 'corners') && !method_exists(Theme::class, 'cornersSaid'),
        'the builder has no corners to hold, and keeps a Corners line as a note' => static fn (): bool =>
            !array_key_exists('corners', ThemeFile::parse('selftest', $rounded))
            && ThemeFile::parse('selftest', $rounded)['notes'] === 'Corners: rounded'
            && substr_count(ThemeFile::css('selftest', ThemeFile::parse('selftest', $rounded)), 'Corners') === 1,
        'and one written as a comment of its own under the name is kept the same, through any number of saves' => static function () use ($good): bool {
            $apart = swap($good, "/* Name: Self test */\n", "/* Name: Self test */\n/* Corners: rounded */\n");
            $once  = ThemeFile::css('selftest', ThemeFile::parse('selftest', $apart));
            return ThemeFile::parse('selftest', $apart)['notes'] === 'Corners: rounded' && ThemeFile::parse('selftest', $apart)['name'] === 'Self test'
                && substr_count($once, 'Corners: rounded') === 1 && ThemeFile::css('selftest', ThemeFile::parse('selftest', $once)) === $once
                && ThemeFile::parse('selftest', $apart)['root'] === ThemeFile::parse('selftest', $good)['root'];
        },
        'check says a Corners line does nothing, and says nothing of corners without one' => static fn (): bool =>
            str_contains(cornersNote($rounded), 'does nothing') && cornersNote($good) === '' && cornersNote("/* Name: X */\n/* corners: Rounded */\n") !== '',
    ];
    foreach ($corners as $case => $holds) {
        if (!$holds()) {
            $wrong++;
            echo "  FAIL  {$case}\n";
        }
    }

    // A THEME IS ITS COLOURS AND ITS LOGOS, AND IT HAS NO OTHER FIELD: no
    // typeface, no corners, no size or effect, no switch for light or dark,
    // no box of CSS. The lists written out here are that rule, not a copy of
    // the code's: a field added to the builder, on the screen or at a
    // terminal, turns a case red until the rule itself is changed.
    $colours = ['--bg', '--surface', '--surface-2', '--border', '--border-strong', '--ink', '--ink-2', '--ink-3', '--ink-disabled',
        '--accent', '--accent-strong', '--accent-soft', '--ink-on-strong', '--focus', '--hover', '--active',
        '--danger', '--danger-soft', '--warning', '--warning-soft', '--surface-hero', '--ink-hero', '--surface-inset', '--ink-inset'];
    $chrome = ['--bg', '--surface', '--surface-2', '--ink', '--ink-2', '--ink-3', '--ink-disabled', '--border', '--border-strong', '--hover', '--active'];
    $sorted = static function (array $list): array {
        sort($list);
        return $list;
    };
    $fieldsOf = static fn (string $part): array => $sorted(array_keys(array_filter(ThemeFile::names($part), static fn (string $name): bool => $name !== '')));
    $parsed  = ThemeFile::parse('selftest', $good);
    $written = static fn (array $def): string => ThemeFile::css('selftest', $def);
    $sent    = static fn (array $post, ?array $def = null): string => $written(\Cms\Controllers\Admin\AdminThemeController::fromPost($def ?? $parsed, $post));
    $block   = static fn (string $css, string $scope): array => ThemeFile::blockOf(ThemeFile::rules($css), ':root[data-theme="selftest"]' . $scope) ?? [];
    $hasEach = static fn (string $css, array $each): bool => array_filter($each, static fn (string $text): bool => substr_count($css, $text) !== 1) === [];

    // The editor's own source: the colours it draws, and every control it names.
    $screen = (string) file_get_contents(ROOT_PATH . '/admin/templates/settings/admin-theme.php');
    $drawn  = ['root' => [], 'nav' => [], 'rail' => []];
    preg_match_all('/\$group\(\'(root|nav|rail)\',\s*\[([^\]]*)\]/', $screen, $groups, PREG_SET_ORDER);
    foreach ($groups as $call) {
        preg_match_all('/\'(--[a-z0-9-]+)\'/', $call[2], $tokens);
        $drawn[$call[1]] = array_merge($drawn[$call[1]], $tokens[1]);
    }
    preg_match_all('/\bname="([^"]*)"/', $screen, $named);
    preg_match_all('/FieldRenderer::(\w+)\(\'([a-z_]+)\'/', $screen, $pickers, PREG_SET_ORDER);
    $controls = $sorted(array_merge($named[1], array_map(static fn (array $call): string => $call[1] . ':' . $call[2], $pickers)));

    // A stylesheet written by hand, with what the builder has no field for.
    $byHand = swap($good, "/* Name: Self test */\n", "/* Name: Self test\n   Made by hand for a client. */\n/* Its colours are the style guide's. */\n");
    $byHand = swap($byHand, '--picker-invert: 0; --surface-hero', '--picker-invert: 0; --font-sans: Georgia, serif; --surface-hero');
    $byHand = swap($byHand, '--bg: #0d1218; --surface: #0d1218;', 'border-bottom-width: 3px; --bg: #0d1218; --surface: #0d1218;')
        . ":root[data-theme=\"selftest\"] .btn { letter-spacing: 0.02em; }\n";
    $itsOwn = ['Made by hand for a client.', "Its colours are the style guide's.", '--font-sans: Georgia, serif;', 'border-bottom-width: 3px;',
        '--shadow: 0 4px 12px rgba(0, 0, 0, 0.10);', ':root[data-theme="selftest"] .btn { letter-spacing: 0.02em; }'];

    // Every declaration a stylesheet makes under a key, each rule's selectors
    // taken one by one and a later one over an earlier: read here on its own,
    // not through the builder's reader.
    $declared = static function (string $css, string $key): array {
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        $out = [];
        preg_match_all('/([^{}]+)\{((?:[^{}"\']|"[^"]*"|\'[^\']*\')*)\}/', $css, $found, PREG_SET_ORDER);
        foreach ($found as [, $selectors, $body]) {
            preg_match_all('/([a-z0-9-]+)\s*:\s*((?:[^;"\'()]|"[^"]*"|\'[^\']*\'|\((?:[^()"\']|"[^"]*"|\'[^\']*\')*\))+)/i', $body, $decls, PREG_SET_ORDER);
            foreach (explode(',', $selectors) as $selector) {
                $selector = (string) preg_replace('/\s+/', ' ', trim($selector));
                if (!str_starts_with($selector, ':root[data-theme="' . $key . '"]')) {
                    continue;
                }
                foreach ($decls as [, $property, $value]) {
                    $out[$selector . ' | ' . strtolower($property)] = trim($value);
                }
            }
        }
        return $out;
    };

    // Each theme the CMS ships, through the builder with no word of light or dark.
    $asShipped = static function (string $key) use ($written, $block): bool {
        $t    = Theme::shippedTokens($key);
        $bare = static fn (?array $tokens): array => array_diff_key($tokens ?? [], ['--color-scheme' => 1, '--picker-invert' => 1]);
        $css  = $written(['key' => 'selftest', 'name' => $key, 'root' => $bare($t['root']), 'nav' => $bare($t['nav']), 'rail' => $bare($t['rail'])]);
        foreach (['root' => '', 'nav' => ' .nav-top', 'rail' => ' .sb'] as $part => $scope) {
            $ships = ($t[$part] ?? []) + $t['root'];
            $got   = $block($css, $scope);
            if (($got['--color-scheme'] ?? '') !== $ships['--color-scheme'] || (float) ($got['--picker-invert'] ?? -1) !== (float) $ships['--picker-invert']) {
                return false;
            }
        }
        return true;
    };
    $shippedColours = static function () use ($fieldsOf): bool {
        foreach (Theme::SHIPPED as $key) {
            $t = Theme::shippedTokens($key);
            foreach (['root', 'nav', 'rail'] as $part) {
                foreach ($fieldsOf($part) as $token) {
                    if (!ThemeFile::isColour((string) (($t[$part] ?? [])[$token] ?? $t['root'][$token] ?? ''))) {
                        return false;
                    }
                }
            }
        }
        return true;
    };

    $fields = [
        'the fields that are no colour are the name and the logos' => static fn (): bool =>
            ThemeFile::FIELDS === ['name', 'logo', 'logo_dark', 'logo_place', 'signin_place', 'logo_height'],
        'the page\'s other fields are its colours' => static fn (): bool => $fieldsOf('root') === $sorted($colours),
        'the top bar\'s and the sidebar\'s are theirs' => static fn (): bool =>
            $fieldsOf('nav') === $sorted(array_values(array_diff($chrome, ['--bg']))) && $fieldsOf('rail') === $sorted(array_merge($chrome, ['--accent'])),
        'the sidebar\'s accent is its own when its block names one, the page\'s when it does not, and a top bar\'s is no field' => static function () use ($good): bool {
            $rail = '--bg: #06090c; --surface: #161c25;';
            $own  = ThemeFile::parse('selftest', swap($good, $rail, '--accent: #abcdef; ' . $rail));
            $bar  = ThemeFile::parse('selftest', swap($good, '--bg: #0d1218; --surface: #0d1218;', '--accent: #fedcba; --bg: #0d1218; --surface: #0d1218;'));
            return ThemeFile::parse('selftest', $good)['rail']['--accent'] === '#167a3e' && $own['rail']['--accent'] === '#abcdef' && $own['rail_extra'] === ''
                && !isset($bar['nav']['--accent']) && $bar['nav_extra'] === '--accent: #fedcba;' && problems('selftest', $good) === [];
        },
        'every one of them is a colour in each theme the CMS ships' => $shippedColours,
        'the screen draws each of them, and no other colour' => static fn (): bool =>
            $sorted($drawn['root']) === $fieldsOf('root') && $sorted($drawn['nav']) === $fieldsOf('nav') && $sorted($drawn['rail']) === $fieldsOf('rail'),
        'the screen has no other field' => static fn (): bool => $controls === $sorted(
            ['name', 'logo_place', 'logo_height', 'signin_place', 'renderImage:logo', 'renderImage:logo_dark', "' . h(\$part) . '[' . h(\$token) . ']"]
        ) && !str_contains($screen, '<textarea'),
        'a form that sends anything else changes nothing' => static fn (): bool => $sent([
            'font' => 'fira-sans', 'bar_edge' => '3', 'rules' => 'body { display: none; }', 'corners' => 'rounded', 'notes' => 'A note.', 'key' => 'other',
            'root_extra' => '--font-sans: serif;', 'nav_extra' => 'border-bottom-width: 9px;', 'rail_extra' => 'width: 9px;',
            'root' => ['--shadow' => '0 0 9px #ff0000', '--color-scheme' => 'dark', '--picker-invert' => '1', '--font-sans' => 'serif', '--radius' => '9px'],
            'nav'  => ['--color-scheme' => 'light', '--picker-invert' => '0', '--bg' => '#ffffff', 'border-bottom-width' => '9px'],
            'rail' => ['--color-scheme' => 'light', '--picker-invert' => '0', '--shadow' => 'none'],
        ]) === $written($parsed),
        'and one that sends its fields changes each' => static fn (): bool => $hasEach($sent([
            'name' => 'Renamed', 'logo' => '12', 'logo_dark' => '13', 'logo_place' => 'name', 'signin_place' => 'logo-and-name', 'logo_height' => '40',
            'root' => ['--border' => '#123456'], 'nav' => ['--border' => '#234567'], 'rail' => ['--border' => '#345678'],
        ]), ['Name: Renamed', 'Logo: 12', 'Logo on dark: 13', 'Logo placement: name alone', 'Sign-in placement: logo and name', 'Logo height: 40',
            '--brand-mark-h: 40px;', '--border: #123456;', '--border: #234567;', '--border: #345678;']),
        'light or dark is worked out from each background, whatever was said' => static function () use ($sent, $block): bool {
            $css = $sent(['root' => ['--bg' => '#101418', '--color-scheme' => 'light'], 'nav' => ['--surface' => '#f4f4f4'], 'rail' => ['--bg' => '#fafafa']]);
            return [$block($css, '')['--color-scheme'], $block($css, '')['--picker-invert'], $block($css, ' .nav-top')['--color-scheme'],
                $block($css, ' .nav-top')['--picker-invert'], $block($css, ' .sb')['--color-scheme']] === ['dark', '0.6', 'light', '0', 'light'];
        },
        'each theme the CMS ships comes out light or dark as it ships' => static fn (): bool =>
            array_filter(Theme::SHIPPED, static fn (string $key): bool => !$asShipped($key)) === [],
        'what else a stylesheet holds is kept as it is found' => static fn (): bool =>
            $hasEach($written(ThemeFile::parse('selftest', $byHand)), $itsOwn)
            && $hasEach($sent(['root' => ['--border' => '#123456']], ThemeFile::parse('selftest', $byHand)), array_merge($itsOwn, ['--border: #123456;'])),
        'a block written as two rules is one block: the later rule wins, and nothing of either is lost' => static function () use ($good): bool {
            $first = swap($good, '--bg: #0d1218; --surface: #0d1218;', 'border-bottom-width: 3px; --bg: #0d1218; --surface: #0d1218;');
            $def   = ThemeFile::parse('selftest', $first . ":root[data-theme=\"selftest\"] .nav-top { border-bottom-color: #123456; --ink-2: #c0c8d0; }\n");
            $css   = ThemeFile::css('selftest', $def);
            return $def['nav']['--surface'] === '#0d1218' && $def['nav']['--ink-2'] === '#c0c8d0'
                && $def['nav_extra'] === "border-bottom-width: 3px;\nborder-bottom-color: #123456;"
                && substr_count($css, '.nav-top {') === 1 && substr_count($css, 'border-bottom-color: #123456;') === 1
                && substr_count($css, 'border-bottom-width: 3px;') === 1 && problems('selftest', $css) === [];
        },
        'a theme the CMS ships, written out whole, holds every declaration its own sheet makes under its key' => static function () use ($declared): bool {
            $sheet = (string) file_get_contents(PUBLIC_PATH . '/admin/assets/css/tokens/signature-styles.css');
            foreach (Theme::SHIPPED as $key) {
                $ships = $declared($sheet, $key);
                if (array_diff_assoc($ships, $declared(ThemeFile::css($key, ThemeFile::asShipped($key)), $key)) !== [] || ($key === 'carton' && count($ships) < 80)) {
                    return false;
                }
            }
            return true;
        },
        'the solid green is each green theme\'s in the token sheet, beside the accent it belongs to, and no other theme\'s' => static function (): bool {
            $css   = static fn (string $file): array => ThemeFile::rules((string) file_get_contents(PUBLIC_PATH . '/admin/assets/css/' . $file));
            $green = Theme::green();
            $names = array_flip(Theme::SOLID);
            $solid = array_map(static fn (array $values): string => (string) ($values[0] ?? ''), array_intersect_key($green, $names));
            // One accent and one solid pair, on which white reads as text must.
            if (count($green['--accent']) !== 1 || count($green['--accent-solid']) !== 1 || count($green['--accent-solid-hover']) !== 1
                || (float) Theme::contrast('#ffffff', $solid['--accent-solid']) < 4.5 || (float) Theme::contrast('#ffffff', $solid['--accent-solid-hover']) < 4.5) {
                return false;
            }
            $themes = 0;
            foreach ($css('tokens/signature-styles.css') as $rule) {
                $props = $rule['props'];
                $is    = in_array($props['--accent'] ?? '', $green['--accent'], true);
                $themes += $is ? 1 : 0;
                if (array_intersect_key($props, $names) !== ($is ? $solid : [])
                    || ($is && !in_array($props['--accent-strong'] ?? '', $green['--accent-strong'], true))) {
                    return false;
                }
            }
            return $themes === 6 && array_intersect_key(ThemeFile::blockOf($css('tokens-base.css'), ':root') ?? ['--accent-solid' => ''], $names) === [];
        },
        'a site\'s own accent takes the solid green off where it is set, and nowhere else' => static function () use ($good): bool {
            $page = ':root[data-theme="tuxedo"]';
            $both = ' { --accent-solid: initial; --accent-solid-hover: initial; }' . "\n";
            $copy = swap(copyOf('tuxedo', 'selftest'), "--accent: #1b944b;\n  --accent-strong: #167a3e;\n  --accent-soft: rgba(27, 148, 75, 0.10);", '--accent: #7a2e12; --accent-strong: #167a3e; --accent-soft: transparent;');
            $says = [
                'its page'                => [$page . ' { --accent: #7A2E12; }', 'tuxedo', $page . $both],
                'by a name'               => [$page . ' { --accent: var(--brand); }', 'tuxedo', $page . $both],
                'its sidebar alone'       => [$page . " { --accent: #1B944B; }\n" . $page . ' .sb, ' . $page . ' .nav-rail { --accent: #E0A030; }', 'tuxedo', $page . ' .sb, ' . $page . ' .nav-rail' . $both],
                'its pressed tone alone'  => [$page . ' { --accent-strong: #0F5F2F; }', 'tuxedo', $page . ' { --accent-solid-hover: initial; }' . "\n"],
                'a solid of its own'      => [$page . ' { --accent: #7A2E12; --accent-solid: #5C220D; }', 'tuxedo', $page . ' { --accent-solid-hover: initial; }' . "\n"],
                'the accent as it ships'  => [$page . ' { --accent: #1B944B; --accent-strong: #167A3E; --border: #D0D6DD; }', 'tuxedo', ''],
                'Midnight as it ships'    => [':root[data-theme="midnight"] { --accent: #1b944b; --accent-strong: #239e54; }', 'midnight', ''],
                'a theme with no green'   => [':root[data-theme="carton"] { --accent: #7A2E12; }', 'carton', ''],
                'a theme of the site\'s'  => [$good, 'selftest', ''],
                'a copy of Tuxedo'        => [copyOf('tuxedo', 'selftest'), 'selftest', ''],
                'a copy with its accent'  => [$copy, 'selftest', ':root[data-theme="selftest"]' . $both],
            ];
            foreach ($says as $what => [$css, $key, $want]) {
                if (Theme::withoutGreen($key, $css) !== $want) {
                    echo "        {$what}: " . json_encode(Theme::withoutGreen($key, $css)) . "\n";
                    return false;
                }
            }
            return true;
        },
        'the builder writes no typeface, edge or corners of its own' => static fn (): bool =>
            array_filter(['font', 'Font', 'border-bottom-width', 'edge', 'Corners', 'radius'], static fn (string $text): bool => str_contains($written($parsed), $text)) === [],
    ];
    foreach ($fields as $case => $holdsTrue) {
        if (!$holdsTrue()) {
            $wrong++;
            echo "  FAIL  {$case}\n";
        }
    }

    // THE SITE'S LIST, config.php's 'admin_themes', tried on the four
    // themes the CMS ships.
    $offered = static fn (): string => implode(',', array_column(Theme::offered(), 'key'));
    // Each case: config.php's list, the theme the site put in use, the
    // shipped themes it deleted, and what must then hold.
    $shippedHere = static fn (): array => array_values(array_intersect(array_column(Theme::all(), 'key'), Theme::SHIPPED));
    $lists = [
        'without the key, every theme is offered, Carton in use' => [[], '', [],
            static fn (): bool => array_slice(array_column(Theme::offered(), 'key'), 0, 4) === ['carton', 'tuxedo', 'midnight', 'pearl'] && Theme::defaultKey() === 'carton'],
        'a list offers its themes alone, in its order, the first in use' => [['pearl', 'tuxedo'], '', [],
            static fn (): bool => $offered() === 'pearl,tuxedo' && Theme::defaultKey() === 'pearl'],
        'a choice the list leaves out is not offered, and wears the one in use' => [['pearl', 'tuxedo'], '', [],
            static fn (): bool => !Theme::offers('midnight') && Theme::resolve(['theme_preset' => 'midnight']) === 'pearl'],
        'a choice the list keeps is worn, and no choice wears the one in use' => [['pearl', 'tuxedo'], '', [],
            static fn (): bool => Theme::resolve(['theme_preset' => 'tuxedo']) === 'tuxedo' && Theme::resolve(null) === 'pearl'],
        'a key that names no theme is passed over' => [['nosuch', 'midnight'], '', [],
            static fn (): bool => $offered() === 'midnight' && Theme::defaultKey() === 'midnight'],
        'a list that names no theme offers every theme' => [['nosuch'], '', [],
            static fn (): bool => Theme::defaultKey() === 'carton' && count(Theme::offered()) === count(Theme::all())],
        'a theme named twice is offered once' => [['pearl', 'pearl', 'tuxedo'], '', [],
            static fn (): bool => $offered() === 'pearl,tuxedo'],
        'the theme the site put in use is worn by an account with no choice' => [[], 'midnight', [],
            static fn (): bool => Theme::defaultKey() === 'midnight' && Theme::resolve(null) === 'midnight' && Theme::resolve(['theme_preset' => 'pearl']) === 'pearl'],
        'a theme in use that the list leaves out gives way to the list\'s first' => [['pearl', 'tuxedo'], 'midnight', [],
            static fn (): bool => Theme::defaultKey() === 'pearl'],
        'a theme in use that is no theme gives way to the first' => [[], 'nosuch', [],
            static fn (): bool => Theme::defaultKey() === 'carton'],
        'a shipped theme the site deleted is not on the list or offered, and can be put back' => [[], '', ['tuxedo'],
            static fn (): bool => $shippedHere() === ['carton', 'midnight', 'pearl'] && !Theme::has('tuxedo') && !Theme::offers('tuxedo') && Theme::removed() === ['tuxedo']],
        'an account that wore a deleted theme wears the one in use' => [[], 'pearl', ['tuxedo'],
            static fn (): bool => Theme::resolve(['theme_preset' => 'tuxedo']) === 'pearl' && Theme::get('tuxedo')['key'] === 'pearl'],
        'with the first deleted and none put in use, the next is in use' => [[], '', ['carton'],
            static fn (): bool => Theme::defaultKey() === 'tuxedo'],
        'a deleted theme put in use is not in use' => [[], 'carton', ['carton'],
            static fn (): bool => Theme::defaultKey() === 'tuxedo'],
        'a site is never left with no theme' => [[], '', Theme::SHIPPED,
            static fn (): bool => Theme::all() !== [] && Theme::offers(Theme::defaultKey())],
    ];
    foreach ($lists as $case => [$keys, $inUse, $deleted, $holds]) {
        Theme::configure($keys);
        Theme::keep($inUse, $deleted);
        if (!$holds()) {
            $wrong++;
            echo "  FAIL  {$case}: offered " . $offered() . ', in use ' . Theme::defaultKey() . "\n";
        }
    }
    Theme::configure(null);
    Theme::keep(null);

    $total = count($cases) + count($corners) + count($fields) + count($lists);
    echo $wrong === 0
        ? "admin-theme self-test: {$total} cases, each as it must be.\n"
        : "admin-theme self-test: {$wrong} of {$total} cases wrong.\n";
    exit($wrong === 0 ? 0 : 1);
}

if (count($args) >= 3 && $args[0] === 'create') {
    // A NEW THEME made at a terminal, by a person or a script: the same as Make theme on the screen.
    [, $key, $name] = $args;
    $from = $args[3] ?? Theme::defaultKey();
    refused(ThemeFile::create($key, $name, $from));
    echo "MADE  {$key}: \"{$name}\", a copy of {$from}, in www/" . Theme::SITE_DIR . "/{$key}.css\n";
    exit(0);
}

if (count($args) === 4 && $args[0] === 'duplicate') {
    [, $from, $key, $name] = $args;
    refused(ThemeFile::create($key, $name, $from));
    echo "MADE  {$key}: \"{$name}\", a copy of {$from}, in www/" . Theme::SITE_DIR . "/{$key}.css\n";
    exit(0);
}

if (count($args) === 2 && $args[0] === 'show') {
    $def = ThemeFile::load($args[1]);
    if ($def === null) {
        fwrite(STDERR, "No theme {$args[1]}.\n");
        exit(2);
    }
    // Its fields, as `set` names them: its name, its logos and its colours.
    // Whatever else its stylesheet holds is the file's own, and no field.
    $shown = ['key' => $def['key']];
    foreach (ThemeFile::FIELDS as $field) {
        $shown[$field] = $def[$field];
    }
    foreach (['root', 'nav', 'rail'] as $part) {
        $shown[$part] = array_filter((array) $def[$part], static fn (string $token): bool => ThemeFile::isField($part, $token), ARRAY_FILTER_USE_KEY);
    }
    echo json_encode($shown, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if (count($args) >= 4 && $args[0] === 'set' && count($args) % 2 === 0) {
    // FIELDS SET AND SAVED, checked as the screen checks them: nothing is written on a refusal.
    $key = $args[1];
    $def = ThemeFile::load($key);
    if ($def === null) {
        refused(["There is no theme {$key}."]);
    }
    $post = [];
    for ($n = 2; $n < count($args); $n += 2) {
        [$field, $value] = [$args[$n], $args[$n + 1]];
        if ($field === 'nav.--bg') {
            refused(['The top bar is painted with nav.--surface; its --bg is written the same.']);
        }
        if (preg_match('/^(root|nav|rail)\.(--[a-z0-9-]+)$/', $field, $m) === 1 && ThemeFile::isField($m[1], $m[2])) {
            $post[$m[1]][$m[2]] = $value;
        } elseif (in_array($field, ThemeFile::FIELDS, true)) {
            $post[$field] = $value;
        } else {
            refused(["There is no field \"{$field}\"."]);
        }
    }
    refused(ThemeFile::save($key, \Cms\Controllers\Admin\AdminThemeController::fromPost($def, $post)));
    echo "SAVED {$key}\n";
    exit(0);
}

if (count($args) === 2 && $args[0] === 'delete') {
    $error = ThemeFile::delete($args[1]);
    if ($error !== null) {
        refused([$error]);
    }
    echo "DELETED {$args[1]}" . (in_array($args[1], Theme::SHIPPED, true) ? ', which ships with the CMS: put-back returns it' : '') . "\n";
    exit(0);
}

if (count($args) === 2 && $args[0] === 'use') {
    $error = Theme::useNow($args[1]);
    if ($error !== null) {
        refused([$error]);
    }
    echo "IN USE {$args[1]}: every account that has not chosen its own wears it\n";
    exit(0);
}

if (count($args) === 2 && $args[0] === 'put-back') {
    $error = ThemeFile::putBack($args[1]);
    if ($error !== null) {
        refused([$error]);
    }
    echo "PUT BACK {$args[1]}, as the CMS ships it\n";
    exit(0);
}

if ($args === ['list']) {
    $offered = array_column(Theme::offered(), 'key');
    foreach (Theme::all() as $t) {
        printf("%-14s %-24s %-5s %-36s %s\n", $t['key'], $t['label'], $t['kind'],
            $t['href'] === null ? 'ships with the CMS' : Theme::SITE_DIR . '/' . $t['key'] . '.css',
            $t['key'] === Theme::defaultKey() ? 'in use' : (in_array($t['key'], $offered, true) ? 'offered' : 'not offered'));
    }
    foreach (Theme::removed() as $key) {
        printf("%-14s %-24s %-5s %-36s %s\n", $key, ucfirst($key), '', 'ships with the CMS', 'deleted here');
    }
    if (Theme::named() !== []) {
        echo "\nconfig.php's 'admin_themes': " . implode(', ', Theme::named()) . "\n";
        foreach (array_diff(Theme::named(), array_column(Theme::all(), 'key')) as $key) {
            echo "  {$key} is no theme here, so it is passed over.\n";
        }
    }
    exit(0);
}

if (count($args) === 2 && $args[0] === 'check') {
    $file = $args[1];
    if (!is_file($file)) {
        fwrite(STDERR, "No file at {$file}.\n");
        exit(2);
    }
    $key = basename($file, '.css');
    $out = substr($file, -4) === '.css' ? problems($key, (string) file_get_contents($file)) : ['Its name must end .css.'];
    if (realpath(dirname($file)) !== realpath(PUBLIC_PATH . '/' . Theme::SITE_DIR)) {
        $out[] = 'It must be in www/' . Theme::SITE_DIR . '/ for the admin to find it.';
    }
    if ($out === []) {
        $theme = Theme::read($key, (string) file_get_contents($file));
        echo "READY  {$key}: \"{$theme['label']}\", {$theme['kind']}. Set it on an account's Admin theme, or as the sign-in page's on Settings → Branding.\n";
        echo cornersNote((string) file_get_contents($file));
        exit(0);
    }
    echo "NOT READY  {$key}\n";
    foreach ($out as $problem) {
        echo "  - {$problem}\n";
    }
    exit(1);
}

fwrite(STDERR, USAGE);
exit(2);
