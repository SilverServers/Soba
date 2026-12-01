<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Option;
use PDO;

/**
 * THE EMAILS A BOOKING SENDS ON ITS OWN (Settings → Bookings → Emails): a
 * reminder before it, and, when chosen, a thank-you after it, sent by the
 * sweep (`Lifecycle::due()`, after a visit at most every five minutes, and
 * `admin/bin/run-due.php`).
 *
 * ── A REMINDER ──────────────────────────────────────────────────────────────
 * Only a confirmed booking with an email address gets one, once
 * (`reminder_sent_at`), from the moment its days before and time say until it
 * begins. One settled after that moment, made or confirmed (`confirmed_at`),
 * gets none: its confirmation has just told them everything. Moving a booking
 * clears its reminder, so the reminder follows it (`Staff::change()`).
 *
 * ── A THANK-YOU ─────────────────────────────────────────────────────────────
 * None until chosen. A confirmed booking with an email address gets one, once
 * (`thanks_sent_at`), the day or two after at the time chosen, with the review
 * link when there is one. A no-show gets none, and nothing further back than
 * two days past its moment, so choosing it does not write to last year's.
 *
 * EACH IS CLAIMED BEFORE IT IS SENT, while it is still that confirmed booking
 * at that time, so two sweeps at once never send one twice; one whose email
 * could not go is given back, to go on the next sweep.
 */
final class Reminders
{
    public const DAYS_KEY        = 'booking_reminder_days';
    public const AT_KEY          = 'booking_reminder_at';
    public const THANKS_DAYS_KEY = 'booking_thanks_days';
    public const THANKS_AT_KEY   = 'booking_thanks_at';
    public const REVIEW_KEY      = 'booking_review_url';

    /** How long before a booking its reminder goes, as the choice reads; 0 is none. */
    public const DAYS = [0 => 'No reminder', 1 => 'The day before', 2 => 'Two days before', 3 => 'Three days before', 7 => 'A week before'];

    /** How long after a booking its thank-you goes; 0 is none, as it starts. */
    public const THANKS_DAYS = [0 => 'No thank-you', 1 => 'The day after', 2 => 'Two days after'];

    /** The times of day either goes, short enough to choose on a phone. */
    public const TIMES = ['07:00', '08:00', '09:00', '10:00', '12:00', '15:00', '17:00', '18:00', '19:00', '20:00'];

    /** How far back a thank-you reaches past its moment, in days. */
    private const CATCH_UP_DAYS = 2;

    /** @return array{days: int, at: string, thanks_days: int, thanks_at: string, review: string} */
    public static function settings(): array
    {
        $o = Option::getMany([self::DAYS_KEY => '1', self::AT_KEY => '09:00', self::THANKS_DAYS_KEY => '0', self::THANKS_AT_KEY => '10:00', self::REVIEW_KEY => '']);

        return [
            'days'        => isset(self::DAYS[(int) $o[self::DAYS_KEY]]) ? (int) $o[self::DAYS_KEY] : 1,
            'at'          => in_array((string) $o[self::AT_KEY], self::TIMES, true) ? (string) $o[self::AT_KEY] : '09:00',
            'thanks_days' => isset(self::THANKS_DAYS[(int) $o[self::THANKS_DAYS_KEY]]) ? (int) $o[self::THANKS_DAYS_KEY] : 0,
            'thanks_at'   => in_array((string) $o[self::THANKS_AT_KEY], self::TIMES, true) ? (string) $o[self::THANKS_AT_KEY] : '10:00',
            'review'      => trim((string) $o[self::REVIEW_KEY]),
        ];
    }

    /** The moment a booking's reminder goes: its day, less the days, at the time. */
    public static function remindAt(string $day, int $days, string $at): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($day . ' ' . $at, Dates::zone()))->modify('-' . $days . ' days');
    }

    /** The moment a booking's thank-you goes: its day, and the days, at the time. */
    public static function thankAt(string $day, int $days, string $at): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($day . ' ' . $at, Dates::zone()))->modify('+' . $days . ' days');
    }

    /** The reminders due now, sent: how many went. */
    public static function remind(): int
    {
        $s = self::settings();
        if ($s['days'] === 0) {
            return 0;
        }
        $today = Dates::today();
        $last  = (new \DateTimeImmutable($today))->modify('+' . ($s['days'] + 1) . ' days')->format('Y-m-d');
        $stmt  = Database::getInstance()->prepare(
            "SELECT b.id, b.time_id, b.created_at, b.confirmed_at, t.day, t.starts_at FROM bookings b JOIN booking_times t ON t.id = b.time_id
              WHERE b.status = 'confirmed' AND b.reminder_sent_at IS NULL AND TRIM(b.email) <> '' AND t.day BETWEEN ? AND ?
              ORDER BY t.day, t.starts_at, b.id"
        );
        $stmt->execute([$today, $last]);
        $now  = time();
        $sent = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $due    = self::remindAt((string) $row['day'], $s['days'], $s['at'])->getTimestamp();
            $starts = (new \DateTimeImmutable((string) $row['day'] . ' ' . (string) $row['starts_at'], Dates::zone()))->getTimestamp();
            if ($now < $due || $now >= $starts || self::settled($row) >= $due) {
                continue;
            }
            $sent += self::claimAndSend('reminder_sent_at', $row, static fn (array $b): bool => BookingMail::reminder($b)) ? 1 : 0;
        }

        return $sent;
    }

    /** The thank-yous due now, sent: how many went. */
    public static function thank(): int
    {
        $s = self::settings();
        if ($s['thanks_days'] === 0) {
            return 0;
        }
        $today = Dates::today();
        $first = (new \DateTimeImmutable($today))->modify('-' . ($s['thanks_days'] + self::CATCH_UP_DAYS) . ' days')->format('Y-m-d');
        $stmt  = Database::getInstance()->prepare(
            "SELECT b.id, b.time_id, t.day, t.starts_at FROM bookings b JOIN booking_times t ON t.id = b.time_id
              WHERE b.status = 'confirmed' AND b.thanks_sent_at IS NULL AND TRIM(b.email) <> '' AND t.day BETWEEN ? AND ?
              ORDER BY t.day, t.starts_at, b.id"
        );
        $stmt->execute([$first, $today]);
        $now  = time();
        $sent = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($now < self::thankAt((string) $row['day'], $s['thanks_days'], $s['thanks_at'])->getTimestamp()) {
                continue;
            }
            $sent += self::claimAndSend('thanks_sent_at', $row, static fn (array $b): bool => BookingMail::thanks($b, $s['review'])) ? 1 : 0;
        }

        return $sent;
    }

    /**
     * What a booking's reminder is doing, for its screen; null when there is
     * nothing to say (not confirmed, or begun).
     *
     * @param array<string, mixed> $b from `Booking::find()`
     */
    public static function statusFor(array $b): ?string
    {
        if ($b['reminder_sent_at'] !== null) {
            return 'Sent ' . Dates::stamp((string) $b['reminder_sent_at']);
        }
        $starts = (new \DateTimeImmutable((string) $b['day'] . ' ' . (string) $b['starts_at'], Dates::zone()))->getTimestamp();
        if ((string) $b['status'] !== 'confirmed' || time() >= $starts) {
            return null;
        }
        $s = self::settings();
        if ($s['days'] === 0) {
            return 'None: Settings → Bookings sends no reminder';
        }
        if (trim((string) $b['email']) === '') {
            return 'None: no email address';
        }
        $due = self::remindAt((string) $b['day'], $s['days'], $s['at'])->getTimestamp();
        if (self::settled($b) >= $due) {
            return 'Not sent: confirmed after its time to go, so its confirmation said it';
        }

        return time() < $due ? 'Goes ' . Dates::stamp($due) : 'Goes with the next sweep';
    }

    /** When a booking was settled: made, or confirmed later. @param array<string, mixed> $b */
    private static function settled(array $b): int
    {
        $made      = (int) strtotime((string) $b['created_at'] . ' UTC');
        $confirmed = ($b['confirmed_at'] ?? null) !== null ? (int) strtotime((string) $b['confirmed_at'] . ' UTC') : 0;

        return max($made, $confirmed);
    }

    /**
     * One email claimed by its column, while it is still that confirmed
     * booking at that time, then sent; given back when it could not go.
     *
     * @param array<string, mixed> $row
     * @param callable(array<string, mixed>): bool $send
     */
    private static function claimAndSend(string $column, array $row, callable $send): bool
    {
        $db    = Database::getInstance();
        $claim = $db->prepare("UPDATE bookings SET {$column} = UTC_TIMESTAMP() WHERE id = ? AND {$column} IS NULL AND status = 'confirmed' AND time_id = ?");
        $claim->execute([(int) $row['id'], (int) $row['time_id']]);
        if ($claim->rowCount() !== 1) {
            return false;
        }
        $b  = Booking::find((int) $row['id']);
        $ok = false;
        try {
            $ok = $b !== null && $send($b);
        } catch (\Throwable $e) {
            error_log('Bookings: the ' . ($column === 'reminder_sent_at' ? 'reminder' : 'thank-you') . ' for booking ' . (int) $row['id'] . ' failed: ' . $e->getMessage());
        }
        if (!$ok) {
            $db->prepare("UPDATE bookings SET {$column} = NULL WHERE id = ?")->execute([(int) $row['id']]);
        }

        return $ok;
    }
}
