<?php

declare(strict_types=1);

namespace Cms\Addons;

use Cms\Auth\Auth;
use Cms\Database\Database;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Http\Cache;
use Cms\Models\Option;
use Cms\Security\Csrf;
use Cms\Security\Session;
use Cms\Site\Tools;
use Cms\Site\Words;
use Cms\Ui\Theme;

/**
 * WHAT AN ADD-ON CALLS — the one class its code uses to reach the CMS. Every
 * call here is kept from release to release, and a change to one is named in
 * the release text; an add-on that reaches into the CMS's other classes does
 * so at its own risk, since those change when the CMS needs them to.
 *
 * The CMS sets the add-on before its entry runs (`enter()`): a screen's, by
 * the site tools' door (`Site\Tools`), or a public page's, by the front
 * controller (`Addons::dispatchPublic()`). So every call below is about the
 * add-on whose code is running.
 *
 *   name(), path()             its folder name, and a file in its folder
 *   data(), files(), filesUrl() its private folder, its public folder and the
 *                              address of a file in it
 *   url(), pageUrl(), asset()  its screen's address, its public page's, and
 *                              an asset of its screen's, kept by version
 *   rest()                     what follows either address in this request
 *   user(), can()              who is signed in, and whether they have a role
 *   token(), tokenField(),     the form token every POST carries, as a hidden
 *   tokenValid()               field, and whether this request carried it
 *   flash(), flashes(), page() a line for its next page; a page drawn in the
 *                              admin's frame
 *   appearance()               the signed-in user's admin theme, for a screen
 *                              that draws its own page
 *   sendFile(), notFound()     a file with its type and caching; a plain 404
 *   say()                      one of its phrases, as Settings → Site text has it
 *   db(), option(), setOption() the database, and settings of its own
 *   log()                      a line in the PHP error log, named for it
 */
final class Addon
{
    /** A file it may be sent, by extension: its Content-Type. Anything else is a 404 from `sendFile()`'s callers. */
    public const TYPES = [
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'text/javascript; charset=utf-8',
        'mjs'   => 'text/javascript; charset=utf-8',
        'json'  => 'application/json',
        'map'   => 'application/json',
        'txt'   => 'text/plain; charset=utf-8',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'webp'  => 'image/webp',
        'avif'  => 'image/avif',
        'ico'   => 'image/x-icon',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'otf'   => 'font/otf',
        'pdf'   => 'application/pdf',
        'mp3'   => 'audio/mpeg',
        'mp4'   => 'video/mp4',
        'webm'  => 'video/webm',
        'vtt'   => 'text/vtt; charset=utf-8',
    ];

    /** @var array{name: string, screen: string, public: string}|null */
    private static ?array $current = null;

    /**
     * The add-on whose code runs next: its name, and the screen path or public
     * address it answers. Set by the CMS, never by an add-on.
     *
     * @param array{screen?: string, public?: string} $where
     */
    public static function enter(string $name, array $where): void
    {
        self::$current = ['name' => $name, 'screen' => (string) ($where['screen'] ?? ''), 'public' => (string) ($where['public'] ?? '')];
    }

    // ── WHO AND WHERE ───────────────────────────────────────────────────────

    /** Its folder's name, which is its name in the CMS. */
    public static function name(): string
    {
        if (self::$current === null) {
            throw new \LogicException('Addon:: is called only from an add-on\'s code, once the CMS has handed it the request.');
        }

        return self::$current['name'];
    }

    /** Its folder, or a file in it: `Addon::path('lib/store.php')`. */
    public static function path(string $rel = ''): string
    {
        return Addons::codeDir(self::name()) . ($rel !== '' ? '/' . ltrim($rel, '/') : '');
    }

    /**
     * Its private folder, outside the web root, made the first time it is
     * asked for, or a path in it: `Addon::data('shares/' . $id . '.json')`.
     * Kept when its folder is replaced by its next version, and deleted with it.
     */
    public static function data(string $rel = ''): string
    {
        $dir = Addons::dataDir(self::name());
        self::makeDir($dir, 0770);

        return $dir . ($rel !== '' ? '/' . ltrim($rel, '/') : '');
    }

    /**
     * Its public folder, `www/site/addons/<name>/`, made the first time it is
     * asked for, or a path in it. The web server serves what is in it as it
     * is, a video with every byte range, holding no PHP worker; no script in
     * it runs and no folder in it is listed (`www/site/addons/.htaccess`).
     * Anyone with a file's address can fetch it, so a private file's folder
     * name is the secret: 32 random characters or more.
     */
    public static function files(string $rel = ''): string
    {
        $root = Addons::filesDir();
        self::makeDir($root, 0775);
        if (!is_file($root . '/.htaccess')) {
            @file_put_contents($root . '/.htaccess', self::FILES_HTACCESS);
        }
        $dir = Addons::filesDir(self::name());
        self::makeDir($dir, 0775);

        return $dir . ($rel !== '' ? '/' . ltrim($rel, '/') : '');
    }

    /** The address of a file in its public folder: `Addon::filesUrl($key . '/' . $name)`. */
    public static function filesUrl(string $rel = ''): string
    {
        $parts = array_map('rawurlencode', array_filter(explode('/', $rel), static fn (string $p): bool => $p !== ''));

        return rtrim((string) BASE_URL, '/') . '/site/addons/' . self::name() . '/' . implode('/', $parts);
    }

    /**
     * Its screen's address: `url()` its first page, `url('?do=save')`,
     * `url('rows/4')`; another of its screens by its path as the second.
     */
    public static function url(string $sub = '', string $screen = ''): string
    {
        $screen = $screen !== '' ? $screen : ((self::$current['screen'] ?? '') ?: self::firstOf('screens'));
        $at     = Url::admin('tools/' . $screen);
        $sub    = ltrim($sub, '/');

        return $sub === '' ? $at : $at . (str_starts_with($sub, '?') ? '' : '/') . $sub;
    }

    /**
     * What follows its screen's path or its public address in this request's
     * path, without a slash at either end: '' on its first page, `abc123` at
     * /share/abc123, `rows/4` at /admin/tools/notes/rows/4.
     */
    public static function rest(): string
    {
        self::name();
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = defined('BASE_PATH') ? rtrim((string) BASE_PATH, '/') : '';
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $at = self::$current['public'] !== '' ? '/' . self::$current['public']
            : '/' . (defined('ADMIN_URL_SLUG') ? ADMIN_URL_SLUG : 'admin') . '/tools/' . self::$current['screen'];
        if ($path !== $at && !str_starts_with($path, $at . '/')) {
            return '';
        }

        return trim(rawurldecode(substr($path, strlen($at))), '/');
    }

    /** Its public page's address: `pageUrl()`, `pageUrl($id . '/')`; another of its addresses as the second. */
    public static function pageUrl(string $sub = '', string $address = ''): string
    {
        $address = $address !== '' ? $address : ((self::$current['public'] ?? '') ?: self::firstOf('public'));

        return rtrim((string) BASE_URL, '/') . '/' . $address . '/' . ltrim($sub, '/');
    }

    /**
     * An asset of its screen, from its `assets/` folder, with its version in
     * the address so the browser keeps it a year and fetches it again when it
     * changes: `Addon::asset('css/app.css')`.
     */
    public static function asset(string $rel, string $screen = ''): string
    {
        $file = self::within(self::path('assets'), $rel);

        return self::url('assets/' . ltrim($rel, '/'), $screen) . ($file !== null ? '?v=' . (int) filemtime($file) : '');
    }

    // ── WHO IS SIGNED IN ────────────────────────────────────────────────────

    /**
     * The signed-in user, or null: id, username, display name, email and role.
     * On a public page, a visitor's own session is resumed to answer; none is
     * started.
     *
     * @return array{id: int, username: string, display_name: string, email: string, role: string}|null
     */
    public static function user(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE && isset($_COOKIE[session_name()])) {
            Session::ensure();
        }
        $user = Auth::user();
        if ($user === null) {
            return null;
        }

        return [
            'id'           => (int) ($user['id'] ?? 0),
            'username'     => (string) ($user['username'] ?? ''),
            'display_name' => (string) ($user['display_name'] ?? $user['username'] ?? ''),
            'email'        => (string) ($user['email'] ?? ''),
            'role'         => (string) ($user['role'] ?? ''),
        ];
    }

    /** Has the signed-in user this role or a higher one: 'author', 'editor', 'admin'? */
    public static function can(string $role): bool
    {
        return self::user() !== null && Auth::hasRole($role);
    }

    // ── THE FORM TOKEN ──────────────────────────────────────────────────────

    /**
     * The form token. Every POST to its screens carries it, as the hidden
     * field `tokenField()` prints or, from a script, the `X-CSRF-Token`
     * header; the door refuses one without it before its code runs.
     */
    public static function token(): string
    {
        return Csrf::token();
    }

    /** The form token as the hidden field a form posts. */
    public static function tokenField(): string
    {
        return Csrf::field();
    }

    /** Did this request carry the form token? For a public page's own forms; a screen's are checked at the door. */
    public static function tokenValid(): bool
    {
        return Csrf::validate();
    }

    // ── ITS SCREENS' PAGES ──────────────────────────────────────────────────

    /** A line for its screen's next page, shown once: 'success', 'error' or 'info'. */
    public static function flash(string $message, string $kind = 'success'): void
    {
        Tools::flash($message, $kind);
    }

    /**
     * The lines left for this screen, taken: a screen that draws its own page
     * prints them; one in the admin's frame has them shown above it.
     *
     * @return list<array{kind: string, message: string}>
     */
    public static function flashes(): array
    {
        return Tools::takeFlashes();
    }

    /**
     * A page for the admin's frame, which a screen with `'frame' => true`
     * returns from its entry: its title and its markup, escaped by the add-on,
     * and if it likes a back link (`'back' => ['Shares', Addon::url()]`) and a
     * line under the title (`'subtitle' => …`).
     *
     * @param array<string, mixed> $opts
     * @return array{title: string, content: string, back: array{label: string, url: string}|null, subtitle: string}
     */
    public static function page(string $title, string $html, array $opts = []): array
    {
        return Tools::page($title, $html, $opts);
    }

    /**
     * The signed-in user's admin theme, for a screen that draws its own page:
     * `theme`, `radius` and `scheme`, the values the admin puts on `<html>` as
     * `data-theme`, `data-radius` and `color-scheme`; `paint`, the first-paint
     * colours; `stylesheets`, the addresses of the admin's fonts, its tokens
     * and the theme's own sheet, so the page wears what the admin wears; and
     * `style`, rules to print in a `<style>` after them, or '', which keep a
     * button to the accent of a site's own theme (`Theme::ownAccent()`).
     *
     * @return array{theme: string, radius: string, scheme: string, paint: array<string, string>, stylesheets: list<string>, style: string}
     */
    public static function appearance(): array
    {
        $user  = Auth::user();
        $theme = Theme::resolve($user);

        return [
            'theme'       => $theme,
            'radius'      => Theme::resolveRadius($user),
            'scheme'      => Theme::scheme($theme),
            'paint'       => array_map('strval', Theme::paint($theme)),
            'stylesheets' => array_values(array_filter([
                Asset::admin('css/fonts.css'),
                Asset::admin('css/tokens-base.css'),
                Asset::admin('css/tokens/signature-styles.css'),
                Theme::stylesheet($theme),
            ])),
            'style'       => Theme::ownAccent($theme),
        ];
    }

    // ── FILES ───────────────────────────────────────────────────────────────

    /**
     * A file in `$dir` by a path from the request, or null: plain names with
     * dots only between other characters, so `..` cannot be spelled, and a
     * type `TYPES` names. Never outside `$dir`, a link included.
     */
    public static function within(string $dir, string $rel): ?string
    {
        if (preg_match('~^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*$~', $rel) !== 1) {
            return null;
        }
        if (!isset(self::TYPES[strtolower(pathinfo($rel, PATHINFO_EXTENSION))])) {
            return null;
        }
        $root = realpath($dir);
        $file = realpath($dir . '/' . $rel);
        if ($root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $file;
    }

    /**
     * Send a file and end the request: its type by its extension (`TYPES`),
     * its length, when it last changed, and a 304 when the browser has it
     * already. Options: `cache` (seconds the browser may keep it, privately;
     * 0, the default, asks it to check each time), `download` (a file name:
     * saved rather than shown), `type` (a Content-Type of its own).
     *
     * @param array{cache?: int, download?: string, type?: string} $opts
     */
    public static function sendFile(string $file, array $opts = []): never
    {
        if (!is_file($file) || !is_readable($file)) {
            self::notFound();
        }
        $type = (string) ($opts['type'] ?? self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream');
        $mtime = (int) filemtime($file);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header_remove('Pragma');
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        Cache::privateFor((int) ($opts['cache'] ?? 0));
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        if (isset($opts['download']) && $opts['download'] !== '') {
            $name = str_replace(['"', '\\', "\r", "\n"], '', (string) $opts['download']);
            header('Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        }
        $since = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        if ($since !== false && $since >= $mtime) {
            http_response_code(304);
            exit;
        }
        header('Content-Length: ' . (string) filesize($file));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            readfile($file);
        }
        exit;
    }

    /** A plain 404, and the request ends: a wrong address and a missing file read the same. */
    public static function notFound(): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html>\n<title>404 Not Found</title>\n<h1>Not Found</h1>\n";
        exit;
    }

    // ── ITS OWN DATA ────────────────────────────────────────────────────────

    /**
     * The CMS's database connection, for its own tables. Their names begin
     * `addon_` and its name with `_` for `-` (`addon_media_sharing_shares`),
     * so no update's table can ever be one of them; they are made by the
     * `.sql` files in its `migrations/` folder and dropped by its `uninstall.sql`.
     */
    public static function db(): \PDO
    {
        return Database::getInstance();
    }

    /**
     * ONE OF ITS PHRASES, `'site_text'` in its addon.php, by its key: what the
     * site typed for it on Settings → Site text, else what ships, in the
     * language of the page being drawn, escaped, with `{n}` or any other name in
     * braces filled from `$fill`: `Addon::say('left', ['n' => 3])`.
     *
     * @param array<string, string|int> $fill
     */
    public static function say(string $key, array $fill = []): string
    {
        return Words::say(self::name() . '.' . $key, $fill);
    }

    /** One of its own settings, or `$default`. Deleted with it. */
    public static function option(string $key, ?string $default = null): ?string
    {
        return Option::get(self::optionPrefix(self::name()) . $key, $default);
    }

    /** Keep one of its own settings; null keeps an empty one. */
    public static function setOption(string $key, ?string $value): void
    {
        Option::set(self::optionPrefix(self::name()) . $key, $value);
    }

    /** How its settings' keys begin in the options table: `addon:<name>:`. */
    public static function optionPrefix(string $name): string
    {
        return 'addon:' . $name . ':';
    }

    /** A line in the PHP error log, named for it. */
    public static function log(string $line): void
    {
        error_log('CMS add-on "' . (self::$current['name'] ?? '?') . '": ' . $line);
    }

    // ── INSIDE ──────────────────────────────────────────────────────────────

    /** Its first screen's path, or its first public address. */
    private static function firstOf(string $what): string
    {
        $manifest = Addons::loaded()[self::name()] ?? Addons::found()[self::name()]['manifest'] ?? null;
        $keys     = array_keys((array) ($manifest[$what] ?? []));

        return (string) ($keys[0] ?? '');
    }

    private static function makeDir(string $dir, int $mode): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new \RuntimeException('The folder ' . $dir . ' could not be made; the web server needs to be able to write to its parent.');
        }
    }

    /**
     * www/site/addons/.htaccess: the web server serves each file as it is, and
     * never runs one or lists a folder, whatever an add-on puts there.
     */
    private const FILES_HTACCESS = <<<'HTACCESS'
        # Add-ons' public files (Cms\Addons\Addon::files()): served as they are,
        # never executed, no folder listed, as www/uploads/ is.
        Options -Indexes
        <FilesMatch "\.(php|phtml|phar|pht|php[0-9]|cgi|pl|py|sh)$">
            Require all denied
        </FilesMatch>

        HTACCESS;
}
