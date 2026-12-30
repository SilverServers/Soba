<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Models\Option;
use Cms\Models\Order;
use PDO;

/**
 * WHAT HAPPENS TO A BOOKING AS ITS ORDER MOVES, and as its hold runs out.
 *
 * ── PAID: CONFIRMED ─────────────────────────────────────────────────────────
 * An order reaching a paid status, however it got there (Stripe's webhook or
 * the customer's return, staff marking it paid, a manual order taken as
 * paid), confirms its bookings that are waiting (`Order::setStatus()`). One
 * paid by card after its hold ran out is asked again under its day's lock: it
 * is confirmed if the time can still take it, and let go if not, the order
 * noted for staff to refund. A booking cancelled before its order was paid
 * stays cancelled, and the order says so.
 *
 * ── CANCELLED OR REFUNDED: THE PLACE IS FREE ────────────────────────────────
 * The order cancelled cancels its bookings still holding a place; refunded in
 * full, they are refunded. Either frees the place. A part refund changes no
 * booking: staff cancel one themselves if it is one of several.
 *
 * ── LET GO ──────────────────────────────────────────────────────────────────
 * A pending booking holds its place only while its hold lasts (`Schedule::
 * LIVE`), so its place is free the moment the hold runs out, whatever else
 * happens. `sweep()` tidies its status to cancelled and says so on the
 * booking and its order: on a visit at most every five minutes, after the
 * page is sent (`onVisit()`), as unpaid orders lapse (`Commerce\Lapse`), and
 * from `admin/bin/run-due.php` where the host has cron; and with it, the
 * reminders and thank-yous that are due (`Reminders`).
 */
final class Lifecycle
{
    /** What staff and the customer see a booking's status as, said in its history. */
    private const SAID = [
        'confirmed' => 'Confirmed',
        'cancelled' => 'Cancelled',
        'refunded'  => 'Refunded',
        'requested' => 'Requested',
        'pending'   => 'Paying',
        'no_show'   => 'Marked a no-show',
    ];

    private const SWEPT_KEY = 'booking_swept_at';
    private const EVERY     = 300;

    /** On every visit: one read, and the sweep after the page when it is due. */
    public static function onVisit(): void
    {
        if (Offering::types() === [] || time() - (int) (Option::get(self::SWEPT_KEY, '0') ?? '0') < self::EVERY) {
            return;
        }
        register_shutdown_function([self::class, 'due']);
    }

    /** The sweep, when this request wins the claim to it. Never throws: a booking that will not move must not become a broken page. */
    public static function due(): void
    {
        try {
            if (!self::claim()) {
                return;
            }
            if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
            }
            self::sweep();
            Reminders::remind();
            Reminders::thank();
        } catch (\Throwable $e) {
            error_log('Bookings: the sweep stopped: ' . $e->getMessage());
        }
    }

    /** The time claimed, so two visits at once do not both sweep. */
    private static function claim(): bool
    {
        $db   = Database::getInstance();
        $now  = time();
        $read = $db->prepare('SELECT option_value FROM options WHERE option_key = ?');
        $read->execute([self::SWEPT_KEY]);
        $last = $read->fetchColumn();
        if ($last === false) {
            $stmt = $db->prepare('INSERT IGNORE INTO options (option_key, option_value) VALUES (?, ?)');
            $stmt->execute([self::SWEPT_KEY, (string) $now]);

            return $stmt->rowCount() === 1;
        }
        if ($now - (int) $last < self::EVERY) {
            return false;
        }
        $stmt = $db->prepare('UPDATE options SET option_value = ? WHERE option_key = ? AND option_value <=> ?');
        $stmt->execute([(string) $now, self::SWEPT_KEY, $last]);

        return $stmt->rowCount() === 1;
    }

    /** The order reached a paid status: its waiting bookings confirmed, and its customer told of them in one email. Whether they were. */
    public static function paid(int $orderId, string $by): bool
    {
        $done = [];
        foreach (Booking::forOrder($orderId) as $b) {
            $id = (int) $b['id'];
            if ((string) $b['status'] === 'cancelled') {
                Order::addNote($orderId, 'Paid, but the booking for ' . self::what($b) . ' was cancelled before it was: refund it, or restore the booking.', false, 'Bookings');
                continue;
            }
            if (!in_array((string) $b['status'], ['pending', 'requested'], true)) {
                continue;
            }
            if ((string) $b['status'] === 'pending' && !self::stillHeld($b)) {
                // PAID AFTER ITS HOLD RAN OUT: asked again under its day's lock.
                if (self::confirmLate($b, $by)) {
                    $done[] = $id;
                } else {
                    Order::addNote($orderId, 'Paid after the hold on ' . self::what($b) . ' ran out, and the time had filled: refund it, or book the party another time.', false, 'Bookings');
                }
                continue;
            }
            self::set($id, 'confirmed', $by, 'Confirmed: its order is paid.');
            $done[] = $id;
        }
        $now = array_values(array_filter(array_map(Booking::find(...), $done)));

        return $now !== [] && BookingMail::confirmed($now, $by);
    }

    /** The order cancelled: its bookings holding a place, cancelled, their places free. */
    public static function cancelled(int $orderId, string $by): void
    {
        foreach (Booking::forOrder($orderId) as $b) {
            if (in_array((string) $b['status'], ['pending', 'requested', 'confirmed'], true)) {
                self::set((int) $b['id'], 'cancelled', $by, 'Cancelled with its order.');
            }
        }
    }

    /** The order refunded in full: its bookings refunded, their places free. */
    public static function refunded(int $orderId, string $by): void
    {
        foreach (Booking::forOrder($orderId) as $b) {
            if (in_array((string) $b['status'], ['pending', 'requested', 'confirmed', 'no_show'], true)) {
                self::set((int) $b['id'], 'refunded', $by, 'Refunded with its order.');
            }
        }
    }

    /**
     * Pending bookings whose hold ran out, let go: cancelled, and their
     * orders noted. How many.
     */
    public static function sweep(): int
    {
        $stmt = Database::getInstance()->query(
            "SELECT id, order_id FROM bookings WHERE status = 'pending' AND held_until IS NOT NULL AND held_until <= UTC_TIMESTAMP()"
        );
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $b = Booking::find((int) $row['id']);
            if ($b === null) {
                continue;
            }
            self::set((int) $row['id'], 'cancelled', 'Bookings', 'Let go: it was not paid for while its place was held.');
            if ($row['order_id'] !== null) {
                Order::addNote((int) $row['order_id'], 'The place held for ' . self::what($b) . ' was let go: it was not paid for in time.', false, 'Bookings');
                self::closeIfEmpty((int) $row['order_id']);
            }
            $n++;
        }

        return $n;
    }

    /**
     * An unpaid order's bookings held again before it is paid by card once
     * more: a pending one whose hold ran out is asked again under its day's
     * lock and held for the hold's minutes if its time can still take it.
     * Null when the order can be paid; else why not, in words.
     */
    public static function holdAgain(int $orderId): ?string
    {
        $hold = Availability::rules()['hold'];
        foreach (Booking::forOrder($orderId) as $b) {
            if ((string) $b['status'] === 'cancelled') {
                return 'The place held for ' . self::what($b) . ' was let go, so this order cannot be paid as it is: book the time again.';
            }
            if ((string) $b['status'] !== 'pending' || self::stillHeld($b)) {
                continue;
            }
            $db = Database::getInstance();
            $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->beginTransaction();
            try {
                $lock = $db->prepare('SELECT id FROM booking_times WHERE day = ? FOR UPDATE');
                $lock->execute([(string) $b['day']]);
                $lock->fetchAll();
                $time = Book::time((int) $b['time_id']);
                $fits = $time !== null && Book::left($time) >= (int) $b['party'];
                if ($fits) {
                    $db->prepare('UPDATE bookings SET held_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . (int) $hold . ' MINUTE) WHERE id = ?')
                        ->execute([(int) $b['id']]);
                    Booking::log((int) $b['id'], 'Held again while it is paid for.', 'Shop');
                } else {
                    self::set((int) $b['id'], 'cancelled', 'Shop', 'Let go: its hold ran out, and the time filled before it was paid for.');
                }
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
            if (!$fits) {
                return self::what($b) . ' filled while it waited to be paid for, so this order cannot be paid as it is: book another time.';
            }
        }

        return null;
    }

    /** A booking confirmed, said in its history, and its customer emailed (`BookingMail`). */
    public static function confirm(int $id, string $by, string $why): void
    {
        self::set($id, 'confirmed', $by, $why);
        $b = Booking::find($id);
        if ($b !== null) {
            BookingMail::confirmed([$b], $by);
        }
    }

    /** A booking's status set, and said in its history; confirmed, when (`Reminders`). */
    public static function set(int $id, string $status, string $by, string $why): void
    {
        Database::getInstance()->prepare('UPDATE bookings SET status = ?, held_until = ' . ($status === 'pending' ? 'held_until' : 'NULL')
            . ($status === 'confirmed' ? ', confirmed_at = UTC_TIMESTAMP()' : '') . ' WHERE id = ?')
            ->execute([$status, $id]);
        Booking::log($id, $why !== '' ? $why : (self::SAID[$status] ?? $status) . '.', $by);
    }

    /**
     * What staff did to a booking, said on its order when it has one. An
     * unpaid order that was its bookings alone, every one of them now
     * cancelled, is cancelled too: nobody is asked to pay for nothing.
     */
    public static function noteOrder(array $b, string $said, string $by): void
    {
        if ($b['order_id'] === null) {
            return;
        }
        Order::addNote((int) $b['order_id'], $said, false, $by);
        self::closeIfEmpty((int) $b['order_id']);
    }

    /**
     * An unpaid order that was its bookings alone, every one let go, cancelled:
     * nothing is left in it to pay for. Unpaid is pending, or on hold as a
     * request's order waits, paid in person (`Request`). One with anything
     * else in it is left to staff.
     */
    private static function closeIfEmpty(int $orderId): void
    {
        $order = Order::find($orderId);
        if ($order === null || !((string) $order['status'] === 'pending'
            || ((string) $order['status'] === 'on-hold' && (string) $order['payment_method'] === \Cms\Commerce\PaymentMethods::IN_PERSON))) {
            return;
        }
        $lines    = count(Order::items($orderId));
        $bookings = Booking::forOrder($orderId);
        $gone     = array_filter($bookings, static fn (array $b): bool => (string) $b['status'] === 'cancelled');
        if ($lines > 0 && count($bookings) === $lines && count($gone) === $lines) {
            Order::setStatus($orderId, 'cancelled', 'Bookings');
        }
    }

    /** Whether a pending booking's hold still lasts. */
    private static function stillHeld(array $b): bool
    {
        return $b['held_until'] !== null && strtotime((string) $b['held_until'] . ' UTC') > time();
    }

    /**
     * A pending booking paid after its hold ran out, confirmed under its day's
     * lock if its time can still take it, else let go there and then. Whether
     * it was confirmed; `paid()` emails its customer.
     */
    private static function confirmLate(array $b, string $by): bool
    {
        $db  = Database::getInstance();
        $own = !$db->inTransaction();
        if ($own) {
            $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->beginTransaction();
        }
        try {
            $lock = $db->prepare('SELECT id FROM booking_times WHERE day = ? FOR UPDATE');
            $lock->execute([(string) $b['day']]);
            $lock->fetchAll();
            $time = Book::time((int) $b['time_id']);
            $fits = $time !== null && Book::left($time) >= (int) $b['party'];
            $fits
                ? self::set((int) $b['id'], 'confirmed', $by, 'Confirmed: paid after its hold ran out, and its time could still take it.')
                : self::set((int) $b['id'], 'cancelled', $by, 'Let go: paid after its hold ran out, and the time could no longer take it.');
            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $fits;
    }

    /** A booking in words: its offering and its time. */
    private static function what(array $b): string
    {
        return (string) $b['title'] . ' at ' . Book::when(['day' => (string) $b['day'], 'starts_at' => (string) $b['starts_at']]);
    }
}
