<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Forms\Guard;
use Cms\Helpers\Dates;

/**
 * WHAT STAFF DO TO BOOKINGS (Bookings → Bookings): book a time for someone,
 * confirm or decline a request, cancel, restore, move a booking or change its
 * party, and on the day, mark who came and who did not; each said in the
 * booking's history, beside staff's notes, and on its order when it has one.
 *
 * ── WHICH BOOKING TAKES WHICH ───────────────────────────────────────────────
 * A request is confirmed or declined; a booking paying or confirmed is
 * cancelled; a cancelled one is restored, requested again; a request or a
 * confirmed booking is moved, or its party changed; a confirmed one is marked
 * arrived or a no-show from its day on, and either is undone. Cancelling
 * refunds nothing: an order's money is the order's, refunded there.
 *
 * ── THE SAME RULES, NAMED, AND BOOK ANYWAY ──────────────────────────────────
 * Whatever takes or moves a place (a booking, a restore, a move, a bigger
 * party) is asked under its day's lock with the rules a customer is held to
 * (`Availability::broken()`), and when it breaks any, refused with each one
 * in words and the numbers. Book anyway goes past them with a token for that
 * time, that party and exactly those rules (`anywayToken()`, keyed with the
 * site's secret): if another booking changed what is broken meanwhile, the
 * token no longer holds, and staff are shown the rules again. Booking online's
 * closing is not a rule staff are held to: they book until a time starts.
 */
final class Staff
{
    /** Who may: the role that runs the shop (`Ui\AdminMenu::admits()`). */
    public const ROLE = 'shop_manager';

    /** The most people staff book in one party. */
    public const MOST_PARTY = 500;

    /** Still holding a place, and so still to be moved, cancelled or changed. */
    private const ON = ['pending', 'requested', 'confirmed'];

    /**
     * Every time on a day, of one offering or all, as staff see them: each
     * with its offering's title, the people booked on it, and the places left
     * for staff (0 once it is closed or has started), with the booking moved
     * or restored left out. A request's time (`Request`) is never one of them,
     * but for the booking moved's own, where its party is changed.
     *
     * @return list<array<string, mixed>>
     */
    public static function dayTimes(string $day, ?int $offeringId = null, ?int $except = null): array
    {
        if (!Schedule::isDay($day)) {
            return [];
        }
        Schedule::inStep();
        $stmt = Database::getInstance()->prepare(
            "SELECT t.id FROM booking_times t JOIN posts p ON p.id = t.offering_id
              WHERE t.day = ? AND (t.status <> '" . Request::STATUS . "' OR t.id = (SELECT b.time_id FROM bookings b WHERE b.id = ?))"
            . ($offeringId !== null ? ' AND t.offering_id = ?' : '') . ' ORDER BY t.starts_at, p.title, t.id'
        );
        $stmt->execute($offeringId !== null ? [$day, (int) $except, $offeringId] : [$day, (int) $except]);
        $live  = Availability::liveOn($day, $except);
        $rules = Availability::rules();
        $now   = new \DateTimeImmutable('now', Dates::zone());
        $out   = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $time = Book::time((int) $id);
            if ($time === null) {
                continue;
            }
            $offering = Offering::find($time['offering_id']);
            $started  = new \DateTimeImmutable($time['day'] . ' ' . $time['starts_at'], Dates::zone()) <= $now;
            $booked   = 0;
            foreach ($live as $b) {
                $booked += $b['time_id'] === $time['id'] ? $b['party'] : 0;
            }
            $left = $time['status'] !== 'open' || $started || $offering === null ? 0
                : Availability::fits($time, $live, $rules['mode'], $rules['gap'],
                    Schedule::mostOn($day, $time['offering_id'], (int) $offering['most']),
                    Schedule::poolOn($day, $rules['pool']))['people'];
            $out[] = $time + ['title' => (string) ($offering['title'] ?? ''), 'booked' => $booked, 'left' => $left, 'started' => $started];
        }

        return $out;
    }

    /**
     * The rules a party would break at a time now, a booking moved or
     * restored left out of what is counted.
     *
     * @param  array<string, mixed> $time from `Book::time()`
     * @return list<array{code: string, text: string}>
     */
    public static function brokenAt(array $time, int $party, ?int $except = null): array
    {
        $offering = Offering::find((int) $time['offering_id']);
        $rules    = Availability::rules();

        return Availability::broken($time, (string) ($offering['title'] ?? ''), Availability::liveOn((string) $time['day'], $except),
            $rules['mode'], $rules['gap'], Schedule::mostOn((string) $time['day'], (int) $time['offering_id'], (int) ($offering['most'] ?? 0)),
            Schedule::poolOn((string) $time['day'], $rules['pool']), $party);
    }

    /**
     * The token that books past exactly these rules, at this time, for this
     * party, for this one thing (`$what`: a new booking, or which booking and
     * what is done to it).
     *
     * @param list<array{code: string, text: string}> $broken
     */
    public static function anywayToken(string $what, int $timeId, int $party, array $broken): string
    {
        $codes = array_column($broken, 'code');
        sort($codes);

        return Guard::mac('book-anyway|' . $what . '|' . $timeId . '|' . $party . '|' . implode(',', $codes));
    }

    /**
     * A booking staff make of a time, written under its day's lock, or
     * refused with the rules it breaks and the token past them. Staff
     * bookings keep no terms or waiver: nobody agreed to them on this site.
     *
     * @param  array{name: string, email: string, phone: string} $who
     * @return array{id: int|null, broken: list<array{code: string, text: string}>, token: string}
     */
    public static function book(int $timeId, int $party, array $who, bool $confirmed, bool $tell, string $by, string $anyway): array
    {
        if (Book::time($timeId) === null) {
            return ['id' => null, 'broken' => [['code' => 'time', 'text' => 'That time is not there any more.']], 'token' => ''];
        }
        $id   = null;
        $done = self::locked([], $timeId, $party, null, 'new', $anyway, static function (array $time, array $broken) use ($party, $who, $confirmed, $by, &$id): void {
            $db = Database::getInstance();
            $db->prepare("INSERT INTO bookings (time_id, offering_id, party, name, email, phone, answers, status, confirmed_at, token, created_by)
                          VALUES (?, ?, ?, ?, ?, ?, '{}', ?, " . ($confirmed ? 'UTC_TIMESTAMP()' : 'NULL') . ', ?, ?)')
                ->execute([$time['id'], $time['offering_id'], $party, mb_substr(trim($who['name']), 0, 120), mb_substr(trim($who['email']), 0, 190),
                           mb_substr(trim($who['phone']), 0, 40), $confirmed ? 'confirmed' : 'requested', Booking::token(), mb_substr($by, 0, 190)]);
            $id = (int) $db->lastInsertId();
            Booking::log($id, 'Booked by ' . $by . ($confirmed ? ', confirmed.' : ', requested.'), $by);
            self::logPast($id, $broken, $by);
        });
        if ($id !== null && $tell && $confirmed) {
            $b = Booking::find($id);
            if ($b !== null) {
                BookingMail::confirmed([$b], $by);
            }
        }

        return ['id' => $id, 'broken' => $done['broken'], 'token' => $done['token']];
    }

    /**
     * A request or a confirmed booking moved to another time of its offering,
     * or its party changed, or both: asked again at the time it would be,
     * itself left out. Moved, its reminder is sent again for the new time.
     *
     * @return array{done: bool, broken: list<array{code: string, text: string}>, token: string}
     */
    public static function change(int $id, int $timeId, int $party, string $by, string $anyway): array
    {
        $b    = Booking::find($id);
        $time = Book::time($timeId);
        if ($b === null || !in_array((string) $b['status'], ['requested', 'confirmed'], true)) {
            return ['done' => false, 'broken' => [['code' => 'status', 'text' => 'Only a request or a confirmed booking is moved or changed.']], 'token' => ''];
        }
        if ($time === null || $time['offering_id'] !== (int) $b['offering_id']) {
            return ['done' => false, 'broken' => [['code' => 'time', 'text' => 'Choose a time of ' . (string) $b['title'] . '.']], 'token' => ''];
        }
        if ($time['id'] === (int) $b['time_id'] && $party === (int) $b['party']) {
            return ['done' => true, 'broken' => [], 'token' => ''];
        }

        return self::locked([(string) $b['day']], $timeId, $party, $id, 'change-' . $id, $anyway,
            static function (array $time, array $broken) use ($b, $party, $id, $by): void {
                // MOVED, ITS REMINDER GOES AGAIN, for the new time; a party
                // changed keeps the one already sent.
                $moved = $time['id'] !== (int) $b['time_id'];
                Database::getInstance()->prepare('UPDATE bookings SET time_id = ?, party = ?' . ($moved ? ', reminder_sent_at = NULL' : '') . ' WHERE id = ?')
                    ->execute([$time['id'], $party, $id]);
                if ($moved && (int) ($b['order_item_id'] ?? 0) > 0) {
                    self::nameTime((int) $b['order_item_id'], $time);
                }
                $said  = ($moved ? 'Moved from ' . self::when($b) . ' to ' . Book::when($time) : 'Changed')
                       . ((int) $b['party'] !== $party ? ($moved ? ', ' : ' ') . 'for ' . self::people($party) . ' instead of ' . (int) $b['party'] : '') . '.';
                Booking::log($id, $said, $by);
                self::logPast($id, $broken, $by);
                Lifecycle::noteOrder($b, 'The booking for ' . (string) $b['title'] . ' at ' . self::when($b) . ': ' . lcfirst($said), $by);
            });
    }

    /**
     * A BOOKING'S LINE ON ITS ORDER names its time (`Commerce\Checkout`), and
     * the emails print it: moved, it names the new one.
     *
     * @param array<string, mixed> $time `Book::time()`
     */
    private static function nameTime(int $orderItemId, array $time): void
    {
        $pdo  = Database::getInstance();
        $line = $pdo->prepare('SELECT name FROM order_items WHERE id = ?');
        $line->execute([$orderItemId]);
        $name = (string) $line->fetchColumn();
        $at   = mb_strrpos($name, ' — ');
        if ($at !== false) {
            $pdo->prepare('UPDATE order_items SET name = ? WHERE id = ?')->execute([mb_substr($name, 0, $at) . ' — ' . Book::when($time), $orderItemId]);
        }
    }

    /**
     * A cancelled booking back on, requested, asked again at its time.
     *
     * @return array{done: bool, broken: list<array{code: string, text: string}>, token: string}
     */
    public static function restore(int $id, string $by, string $anyway): array
    {
        $b = Booking::find($id);
        if ($b === null || (string) $b['status'] !== 'cancelled') {
            return ['done' => false, 'broken' => [['code' => 'status', 'text' => 'Only a cancelled booking is restored.']], 'token' => ''];
        }

        return self::locked([], (int) $b['time_id'], (int) $b['party'], $id, 'restore-' . $id, $anyway,
            static function (array $time, array $broken) use ($b, $id, $by): void {
                Lifecycle::set($id, 'requested', $by, 'Restored by ' . $by . ': requested again.');
                self::logPast($id, $broken, $by);
                Lifecycle::noteOrder($b, 'The booking for ' . (string) $b['title'] . ' at ' . self::when($b) . ' was restored by ' . $by . ', requested again.', $by);
            });
    }

    /** A request confirmed, and its customer emailed. Why not, or null. */
    public static function confirm(int $id, string $by): ?string
    {
        $b = Booking::find($id);
        if ($b === null || (string) $b['status'] !== 'requested') {
            return 'Only a request is confirmed.';
        }
        Lifecycle::confirm($id, $by, 'Confirmed by ' . $by . '.');

        return null;
    }

    /** A request declined, its place freed, and its customer told when asked. Why not, or null. */
    public static function decline(int $id, string $by, bool $tell): ?string
    {
        $b = Booking::find($id);
        if ($b === null || (string) $b['status'] !== 'requested') {
            return 'Only a request is declined.';
        }
        Lifecycle::set($id, 'cancelled', $by, 'Declined by ' . $by . '.');
        if ($tell) {
            BookingMail::declined($b, $by);
        }
        Lifecycle::noteOrder($b, 'The booking for ' . (string) $b['title'] . ' at ' . self::when($b) . ' was declined by ' . $by . '.', $by);

        return null;
    }

    /** A booking paying or confirmed, cancelled, its place freed, and its customer told when asked. Why not, or null. */
    public static function cancel(int $id, string $by, bool $tell): ?string
    {
        $b = Booking::find($id);
        if ($b === null || !in_array((string) $b['status'], ['pending', 'confirmed'], true)) {
            return 'Only a booking paying or confirmed is cancelled; a request is declined.';
        }
        Lifecycle::set($id, 'cancelled', $by, 'Cancelled by ' . $by . '.');
        if ($tell) {
            BookingMail::cancelled($b, $by);
        }
        Lifecycle::noteOrder($b, 'The booking for ' . (string) $b['title'] . ' at ' . self::when($b) . ' was cancelled by ' . $by . '.', $by);

        return null;
    }

    /** A confirmed booking's email sent again, built as it is now. Why not, or null. */
    public static function resend(int $id, string $by): ?string
    {
        $b = Booking::find($id);
        if ($b === null || (string) $b['status'] !== 'confirmed') {
            return 'Only a confirmed booking is emailed again.';
        }
        if (trim((string) $b['email']) === '') {
            return 'This booking has no email address.';
        }

        return BookingMail::confirmed([$b], $by) ? null : 'The email could not be sent. Check Settings → Email.';
    }

    /**
     * From its day on, a confirmed booking's party came (`arrived`) or did
     * not (`no_show`), or neither was so after all (`undo`). Why not, or null.
     *
     * A NO-SHOW FREED ITS PLACE: taken back on its day (undone, or arrived
     * after all), it is asked again under the day's lock, the time's having
     * begun or closed aside, and refused naming what took the place meanwhile.
     */
    public static function mark(int $id, string $what, string $by): ?string
    {
        $b = Booking::find($id);
        if ($b === null) {
            return 'That booking is not there any more.';
        }
        if ((string) $b['day'] > Dates::today()) {
            return 'Who came is marked from its day on.';
        }
        $status  = (string) $b['status'];
        $arrived = $b['arrived_at'] !== null;
        $db      = Database::getInstance();
        if ($status === 'no_show' && in_array($what, ['undo', 'arrived'], true)) {
            $done = self::locked([], (int) $b['time_id'], (int) $b['party'], $id, 'no-show-' . $id, '', static function () use ($db, $id, $what, $by): void {
                $db->prepare("UPDATE bookings SET status = 'confirmed', arrived_at = " . ($what === 'arrived' ? 'UTC_TIMESTAMP()' : 'NULL') . ' WHERE id = ?')->execute([$id]);
                Booking::log($id, $what === 'arrived' ? 'Not a no-show after all: arrived.' : 'Not a no-show after all: confirmed, as it was.', $by);
            }, ['closed', 'past']);
            if (!$done['done']) {
                return 'That time was booked again after ' . (trim((string) $b['name']) !== '' ? trim((string) $b['name']) : 'this booking')
                    . ' was marked a no-show: ' . lcfirst(implode(' ', array_column($done['broken'], 'text')));
            }
        } elseif ($what === 'arrived' && $status === 'confirmed' && !$arrived) {
            $db->prepare('UPDATE bookings SET arrived_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$id]);
            Booking::log($id, 'Arrived.', $by);
        } elseif ($what === 'no_show' && $status === 'confirmed' && !$arrived) {
            Lifecycle::set($id, 'no_show', $by, 'Marked a no-show by ' . $by . '.');
        } elseif ($what === 'undo' && $status === 'confirmed' && $arrived) {
            $db->prepare('UPDATE bookings SET arrived_at = NULL WHERE id = ?')->execute([$id]);
            Booking::log($id, 'Not arrived after all: confirmed, as it was.', $by);
        } else {
            return 'Only a confirmed booking is marked arrived or a no-show, and only one so marked is undone.';
        }

        return null;
    }

    /** A note staff write on a booking, in its history. Why not, or null. */
    public static function note(int $id, string $text, string $by): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return 'Write the note first.';
        }
        if (Booking::find($id) === null) {
            return 'That booking is not there any more.';
        }
        Booking::log($id, mb_substr($text, 0, 2000), $by, 'note');

        return null;
    }

    /** A party in words: "1 person", "4 people". */
    public static function people(int $n): string
    {
        return $n . ($n === 1 ? ' person' : ' people');
    }

    /** A booking's time in words, as `Book::when()` says a time. */
    public static function when(array $b): string
    {
        return Book::when(['day' => (string) $b['day'], 'starts_at' => (string) $b['starts_at']]);
    }

    /**
     * `$write` under the days' locks (the time's and `$days`) when the time
     * can take the party, or when staff book past exactly the rules it
     * breaks; else nothing written, the rules and the token past them.
     *
     * @param  list<string> $days other days to lock, a moved booking's own
     * @param  callable(array<string, mixed>, list<array{code: string, text: string}>): void $write
     * @param  list<string> $ignore rules not asked, by code
     * @return array{done: bool, broken: list<array{code: string, text: string}>, token: string}
     */
    private static function locked(array $days, int $timeId, int $party, ?int $except, string $what, string $anyway, callable $write, array $ignore = []): array
    {
        if ($party < 1 || $party > self::MOST_PARTY) {
            return ['done' => false, 'broken' => [['code' => 'party', 'text' => 'Give how many people, from 1 to ' . self::MOST_PARTY . '.']], 'token' => ''];
        }
        $time = Book::time($timeId);
        if ($time === null) {
            return ['done' => false, 'broken' => [['code' => 'time', 'text' => 'That time is not there any more.']], 'token' => ''];
        }
        // EVERY DAY IT TOUCHES, LOCKED IN DATE ORDER, as the checkout locks
        // a basket's days, so two staff never wait on each other in a ring.
        $days[] = $time['day'];
        $days   = array_values(array_unique($days));
        sort($days);
        $db = Database::getInstance();
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT id FROM booking_times WHERE day = ? FOR UPDATE');
            foreach ($days as $day) {
                $lock->execute([$day]);
                $lock->fetchAll();
            }
            $time   = Book::time($timeId);
            $broken = $time !== null ? array_values(array_filter(self::brokenAt($time, $party, $except), static fn (array $r): bool => !in_array($r['code'], $ignore, true)))
                : [['code' => 'time', 'text' => 'That time is not there any more.']];
            if ($time === null || ($broken !== [] && !hash_equals(self::anywayToken($what, $timeId, $party, $broken), $anyway))) {
                $db->rollBack();

                return ['done' => false, 'broken' => $broken, 'token' => $time !== null ? self::anywayToken($what, $timeId, $party, $broken) : ''];
            }
            $write($time, $broken);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return ['done' => true, 'broken' => $broken, 'token' => ''];
    }

    /** @param list<array{code: string, text: string}> $broken */
    private static function logPast(int $id, array $broken, string $by): void
    {
        if ($broken !== []) {
            Booking::log($id, 'Booked anyway, past: ' . implode(' ', array_column($broken, 'text')), $by);
        }
    }
}
