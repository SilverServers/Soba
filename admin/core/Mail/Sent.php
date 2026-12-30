<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Database\Database;
use PDO;

/**
 * EVERY EMAIL THE SITE SENDS, AND HOW IT WENT (`mail_log`, migration 160),
 * written by `Mailer` for each message it is handed with an address to send
 * to, and read on Tools → Email log.
 *
 * A ROW SAYS who it went to, its subject and what came of it, never its body:
 * a sign-in link or a receipt is the recipient's, and the log is read by
 * staff. A subject that carries a code is written as its sender asks
 * (`Mailer::send()`'s `log_subject`). Kept `KEEP_DAYS`, then deleted
 * (`prune()`, from `admin/bin/run-due.php` and now and then as one is
 * written). Never thrown: a log that cannot be written must not stop mail.
 */
final class Sent
{
    public const KEEP_DAYS = 90;
    public const PER_PAGE  = 50;

    /** What came of a message, as the log says it. */
    public const OUTCOMES = [
        'sent'   => 'Sent',
        'failed' => 'Not sent',
        'held'   => 'Held',
        'kept'   => 'Kept in the mail file',
    ];

    /** @param list<string> $to */
    public static function record(array $to, string $subject, string $outcome, string $via, string $error): void
    {
        try {
            Database::getInstance()->prepare('INSERT INTO mail_log (recipients, subject, outcome, via, error) VALUES (?, ?, ?, ?, ?)')
                ->execute([mb_substr(implode(', ', $to), 0, 500), mb_substr(trim((string) preg_replace('/\s+/', ' ', $subject)), 0, 255),
                           isset(self::OUTCOMES[$outcome]) ? $outcome : 'failed', mb_substr($via, 0, 10), mb_substr($error, 0, 500)]);
            if (random_int(1, 200) === 1) {
                self::prune();
            }
        } catch (\Throwable $e) {
            error_log('Mail log: a message could not be written to the log: ' . $e->getMessage());
        }
    }

    /** How many messages with this subject went to this one address in the last hours. */
    public static function countTo(string $to, string $subject, int $hours): int
    {
        $q = Database::getInstance()->prepare('SELECT COUNT(*) FROM mail_log WHERE recipients = ? AND subject = ? AND sent_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . max(1, $hours) . ' HOUR)');
        $q->execute([$to, mb_substr(trim((string) preg_replace('/\s+/', ' ', $subject)), 0, 255)]);

        return (int) $q->fetchColumn();
    }

    /**
     * A page of the log, newest first, by what came of each and by words in
     * its recipients or its subject.
     *
     * @param  array{q: string, outcome: string} $f
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function page(array $f, int $page): array
    {
        $where = [];
        $args  = [];
        if (isset(self::OUTCOMES[$f['outcome']])) {
            $where[] = 'outcome = ?';
            $args[]  = $f['outcome'];
        }
        $q = trim($f['q']);
        if ($q !== '') {
            $like    = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(recipients LIKE ? OR subject LIKE ?)';
            array_push($args, $like, $like);
        }
        $sql   = ' FROM mail_log' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '');
        $db    = Database::getInstance();
        $count = $db->prepare('SELECT COUNT(*)' . $sql);
        $count->execute($args);
        $stmt  = $db->prepare('SELECT *' . $sql . ' ORDER BY id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PER_PAGE);
        $stmt->execute($args);

        return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int) $count->fetchColumn()];
    }

    /** The rows older than `KEEP_DAYS`, deleted: how many. */
    public static function prune(): int
    {
        $stmt = Database::getInstance()->prepare('DELETE FROM mail_log WHERE sent_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::KEEP_DAYS . ' DAY)');
        $stmt->execute();

        return $stmt->rowCount();
    }
}
