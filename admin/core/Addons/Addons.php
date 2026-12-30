<?php

declare(strict_types=1);

namespace Cms\Addons;

use Cms\Database\Database;
use Cms\Database\Migrator;
use Cms\Models\Option;
use Cms\Security\Door;
use Cms\Site\ConfigFile;
use Cms\Site\Tools;
use Cms\Site\Words;
use Cms\Update\Release;

/**
 * ADD-ONS: what a developer writes for one install that is not part of the
 * CMS, kept by every update. One folder each, registered on each install.
 *
 *   admin/addons/<name>/          the add-on: its `addon.php` and all its code.
 *                                 The site's: no package carries it and no
 *                                 update touches it (`Update/ownership.php`)
 *   admin/addon-data/<name>/      its private data, outside the web root, kept
 *                                 when its folder is replaced by its next
 *                                 version (`Addon::data()`)
 *   www/site/addons/<name>/       its public files, served by the web server
 *                                 itself, where no script runs (`Addon::files()`)
 *
 * ── addon.php ───────────────────────────────────────────────────────────────
 * Returns what the add-on is and what it adds (`manifest()` reads it, and
 * docs/addons.md lists every key):
 *
 *   name, description, version          what Tools → Add-ons shows
 *   author, author_url, url             who made it, and where it is described
 *   requires, requires_php              the least Soba and PHP it runs on
 *   screens                             its admin screens: rows as a site tool's
 *                                       row is (`Site\Tools`), with `entry`, the
 *                                       file in its folder that answers
 *   public                              its public pages: an address of the
 *                                       site's => the file that answers every
 *                                       address under it
 *   site_text                           the phrases its public pages say, for
 *                                       Settings → Site text (`Site\Words`)
 *
 * ── REGISTERED ON EACH INSTALL ──────────────────────────────────────────────
 * A folder in admin/addons/ is installed, and does nothing until it is
 * activated on Tools → Add-ons or with `admin/bin/addons.php`. The active ones
 * are one option row (`OPTION`), so a database restored from a backup brings
 * back what was active with it. Activating one checks that what it claims is
 * free (`claims()`) and applies its tables (`migrations/`); deactivating takes
 * its screens and pages away and keeps everything else; deleting runs its
 * `uninstall.sql` and removes its folder, its data, its files and its options.
 *
 * ── ONE THAT CANNOT LOAD NEVER TAKES THE SITE WITH IT ───────────────────────
 * An active add-on's addon.php is read on every admin page (the column draws
 * its screens' rows) and on every request for its addresses, and every one on
 * Tools → Add-ons. A file that does not compile there
 * would stop every page, so `manifest()` refuses one with anything before its
 * `<?php` (which a declare(strict_types=1) turns into a fatal error no handler
 * can catch) and catches everything else it throws. An active add-on that
 * stops loading is left out of the request, said in the log, and shown on
 * Tools → Add-ons with why.
 */
final class Addons
{
    /** A folder's name, which is the add-on's, and a public address: begun with a letter, as one of digits alone is read as a number. */
    public const NAME = '/^[a-z][a-z0-9-]{0,49}$/';

    /** The option row holding the active add-ons: name => the version activated and when. */
    public const OPTION = 'addons_active';

    /** The keys addon.php may return. Anything else is noted on Tools → Add-ons. */
    public const KEYS = ['name', 'description', 'version', 'author', 'author_url', 'url', 'requires', 'requires_php', 'screens', 'public', 'site_text'];

    /** Active add-ons that stopped since Tools → Add-ons last showed it: name => why. */
    public const STOPPED = 'addons_stopped';

    /** The keys of one of its screens: a site tool's row, and the file that answers it. */
    public const SCREEN_KEYS = ['label', 'path', 'icon', 'role', 'place', 'frame', 'csrf', 'entry'];

    /** A file in an add-on's folder that answers an address: plain names, never `..`. */
    private const ENTRY = '~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\.php$~';

    /** A version: numbers with dots, and an optional suffix (`1.2.0`, `0.8.6`, `2.0.0-beta.1`). */
    private const VERSION = '/^\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z.-]+)?$/';

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $found = null;

    /** @var array<string, array{version: string, since: string}>|null */
    private static ?array $recorded = null;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $loaded = null;

    // ── WHERE THINGS ARE ────────────────────────────────────────────────────

    /** admin/addons/, or one add-on's folder in it. */
    public static function codeDir(string $name = ''): string
    {
        return self::admin() . '/addons' . ($name !== '' ? '/' . $name : '');
    }

    /** admin/addon-data/, or one add-on's private folder in it. */
    public static function dataDir(string $name = ''): string
    {
        return self::admin() . '/addon-data' . ($name !== '' ? '/' . $name : '');
    }

    /** www/site/addons/, or one add-on's public folder in it. */
    public static function filesDir(string $name = ''): string
    {
        $www = defined('PUBLIC_PATH') ? (string) PUBLIC_PATH : dirname(self::admin()) . '/www';

        return rtrim($www, '/') . '/site/addons' . ($name !== '' ? '/' . $name : '');
    }

    private static function admin(): string
    {
        return defined('ROOT_PATH') ? rtrim((string) ROOT_PATH, '/') : dirname(__DIR__, 2);
    }

    // ── WHAT IS INSTALLED ───────────────────────────────────────────────────

    /**
     * Every folder in admin/addons/, by name, in name order: its manifest, or
     * why it cannot be used, and whether it is active. A folder whose name is
     * not an add-on's is listed too, with why, so nothing put there is hidden.
     *
     * @return array<string, array{name: string, dir: string, manifest: array<string, mixed>|null, problem: string|null, notes: list<string>, active: bool, since: string}>
     */
    public static function found(): array
    {
        if (self::$found !== null) {
            return self::$found;
        }
        $recorded = self::recorded();
        $found    = [];
        // NO FOLDER AT ALL is no add-ons: an install has none until one is put there.
        $entries = is_dir(self::codeDir()) ? (scandir(self::codeDir()) ?: []) : [];
        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.' || !is_dir(self::codeDir($entry))) {
                continue;
            }
            $record = ['name' => $entry, 'dir' => self::codeDir($entry), 'manifest' => null, 'problem' => null, 'notes' => [],
                       'active' => isset($recorded[$entry]), 'since' => (string) ($recorded[$entry]['since'] ?? '')];
            if (preg_match(self::NAME, $entry) !== 1) {
                $record['problem'] = 'Its folder name is not an add-on\'s: lower-case letters, digits and hyphens, starting with a letter, at most 50.';
            } else {
                [$manifest, $problem, $notes] = self::manifest(self::codeDir($entry));
                if ($manifest !== null && $problem === null && isset($recorded[$entry])) {
                    $served = self::checked($manifest, $recorded[$entry]);
                    $waits  = [...array_map(static fn ($p): string => '/admin/tools/' . $p, array_keys(array_diff_key($manifest['screens'], $served['screens']))),
                               ...array_map(static fn ($a): string => '/' . $a, array_keys(array_diff_key($manifest['public'], $served['public'])))];
                    if ($waits !== []) {
                        $notes[] = 'This version adds ' . implode(', ', $waits) . ', which is not served until it is checked: Deactivate it, then Activate it.';
                    }
                }
                $record['manifest'] = $manifest;
                $record['problem']  = $problem;
                $record['notes']    = $notes;
            }
            $found[$entry] = $record;
        }
        ksort($found, SORT_STRING);

        return self::$found = $found;
    }

    /**
     * The active add-ons that load, by name: each one's manifest. Only theirs
     * are read: an inactive add-on's addon.php is not run on a request. One
     * whose addon.php no longer reads is left out, and the log says why on each
     * request; one whose folder is gone is left out without a word, until Tools
     * → Add-ons deactivates it (`forgetMissing()`). A screen or a public
     * address its addon.php has gained since it was activated is left out
     * until it is activated again, so what it asks for is checked first.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function loaded(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }
        $loaded = [];
        foreach (array_keys(self::recorded()) as $name) {
            if (!is_dir(self::codeDir($name))) {
                continue;
            }
            [$manifest, $problem] = self::manifest(self::codeDir($name));
            if ($problem !== null || $manifest === null) {
                error_log('CMS add-ons: "' . $name . '" is active but left out: ' . $problem);
                continue;
            }
            $loaded[$name] = self::checked($manifest, self::recorded()[$name]);
        }
        ksort($loaded, SORT_STRING);

        return self::$loaded = $loaded;
    }

    /**
     * The active add-ons as recorded, by name. None before the options table
     * exists (an install's first request) or when the row cannot be read.
     *
     * With each, the screens' paths and the public addresses checked when it
     * was activated (`claims()`): only those are served.
     *
     * @return array<string, array{version: string, since: string, screens: list<string>|null, public: list<string>|null}>
     */
    public static function recorded(): array
    {
        if (self::$recorded !== null) {
            return self::$recorded;
        }
        try {
            $raw = Option::get(self::OPTION);
        } catch (\Throwable) {
            return [];   // not kept: the table may exist on the next call
        }
        $list = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $out  = [];
        $paths = static fn (mixed $v): ?array => is_array($v) ? array_values(array_map('strval', $v)) : null;
        foreach (is_array($list) ? $list : [] as $name => $row) {
            if (is_string($name) && preg_match(self::NAME, $name) === 1) {
                $out[$name] = ['version' => (string) ($row['version'] ?? ''), 'since' => (string) ($row['since'] ?? ''),
                               'screens' => $paths($row['screens'] ?? null), 'public' => $paths($row['public'] ?? null)];
            }
        }

        return self::$recorded = $out;
    }

    /**
     * Its manifest with only the screens and public addresses checked when it
     * was activated. A record from before they were kept serves them all.
     *
     * @param array<string, mixed> $manifest
     * @param array{screens?: list<string>|null, public?: list<string>|null} $row
     * @return array<string, mixed>
     */
    private static function checked(array $manifest, array $row): array
    {
        foreach (['screens', 'public'] as $key) {
            if (($row[$key] ?? null) !== null) {
                $manifest[$key] = array_intersect_key($manifest[$key], array_flip($row[$key]));
            }
        }

        return $manifest;
    }

    /**
     * Deactivate an active add-on that stopped, and keep why for Tools →
     * Add-ons to say (`takeStopped()`): one of its migrations failed
     * (`Database\Migrator::run()`). Its data, public files and tables stay.
     */
    public static function stop(string $name, string $why): void
    {
        self::reset();
        $recorded = self::recorded();
        if (!isset($recorded[$name])) {
            return;
        }
        unset($recorded[$name]);
        self::save($recorded);
        $stopped        = json_decode((string) (Option::get(self::STOPPED) ?? ''), true);
        $stopped        = is_array($stopped) ? $stopped : [];
        $stopped[$name] = $why;
        Option::set(self::STOPPED, json_encode($stopped, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        error_log('CMS add-ons: "' . $name . '" is deactivated: ' . $why);
    }

    /**
     * The add-ons that stopped since this was last asked, and why, taken.
     *
     * @return array<string, string>
     */
    public static function takeStopped(): array
    {
        $stopped = json_decode((string) (Option::get(self::STOPPED) ?? ''), true);
        if (!is_array($stopped) || $stopped === []) {
            return [];
        }
        Option::delete(self::STOPPED);

        return array_map('strval', array_filter($stopped, 'is_string', ARRAY_FILTER_USE_KEY));
    }

    /**
     * Deactivate each active add-on whose folder is gone (deleted by FTP or the
     * host's file manager), and give their names. Its data, public files and
     * tables stay, as deactivating leaves them.
     *
     * @return list<string>
     */
    public static function forgetMissing(): array
    {
        self::reset();
        $recorded = self::recorded();
        $gone     = array_values(array_filter(array_keys($recorded), static fn (string $name): bool => !is_dir(self::codeDir($name))));
        if ($gone !== []) {
            self::save(array_diff_key($recorded, array_flip($gone)));
        }

        return $gone;
    }

    /** Forget what was read, so the next call reads the folder, the files and the option again. */
    public static function reset(): void
    {
        self::$found = self::$recorded = self::$loaded = null;
        Tools::reset();
    }

    // ── addon.php ───────────────────────────────────────────────────────────

    /**
     * An add-on's addon.php, read and checked: [its manifest, null, notes], or
     * [null|partial, why it cannot be used, notes]. Pure apart from reading the
     * folder; never throws.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null, 2: list<string>}
     */
    public static function manifest(string $dir): array
    {
        $file = $dir . '/addon.php';
        if (!is_file($file)) {
            return [null, 'It has no addon.php.', []];
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            return [null, 'Its addon.php cannot be read.', []];
        }
        // ANYTHING BEFORE `<?php` is output, and in a file that declares
        // strict_types a fatal error no handler catches: never required.
        if (!str_starts_with($text, '<?php')) {
            $stray = ConfigFile::strayOutput($text);

            return [null, 'Its addon.php has ' . ($stray['before'] ?? 'something') . ' before <?php. Delete it'
                . (str_starts_with($text, "\xEF\xBB\xBF") ? ' (save the file as UTF-8 without a byte-order mark)' : '') . '.', []];
        }
        $level = ob_get_level();
        ob_start();
        try {
            $raw = (static function (string $__file): mixed {
                return require $__file;
            })($file);
        } catch (\Throwable $e) {
            return [null, 'Its addon.php stops with an error on line ' . $e->getLine() . ': ' . $e->getMessage(), []];
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return self::check(is_array($raw) ? $raw : null, $dir);
    }

    /**
     * What addon.php returned, checked and made plain. Pure but for looking
     * for its entry files in `$dir`.
     *
     * @param array<mixed>|null $raw
     * @return array{0: array<string, mixed>|null, 1: string|null, 2: list<string>}
     */
    public static function check(?array $raw, string $dir): array
    {
        if ($raw === null) {
            return [null, 'Its addon.php returns no list of what the add-on is (return [\'name\' => …, \'version\' => …];).', []];
        }
        $notes = [];
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $notes[] = 'Its addon.php has a key the CMS does not know: "' . $key . '".';
            }
        }
        $text = static fn (string $key): string => is_scalar($raw[$key] ?? null) ? trim((string) $raw[$key]) : '';
        $m = [
            'name'         => $text('name'),
            'description'  => $text('description'),
            'version'      => $text('version'),
            'author'       => $text('author'),
            'author_url'   => $text('author_url'),
            'url'          => $text('url'),
            'requires'     => $text('requires'),
            'requires_php' => $text('requires_php'),
            'screens'      => [],
            'public'       => [],
            'site_text'    => [],
        ];
        $why = null;
        if ($m['name'] === '') {
            $why = 'Its addon.php gives it no name (\'name\').';
        } elseif (preg_match(self::VERSION, $m['version']) !== 1) {
            $why = 'Its addon.php gives no version such as 1.0.0 (\'version\').';
        } elseif ($m['requires'] !== '' && preg_match(self::VERSION, $m['requires']) !== 1) {
            $why = 'Its addon.php names a version it needs that is not a version (\'requires\': "' . $m['requires'] . '").';
        } elseif ($m['requires_php'] !== '' && preg_match(self::VERSION, $m['requires_php']) !== 1) {
            $why = 'Its addon.php names a PHP that is not a version (\'requires_php\': "' . $m['requires_php'] . '").';
        }
        foreach (['author_url', 'url'] as $key) {
            if ($m[$key] !== '' && preg_match('~^https?://[^\s/]+~i', $m[$key]) !== 1) {
                $notes[] = 'Its addon.php gives an address that is not a web address (\'' . $key . '\'); it is not shown.';
                $m[$key] = '';
            }
        }

        // ITS SCREENS: a site tool's row each, with the file that answers it.
        $screens = $raw['screens'] ?? [];
        if (!is_array($screens) || ($screens !== [] && !array_is_list($screens))) {
            $why ??= 'Its addon.php\'s \'screens\' is not a list of screens.';
            $screens = [];
        }
        foreach ($screens as $i => $screen) {
            if (!is_array($screen)) {
                $why ??= 'Its addon.php\'s screen ' . ($i + 1) . ' is not a list of what the screen is.';
                continue;
            }
            foreach (array_keys($screen) as $key) {
                if (!in_array($key, self::SCREEN_KEYS, true)) {
                    $notes[] = 'Its screen "' . (string) ($screen['path'] ?? ($i + 1)) . '" has a key the CMS does not know: "' . $key . '".';
                }
            }
            $entry = trim((string) ($screen['entry'] ?? ''), '/');
            $rows  = Tools::rows([$screen], false);
            if ($rows === []) {
                $why ??= 'Its screen ' . ($i + 1) . ' needs a label, a path of lower-case letters, digits and hyphens that is not one of the CMS\'s own Tools pages, and a role there is (\'label\', \'path\', \'role\').';
                continue;
            }
            $row = array_values($rows)[0];
            if (preg_match(self::ENTRY, $entry) !== 1 || !is_file($dir . '/' . $entry)) {
                $why ??= 'Its screen "' . $row['path'] . '" names no file in its folder that answers it (\'entry\' => \'admin.php\').';
                continue;
            }
            if (isset($m['screens'][$row['path']])) {
                $why ??= 'Its addon.php has two screens at "' . $row['path'] . '".';
                continue;
            }
            $m['screens'][$row['path']] = $row + ['entry' => $entry];
        }

        // ITS PUBLIC PAGES: an address of the site's each, and the file under it.
        $public = $raw['public'] ?? [];
        if (!is_array($public) || ($public !== [] && array_is_list($public))) {
            $why ??= 'Its addon.php\'s \'public\' is not a list of addresses and the files that answer them (\'public\' => [\'share\' => \'public.php\']).';
            $public = [];
        }
        foreach ($public as $address => $entry) {
            $address = trim((string) $address, '/');
            $entry   = is_string($entry) ? trim($entry, '/') : '';
            if (preg_match(self::NAME, $address) !== 1) {
                $why ??= 'Its public address "' . $address . '" is not lower-case letters, digits and hyphens, starting with a letter.';
                continue;
            }
            if (preg_match(self::ENTRY, $entry) !== 1 || !is_file($dir . '/' . $entry)) {
                $why ??= 'Its public address "/' . $address . '" names no file in its folder that answers it.';
                continue;
            }
            $m['public'][$address] = $entry;
        }

        // ITS PHRASES, for Settings → Site text: one that is not one is said
        // and left out, and the add-on works without it.
        $phrases = $raw['site_text'] ?? [];
        if (!is_array($phrases)) {
            $notes[] = 'Its addon.php\'s \'site_text\' is not groups of phrases (\'site_text\' => [\'Notices\' => [\'closed\' => [\'Closed\', \'Where it is seen\']]]).';
        } elseif ($phrases !== []) {
            foreach (Words::rows(basename($dir), $phrases)[1] as $problem) {
                $notes[] = 'Its site text: ' . $problem;
            }
            $m['site_text'] = $phrases;
        }

        if ($why === null && $m['requires'] !== '' && version_compare(self::release(), $m['requires'], '<')) {
            $why = 'It needs version ' . $m['requires'] . ' or later; this is version ' . self::release() . '.';
        }
        if ($why === null && $m['requires_php'] !== '' && version_compare(PHP_VERSION, $m['requires_php'], '<')) {
            $why = 'It needs PHP ' . $m['requires_php'] . ' or later; this server runs ' . PHP_VERSION . '.';
        }

        return [$m, $why, $notes];
    }

    /** This install's release, as admin/VERSION says. */
    public static function release(): string
    {
        try {
            return Release::version();
        } catch (\Throwable) {
            return '0.0.0';
        }
    }

    // ── WHAT THE ACTIVE ONES ADD ────────────────────────────────────────────

    /**
     * The active add-ons' screens, as rows for `Site\Tools`: each with its
     * entry's absolute path, its add-on's name and its assets folder.
     *
     * @return list<array<string, mixed>>
     */
    public static function screens(): array
    {
        $rows = [];
        foreach (self::loaded() as $name => $manifest) {
            foreach ($manifest['screens'] as $row) {
                $rows[] = ['entry' => self::codeDir($name) . '/' . $row['entry'], 'addon' => $name, 'assets' => self::codeDir($name) . '/assets'] + $row;
            }
        }

        return $rows;
    }

    /**
     * The active add-ons' public addresses: address => [add-on, entry]. Two
     * claiming one keep the first by name, the other said in the log (an
     * activation refuses that, so only a hand-edited option row gets here).
     *
     * @return array<string, array{addon: string, entry: string}>
     */
    public static function addresses(): array
    {
        $out = [];
        foreach (self::loaded() as $name => $manifest) {
            foreach ($manifest['public'] as $address => $entry) {
                if (isset($out[$address])) {
                    error_log('CMS add-ons: "' . $name . '" asks for /' . $address . ', which "' . $out[$address]['addon'] . '" has; it is left to that one');
                    continue;
                }
                $out[$address] = ['addon' => $name, 'entry' => self::codeDir($name) . '/' . $entry];
            }
        }

        return $out;
    }

    /**
     * The active add-ons' migrations folders, by name, for the CMS's own
     * runner (`Database\Migrator`). None before the options table exists.
     *
     * @return array<string, string>
     */
    public static function migrationDirs(): array
    {
        $dirs = [];
        foreach (array_keys(self::loaded()) as $name) {
            if (is_dir(self::codeDir($name) . '/migrations')) {
                $dirs[$name] = self::codeDir($name) . '/migrations';
            }
        }

        return $dirs;
    }

    // ── THE FRONT CONTROLLER'S HAND-OVER FOR A PUBLIC PAGE ──────────────────

    /**
     * Returns at once unless the request's first segment is an active add-on's
     * public address; otherwise runs its entry, and the request ends there.
     * The door is the one every public page has: the headers every response
     * carries, and the maintenance page during an update, which the front
     * controller gives before this. No session is started; a visitor's own is
     * resumed when `Addon::user()` asks for it.
     */
    public static function dispatchPublic(): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = defined('BASE_PATH') ? rtrim((string) BASE_PATH, '/') : '';
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $first = explode('/', ltrim($path, '/'), 2)[0];
        if ($first === '' || preg_match(self::NAME, $first) !== 1) {
            return;
        }
        $page = self::addresses()[$first] ?? null;
        if ($page === null) {
            return;
        }

        Door::everywhere();
        Addon::enter($page['addon'], ['public' => $first]);
        (static function (string $__entry): void {
            require $__entry;
        })($page['entry']);
        exit;
    }

    // ── ACTIVATE, DEACTIVATE, DELETE ────────────────────────────────────────

    /**
     * Activate an installed add-on: null when done, else why not, in words for
     * the screen and the command line. Its claims are checked, then its tables
     * applied, then it is recorded active.
     */
    public static function activate(string $name): ?string
    {
        self::reset();
        $record = self::found()[$name] ?? null;
        if ($record === null) {
            return 'There is no add-on "' . $name . '" in admin/addons/.';
        }
        if ($record['active']) {
            return (string) ($record['manifest']['name'] ?? $name) . ' is already active.';
        }
        if ($record['problem'] !== null || $record['manifest'] === null) {
            return 'It cannot be activated. ' . $record['problem'];
        }
        $taken = self::claims($name, $record['manifest']);
        if ($taken !== null) {
            return $taken;
        }
        try {
            $migrator = self::migrator([$name => $record['dir'] . '/migrations']);
            $migrator->run(30);
        } catch (\Throwable $e) {
            return 'Its tables could not be made, so it is not active. ' . $e->getMessage();
        }
        if (isset($migrator->addonFailures()[$name])) {
            return 'Its tables could not be made, so it is not active. ' . $migrator->addonFailures()[$name];
        }
        $recorded        = self::recorded();
        $recorded[$name] = ['version' => (string) $record['manifest']['version'], 'since' => date('Y-m-d H:i:s'),
                            'screens' => array_map('strval', array_keys($record['manifest']['screens'])),
                            'public'  => array_map('strval', array_keys($record['manifest']['public']))];
        self::save($recorded);

        return null;
    }

    /** Deactivate an add-on: its screens and pages go, its files, data and tables stay. */
    public static function deactivate(string $name): ?string
    {
        self::reset();
        $recorded = self::recorded();
        if (!isset($recorded[$name])) {
            return 'It is not active.';
        }
        unset($recorded[$name]);
        self::save($recorded);

        return null;
    }

    /**
     * Delete an inactive add-on, and everything it kept: its `uninstall.sql`
     * run, its migrations' records, its options and what the site typed for
     * its phrases removed, its data folder, its public files and its own
     * folder deleted. An active one is refused:
     * it is deactivated first.
     */
    public static function delete(string $name): ?string
    {
        self::reset();
        if (preg_match(self::NAME, $name) !== 1 || !is_dir(self::codeDir($name))) {
            return 'There is no add-on "' . $name . '" in admin/addons/.';
        }
        if (isset(self::recorded()[$name])) {
            return 'Deactivate it first.';
        }
        $pdo = Database::getInstance();
        $uninstall = self::codeDir($name) . '/uninstall.sql';
        if (is_file($uninstall)) {
            try {
                foreach (\Cms\Database\SqlScript::statements((string) file_get_contents($uninstall)) as $statement) {
                    $pdo->exec($statement);
                }
            } catch (\Throwable $e) {
                return 'Its uninstall.sql stopped, so nothing was deleted: ' . $e->getMessage();
            }
        }
        $pdo->prepare('DELETE FROM migrations WHERE id LIKE :p')->execute([':p' => Migrator::addonPrefix($name) . '%']);
        $pdo->prepare('DELETE FROM options WHERE option_key LIKE :p')->execute([':p' => Addon::optionPrefix($name) . '%']);
        Words::forget($name);

        foreach ([self::dataDir($name), self::filesDir($name), self::codeDir($name)] as $dir) {
            if (is_dir($dir) && !self::removeTree($dir)) {
                return 'Some of ' . $dir . ' could not be deleted; the web server may not own all of it.';
            }
        }
        self::reset();

        return null;
    }

    /**
     * Whatever this add-on claims that something else already has, in words,
     * or null: a screen's path (one of the CMS's own Tools pages, a site
     * tool's or another add-on's), a public address (one of the CMS's own
     * first segments, a site's own router's, a type's, a taxonomy's, a page's,
     * another add-on's, or a folder or file in www/).
     *
     * @param array<string, mixed> $manifest
     */
    public static function claims(string $name, array $manifest): ?string
    {
        $tools = [];
        foreach (Tools::all() as $path => $tool) {
            if (($tool['addon'] ?? '') !== $name) {
                $tools[$path] = $tool;
            }
        }
        foreach (array_keys($manifest['screens']) as $path) {
            if (isset($tools[$path])) {
                return 'Its screen /admin/tools/' . $path . ' is already "' . $tools[$path]['label'] . '"'
                    . (($tools[$path]['addon'] ?? '') !== '' ? ', in the add-on ' . $tools[$path]['addon'] : ', one of the site\'s tools') . '.';
            }
        }
        foreach (array_keys($manifest['public']) as $address) {
            $why = self::addressTaken((string) $address, $name);
            if ($why !== null) {
                return 'Its public address /' . $address . ' ' . $why;
            }
        }

        return null;
    }

    /** What already answers at /`$address`, in words, or null when it is free. */
    public static function addressTaken(string $address, string $except = ''): ?string
    {
        foreach (self::addresses() as $at => $page) {
            if ($at === $address && $page['addon'] !== $except) {
                return 'is the add-on ' . $page['addon'] . '\'s.';
            }
        }
        if (in_array($address, \Cms\Helpers\Slug::reservedFirstSegments(), true)) {
            return 'belongs to the CMS itself.';
        }
        if (file_exists(rtrim(defined('PUBLIC_PATH') ? (string) PUBLIC_PATH : dirname(self::admin()) . '/www', '/') . '/' . $address)) {
            return 'is a folder or file in www/, which the web server answers before the CMS.';
        }
        if (in_array($address, \Cms\Site\Front::siteAddresses(), true)) {
            return 'is one of the site\'s own pages.';
        }
        foreach (\Cms\ContentType\Registry::all() as $key => $type) {
            $slug = explode('/', trim((string) \Cms\ContentType\Registry::publicSlug((string) $key), '/'))[0];
            if ($slug === $address) {
                return 'is the address of ' . (string) ($type['label'] ?? $key) . '.';
            }
        }
        foreach (\Cms\ContentType\TaxonomyRegistry::all() as $key => $tax) {
            if (explode('/', trim((string) ($tax['public_slug'] ?? ''), '/'))[0] === $address) {
                return 'is the address of the ' . (string) ($tax['label'] ?? $key) . ' taxonomy.';
            }
        }
        $page = \Cms\Models\Page::findBySlug($address);
        if ($page !== null && (int) ($page['parent_id'] ?? 0) === 0) {
            return 'is the page "' . (string) ($page['title'] ?? $address) . '".';
        }

        return null;
    }

    /**
     * The CMS's own migration runner over its migrations, the site's and the
     * active add-ons', with `$extra` beside them (an add-on being activated).
     *
     * @param array<string, string> $extra name => its migrations folder
     */
    public static function migrator(array $extra = []): Migrator
    {
        $dirs = self::migrationDirs();
        foreach ($extra as $name => $dir) {
            if (is_dir($dir)) {
                $dirs[$name] = $dir;
            }
        }

        return Migrator::forInstall(Database::getInstance(), self::admin(), $dirs);
    }

    /** @param array<string, array{version: string, since: string}> $recorded */
    private static function save(array $recorded): void
    {
        ksort($recorded, SORT_STRING);
        Option::set(self::OPTION, json_encode($recorded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::reset();
    }

    /** Delete a folder and everything in it, links unfollowed. True when it is gone. */
    private static function removeTree(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir)) {
            return @unlink($dir) || !file_exists($dir);
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);

        return !file_exists($dir);
    }
}
