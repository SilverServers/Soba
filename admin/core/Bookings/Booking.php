<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Site\Words;
use PDO;

/**
 * A BOOKING (`bookings`, migration 157): a party's place at one time.
 *
 * ── TAKEN WITH ITS ORDER ────────────────────────────────────────────────────
 * A booking is bought through the shop's checkout, a line of its order. Its
 * place is held before the order is written, under a lock on its day, with
 * the rules asked again (`holdFor()`), all of a basket's or none: two
 * customers cannot both take the last place, and one who took it while this
 * one was checking out is said by name. Paid by card, it is pending and holds
 * its place until its hold runs out; taken without paying online, it is
 * requested and holds it until staff confirm or decline it.
 */
final class Booking
{
    public const STATUSES = [
        'pending'   => 'Paying',
        'requested' => 'Requested',
        'confirmed' => 'Confirmed',
        'cancelled' => 'Cancelled',
        'refunded'  => 'Refunded',
        'no_show'   => 'No-show',
    ];

    /** The most bookings waiting on payment or staff for one email or phone, and over how many days. */
    public const MOST_WAITING = 3;
    public const WAITING_DAYS = 60;

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT b.*, t.day, t.starts_at, t.minutes, p.title FROM bookings b
               JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id WHERE b.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return array<string, mixed>|null a booking by its token, as its own page is found */
    public static function findByToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        $stmt = Database::getInstance()->prepare('SELECT id FROM bookings WHERE token = ?');
        $stmt->execute([$token]);
        $id = $stmt->fetchColumn();

        return $id !== false ? self::find((int) $id) : null;
    }

    /** A booking's own page (`Controllers\Public\BookingController`). */
    public static function pageUrl(array $booking): string
    {
        return \Cms\Helpers\Url::page('booking/' . (string) $booking['token']);
    }

    /** @return list<array<string, mixed>> an order's bookings, in its lines' order */
    public static function forOrder(int $orderId): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT b.*, t.day, t.starts_at, t.minutes, p.title FROM bookings b
               JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id
              WHERE b.order_id = ? ORDER BY b.id'
        );
        $stmt->execute([$orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** How many the bookings list shows a page. */
    public const PER_PAGE = 50;

    /**
     * A page of bookings as staff filter them (Bookings → Bookings): by
     * status, offering and the days of their times, and by words: a name, an
     * email, a telephone (its digits, however it was written) or a booking's
     * number (#12). From a day on, soonest first; with no first day, latest
     * first.
     *
     * @param  array{q: string, status: string, offering: int, from: string, to: string} $f
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function search(array $f, int $page): array
    {
        $where = [];
        $args  = [];
        if (isset(self::STATUSES[$f['status']])) {
            $where[] = 'b.status = ?';
            $args[]  = $f['status'];
        }
        if ($f['offering'] > 0) {
            $where[] = 'b.offering_id = ?';
            $args[]  = $f['offering'];
        }
        if ($f['from'] !== '') {
            $where[] = 't.day >= ?';
            $args[]  = $f['from'];
        }
        if ($f['to'] !== '') {
            $where[] = 't.day <= ?';
            $args[]  = $f['to'];
        }
        $q = trim($f['q']);
        if ($q !== '') {
            $like  = '%' . addcslashes($q, '%_\\') . '%';
            $words = ['b.name LIKE ?', 'b.email LIKE ?'];
            array_push($args, $like, $like);
            $digits = self::digits($q);
            if (strlen($digits) >= 3) {
                // A TELEPHONE BY ITS DIGITS, its usual marks taken out in SQL:
                // MySQL 5.7 has no REGEXP_REPLACE.
                $words[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(b.phone, ' ', ''), '-', ''), '(', ''), ')', ''), '.', ''), '+', '') LIKE ?";
                $args[]  = '%' . $digits . '%';
            }
            if (preg_match('/^#?(\d{1,9})$/', $q, $m) === 1) {
                $words[] = 'b.id = ?';
                $args[]  = (int) $m[1];
            }
            $where[] = '(' . implode(' OR ', $words) . ')';
        }
        $from = ' FROM bookings b JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id'
              . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '');
        $db    = Database::getInstance();
        $count = $db->prepare('SELECT COUNT(*)' . $from);
        $count->execute($args);
        $dir   = $f['from'] !== '' ? 'ASC' : 'DESC';
        $stmt  = $db->prepare('SELECT b.*, t.day, t.starts_at, t.minutes, p.title' . $from
            . ' ORDER BY t.day ' . $dir . ', t.starts_at ' . $dir . ', b.id ' . $dir
            . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PER_PAGE);
        $stmt->execute($args);

        return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int) $count->fetchColumn()];
    }

    /** How many requests wait for staff to confirm or decline them. */
    public static function requested(): int
    {
        return (int) Database::getInstance()->query("SELECT COUNT(*) FROM bookings WHERE status = 'requested'")->fetchColumn();
    }

    /** @return list<array<string, mixed>> a booking's history and notes, newest first */
    public static function history(int $id): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM booking_log WHERE booking_id = ? ORDER BY id DESC');
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * How many bookings are waiting, pending or requested, for this email or
     * this phone, made in the last `WAITING_DAYS`.
     */
    public static function waiting(string $email, string $phone): int
    {
        // THE PHONE'S DIGITS ARE COMPARED HERE, not in SQL: MySQL 5.7 has no
        // REGEXP_REPLACE, and the bookings waiting are few.
        $email = strtolower(trim($email));
        $phone = self::digits($phone);
        $stmt  = Database::getInstance()->prepare(
            "SELECT email, phone FROM bookings WHERE status IN ('pending', 'requested')
                AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::WAITING_DAYS . ' DAY)'
        );
        $stmt->execute();
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            if (($email !== '' && strtolower(trim((string) $b['email'])) === $email)
                || ($phone !== '' && self::digits((string) $b['phone']) === $phone)) {
                $n++;
            }
        }

        return $n;
    }

    /** A telephone number's digits alone, so two ways of writing one are one. */
    public static function digits(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    /** A line in a booking's history, or a staff note on it. */
    public static function log(int $id, string $body, string $by, string $kind = 'event'): void
    {
        $body = trim($body);
        if ($body === '') {
            return;
        }
        Database::getInstance()->prepare('INSERT INTO booking_log (booking_id, kind, body, author) VALUES (?, ?, ?, ?)')
            ->execute([$id, $kind === 'note' ? 'note' : 'event', $body, mb_substr($by, 0, 190)]);
    }

    /**
     * The places a basket's bookings need, held before its order is written:
     * every day it books locked, in date order so two baskets never wait on
     * each other in a ring, and each time's places asked again with what is
     * held now, this basket's own held so far included. All of them or none:
     * `short` names the first that no longer fits. Paid by card, each is
     * pending, holding its place for the hold's minutes (Settings →
     * Bookings); otherwise it is requested, holding it until staff decide.
     *
     * @param  list<array<string, mixed>> $lines `Cart::items()`'s lines with a `time`, each with its `details`
     * @param  array{name: string, email: string, phone: string, member_id: int|null} $who
     * @return array{ok: bool, ids: list<int>, short: string}
     */
    public static function holdFor(array $lines, array $who, bool $card): array
    {
        if ($lines === []) {
            return ['ok' => true, 'ids' => [], 'short' => ''];
        }
        $db   = Database::getInstance();
        $hold = Availability::rules()['hold'];
        $days = array_values(array_unique(array_map(static fn (array $l): string => (string) $l['time']['day'], $lines)));
        sort($days);
        // EACH READ AFTER THE LOCK SEES WHAT IS COMMITTED THEN, not a snapshot
        // older than the lock: a basket that took the last place just before
        // this one got the day is seen.
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT id FROM booking_times WHERE day = ? FOR UPDATE');
            foreach ($days as $day) {
                $lock->execute([$day]);
                $lock->fetchAll();
            }
            $insert = $db->prepare(
                "INSERT INTO bookings (time_id, offering_id, member_id, party, name, email, phone, answers, status, held_until,
                                       terms_version, terms_agreed_at, waiver_version, waiver_agreed_at, token, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, IF(?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL " . (int) $hold . " MINUTE), NULL), ?, ?, ?, ?, ?, '')"
            );
            $ids = [];
            foreach ($lines as $line) {
                // READ AGAIN UNDER THE LOCK: the time, and the places it has now.
                $time = Book::time((int) $line['time']['id']);
                if ($time === null || Book::left($time) < (int) $line['quantity']) {
                    $db->rollBack();

                    return ['ok' => false, 'ids' => [], 'short' => (string) $line['product']['title'] . ' at ' . Book::when($line['time'])];
                }
                $d = (array) ($line['details'] ?? []);
                // A REQUEST FOR A DAY (`Request`) WAITS ON STAFF however it is paid.
                $pays = $card && $time['status'] !== Request::STATUS;
                $insert->execute([
                    $time['id'], $time['offering_id'], $who['member_id'], (int) $line['quantity'],
                    mb_substr($who['name'], 0, 120), mb_substr($who['email'], 0, 190), mb_substr($who['phone'], 0, 40),
                    json_encode((array) ($d['answers'] ?? []), JSON_UNESCAPED_UNICODE), $pays ? 'pending' : 'requested',
                    $pays ? 1 : 0,
                    (string) ($d['terms'] ?? ''), ($d['terms'] ?? '') !== '' ? ($d['agreed_at'] ?? null) : null,
                    (string) ($d['waiver'] ?? ''), ($d['waiver'] ?? '') !== '' ? ($d['agreed_at'] ?? null) : null,
                    self::token(),
                ]);
                $ids[] = (int) $db->lastInsertId();
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return ['ok' => true, 'ids' => $ids, 'short' => ''];
    }

    /** What a booking's status is called, in the language of the page a visitor reads. */
    public static function statusLabel(string $status): string
    {
        return isset(self::STATUSES[$status]) ? Words::label('booking_' . $status) : $status;
    }

    /**
     * The bookings held for a basket given their order, each its line's, and
     * the first line of each one's history.
     *
     * @param list<int>      $ids     from `holdFor()`, in the basket's order
     * @param list<int|null> $itemIds each one's line of the order, in the same order
     */
    public static function attach(array $ids, int $orderId, array $itemIds, string $number): void
    {
        $stmt = Database::getInstance()->prepare('UPDATE bookings SET order_id = ?, order_item_id = ? WHERE id = ?');
        foreach ($ids as $i => $id) {
            $stmt->execute([$orderId, $itemIds[$i] ?? null, $id]);
            $b = self::find($id);
            self::log($id, 'Booked by the customer with order ' . $number . ': '
                . (($b['status'] ?? '') === 'pending' ? 'paying by card, its place held while they pay.' : 'to be paid as the order says, waiting to be confirmed.'), 'Shop');
        }
    }

    /**
     * Bookings held for a basket whose order was never written, taken away:
     * their places are free again.
     *
     * @param list<int> $ids
     */
    public static function release(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        Database::getInstance()->prepare('DELETE FROM bookings WHERE order_id IS NULL AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')')
            ->execute(array_values($ids));
    }

    /** The Book form's tries one address may make, and in how many minutes (migration 158). */
    public const MOST_TRIES   = 5;
    public const TRY_MINUTES  = 10;

    /**
     * A try of the Book form from an address, counted, or false when it has
     * made its `MOST_TRIES` in `TRY_MINUTES` already: then it is not counted,
     * and waits. Tries older than a day are deleted as it goes.
     */
    public static function tryFrom(string $address): bool
    {
        $db = Database::getInstance();
        $db->exec('DELETE FROM booking_tries WHERE tried_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $count = $db->prepare('SELECT COUNT(*) FROM booking_tries WHERE address = ? AND tried_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::TRY_MINUTES . ' MINUTE)');
        $count->execute([$address]);
        if ((int) $count->fetchColumn() >= self::MOST_TRIES) {
            return false;
        }
        $db->prepare('INSERT INTO booking_tries (address, tried_at) VALUES (?, UTC_TIMESTAMP())')->execute([$address]);

        return true;
    }

    /** A new booking's token: how its own page and its calendar file are found. */
    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }
}
