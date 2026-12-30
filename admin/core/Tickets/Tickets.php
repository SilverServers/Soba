<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Database\Database;

/**
 * SUPPORT TICKETS — a form's submissions with a conversation, kept in their
 * own pool beside the forms' inbox.
 *
 *   Forms → a form → Settings → "Opens support tickets"   its submissions are tickets
 *   Tickets (the sidebar's section after Forms)          the pool, a ticket, New ticket, Settings
 *   the dashboard                                        "N unread tickets", beside the unread submissions
 *   the customers' pages (`Portal`)                      a ticket's conversation and a reply box
 *   the mailbox reader (`Mailbox`)                       the customers' email replies, filed
 *
 * The rest of the CMS comes in through here: the sidebar, the dashboard and
 * the form's hand-off.
 */
final class Tickets
{
    private static ?bool $inUse = null;

    /**
     * Does this site take tickets: a form opens them, or there is one? The
     * sidebar's Tickets and the Ticket emails show only then. The form's own
     * box is the switch.
     */
    public static function inUse(): bool
    {
        if (self::$inUse === null) {
            try {
                self::$inUse = Store::any() || self::ticketForms() !== [];
            } catch (\PDOException $e) {
                error_log('Tickets: cannot tell whether tickets are in use: ' . $e->getMessage());
                self::$inUse = false;
            }
        }
        return self::$inUse;
    }

    /** @return list<int> the forms whose Settings open tickets */
    public static function ticketForms(): array
    {
        $out = [];
        foreach (Database::getInstance()->query('SELECT id, settings FROM forms')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $settings = is_string($row['settings']) && $row['settings'] !== '' ? json_decode($row['settings'], true) : [];
            if (is_array($settings) && (string) ($settings['tickets'] ?? '') === '1') {
                $out[] = (int) $row['id'];
            }
        }
        return $out;
    }

    /** New tickets and new messages from customers nobody has opened: the dashboard's and the sidebar's number. */
    public static function countUnread(): int
    {
        try {
            return Store::countUnread();
        } catch (\PDOException $e) {
            error_log('Tickets: count failed: ' . $e->getMessage());
            return 0;
        }
    }

    /** A form whose submissions open tickets (its Settings). */
    public static function isTicketForm(array $form): bool
    {
        return (string) (($form['settings'] ?? [])['tickets'] ?? '') === '1';
    }

    /**
     * A ticket form's submission, through every check a submission goes
     * through: the ticket, with the answers kept as a submission keeps them
     * and the files the form took on its first message; its customer's copy
     * and the alert sent. A second send of the same page answers with the
     * ticket the first one opened.
     *
     * @param array<string, mixed>       $form
     * @param list<array<string, mixed>> $fields the form's fields, expanded
     * @param array<string, string>      $data   name => answer, as a submission keeps it
     * @param array<string, string>      $meta   ip, user_agent, source_page
     * @param list<array{name: string, bytes: string}> $files the files its file fields took
     * @return array<string, mixed> the ticket
     */
    public static function fromForm(array $form, array $fields, array $data, array $meta, ?string $tokenHash, array $files = []): array
    {
        if ($tokenHash !== null && ($t = Store::byToken($tokenHash)) !== null) {
            return $t;
        }
        $folders = [];
        $refused = [];
        foreach (array_slice($files, 0, Files::MOST) as $file) {
            try {
                $folders[] = (string) Files::store($file['bytes'], $file['name'])['folder'];
            } catch (\InvalidArgumentException $e) {
                $refused[] = $file['name'] . ' (' . rtrim($e->getMessage(), '.') . ')';
            }
        }
        $pick = self::pick($fields, $data);
        $body = $pick['body'] . ($refused !== [] ? "\n\n[Not attached: " . implode('; ', $refused) . ']' : '');
        $t = Store::open([
            'form_id'    => (int) $form['id'],
            'data'       => $data,
            'subject'    => $pick['subject'],
            'topic'      => $pick['topic'],
            'name'       => $pick['name'],
            'email'      => $pick['email'],
            'phone'      => $pick['phone'],
            'website'    => $pick['website'],
            'body'       => $body,
            'source'     => 'web',
            'token_hash' => $tokenHash,
            'ip'         => ($meta['ip'] ?? '') !== '' ? $meta['ip'] : null,
            'ua'         => (string) ($meta['user_agent'] ?? ''),
        ], $folders);

        $first = Store::firstMessage($t);
        TicketMail::opened($t, $first);
        TicketMail::alertNew($t, $first);
        return $t;
    }

    /** The most tickets one address, or one email address, opens in an hour. */
    public const OPENS_PER_HOUR = 5;

    /** May this address open another ticket, for this email address? Counted from the tickets themselves. */
    public static function allowed(string $ip, string $email): bool
    {
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        $db    = Database::getInstance();
        if ($ip !== '') {
            $q = $db->prepare('SELECT COUNT(*) FROM tickets WHERE ip_address = ? AND created_at > ?');
            $q->execute([$ip, $since]);
            if ((int) $q->fetchColumn() >= self::OPENS_PER_HOUR) {
                return false;
            }
        }
        $q = $db->prepare('SELECT COUNT(*) FROM tickets WHERE email = ? AND created_at > ?');
        $q->execute([strtolower($email), $since]);
        return (int) $q->fetchColumn() < self::OPENS_PER_HOUR;
    }

    /**
     * Who wrote and about what, from the form's answers by the fields' types
     * and names: the first Email field, the Name field (or one named name, or
     * first and last name), Phone, a website, a field named topic, one named
     * subject, and the message (a field named details, message, notes or
     * description, else the first Paragraph). Without a subject, the
     * message's first words are it.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, string>      $data
     * @return array{name: string, email: string, phone: string, website: string, topic: string, subject: string, body: string}
     */
    public static function pick(array $fields, array $data): array
    {
        $by = static function (callable $match) use ($fields, $data): string {
            foreach ($fields as $f) {
                $name = (string) ($f['name'] ?? '');
                if ($name !== '' && isset($data[$name]) && trim((string) $data[$name]) !== '' && $match($f, strtolower($name))) {
                    return trim((string) $data[$name]);
                }
            }
            return '';
        };
        $email = $by(static fn (array $f): bool => ($f['type'] ?? '') === 'email');
        $name  = $by(static fn (array $f, string $n): bool => ($f['type'] ?? '') === 'name' || in_array($n, ['name', 'full_name', 'your_name'], true));
        if ($name === '') {
            $name = trim($by(static fn (array $f, string $n): bool => $n === 'first_name') . ' ' . $by(static fn (array $f, string $n): bool => $n === 'last_name'));
        }
        $phone   = $by(static fn (array $f, string $n): bool => ($f['type'] ?? '') === 'tel' || $n === 'phone');
        $website = $by(static fn (array $f, string $n): bool => ($f['type'] ?? '') === 'url' || in_array($n, ['website', 'domain', 'site'], true));
        $topic   = $by(static fn (array $f, string $n): bool => $n === 'topic');
        $subject = $by(static fn (array $f, string $n): bool => in_array($n, ['subject', 'summary'], true));
        $body    = $by(static fn (array $f, string $n): bool => in_array($n, ['details', 'message', 'notes', 'description'], true));
        if ($body === '') {
            $body = $by(static fn (array $f): bool => ($f['type'] ?? '') === 'textarea');
        }
        if ($subject === '') {
            $words   = trim((string) preg_replace('/\s+/', ' ', $body));
            $subject = mb_strlen($words) > 80 ? rtrim(mb_substr($words, 0, 77)) . '…' : ($words !== '' ? $words : 'Support request');
        }
        return [
            'name'    => $name !== '' ? $name : ($email !== '' ? (string) strstr($email, '@', true) : 'Customer'),
            'email'   => strtolower($email),
            'phone'   => $phone,
            'website' => $website,
            'topic'   => $topic,
            'subject' => $subject,
            'body'    => $body !== '' ? $body : '(no message)',
        ];
    }

    /** The name a user signs a reply, a note or a change with. */
    public static function who(array $user): string
    {
        return trim((string) ($user['display_name'] ?? '')) ?: (string) ($user['username'] ?? 'someone');
    }
}
