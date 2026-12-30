<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Database\Database;
use Cms\Site\Words;

/**
 * THE TICKETS, THEIR CONVERSATIONS AND WHO HAS THEM (migration 180), read and
 * written for the admin's screens, the customers' pages, the form that opens
 * one and the mailbox reader alike.
 *
 * A TICKET'S ADDRESS IS ITS NUMBER AND A KEY: /482913/<32 characters>/. The
 * number is what people say on the phone; the key is what makes the page
 * theirs, so a guessed number opens nothing. Every email to the customer
 * carries the whole link (`Portal::link()`).
 *
 * OPEN IS TWO STATES: needs a reply (stored `open`) and waiting on the
 * customer (`waiting`). Only closed and spam are not open.
 */
final class Store
{
    public const STATUSES = ['open', 'waiting', 'closed', 'spam'];

    public const NUMBER_RE = '/^[1-9][0-9]{5}$/';
    public const KEY_RE    = '/^[A-Za-z0-9]{32}$/';

    private static function db(): \PDO
    {
        return Database::getInstance();
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Letters and digits from the system's CSPRNG. */
    public static function random(int $length): string
    {
        $abc = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $abc[random_int(0, 61)];
        }
        return $out;
    }

    // ── A TICKET ─────────────────────────────────────────────────────────────

    public static function get(int $id): ?array
    {
        $q = self::db()->prepare('SELECT * FROM tickets WHERE id = ?');
        $q->execute([$id]);
        $t = $q->fetch(\PDO::FETCH_ASSOC);
        return $t === false ? null : $t;
    }

    public static function byNumber(int $number): ?array
    {
        $q = self::db()->prepare('SELECT * FROM tickets WHERE number = ?');
        $q->execute([$number]);
        $t = $q->fetch(\PDO::FETCH_ASSOC);
        return $t === false ? null : $t;
    }

    /** The ticket a customer's link opens, or null: the number and the key must both be right, and it is not spam. */
    public static function byLink(string $number, string $key): ?array
    {
        if (preg_match(self::NUMBER_RE, $number) !== 1 || preg_match(self::KEY_RE, $key) !== 1) {
            return null;
        }
        $t = self::byNumber((int) $number);
        return $t !== null && $t['status'] !== 'spam' && hash_equals((string) $t['access_key'], $key) ? $t : null;
    }

    /** The ticket a form page already opened, by its time-trap token: a page sent twice opens one ticket. */
    public static function byToken(string $tokenHash): ?array
    {
        $q = self::db()->prepare("SELECT * FROM tickets WHERE token_hash = ? AND status <> 'spam'");
        $q->execute([$tokenHash]);
        $t = $q->fetch(\PDO::FETCH_ASSOC);
        return $t === false ? null : $t;
    }

    /** Six digits nobody has, never starting with 0 (said aloud, a leading zero is dropped). */
    private static function newNumber(): int
    {
        $q = self::db()->prepare('SELECT 1 FROM tickets WHERE number = ?');
        for ($i = 0; $i < 50; $i++) {
            $n = random_int(100000, 999999);
            $q->execute([$n]);
            if ($q->fetchColumn() === false) {
                return $n;
            }
        }
        throw new \RuntimeException('no free ticket number after 50 tries');
    }

    /**
     * Opens a ticket with its first message, and takes the files uploaded for
     * it. Returns the ticket.
     *
     * @param array{subject: string, topic?: string, name: string, email: string, phone?: string, website?: string,
     *              body: string, source?: string, opened_by?: ?int, token_hash?: ?string, ip?: ?string, ua?: ?string,
     *              status?: string, spam_reason?: ?string, message_id?: ?string, author?: string,
     *              form_id?: ?int, data?: array<string, mixed>, is_read?: int} $f
     * @param list<string> $folders uploads waiting for it
     */
    public static function open(array $f, array $folders = []): array
    {
        $pdo    = self::db();
        $now    = self::now();
        $source = $f['source'] ?? 'web';
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO tickets (form_id, number, access_key, subject, topic, status, is_read, name, email, phone, website, data,
                             source, opened_by, token_hash, ip_address, user_agent, spam_reason, created_at, updated_at, customer_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $f['form_id'] ?? null, self::newNumber(), self::random(32), Text::clip($f['subject'], 200), Text::clip($f['topic'] ?? '', 80),
                    in_array($f['status'] ?? 'open', self::STATUSES, true) ? ($f['status'] ?? 'open') : 'open', (int) ($f['is_read'] ?? 0),
                    Text::clip($f['name'], 150), Text::clip(strtolower($f['email']), 255),
                    Text::clip($f['phone'] ?? '', 50), Text::clip($f['website'] ?? '', 255),
                    isset($f['data']) && is_array($f['data']) ? json_encode($f['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
                    $source, $f['opened_by'] ?? null, $f['token_hash'] ?? null, $f['ip'] ?? null,
                    isset($f['ua']) ? Text::clip((string) $f['ua'], 300) : null, $f['spam_reason'] ?? null, $now, $now, $now,
                ]);
            $id  = (int) $pdo->lastInsertId();
            $mid = self::insertMessage($id, 'customer', $f['body'], $f['author'] ?? $f['name'], $f['opened_by'] ?? null,
                in_array($source, ['email', 'staff'], true) ? $source : 'web', $f['message_id'] ?? null);
            Files::bind($folders, $id, $mid);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return (array) self::get($id);
    }

    /** The first message's id: what the opening emails carry. */
    public static function firstMessage(array $t): int
    {
        $q = self::db()->prepare('SELECT MIN(id) FROM ticket_messages WHERE ticket_id = ?');
        $q->execute([$t['id']]);
        return (int) $q->fetchColumn();
    }

    /** One row of the conversation; returns its id. */
    private static function insertMessage(int $ticketId, string $kind, string $body, string $author, ?int $userId, string $via, ?string $messageId = null): int
    {
        $pdo = self::db();
        $pdo->prepare('INSERT INTO ticket_messages (ticket_id, kind, user_id, author, body, via, message_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ticketId, $kind, $userId, Text::clip($author, 150), Text::clean($body), $via,
                       $messageId !== null ? substr($messageId, 0, 255) : null, self::now()]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Adds to the conversation and moves the ticket on. Returns the message's id.
     *   customer   needs a reply again (unless it is spam), unread, customer_at
     *   reply      a user answered: the status they chose (waiting unless they
     *              chose otherwise), staff_at
     *   note       the admin's own: nothing moves but updated_at
     *
     * @param list<string> $folders
     */
    public static function add(array $t, string $kind, string $body, string $author, ?int $userId, string $via, array $folders = [],
                               ?string $messageId = null, ?string $status = null): int
    {
        $pdo = self::db();
        $now = self::now();
        $pdo->beginTransaction();
        try {
            $mid = self::insertMessage((int) $t['id'], $kind, $body, $author, $userId, $via, $messageId);
            Files::bind($folders, (int) $t['id'], $mid);
            if ($kind === 'customer') {
                $pdo->prepare("UPDATE tickets SET status = IF(status = 'spam', status, 'open'), closed_at = NULL, is_read = 0,
                               customer_at = ?, updated_at = ? WHERE id = ?")->execute([$now, $now, $t['id']]);
            } elseif ($kind === 'reply') {
                $next = in_array($status, ['open', 'waiting', 'closed'], true) ? $status : 'waiting';
                $pdo->prepare('UPDATE tickets SET status = ?, closed_at = ?, staff_at = ?, updated_at = ? WHERE id = ?')
                    ->execute([$next, $next === 'closed' ? $now : null, $now, $now, $t['id']]);
            } else {
                $pdo->prepare('UPDATE tickets SET updated_at = ? WHERE id = ?')->execute([$now, $t['id']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $mid;
    }

    /** A change made in the admin, as a line in the conversation ("Closed", "Assigned to Sam Lee"). */
    public static function event(array $t, string $what, ?int $userId, string $author): void
    {
        self::insertMessage((int) $t['id'], 'event', $what, $author, $userId, 'staff');
    }

    public static function setStatus(array $t, string $status, ?int $userId, string $author): void
    {
        if (!in_array($status, self::STATUSES, true) || $status === $t['status']) {
            return;
        }
        $now = self::now();
        self::db()->prepare('UPDATE tickets SET status = ?, closed_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $status === 'closed' ? $now : null, $now, $t['id']]);
        $what = $status === 'open' && in_array($t['status'], ['closed', 'spam'], true) ? 'Reopened' : self::eventLabel($status);
        self::event($t, $what, $userId, $author);
    }

    public static function assign(array $t, ?int $to, ?int $userId, string $author): void
    {
        if ((int) ($t['assigned_to'] ?? 0) === (int) $to) {
            return;
        }
        self::db()->prepare('UPDATE tickets SET assigned_to = ?, updated_at = ? WHERE id = ?')->execute([$to, self::now(), $t['id']]);
        $name = $to !== null ? (self::assignable()[$to]['name'] ?? 'someone') : null;
        self::event($t, $name !== null ? 'Assigned to ' . $name : 'Unassigned', $userId, $author);
    }

    public static function setTopic(array $t, string $topic, ?int $userId, string $author): void
    {
        $topic = Text::clip($topic, 80);
        if ($topic === (string) $t['topic']) {
            return;
        }
        self::db()->prepare('UPDATE tickets SET topic = ?, updated_at = ? WHERE id = ?')->execute([$topic, self::now(), $t['id']]);
        self::event($t, 'Topic: ' . ($topic !== '' ? $topic : 'none'), $userId, $author);
    }

    /** Opened by someone (or put back as unread). */
    public static function markRead(array $t, bool $read = true): void
    {
        self::db()->prepare('UPDATE tickets SET is_read = ? WHERE id = ?')->execute([$read ? 1 : 0, $t['id']]);
    }

    /** A reply's email went or did not, and the Message-ID it went with. */
    public static function mailed(int $messageId, bool $sent, ?string $emailId = null): void
    {
        self::db()->prepare('UPDATE ticket_messages SET mailed = ?, message_id = COALESCE(message_id, ?) WHERE id = ?')
            ->execute([$sent ? 1 : 0, $emailId !== null && $emailId !== '' ? substr($emailId, 0, 255) : null, $messageId]);
    }

    /** A message, or null. */
    public static function message(int $messageId): ?array
    {
        $q = self::db()->prepare('SELECT * FROM ticket_messages WHERE id = ?');
        $q->execute([$messageId]);
        $m = $q->fetch(\PDO::FETCH_ASSOC);
        return $m === false ? null : $m;
    }

    /** Has an email with this Message-ID been filed, or sent, already? */
    public static function hasEmail(string $emailId): bool
    {
        $q = self::db()->prepare('SELECT 1 FROM ticket_messages WHERE message_id = ?');
        $q->execute([substr($emailId, 0, 255)]);
        return $q->fetchColumn() !== false;
    }

    /** Deletes a ticket, its conversation and its files for good. */
    public static function delete(array $t): void
    {
        $q = self::db()->prepare('SELECT folder FROM ticket_files WHERE ticket_id = ?');
        $q->execute([$t['id']]);
        foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $folder) {
            Files::removeFolder((string) $folder);
        }
        self::db()->prepare('DELETE FROM tickets WHERE id = ?')->execute([$t['id']]);
    }

    /**
     * The conversation, oldest first, each message with its files; a customer
     * sees no notes or events.
     *
     * @return list<array<string, mixed>>
     */
    public static function messages(array $t, bool $admin): array
    {
        $q = self::db()->prepare('SELECT * FROM ticket_messages WHERE ticket_id = ?' . ($admin ? '' : " AND kind IN ('customer', 'reply')") . ' ORDER BY id');
        $q->execute([$t['id']]);
        $messages = $q->fetchAll(\PDO::FETCH_ASSOC);
        $files = [];
        $f = self::db()->prepare('SELECT * FROM ticket_files WHERE ticket_id = ? AND message_id IS NOT NULL ORDER BY id');
        $f->execute([$t['id']]);
        foreach ($f->fetchAll(\PDO::FETCH_ASSOC) as $file) {
            $files[(int) $file['message_id']][] = $file;
        }
        foreach ($messages as &$m) {
            $m['files'] = $files[(int) $m['id']] ?? [];
        }
        unset($m);
        return $messages;
    }

    // ── THE POOL ─────────────────────────────────────────────────────────────

    /**
     * One page of tickets in a status, newest activity first: `open` is both
     * kinds of open, `needs` only those needing a reply, `all` every one but
     * spam. $mine narrows to one person's; $q is a ticket number, or words in
     * the subject, the customer's name, address or website, or any message.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int, perPage: int}
     */
    public static function page(string $status, ?int $mine, string $q, int $page, int $perPage): array
    {
        [$where, $args] = match ($status) {
            'all'   => [["t.status <> 'spam'"], []],
            'open'  => [["t.status IN ('open', 'waiting')"], []],
            'needs' => [['t.status = ?'], ['open']],
            default => [['t.status = ?'], [$status]],
        };
        if ($mine !== null) {
            $where[] = 't.assigned_to = ?';
            $args[]  = $mine;
        }
        if (preg_match('/^#?([1-9][0-9]{5})$/', $q, $m) === 1) {
            $where = ['t.number = ?'];
            $args  = [(int) $m[1]];
        } elseif ($q !== '') {
            $like    = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(t.subject LIKE ? OR t.name LIKE ? OR t.email LIKE ? OR t.website LIKE ?
                         OR t.id IN (SELECT ticket_id FROM ticket_messages WHERE body LIKE ?))';
            array_push($args, $like, $like, $like, $like, $like);
        }
        $sqlWhere = implode(' AND ', $where);
        $count = self::db()->prepare('SELECT COUNT(*) FROM tickets t WHERE ' . $sqlWhere);
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / max(1, $perPage)));
        $page  = min(max(1, $page), $pages);
        $list  = self::db()->prepare('SELECT t.* FROM tickets t WHERE ' . $sqlWhere . ' ORDER BY t.updated_at DESC, t.id DESC LIMIT '
            . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage));
        $list->execute($args);
        return ['items' => $list->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $pages, 'perPage' => $perPage];
    }

    /** @return array<string, int> tickets in each status */
    public static function counts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach (self::db()->query('SELECT status, COUNT(*) FROM tickets GROUP BY status')->fetchAll(\PDO::FETCH_KEY_PAIR) as $k => $n) {
            $counts[(string) $k] = (int) $n;
        }
        return $counts;
    }

    /** Tickets nobody has opened since they arrived or since their customer last wrote. */
    public static function countUnread(): int
    {
        return (int) self::db()->query("SELECT COUNT(*) FROM tickets WHERE is_read = 0 AND status NOT IN ('spam', 'closed')")->fetchColumn();
    }

    /** Any ticket at all? */
    public static function any(): bool
    {
        return self::db()->query('SELECT 1 FROM tickets LIMIT 1')->fetchColumn() !== false;
    }

    /** @return list<array<string, mixed>> the tickets under an address, newest activity first */
    public static function forEmail(string $email, int $limit = 20): array
    {
        $q = self::db()->prepare("SELECT * FROM tickets WHERE email = ? AND status <> 'spam' ORDER BY updated_at DESC LIMIT " . max(1, $limit));
        $q->execute([strtolower($email)]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ── WORDS FOR A STATUS ───────────────────────────────────────────────────

    /** The admin's words: both open states say which kind of open. */
    public static function label(string $status): string
    {
        return ['open' => 'Needs a reply', 'waiting' => 'Waiting on customer', 'closed' => 'Closed', 'spam' => 'Spam'][$status] ?? $status;
    }

    /** The customer's words. */
    public static function customerLabel(string $status): string
    {
        return Words::label('ticket_state_' . (in_array($status, ['waiting', 'closed'], true) ? $status : 'open'));
    }

    /** A change, as its line in the conversation. */
    private static function eventLabel(string $status): string
    {
        return ['open' => 'Marked as needing a reply', 'waiting' => 'Marked waiting on the customer', 'closed' => 'Closed', 'spam' => 'Marked as spam'][$status] ?? $status;
    }

    // ── WHO CAN HAVE ONE ─────────────────────────────────────────────────────

    /** @var array<int, array{id: int, name: string, email: string}>|null */
    private static ?array $assignable = null;

    /**
     * The accounts that can open Tickets and be given one: editors and
     * administrators, not suspended.
     *
     * @return array<int, array{id: int, name: string, email: string}>
     */
    public static function assignable(): array
    {
        if (self::$assignable === null) {
            self::$assignable = [];
            $rows = self::db()->query("SELECT id, username, display_name, email FROM users
                                       WHERE role IN ('editor', 'admin') AND suspended_at IS NULL
                                       ORDER BY display_name, username")->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                self::$assignable[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => (string) ($r['display_name'] ?: $r['username']), 'email' => (string) $r['email']];
            }
        }
        return self::$assignable;
    }
}
