<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Site\Words;

/**
 * AN OFFERING BOOKED BY REQUEST (its `booking_request_days` field): asked for
 * on a day, at least that many days ahead, and a morning or an afternoon,
 * with the party within its most; staff confirm it or decline it as any
 * request, from their email or Bookings → Bookings, and Move gives it one of
 * the offering's times when it has some.
 *
 * ── A REQUEST'S TIME STANDS IN FOR ONE ──────────────────────────────────────
 * Each is a booking of a time of its own, made when it is first asked for:
 * the offering, the day, and the part of the day as its start, 9:00:01 for a
 * morning and 13:00:01 for an afternoon, with status `request`. No scheduled
 * time has seconds, so `Schedule::timeName()` names it "morning" or
 * "afternoon" wherever a time is written. It is never offered as a time to
 * book (`Book::days()`), never counted against anyone's places
 * (`Availability::liveOn()`), and never touched by the schedule
 * (`Schedule::syncRows()`).
 */
final class Request
{
    public const STATUS = 'request';

    /** @var array<string, array{0: string}> part => its stand-in start; `partName()` says what it is called */
    public const PARTS = [
        'morning'   => ['09:00:01'],
        'afternoon' => ['13:00:01'],
    ];

    /** A part of the day's name, in the language of the page a visitor reads. */
    public static function partName(string $part): string
    {
        return Words::label('book_' . $part);
    }

    /** The part of the day a stand-in start is, or null for a time of the schedule's. */
    public static function partOf(string $startsAt): ?string
    {
        foreach (self::PARTS as $part => [$at]) {
            if ($startsAt === $at) {
                return $part;
            }
        }

        return null;
    }

    /** The earliest day an offering can be asked for. @param array{notice: int} $offering */
    public static function firstDay(array $offering): string
    {
        return (new \DateTimeImmutable(Dates::today(), Dates::zone()))->modify('+' . max(0, (int) $offering['notice']) . ' days')->format('Y-m-d');
    }

    /** The last day the Book form offers, as for times (`Book::AHEAD`). */
    public static function lastDay(): string
    {
        return (new \DateTimeImmutable(Dates::today(), Dates::zone()))->modify('+' . Book::AHEAD . ' days')->format('Y-m-d');
    }

    /** The most people a request for a day takes: the offering's most that day (`Schedule::mostOn()`). @param array{id: int, most: int} $offering */
    public static function most(array $offering, string $day): int
    {
        return Schedule::mostOn($day, (int) $offering['id'], (int) $offering['most']);
    }

    /**
     * Why a request cannot be made, or null: the offering takes requests and
     * is on the site, the day is a day no sooner than its notice and within
     * what the Book form offers, not closed for it (a closure of the whole
     * day, `Schedule::closureFor()`), the part is one of the two, the party is
     * from one to that day's most.
     *
     * @param array<string, mixed>|null $offering `Offering::find()`
     */
    public static function refused(?array $offering, string $day, string $part, int $party): ?string
    {
        if ($offering === null || empty($offering['requests']) || !Offering::isScheduled($offering)) {
            return Words::label('book_not_requested');
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($at === false || $at->format('Y-m-d') !== $day) {
            return Words::label('book_choose_day');
        }
        if ($day < self::firstDay($offering)) {
            return $offering['notice'] > 0
                ? Words::label('book_ahead' . ((int) $offering['notice'] === 1 ? '_one' : '_many'), ['title' => (string) $offering['title'], 'n' => (int) $offering['notice']])
                : Words::label('book_day_passed');
        }
        if ($day > self::lastDay()) {
            return Words::label('book_within', ['n' => Book::AHEAD]);
        }
        if (!isset(self::PARTS[$part])) {
            return Words::label('book_choose_part');
        }
        if (Schedule::closureFor($day, self::PARTS[$part][0], (int) $offering['id']) !== null) {
            return Words::label('book_closed', ['title' => (string) $offering['title'], 'day' => Schedule::dayName($day)]);
        }
        $most = self::most($offering, $day);
        if ($most < 1) {
            return Words::label('book_no_one', ['title' => (string) $offering['title'], 'day' => Schedule::dayName($day)]);
        }
        if ($party < 1 || $party > $most) {
            return Words::label('book_party_is' . ($most === 1 ? '_one' : '_many'), ['n' => $most]);
        }

        return null;
    }

    /**
     * The time a request for this day and part is a booking of: its own,
     * made the first time it is asked for, the same one after. Null when the
     * offering has a time of the schedule's at that start (none has seconds,
     * so it never does).
     *
     * @param array{id: int, minutes: int} $offering
     */
    public static function timeFor(array $offering, string $day, string $part): ?int
    {
        $start = self::PARTS[$part][0] ?? null;
        if ($start === null) {
            return null;
        }
        $db = Database::getInstance();
        $db->prepare('INSERT INTO booking_times (offering_id, day, starts_at, minutes, at_once, status, note, one_off)
                      VALUES (?, ?, ?, ?, 1, ?, ?, 0)
                      ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)')
            ->execute([(int) $offering['id'], $day, $start, max(1, (int) $offering['minutes']), self::STATUS, $part]);
        $id   = (int) $db->lastInsertId();
        $stmt = $db->prepare('SELECT status FROM booking_times WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetchColumn() === self::STATUS ? $id : null;
    }

    /**
     * Whether a basket has a request in it: it checks out as a request, paid
     * in person (`Rentals\Checkout::method()`).
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     */
    public static function inBasket(array $items): bool
    {
        foreach ($items as $line) {
            if (($line['time']['status'] ?? '') === self::STATUS) {
                return true;
            }
        }

        return false;
    }
}
