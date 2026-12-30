<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Forms\Guard;
use Cms\Http\Cache;
use Cms\Site\Language;
use Cms\Site\Words;

/**
 * THE CUSTOMERS' PAGES: a ticket's conversation and a box to answer in, on a
 * platform of their own. A plain shell in the admin's light grey, with the
 * site's logo or title and its phone number: no menus, no footer, no
 * breadcrumbs and no analytics, so a customer's ticket never sits inside the
 * site's own pages. The form that opens a ticket stays on the site.
 *
 * WHERE: on the host name Tickets → Settings names, where every address is
 * these pages'; else under /ticket/ on the site. With a host named, an address
 * under /ticket/ goes on to the same one on the host.
 *
 *   /               the front: Open a ticket (the form's page) and Find my tickets
 *   /find           POST: an address in, its tickets' links out, by email to it alone
 *   /token          GET: a fresh time-trap token, for a page left open for hours
 *   /<n>/<key>/     an emailed link: this browser keeps the key, then on to /<n>/,
 *                   so the key never sits in the address bar, the history or a Referer
 *   /<n>/           the ticket, for a browser that holds its key; POST, a reply
 *   /<n>/upload     POST: one attachment, as the page picks it (the raw file)
 *
 * A post with JavaScript asks for JSON and gets {ok, …}; without, it gets a
 * 303 on success, or the page again with what was typed and what was wrong.
 *
 * SPAM: the forms' own protections (`Forms\Guard`: the same site, the decoys,
 * the signed time-trap), then the tickets' own limits, counted from their
 * tables: replies a ticket takes in an hour, uploads waiting on a ticket, and
 * Find my tickets' emails to one address in a day. Find my tickets emails only
 * an address that has tickets, and answers the same either way.
 */
final class Portal
{
    /** As long as a browser keeps a cookie. */
    private const COOKIE_DAYS = 400;

    public const REPLIES_PER_HOUR = 20;
    public const UPLOADS_PER_HOUR = 20;
    public const FINDS_PER_DAY    = 3;

    /** The path the pages answer at on the site itself. */
    public const PATH = '/ticket';

    // ── WHERE THEY ARE ───────────────────────────────────────────────────────

    /** The host name Tickets → Settings names, or '' for /ticket/ on the site. */
    public static function host(): string
    {
        return self::bare(Settings::get('host'));
    }

    /** A host name as typed or as sent: lowercased, no port, no trailing dot. */
    public static function bare(string $host): string
    {
        return rtrim(strtolower((string) preg_replace('/:\d+$/', '', trim($host))), '.');
    }

    /** The site's own host name, without `www.`. */
    private static function siteHost(): string
    {
        $host = self::bare((string) parse_url(defined('BASE_URL') ? (string) BASE_URL : '', PHP_URL_HOST));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** Is this request for the site's own name (with or without `www.`), or for none? */
    private static function forSite(): bool
    {
        $host = self::bare((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        return $host === '' || $host === self::siteHost();
    }

    /** Is this request on the ticket pages' own host name? */
    public static function onHost(): bool
    {
        if (self::forSite()) {
            return false;
        }
        $host = self::host();
        return $host !== '' && self::bare((string) ($_SERVER['HTTP_HOST'] ?? '')) === $host;
    }

    /** A host name the setting may hold: a name, never the site's own. */
    public static function validHost(string $host): bool
    {
        $host = self::bare($host);
        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host) === 1
            && $bare !== self::siteHost();
    }

    private static function scheme(): string
    {
        $scheme = strtolower((string) parse_url(defined('BASE_URL') ? (string) BASE_URL : '', PHP_URL_SCHEME));
        return $scheme === 'http' ? 'http' : 'https';
    }

    /** Where the pages are, as a full address with no slash at the end. */
    public static function base(): string
    {
        $host = self::host();
        return $host !== '' ? self::scheme() . '://' . $host : rtrim((string) BASE_URL, '/') . self::PATH;
    }

    /** The ticket's private link: what its emails carry. */
    public static function link(array $t): string
    {
        return self::base() . '/' . $t['number'] . '/' . $t['access_key'] . '/';
    }

    /**
     * The same link as a path on the site, for the form's script, which goes
     * only to an address on the site: with a host named, it goes on from there.
     */
    public static function sitePath(array $t): string
    {
        return rtrim((string) BASE_PATH, '/') . self::PATH . '/' . $t['number'] . '/' . $t['access_key'] . '/';
    }

    /** An attachment's address: a path on the host the page was read on, or a full one for an email. */
    public static function fileUrl(array $f, bool $absolute = false): string
    {
        if ($absolute) {
            $host = self::host();
            return ($host !== '' ? self::scheme() . '://' . $host : rtrim((string) BASE_URL, '/')) . Files::path($f);
        }
        return (self::onHost() ? '' : rtrim((string) BASE_PATH, '/')) . Files::path($f);
    }

    /** Where this request's pages are, as a path: '' on the host, …/ticket on the site. */
    private static function here(): string
    {
        return self::onHost() ? '' : rtrim((string) BASE_PATH, '/') . self::PATH;
    }

    /** A path of the pages', on the host the page was read on. */
    public static function url(string $rest = '/'): string
    {
        return self::here() . '/' . ltrim($rest, '/');
    }

    /** The request's path: no query, no BASE_PATH, one leading slash, no trailing one. */
    private static function path(): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = rtrim(defined('BASE_PATH') ? (string) BASE_PATH : '', '/');
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }
        return '/' . trim($path, '/');
    }

    /** Does the site answer at /ticket/: it takes tickets, and its forms are on. */
    private static function serves(): bool
    {
        return \Cms\Helpers\Modules::enabled('forms') && Tickets::inUse();
    }

    /**
     * Are these pages the request's, for a path as the router sees it (no
     * BASE_PATH): every address on their own host name, and /ticket/ on a
     * site that takes tickets. `Site\Front::owns()` asks, for a site that
     * keeps its own router.
     */
    public static function claims(string $path): bool
    {
        if (!self::forSite()) {
            return self::onHost();
        }
        return ($path === self::PATH || str_starts_with($path, self::PATH . '/')) && self::serves();
    }

    // ── THE HAND-OVER (www/index.php) ────────────────────────────────────────

    /**
     * Every request comes by: one for the pages is answered here and ends;
     * any other returns at once, having read nothing unless it came on
     * another host name than the site's.
     */
    public static function dispatch(): void
    {
        $path = self::path();
        if (self::forSite()) {
            if ($path !== self::PATH && !str_starts_with($path, self::PATH . '/')) {
                return;
            }
            if (!self::serves()) {
                return;
            }
            if (self::host() !== '') {
                // The pages live on their own name: on to the same address there.
                $query = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
                Cache::noStore();
                header('Referrer-Policy: no-referrer');
                $rest  = substr($path, strlen(self::PATH));
                header('Location: ' . self::base() . $rest . '/' . ($query !== '' ? '?' . $query : ''), true, 302);
                exit;
            }
            $rest = substr($path, strlen(self::PATH));
        } elseif (self::onHost()) {
            if (!\Cms\Helpers\Modules::enabled('forms')) {
                http_response_code(404);
                exit;
            }
            $rest = $path;
        } else {
            return;
        }
        self::route('/' . trim($rest, '/'));
        exit;
    }

    /** The pages' own routes. */
    private static function route(string $rest): void
    {
        // A visitor's pages, in the site's own language.
        Language::draw('', true);

        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Frame-Options: DENY');
        Cache::noStore();

        $parts  = $rest === '/' ? [] : explode('/', ltrim($rest, '/'));
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $first  = $parts[0] ?? '';

        if ($parts === []) {
            self::render('front', ['state' => self::blank()]);
            return;
        }
        if (count($parts) === 1 && $first === 'find') {
            if ($method !== 'POST') {
                self::go(self::url('/'), 302);
            }
            self::find();
            return;
        }
        if (count($parts) === 1 && $first === 'token') {
            // Dated a minute back, so a send right after a refresh is not "too fast".
            self::json(['ok' => true, 't' => Guard::token(time() - 60)]);
        }
        if (preg_match(Store::NUMBER_RE, $first) === 1) {
            if (count($parts) === 2 && $parts[1] === 'upload') {
                $t = self::fromCookie($first);
                if ($method !== 'POST' || $t === null) {
                    self::json(['ok' => false, 'say' => Words::of('ticket_locked')], 403);
                }
                self::upload($t);
            }
            if (count($parts) === 2) {
                self::key($first, $parts[1]);
                return;
            }
            if (count($parts) === 1) {
                $t = self::fromCookie($first);
                if ($t === null) {
                    self::render('locked', ['number' => $first, 'state' => self::blank()], 403);
                    return;
                }
                $state = $method === 'POST' ? self::reply($t) : self::blank();
                self::render('ticket', ['t' => Store::get((int) $t['id']) ?? $t, 'state' => $state], $state['status']);
                return;
            }
        }
        self::render('missing', [], 404);
    }

    // ── THE BROWSER'S KEY ────────────────────────────────────────────────────

    private static function cookieName(string $number): string
    {
        return 'ticket_' . $number;
    }

    /** An emailed link: the key is kept in this browser for this ticket alone, and the address loses it. */
    private static function key(string $number, string $key): void
    {
        $t = Store::byLink($number, $key);
        if ($t === null) {
            self::render('locked', ['number' => $number, 'state' => self::blank()], 403);
            return;
        }
        setcookie(self::cookieName((string) $t['number']), (string) $t['access_key'], [
            'expires'  => time() + self::COOKIE_DAYS * 86400,
            'path'     => self::url('/' . $t['number'] . '/'),
            'secure'   => self::scheme() === 'https',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        header('Referrer-Policy: no-referrer');
        self::go(self::url('/' . $t['number'] . '/') . (isset($_GET['opened']) ? '?opened=1' : ''), 302);
    }

    /** The ticket at /<n>/ when this browser holds its key; null otherwise. */
    private static function fromCookie(string $number): ?array
    {
        $key = $_COOKIE[self::cookieName($number)] ?? '';
        return is_string($key) ? Store::byLink($number, $key) : null;
    }

    // ── A REPLY ──────────────────────────────────────────────────────────────

    /**
     * POST /<n>/: the customer writes again. Answers and ends on success;
     * returns the page's state to draw it again otherwise.
     *
     * @return array{fields: array<string, string>, errors: array<string, string>, say: string, status: int, found: bool}
     */
    private static function reply(array $t): array
    {
        $body   = Text::clean(is_string($_POST['message'] ?? null) ? $_POST['message'] : '');
        $fields = ['message' => $body];
        $turn   = Guard::screen($_POST, $_SERVER);
        if ($turn !== null) {
            if ($turn['fake']) {
                self::done(self::url('/' . $t['number'] . '/'));
            }
            return self::refuse(['fields' => $fields, 'say' => Guard::message((string) $turn['code'])], (int) $turn['status']);
        }
        $folders = Files::posted($_POST);
        $sent    = array_filter((array) ($_FILES['upload']['name'] ?? []), static fn ($n): bool => is_string($n) && $n !== '');
        if ($body === '' && $folders === [] && $sent === []) {
            return self::refuse(['fields' => $fields, 'errors' => ['message' => Words::of('ticket_empty')]], 422);
        }
        // A SECOND SEND OF THE SAME WORDS (a double click without JavaScript,
        // Back and send again) is the first one.
        $last = self::lastFromCustomer($t);
        if ($last !== null && $folders === [] && $sent === [] && $last['body'] === $body
            && strtotime((string) $last['created_at'] . ' UTC') > time() - 600) {
            self::done(self::url('/' . $t['number'] . '/') . '#m' . $last['id']);
        }
        if (self::repliesThisHour($t) >= self::REPLIES_PER_HOUR) {
            return self::refuse(['fields' => $fields, 'say' => Guard::message('rate_limited')], 429);
        }
        [$uploaded, $refused] = self::postedUploads((int) $t['id']);
        if ($refused !== []) {
            return self::refuse(['fields' => $fields, 'errors' => ['files' => implode(' ', $refused)]], 422);
        }
        try {
            $mid = Store::add($t, 'customer', $body !== '' ? $body : '(attached)', (string) $t['name'], null, 'web', array_merge($folders, $uploaded));
        } catch (\Throwable $e) {
            error_log('Tickets: a reply on #' . $t['number'] . ' failed: ' . $e->getMessage());
            return self::refuse(['fields' => $fields, 'say' => Words::of('form_failed')], 500);
        }
        TicketMail::alertCustomer(Store::get((int) $t['id']) ?? $t, $mid);
        self::done(self::url('/' . $t['number'] . '/') . '#m' . $mid);
    }

    private static function lastFromCustomer(array $t): ?array
    {
        $q = \Cms\Database\Database::getInstance()->prepare(
            "SELECT id, body, created_at FROM ticket_messages WHERE ticket_id = ? AND kind = 'customer' ORDER BY id DESC LIMIT 1");
        $q->execute([$t['id']]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private static function repliesThisHour(array $t): int
    {
        $q = \Cms\Database\Database::getInstance()->prepare(
            "SELECT COUNT(*) FROM ticket_messages WHERE ticket_id = ? AND kind = 'customer' AND via = 'web' AND created_at > ?");
        $q->execute([$t['id'], gmdate('Y-m-d H:i:s', time() - 3600)]);
        return (int) $q->fetchColumn();
    }

    /**
     * Files sent with the reply itself, by a page without JavaScript (with it,
     * each goes up as it is picked). Returns the kept files' folders and, by
     * file name, why any was refused.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function postedUploads(int $ticketId): array
    {
        $up = $_FILES['upload'] ?? null;
        if (!is_array($up) || !is_array($up['name'] ?? null)) {
            return [[], []];
        }
        $folders = [];
        $refused = [];
        foreach ($up['name'] as $i => $name) {
            $error = (int) ($up['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE || !is_string($name) || $name === '') {
                continue;
            }
            $shown = Files::displayName($name);
            if (count($folders) >= Files::MOST) {
                $refused[] = $shown . ': ' . Words::of('ticket_most', ['n' => Files::MOST]);
                continue;
            }
            $tmp = (string) ($up['tmp_name'][$i] ?? '');
            if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                $refused[] = in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? Words::of('ticket_file_big', ['file' => $shown]) : $shown . ': ' . Words::of('ticket_file_lost');
                continue;
            }
            try {
                $folders[] = (string) Files::store((string) file_get_contents($tmp), $name, $ticketId)['folder'];
            } catch (\InvalidArgumentException $e) {
                $refused[] = $shown . ': ' . $e->getMessage();
            } catch (\Throwable $e) {
                error_log('Tickets: a reply\'s file failed: ' . $e->getMessage());
                $refused[] = $shown . ': ' . Words::of('ticket_file_lost');
            }
        }
        return [$folders, $refused];
    }

    // ── AN ATTACHMENT ────────────────────────────────────────────────────────

    /**
     * POST /<n>/upload: the raw file, its name in X-File-Name, the page's
     * token in X-Form-Token, from this ticket's own page in a browser that
     * holds its key. Kept on the ticket, waiting for the reply that sends it.
     */
    private static function upload(array $t): never
    {
        $from = self::bare((string) parse_url((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), PHP_URL_HOST));
        if ($from !== '' && $from !== self::bare((string) ($_SERVER['HTTP_HOST'] ?? ''))) {
            self::json(['ok' => false, 'say' => Guard::message('cross_site')], 403);
        }
        $token = (string) ($_SERVER['HTTP_X_FORM_TOKEN'] ?? '');
        $hash  = Guard::postedTokenHash([Guard::TOKEN => $token]);
        $age   = time() - (int) explode('.', $token)[0];
        if ($hash === null || $age < 0 || $age > Guard::MAX_SECONDS) {
            self::json(['ok' => false, 'say' => Guard::message('expired')], 400);
        }
        $name   = rawurldecode((string) ($_SERVER['HTTP_X_FILE_NAME'] ?? ''));
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if (($why = Files::refusal(Files::displayName($name), $length)) !== null) {
            self::json(['ok' => false, 'say' => $why], 422);
        }
        $q = \Cms\Database\Database::getInstance()->prepare(
            'SELECT COUNT(*) FROM ticket_files WHERE ticket_id = ? AND message_id IS NULL AND created_at > ?');
        $q->execute([$t['id'], gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $q->fetchColumn() >= self::UPLOADS_PER_HOUR) {
            self::json(['ok' => false, 'say' => Guard::message('rate_limited')], 429);
        }
        $bytes = (string) file_get_contents('php://input', false, null, 0, Files::limit() + 1);
        if (strlen($bytes) !== $length) {
            self::json(['ok' => false, 'say' => Words::of('ticket_file_whole')], 400);
        }
        try {
            Files::sweep();
            $f = Files::store($bytes, $name, (int) $t['id']);
        } catch (\InvalidArgumentException $e) {
            self::json(['ok' => false, 'say' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            error_log('Tickets: an upload on #' . $t['number'] . ' failed: ' . $e->getMessage());
            self::json(['ok' => false, 'say' => Words::of('form_failed')], 500);
        }
        self::json(['ok' => true, 'file' => ['id' => $f['folder'], 'name' => $f['name'], 'size' => Text::size((int) $f['bytes'])]]);
    }

    // ── FIND MY TICKETS ──────────────────────────────────────────────────────

    /** POST /find: the links to an address's tickets, emailed to it; the same answer whether or not it has any. */
    private static function find(): void
    {
        $email  = strtolower(Text::clip(is_string($_POST['email'] ?? null) ? $_POST['email'] : '', 255));
        $fields = ['find_email' => $email];
        $turn   = Guard::screen($_POST, $_SERVER);
        if ($turn !== null && !$turn['fake']) {
            $state = self::refuse(['fields' => $fields, 'say' => Guard::message((string) $turn['code'])], (int) $turn['status']);
            self::render('front', ['state' => $state], $state['status']);
            return;
        }
        if ($turn === null) {
            if (!Text::validEmail($email)) {
                $state = self::refuse(['fields' => $fields, 'errors' => ['find_email' => Words::of('ticket_email_wrong')]], 422);
                self::render('front', ['state' => $state], 422);
                return;
            }
            $tickets = Store::forEmail($email);
            if ($tickets !== []) {
                $subject = TicketMail::compose('ticket-links', $tickets[0], ['tickets' => $tickets])['subject'];
                if (\Cms\Mail\Sent::countTo($email, $subject, 24) >= self::FINDS_PER_DAY) {
                    $state = self::refuse(['fields' => $fields, 'say' => Guard::message('rate_limited')], 429);
                    self::render('front', ['state' => $state], 429);
                    return;
                }
                TicketMail::links($email, $tickets);
            }
        }
        if (self::wantsJson()) {
            self::json(['ok' => true]);
        }
        self::render('front', ['state' => ['found' => true] + self::blank()]);
    }

    // ── ANSWERS ──────────────────────────────────────────────────────────────

    /** @return array{fields: array<string, string>, errors: array<string, string>, say: string, status: int, found: bool} */
    private static function blank(): array
    {
        return ['fields' => [], 'errors' => [], 'say' => '', 'status' => 200, 'found' => false];
    }

    private static function wantsJson(): bool
    {
        return str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    private static function json(array $answer, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        Cache::noStore();
        echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    private static function go(string $to, int $status): never
    {
        Cache::noStore();
        header('Location: ' . $to, true, $status);
        exit;
    }

    /** Sent: the script is told where to go, a browser is sent there. */
    private static function done(string $to): never
    {
        if (self::wantsJson()) {
            self::json(['ok' => true, 'go' => $to]);
        }
        self::go($to, 303);
    }

    /**
     * A refusal: JSON for the page's script, or the page's state to draw it again.
     *
     * @param array{fields?: array<string, string>, errors?: array<string, string>, say?: string} $state
     * @return array{fields: array<string, string>, errors: array<string, string>, say: string, status: int, found: bool}
     */
    private static function refuse(array $state, int $status): array
    {
        $state = ['status' => $status] + $state + self::blank();
        if (self::wantsJson()) {
            self::json(['ok' => false, 'errors' => (object) $state['errors'], 'say' => $state['say']], $status);
        }
        return $state;
    }

    /** One of the pages, in the pages' shell (admin/templates/tickets/portal/). */
    private static function render(string $view, array $vars, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        require_once ROOT_PATH . '/core/Ui/globals.php';   // h(), icon()
        $dir = ROOT_PATH . '/admin/templates/tickets/portal';
        (static function (string $__view, string $__dir, array $__vars): void {
            extract($__vars, EXTR_SKIP);
            ob_start();
            require $__dir . '/' . $__view . '.php';
            $main = (string) ob_get_clean();
            require $__dir . '/shell.php';
        })($view, $dir, $vars);
    }
}
