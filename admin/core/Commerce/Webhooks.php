<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Database\Database;
use Cms\Models\Order;
use PDO;

/**
 * TELLING ANOTHER PROGRAM WHEN AN ORDER COMES IN OR MOVES: bookkeeping that
 * books each sale, a shipping service that wants the parcels to send.
 *
 * ── TO THE ADDRESSES THE OWNER SETS ─────────────────────────────────────────
 * Settings → API takes an address and the events it wants: an order placed,
 * paid, completed, cancelled or refunded. Each is POSTed the order, as the API
 * gives it (`ShopApi::order()`), in JSON, signed with the address's own secret:
 * `X-CMS-Signature: sha256=` the HMAC of the body, which the other program
 * checks with the same secret, shown once when the address is added. Nothing
 * is fetched from anywhere: the shop sends, as the security alerts' webhook
 * does, to an address an owner typed.
 *
 * ── SENT WHEN THE REQUEST ENDS, AND ONLY WHAT STOOD ─────────────────────────
 * Held until the request ends, then sent after the page is handed back, as
 * stock alerts are (`StockAlert`): a checkout does not wait on another
 * program. An order gone by then, or no longer what the event says because
 * its transaction was undone, sends nothing.
 *
 * ── AND SENT AGAIN UNTIL IT ARRIVES ─────────────────────────────────────────
 * Each event to each address is a delivery (migration 163): its body as
 * first sent, and every try's moment and result, `200 OK`, `HTTP 500` or why
 * it never connected, five seconds at most and no redirect followed. A try
 * answered anything but 2xx is tried again later, the waits growing
 * (`RETRY_AFTER`: a minute, five, fifteen, an hour, four, twelve, a day), by
 * a visit after its page is sent and by admin/bin/run-due.php, as the site's
 * other due work is (`onVisit()`, `retryDue()`), until it arrives or its
 * eighth try fails. Each is the same body, signed again, and says which
 * delivery it is (`X-CMS-Delivery`), so the other program can tell a second
 * arrival of one it already has. Settings → API lists each delivery with its
 * tries (`recent()`), and each address its last result; the API is still how
 * the other program catches up on anything older.
 */
final class Webhooks
{
    /** The wait after each failed try before the next, in seconds: seven, so eight tries at most. */
    public const RETRY_AFTER = [60, 300, 900, 3600, 14400, 43200, 86400];

    /** The soonest try due (UTC), or '' for none: what a visit reads to know (`onVisit()`). */
    private const DUE_KEY = 'webhooks_due_at';

    /** How long a run holds the tries it claimed, should it stop part way, in seconds. */
    private const LEASE = 600;

    /** How long a settled delivery is kept, in days. */
    public const KEEP_DAYS = 30;
    public const EVENTS = [
        'order.created'   => 'An order is placed',
        'order.paid'      => 'An order is paid',
        'order.completed' => 'An order is completed',
        'order.cancelled' => 'An order is cancelled',
        'order.refunded'  => 'An order is refunded',
    ];

    /** What became of the order, said after its number on Settings → API's deliveries. */
    public const SAID = [
        'order.created'   => 'placed',
        'order.paid'      => 'paid',
        'order.completed' => 'completed',
        'order.cancelled' => 'cancelled',
        'order.refunded'  => 'refunded',
    ];

    private const TIMEOUT_SECONDS = 5;

    /** @var list<array{0: string, 1: int}> events held until the request ends */
    private static array $held = [];

    private static bool $flushQueued = false;

    /** @var (callable(string, string, array<string, string>): string)|null a recorder in the network's place */
    private static $wire = null;

    /** An order's event, held until the request ends. */
    public static function emit(string $event, int $orderId): void
    {
        if (!isset(self::EVENTS[$event])) {
            return;
        }
        self::$held[] = [$event, $orderId];
        if (!self::$flushQueued) {
            self::$flushQueued = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** When the request ends: each held event to each address that asked for it. Never throws. */
    public static function flush(): void
    {
        $held       = self::$held;
        self::$held = [];
        if ($held === []) {
            return;
        }
        try {
            $db = Database::getInstance();
            if ($db->inTransaction()) {
                return;
            }
            $hooks = self::all();
            $send  = [];
            foreach ($held as [$event, $orderId]) {
                $order = Order::find($orderId);
                $want  = array_filter($hooks, static fn (array $h): bool => in_array($event, explode(',', (string) $h['events']), true));
                if ($order === null || $want === [] || !self::stands($event, $order)) {
                    continue;
                }
                $body = (string) json_encode(['event' => $event, 'sent_at' => gmdate('c'), 'order' => ShopApi::order($order)],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                foreach ($want as $h) {
                    $send[] = [$h, $event, $body, $orderId];
                }
            }
            if ($send === []) {
                return;
            }
            if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
            }
            // EACH A DELIVERY, KEPT BEFORE IT IS TRIED, so one the network
            // drops is tried again however this request ends.
            $keep = $db->prepare('INSERT INTO webhook_deliveries (webhook_id, event, order_id, body, next_at) VALUES (:w, :e, :o, :b, :n)');
            foreach ($send as [$h, $event, $body, $orderId]) {
                $keep->execute([':w' => (int) $h['id'], ':e' => $event, ':o' => $orderId, ':b' => $body,
                                ':n' => gmdate('Y-m-d H:i:s', time() + self::LEASE)]);
                self::attempt((int) $db->lastInsertId(), $h, $event, $body, []);
            }
            self::noteDue();
        } catch (\Throwable $e) {
            error_log('CMS webhooks: ' . $e->getMessage());
        }
    }

    /**
     * ONE TRY OF A DELIVERY: the body signed with its address's secret and
     * sent, the result kept in its tries and as the address's last, and its
     * next try timed: none once it is delivered (2xx) or its tries are spent,
     * else after the next wait in `RETRY_AFTER`.
     *
     * @param array<string, mixed>                            $hook
     * @param list<array{at: string, status: string}>         $tries what was tried before
     */
    private static function attempt(int $id, array $hook, string $event, string $body, array $tries): void
    {
        $status  = mb_substr(self::post((string) $hook['url'], $body, [
            'X-CMS-Event'     => $event,
            'X-CMS-Delivery'  => (string) $id,
            'X-CMS-Signature' => 'sha256=' . hash_hmac('sha256', $body, (string) $hook['secret']),
        ]), 0, 160);
        $tries[] = ['at' => gmdate('Y-m-d H:i:s'), 'status' => $status];
        $count   = count($tries);
        $arrived = self::arrived($status);
        $next    = $arrived || $count > count(self::RETRY_AFTER) ? null : gmdate('Y-m-d H:i:s', time() + self::RETRY_AFTER[$count - 1]);

        $db = Database::getInstance();
        $db->prepare('UPDATE webhook_deliveries SET tries = :t, attempts = :a, last_status = :s, last_at = NOW(), next_at = :n,
                             delivered_at = ' . ($arrived ? 'NOW()' : 'NULL') . ' WHERE id = :id')
           ->execute([':t' => json_encode($tries, JSON_UNESCAPED_UNICODE), ':a' => min(255, $count), ':s' => $status, ':n' => $next, ':id' => $id]);
        $db->prepare('UPDATE webhooks SET last_status = :s, last_at = NOW() WHERE id = :id')->execute([':s' => $status, ':id' => (int) $hook['id']]);
    }

    /** Did a try arrive: answered 2xx (`post()`'s "200 OK")? */
    public static function arrived(string $status): bool
    {
        return preg_match('/^2\d\d OK$/', $status) === 1;
    }

    /**
     * THE TRIES DUE, SENT AGAIN: each delivery whose next try has come, the
     * oldest first, `$most` at a time, each claimed before it is sent so two
     * runs at once never send one twice. Returns how many were sent.
     */
    public static function retryDue(int $most = 20): int
    {
        $db   = Database::getInstance();
        $rows = $db->prepare('SELECT d.id, d.event, d.body, d.tries, d.next_at, w.id AS hook_id, w.url, w.secret
                                FROM webhook_deliveries d JOIN webhooks w ON w.id = d.webhook_id
                               WHERE d.next_at IS NOT NULL AND d.next_at <= NOW() ORDER BY d.next_at, d.id LIMIT ' . max(1, $most));
        $rows->execute();
        $sent  = 0;
        $claim = $db->prepare('UPDATE webhook_deliveries SET next_at = :lease WHERE id = :id AND next_at = :was');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $claim->execute([':lease' => gmdate('Y-m-d H:i:s', time() + self::LEASE), ':id' => (int) $d['id'], ':was' => (string) $d['next_at']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $tries = json_decode((string) ($d['tries'] ?? ''), true);
            self::attempt((int) $d['id'], ['id' => $d['hook_id'], 'url' => $d['url'], 'secret' => $d['secret']],
                (string) $d['event'], (string) $d['body'], is_array($tries) ? array_values($tries) : []);
            $sent++;
        }
        self::noteDue();

        return $sent;
    }

    /** The soonest try still due, kept for a visit to read; '' when none is. */
    private static function noteDue(): void
    {
        $next = Database::getInstance()->query('SELECT MIN(next_at) FROM webhook_deliveries WHERE next_at IS NOT NULL')->fetchColumn();
        \Cms\Models\Option::set(self::DUE_KEY, is_string($next) ? $next : '');
    }

    /** On every visit: one read, and the tries due sent after the page when there are some. */
    public static function onVisit(): void
    {
        $due = (string) (\Cms\Models\Option::get(self::DUE_KEY, '') ?? '');
        if ($due === '' || $due > gmdate('Y-m-d H:i:s')) {
            return;
        }
        register_shutdown_function(static function () use ($due): void {
            self::due($due);
        });
    }

    /** The tries due, when this request wins the claim to them. Never throws. */
    private static function due(string $due): void
    {
        try {
            $claim = Database::getInstance()->prepare('UPDATE options SET option_value = :lease WHERE option_key = :k AND option_value = :was');
            $claim->execute([':lease' => gmdate('Y-m-d H:i:s', time() + self::LEASE), ':k' => self::DUE_KEY, ':was' => $due]);
            if ($claim->rowCount() !== 1) {
                return;
            }
            if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
            }
            self::retryDue();
            self::prune();
        } catch (\Throwable $e) {
            error_log('CMS webhooks: the tries due stopped: ' . $e->getMessage());
        }
    }

    /** Deliveries settled more than `KEEP_DAYS` ago, forgotten. Returns how many. */
    public static function prune(): int
    {
        $stmt = Database::getInstance()->prepare('DELETE FROM webhook_deliveries WHERE next_at IS NULL AND created_at < DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)');
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * The newest deliveries, for Settings → API: each with its address, its
     * order's number, and its tries.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(int $most = 20): array
    {
        $rows = Database::getInstance()->query('SELECT d.*, w.url FROM webhook_deliveries d JOIN webhooks w ON w.id = d.webhook_id
                                                 ORDER BY d.id DESC LIMIT ' . max(1, $most))->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $tries        = json_decode((string) ($row['tries'] ?? ''), true);
            $row['tries'] = is_array($tries) ? array_values($tries) : [];
        }

        return $rows;
    }

    /**
     * Whether the order is still what its event says. The transaction that moved
     * it may have been undone after the event was held, and the order is there
     * either way: a change set that failed part way told nobody it was sent.
     */
    private static function stands(string $event, array $order): bool
    {
        $status = (string) $order['status'];

        return match ($event) {
            'order.paid'      => in_array($status, Order::PAID, true),
            'order.completed' => $status === 'completed',
            'order.cancelled' => $status === 'cancelled',
            'order.refunded'  => $status === 'refunded',
            default           => true,
        };
    }

    /** @return list<array<string, mixed>> every address, oldest first */
    public static function all(): array
    {
        return Database::getInstance()->query('SELECT * FROM webhooks ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Why an address and its events cannot be a webhook, in a sentence, or null
     * when they can.
     *
     * @param list<string> $events
     */
    public static function problem(string $url, array $events): ?string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false || mb_strlen($url) > 500) {
            return 'A webhook is an address that starts with https://.';
        }
        if (array_intersect(array_keys(self::EVENTS), $events) === []) {
            return 'Choose at least one thing to tell it about.';
        }

        return null;
    }

    /**
     * A new address: the events it wants, and a secret of its own, returned to
     * be shown once, as a key is. It is kept, because each message is signed
     * with it, but no screen shows it again: a lost one is a webhook removed and
     * added again.
     *
     * @param list<string> $events
     */
    public static function add(string $url, array $events): string
    {
        $problem = self::problem($url, $events);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        $secret = bin2hex(random_bytes(32));
        $stmt   = Database::getInstance()->prepare('INSERT INTO webhooks (url, events, secret) VALUES (:u, :e, :s)');
        $stmt->execute([':u' => trim($url), ':e' => implode(',', array_values(array_intersect(array_keys(self::EVENTS), $events))), ':s' => $secret]);

        return $secret;
    }

    public static function remove(int $id): void
    {
        Database::getInstance()->prepare('DELETE FROM webhooks WHERE id = :id')->execute([':id' => $id]);
    }

    /** Put something in the network's place — a recorder, say. Null puts the network back. */
    public static function useWire(?callable $wire): void
    {
        self::$wire = $wire;
    }

    /**
     * One POST of JSON, as the security alerts send theirs: five seconds at
     * most, no redirects followed, and the result in words.
     *
     * @param array<string, string> $headers
     */
    private static function post(string $url, string $body, array $headers): string
    {
        if (self::$wire !== null) {
            return (self::$wire)($url, $body, $headers);
        }
        $head = "Content-Type: application/json; charset=utf-8\r\nUser-Agent: Shop-Webhooks/" . \Cms\Update\Release::version() . "\r\n";
        foreach ($headers as $name => $value) {
            $head .= $name . ': ' . $value . "\r\n";
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => $head, 'content' => $body,
            'timeout' => self::TIMEOUT_SECONDS, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        @file_get_contents($url, false, $ctx);
        $lines  = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = isset($lines[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $lines[0], $m) === 1 ? (int) $m[1] : 0;
        if ($status === 0) {
            $err = error_get_last();
            return 'Could not connect' . ($err !== null ? ': ' . mb_substr(preg_replace('/^file_get_contents\([^)]*\): /', '', (string) $err['message']) ?? '', 0, 120) : '');
        }

        return $status >= 200 && $status < 300 ? $status . ' OK' : 'HTTP ' . $status;
    }
}
