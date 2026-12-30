<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use PDO;

/**
 * WHAT A CUSTOMER CAN BOOK: an offering's days with times open, a day's times
 * with the places each has left, and a time in words.
 *
 * ── PLACES LEFT ─────────────────────────────────────────────────────────────
 * A time has places left when it is open, starts after booking online closes
 * for it (Settings → Bookings), and the engine (`Availability::fits()`) finds
 * room for at least one more person under the day's rules: the offering's most
 * people in a group that day, the site's pool that day, and the groups out.
 * The same number the Book form offers is the one the basket clamps a party
 * to, and the one the checkout asks again under the day's lock.
 */
final class Book
{
    /** How many days ahead the Book form offers. */
    public const AHEAD = 90;

    /** @return array<string, mixed>|null a time, by its id */
    public static function time(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM booking_times WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? self::shape($row) : null;
    }

    /**
     * The places a time has left now, 0 when it takes no one.
     *
     * @param array<string, mixed> $time from `time()`
     * @param list<array<string, mixed>>|null $live that day's, when already read
     */
    public static function left(array $time, ?array $live = null): int
    {
        $offering = Offering::find($time['offering_id']);
        // A REQUEST'S TIME (`Request`): its party within the offering's most,
        // while the day can still be asked for; it holds no one else's places.
        if ($time['status'] === Request::STATUS) {
            return $offering !== null && Request::refused($offering, $time['day'], (string) Request::partOf($time['starts_at']), 1) === null
                ? Request::most($offering, $time['day']) : 0;
        }
        $rules    = Availability::rules();
        if ($offering === null || !Offering::isScheduled($offering) || $time['status'] !== 'open'
            || Availability::closedOnline($time['day'], $time['starts_at'], $rules['closes'])) {
            return 0;
        }

        return Availability::fits($time, $live ?? Availability::liveOn($time['day']), $rules['mode'], $rules['gap'],
            Schedule::mostOn($time['day'], $time['offering_id'], $offering['most']),
            Schedule::poolOn($time['day'], $rules['pool']))['people'];
    }

    /**
     * An offering's times on a day, each with its places left.
     *
     * @return list<array<string, mixed>>
     */
    public static function times(int $offeringId, string $day): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM booking_times WHERE offering_id = ? AND day = ? ORDER BY starts_at');
        $stmt->execute([$offeringId, $day]);
        $live = Availability::liveOn($day);
        $out  = [];
        $closes = Availability::rules()['closes'];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $time         = self::shape($row);
            $time['left'] = self::left($time, $live);
            // PAST ITS CLOSING ONLINE: not offered at all, rather than called full.
            $time['closed_online'] = Availability::closedOnline($time['day'], $time['starts_at'], $closes);
            $out[]        = $time;
        }

        return $out;
    }

    /**
     * The days from today on, `AHEAD` of them, on which an offering has a time
     * with places left.
     *
     * @return list<string>
     */
    public static function days(int $offeringId): array
    {
        Schedule::inStep();
        $today = Dates::today();
        $last  = (new \DateTimeImmutable($today))->modify('+' . self::AHEAD . ' days')->format('Y-m-d');
        $stmt  = Database::getInstance()->prepare(
            "SELECT DISTINCT day FROM booking_times WHERE offering_id = ? AND status = 'open' AND day BETWEEN ? AND ? ORDER BY day"
        );
        $stmt->execute([$offeringId, $today, $last]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $day) {
            foreach (self::times($offeringId, (string) $day) as $time) {
                if ($time['left'] > 0) {
                    $out[] = (string) $day;
                    break;
                }
            }
        }

        return $out;
    }

    /** A time in words: its day and its start, as the site writes them. */
    public static function when(array $time): string
    {
        return Schedule::dayName($time['day']) . ', ' . Schedule::timeName($time['starts_at']);
    }

    /**
     * @param  array<string, mixed> $row
     * @return array{id: int, offering_id: int, day: string, starts_at: string, minutes: int, at_once: int, status: string, note: string, one_off: int}
     */
    private static function shape(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'offering_id' => (int) $row['offering_id'],
            'day'         => (string) $row['day'],
            'starts_at'   => (string) $row['starts_at'],
            'minutes'     => (int) $row['minutes'],
            'at_once'     => max(1, (int) $row['at_once']),
            'status'      => (string) $row['status'],
            'note'        => (string) $row['note'],
            'one_off'     => (int) $row['one_off'],
        ];
    }
}
