<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Mail\Mailer;
use Cms\Models\Option;
use PDO;

/**
 * WHAT HAPPENS TO RENTALS WITHOUT STAFF, on a visit's way out (as the booking
 * sweep is, shared hosting having no cron to rely on) and from
 * `admin/bin/run-due.php`:
 *
 *   - a basket never paid for, its hold run out: let go (`Rental::sweep()`)
 *   - the day before pickup, from 9 in the morning: the pickup reminder, with
 *     the deposit's approval link and what to bring
 *   - the day a rental is due back, from 8: the return reminder
 *   - a deposit held on the card that would run out before a rental still
 *     out comes back: told to staff the day before it runs out
 *
 * And when an order is paid (`Order::setStatus()`), its rentals paying on
 * Stripe's page are confirmed and the renter told (`paid()`).
 */
final class Lifecycle
{
    private const SWEPT_KEY = 'rental_swept_at';
    private const EVERY     = 300;

    /** On every visit: one read, and the work after the page when it is due. */
    public static function onVisit(): void
    {
        if (Item::types() === [] || time() - (int) (Option::get(self::SWEPT_KEY, '0') ?? '0') < self::EVERY) {
            return;
        }
        register_shutdown_function([self::class, 'due']);
    }

    /** The work, when this request wins the claim to it. Never throws. */
    public static function due(bool $claimed = false): void
    {
        try {
            if (!$claimed && !self::claim()) {
                return;
            }
            if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
            }
            Rental::sweep();
            self::remind();
            self::flagHolds();
        } catch (\Throwable $e) {
            error_log('Rentals: the sweep stopped: ' . $e->getMessage());
        }
    }

    /**
     * THE ORDER IS PAID: its rentals paying on Stripe's page confirmed and the
     * renter told, with their signed copies. One whose hold ran out first, or
     * that was let go for it (`Rental::lapsed()`), is confirmed when its units
     * are still free; otherwise the order and its history say what to do. A
     * reservation request's order marked paid is only noted: staff confirm
     * it. Whether the renter was emailed that theirs is confirmed.
     */
    public static function paid(int $orderId, string $by = ''): bool
    {
        $told = false;
        foreach (Rental::forOrder($orderId) as $rental) {
            $id = (int) $rental['id'];
            if ((string) $rental['status'] === 'requested') {
                Rental::log($id, 'Its order was marked paid.');
                continue;
            }
            if ((string) $rental['status'] !== 'pending' && !Rental::lapsed($rental)) {
                continue;
            }
            $late = $rental['held_until'] !== null && strtotime((string) $rental['held_until'] . ' UTC') < time();
            if ($late && !self::stillFree($rental)) {
                $why = 'Paid after its hold ran out, and a unit it held is taken now: give it other units at the counter, or refund it.';
                Rental::log($id, $why);
                \Cms\Models\Order::addNote($orderId, 'Rental #' . $id . ': ' . $why, false, 'Rentals');
                continue;
            }
            if (Rental::move($id, ['pending', 'cancelled'], 'confirmed', $late ? 'Paid after its hold ran out, its units still free: confirmed.' : 'Paid on Stripe\'s page: confirmed.')) {
                $told = RentalMail::confirmed(Rental::find($id) ?? $rental) || $told;
            }
        }

        return $told;
    }

    /**
     * THE ORDER IS CANCELLED, or refunded in full: its rentals not yet out
     * are cancelled with it, their units free again and their deposits let
     * go. One that is out stays out, its history saying so, to be checked in.
     */
    public static function cancelled(int $orderId, string $by = '', string $how = 'cancelled'): void
    {
        foreach (Rental::forOrder($orderId) as $rental) {
            $id = (int) $rental['id'];
            if ((string) $rental['status'] === 'out') {
                Rental::log($id, 'Its order was ' . $how . ' while it is out: check it in when it comes back.');
                continue;
            }
            // ITS DEPOSIT LET GO with it, as Release does (`Deposit::cancelled()`).
            if (Rental::move($id, ['pending', 'requested', 'confirmed'], 'cancelled', 'Cancelled: its order was ' . $how . ($by !== '' ? ' by ' . $by : '') . '.')) {
                Deposit::cancelled($rental, null);
            }
        }
    }

    /**
     * ANOTHER TRY AT PAYING an order whose rentals' hold ran out: each held
     * again for the time a hold lasts, when its units are still free; else
     * why not, for the renter.
     */
    public static function holdAgain(int $orderId): ?string
    {
        $pdo = Database::getInstance();
        foreach (Rental::forOrder($orderId) as $rental) {
            $lapsed = Rental::lapsed($rental) || ((string) $rental['status'] === 'pending' && $rental['held_until'] !== null
                && strtotime((string) $rental['held_until'] . ' UTC') < time() + 60);
            if (!$lapsed) {
                continue;
            }
            if (!self::stillFree($rental)) {
                return 'Something you rented was booked by someone else while this order was unpaid: choose other days and check out again.';
            }
            $pdo->prepare("UPDATE rentals SET status = 'pending', held_until = UTC_TIMESTAMP() + INTERVAL " . Settings::holdMinutes() . " MINUTE
                           WHERE id = ? AND status IN ('pending', 'cancelled')")->execute([(int) $rental['id']]);
            Rental::log((int) $rental['id'], 'Held again while it is paid for on Stripe\'s page.');
        }

        return null;
    }

    /** Whether every unit a rental holds is still free for its line's days. @param array<string, mixed> $rental */
    private static function stillFree(array $rental): bool
    {
        foreach (Rental::lines((int) $rental['id']) as $line) {
            $free = Availability::freeUnits((int) $line['post_id'], (string) $line['pickup_on'], (string) $line['return_on'], (int) $rental['id']);
            foreach ($line['units'] as $u) {
                if (!in_array((int) $u['unit_id'], $free, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** The pickup and return reminders that are due, each sent once: how many were sent. */
    public static function remind(): int
    {
        $sent  = 0;
        $now   = new \DateTimeImmutable('now', Dates::zone());
        $today = $now->format('Y-m-d');
        $hour  = (int) $now->format('G');
        $pdo   = Database::getInstance();
        if ($hour >= 9) {
            $stmt = $pdo->prepare("SELECT * FROM rentals WHERE status = 'confirmed' AND pickup_on = ? AND pickup_reminded_at IS NULL");
            $stmt->execute([Availability::plusDays($today, 1)]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rental) {
                if (self::claim1((int) $rental['id'], 'pickup_reminded_at') && RentalMail::pickupReminder($rental)) {
                    $sent++;
                }
            }
        }
        if ($hour >= 8) {
            $stmt = $pdo->prepare("SELECT * FROM rentals WHERE status = 'out' AND return_on = ? AND return_reminded_at IS NULL");
            $stmt->execute([$today]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rental) {
                if (self::claim1((int) $rental['id'], 'return_reminded_at') && RentalMail::returnReminder($rental)) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /**
     * A HOLD THAT RUNS OUT TOMORROW on a rental still out: staff told, once,
     * on its history and by email, so they can take it another way before it
     * goes. How many were told.
     */
    public static function flagHolds(): int
    {
        $told     = 0;
        $tomorrow = Availability::plusDays(Dates::today(), 1);
        $rows = Database::getInstance()->query(
            "SELECT * FROM rentals WHERE status = 'out' AND deposit_status = 'held' AND deposit_held_at IS NOT NULL AND hold_flagged_at IS NULL"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $rental) {
            $runsOut = (string) Deposit::runsOut($rental);
            if ($runsOut > $tomorrow || !self::claim1((int) $rental['id'], 'hold_flagged_at')) {
                continue;
            }
            Rental::log((int) $rental['id'], 'The deposit\'s hold on the card runs out on ' . $runsOut . ' and the rental is not back: take the deposit another way before then.');
            $told++;
            $to = trim(Settings::get('alert_email'));
            $to = $to !== '' ? $to : Mailer::adminAddress();
            if ($to !== '') {
                Mailer::send([$to], 'Rental #' . (int) $rental['id'] . ': the deposit\'s hold runs out ' . $runsOut,
                    'The hold on the card for rental #' . (int) $rental['id'] . ' (' . (string) $rental['name'] . ') runs out on ' . $runsOut
                    . ', and the rental is not back. Take the deposit another way before then.' . "\n\n" . \Cms\Helpers\Url::admin('rentals/' . (int) $rental['id']));
            }
        }

        return $told;
    }

    /** A rental's one-time mark set by this request alone, so two visits at once send one email. */
    private static function claim1(int $id, string $column): bool
    {
        if (!in_array($column, ['pickup_reminded_at', 'return_reminded_at', 'hold_flagged_at'], true)) {
            return false;
        }
        $stmt = Database::getInstance()->prepare("UPDATE rentals SET $column = NOW() WHERE id = ? AND $column IS NULL");
        $stmt->execute([$id]);

        return $stmt->rowCount() === 1;
    }

    /** The time claimed, so two visits at once do not both do the work. */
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
}
