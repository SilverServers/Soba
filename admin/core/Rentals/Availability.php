<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Site\Business;
use Cms\Site\Words;
use PDO;

/**
 * WHICH OF AN ITEM'S UNITS ARE FREE FOR A SPAN OF DAYS, and why a span cannot
 * be rented: one rule for the item's page, its quote, the basket, the checkout
 * and staff, so what a renter is told is what the checkout holds them to.
 *
 * ── A UNIT IS TAKEN FROM ITS PICKUP DAY THROUGH ITS RETURN DAY ──────────────
 * and then the turnaround gap (Settings → Rentals). A span takes the days
 * from its pickup through its return and the gap after it, and a unit is free
 * for it when nothing else takes any of those days: no confirmed rental and
 * none checked out, no request waiting on staff, no basket being paid for on
 * Stripe's page while its hold lasts (`held_until`, UTC), and no span out of
 * service (`rental_outages`). A unit that came back is taken through the day
 * it came back; one checked out and overdue, through today, until it is in.
 *
 * ── PICKUP AND RETURN ON OPEN DAYS ──────────────────────────────────────────
 * Unless the site lets them be any day, a span starts and ends on days
 * Business details says the business opens, or opens by appointment; a site
 * that has set no hours at all opens every day.
 */
final class Availability
{
    /** The statuses that take a unit (and `pending` only while its hold lasts). */
    public const TAKING = ['pending', 'requested', 'confirmed', 'out'];

    /** How far past the day asked for `nextFree()` looks for a pickup, in days: a year. */
    public const AHEAD = 365;

    /**
     * The ids of the item's units in service that are free for the span, in
     * their order. `$except` is a rental whose own units count as free (a
     * change to it).
     *
     * @return list<int>
     */
    public static function freeUnits(int $postId, string $pickup, string $return, ?int $except = null): array
    {
        $taken = self::takenUnits([$postId], $pickup, $return, $except);

        return array_values(array_filter(self::inService($postId), static fn (int $id): bool => !isset($taken[$id])));
    }

    /** The item's units in service, in their order. @return list<int> */
    private static function inService(int $postId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT id FROM rental_units WHERE post_id = ? AND retired_at IS NULL ORDER BY position, id');
        $stmt->execute([$postId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** How many of the item's units are free for the span. */
    public static function free(int $postId, string $pickup, string $return, ?int $except = null): int
    {
        return count(self::freeUnits($postId, $pickup, $return, $except));
    }

    /**
     * THE FIRST DAYS AN ITEM IS FREE for a rental of `$days`, the pickup and
     * return days both counted, picked up on `$from` or later: the first span
     * of that length the basket would take that many of it for, its pickup
     * looked for a year ahead. Null when there is none: fewer units than
     * asked for, too many of them taken all that time, or a rental longer
     * than the site takes. `words` says the days in a sentence.
     *
     * @param array<string, mixed> $item `Item::find()`
     * @return array{pickup: string, return: string, words: string}|null
     */
    public static function nextFree(array $item, int $days, string $from, int $quantity = 1): ?array
    {
        if ($days < 1 || $days > Settings::mostDays() || !self::isDay($from) || self::notOffered($item, $quantity) !== null) {
            return null;
        }
        $id    = (int) $item['id'];
        $units = self::inService($id);
        $from  = max($from, Dates::today());
        $gap   = Settings::gapDays();
        // READ ONCE for every day looked at.
        $taken = count($units) < $quantity ? [] : self::takings([$id], $from, null);
        for ($ahead = 0; $ahead <= self::AHEAD && count($units) >= $quantity; $ahead++) {
            $pickup = self::plusDays($from, $ahead);
            $return = self::plusDays($pickup, $days - 1);
            if (self::spanRefused($pickup, $return) !== null) {
                continue;
            }
            $last = self::plusDays($return, $gap);
            $free = array_filter($units, static fn (int $unit): bool => !self::meets($taken[$unit] ?? [], $pickup, $last));
            if (count($free) >= $quantity) {
                [$first, $final] = Times::days($pickup, $return);

                return ['pickup' => $pickup, 'return' => $return,
                    'words' => Words::label('rent_next' . ($pickup === $return ? '_day' : '') . ($quantity > 1 ? '_many' : ''),
                        ['n' => $quantity, 'day' => $first, 'from' => $first, 'to' => $final])];
            }
        }

        return null;
    }

    /**
     * THE DAYS TO OFFER INSTEAD of a span refused because the item's units are
     * taken: `nextFree()` for as many days, from the pickup asked for. Null
     * for a span that can be rented, and for one refused for any other reason.
     *
     * @param array<string, mixed>|null $item `Item::find()`
     * @return array{pickup: string, return: string, words: string}|null
     */
    public static function instead(?array $item, string $pickup, string $return, int $quantity = 1): ?array
    {
        return self::spanRefused($pickup, $return) !== null || self::notOffered($item, $quantity) !== null
            || self::free((int) $item['id'], $pickup, $return) >= $quantity
            ? null : self::nextFree($item, Pricing::days($pickup, $return), $pickup, $quantity);
    }

    /**
     * THE DAYS A PAGE'S ADDRESS ASKS FOR (`?pickup=2026-12-06&return=2026-12-09`,
     * and `quantity` for more than one), or null when it names none, or one
     * that is not a day.
     *
     * @return array{pickup: string, return: string, quantity: int}|null
     */
    public static function asked(): ?array
    {
        $read   = static fn (string $what): string => is_string($_GET[$what] ?? null) ? trim($_GET[$what]) : '';
        $pickup = $read('pickup');
        $return = $read('return');

        return self::isDay($pickup) && self::isDay($return)
            ? ['pickup' => $pickup, 'return' => $return, 'quantity' => max(1, min(Basket::MOST, (int) $read('quantity')))] : null;
    }

    /**
     * AN ARCHIVE OR CATEGORY PAGE ASKED FOR A SPAN (`?pickup=…&return=…`):
     * how many units of each item rented by the day it lists are free then,
     * for a theme to mark or filter them (`$rentalSpan`); null when the page
     * was asked for no span, the span cannot be rented, or it lists no such
     * item. How many, never which.
     *
     * @param list<array<string, mixed>> $posts the page's entries
     * @return array{pickup: string, return: string, words: string, free: array<int, int>}|null
     */
    public static function spanFor(array $posts): ?array
    {
        $asked = self::asked();
        if ($asked === null || self::spanRefused($asked['pickup'], $asked['return']) !== null) {
            return null;
        }
        ['pickup' => $pickup, 'return' => $return] = $asked;
        $ids = [];
        foreach ($posts as $post) {
            if (Item::isType((string) ($post['post_type'] ?? ''))) {
                $ids[] = (int) $post['id'];
            }
        }

        return $ids === [] ? null : ['pickup' => $pickup, 'return' => $return, 'words' => Basket::spanWords($pickup, $return),
            'free' => self::freeFor($ids, $pickup, $return)];
    }

    /**
     * How many units of each item are free for the span, by item id: an
     * archive told a span marks or filters its items by it.
     *
     * @param list<int> $postIds
     * @return array<int, int>
     */
    public static function freeFor(array $postIds, string $pickup, string $return): array
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($postIds === []) {
            return [];
        }
        $taken = self::takenUnits($postIds, $pickup, $return, null);
        $marks = implode(',', array_fill(0, count($postIds), '?'));
        $stmt  = Database::getInstance()->prepare("SELECT id, post_id FROM rental_units WHERE post_id IN ($marks) AND retired_at IS NULL");
        $stmt->execute($postIds);
        $free = array_fill_keys($postIds, 0);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $unit) {
            if (!isset($taken[(int) $unit['id']])) {
                $free[(int) $unit['post_id']]++;
            }
        }

        return $free;
    }

    /**
     * The units of these items something takes on a day of the span or its
     * gap, by unit id.
     *
     * @param list<int> $postIds
     * @return array<int, true>
     */
    private static function takenUnits(array $postIds, string $pickup, string $return, ?int $except): array
    {
        // THE DAYS THE SPAN TAKES: its pickup through its return and the gap.
        $last = self::plusDays($return, Settings::gapDays());

        return array_map(static fn (): bool => true,
            array_filter(self::takings($postIds, $pickup, $except), static fn (array $spans): bool => self::meets($spans, $pickup, $last)));
    }

    /**
     * Whether any of these meets the days from one to another, both counted.
     *
     * @param list<array{0: string, 1: string}> $spans
     */
    private static function meets(array $spans, string $first, string $last): bool
    {
        foreach ($spans as [$from, $until]) {
            if ($first <= $until && $last >= $from) {
                return true;
            }
        }

        return false;
    }

    /**
     * WHAT TAKES THESE ITEMS' UNITS, by unit id: the first and last day of
     * each, a rental's last after its turnaround. What was over before `$from`
     * is left out.
     *
     * @param list<int> $postIds
     * @return array<int, list<array{0: string, 1: string}>>
     */
    private static function takings(array $postIds, string $from, ?int $except): array
    {
        $gap   = Settings::gapDays();
        $today = Dates::today();
        $marks = implode(',', array_fill(0, count($postIds), '?'));
        $pdo   = Database::getInstance();

        // A RENTAL TAKES A UNIT from its line's pickup through the day it is
        // back (its return day while it is not; today while it is out and
        // overdue), and then the gap.
        $stmt = $pdo->prepare(
            "SELECT lu.unit_id, l.pickup_on, l.return_on, lu.back_at, r.status
             FROM rental_line_units lu
             JOIN rental_lines l ON l.id = lu.line_id
             JOIN rentals r ON r.id = l.rental_id
             JOIN rental_units u ON u.id = lu.unit_id
             WHERE u.post_id IN ($marks)
               AND r.status IN ('pending', 'requested', 'confirmed', 'out')
               AND (r.status <> 'pending' OR r.held_until > UTC_TIMESTAMP())"
            . ($except !== null ? ' AND r.id <> ' . (int) $except : '')
        );
        $stmt->execute($postIds);
        $taken = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $until = (string) $row['return_on'];
            if ($row['back_at'] !== null) {
                $until = substr((string) $row['back_at'], 0, 10);
            } elseif ($row['status'] === 'out' && $today > $until) {
                $until = $today;
            }
            $until = self::plusDays($until, $gap);
            if ($until >= $from) {
                $taken[(int) $row['unit_id']][] = [(string) $row['pickup_on'], $until];
            }
        }

        // OUT OF SERVICE, the days themselves.
        $stmt = $pdo->prepare(
            "SELECT o.unit_id, o.starts_on, o.ends_on FROM rental_outages o JOIN rental_units u ON u.id = o.unit_id
             WHERE u.post_id IN ($marks) AND o.ends_on >= ?"
        );
        $stmt->execute([...$postIds, $from]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $taken[(int) $row['unit_id']][] = [(string) $row['starts_on'], (string) $row['ends_on']];
        }

        return $taken;
    }

    /**
     * WHY THIS SPAN CANNOT BE RENTED ONLINE, in words, or null: a day that is
     * not one, a pickup in the past, a return before it, longer than the
     * longest, or a day the business does not open; then the item's own
     * reasons (not on the site, no day rate, booked out).
     *
     * @param array{id: int, title: string, status: string, rates: array{day: ?int}}|null $item
     */
    public static function refused(?array $item, string $pickup, string $return, int $quantity = 1): ?string
    {
        $why = self::spanRefused($pickup, $return) ?? self::notOffered($item, $quantity);
        if ($why !== null) {
            return $why;
        }
        $free = self::free($item['id'], $pickup, $return);
        if ($free < $quantity) {
            return $free === 0
                ? Words::label('rent_taken', ['title' => (string) $item['title']])
                : Words::label('rent_only' . ($free === 1 ? '_one' : '_many'), ['title' => (string) $item['title'], 'n' => $free]);
        }

        return null;
    }

    /**
     * Why the item cannot be rented online whatever the days, or null.
     *
     * @param array<string, mixed>|null $item
     */
    private static function notOffered(?array $item, int $quantity): ?string
    {
        if ($item === null || !in_array($item['status'], ['published', \Cms\Models\Post::UNLISTED], true)) {
            return Words::label('rent_not_here');
        }
        if ($item['rates']['day'] === null) {
            return Words::label('rent_no_rate', ['title' => (string) $item['title']]);
        }

        return $quantity < 1 ? Words::label('rent_at_least_one') : null;
    }

    /** What is wrong with the span itself, or null. */
    public static function spanRefused(string $pickup, string $return): ?string
    {
        if (!self::isDay($pickup) || !self::isDay($return)) {
            return Words::label('rent_choose_days');
        }
        if ($pickup < Dates::today()) {
            return Words::label('rent_passed');
        }
        if ($return < $pickup) {
            return Words::label('rent_backwards');
        }
        if (Pricing::days($pickup, $return) > Settings::mostDays()) {
            return Words::label('rent_most_days', ['n' => Settings::mostDays()]);
        }
        if (Settings::openDaysOnly()) {
            foreach (['pickup' => $pickup, 'return' => $return] as $what => $day) {
                if (!self::opensOn($day)) {
                    return Words::label('rent_closed_' . $what, ['day' => self::dayName($day)]);
                }
            }
        }

        return null;
    }

    /**
     * WHETHER THE BUSINESS OPENS ON A DAY, by Business details' week: open
     * hours or by appointment. With no hours set at all, every day.
     */
    public static function opensOn(string $day): bool
    {
        $week = (array) (Business::get()['hours']['week'] ?? []);
        if (array_filter($week, static fn ($d): bool => $d !== null && $d !== []) === []) {
            return true;
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $at !== false && ($week[strtolower($at->format('l'))] ?? null) !== null;
    }

    /**
     * THE HOURS A PICKUP'S TIME KEEPS TO on a day: the opening and closing
     * Business details gives that weekday. Null when any time will do: a day
     * open by appointment, a day with no hours (a pickup then when Settings →
     * Rentals takes any day), or no hours set at all.
     *
     * @return array{opens: string, closes: string}|null each 'HH:MM'
     */
    public static function hoursOn(string $day): ?array
    {
        $at   = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        $span = $at !== false ? (((array) (Business::get()['hours']['week'] ?? []))[strtolower($at->format('l'))] ?? null) : null;

        return is_array($span) && empty($span['appointment']) && (string) ($span['opens'] ?? '') !== '' && (string) ($span['closes'] ?? '') !== ''
            ? ['opens' => substr((string) $span['opens'], 0, 5), 'closes' => substr((string) $span['closes'], 0, 5)]
            : null;
    }

    /** Whether Business details has the business open by appointment on a day. */
    public static function byAppointment(string $day): bool
    {
        $at   = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        $span = $at !== false ? (((array) (Business::get()['hours']['week'] ?? []))[strtolower($at->format('l'))] ?? null) : null;

        return is_array($span) && !empty($span['appointment']);
    }

    /**
     * What is wrong with a pickup's time on its day, or null: a time of day,
     * from the day's opening to its closing (`hoursOn()`); midnight closes the
     * day it opened.
     */
    public static function pickupTimeProblem(string $day, string $typed): ?string
    {
        $time = \Cms\Bookings\Schedule::time($typed);
        if ($time === null) {
            return Words::label('rent_time_missing');
        }
        $hours = self::hoursOn($day);
        if ($hours !== null) {
            $at     = substr($time, 0, 5);
            $closes = $hours['closes'] === '00:00' ? '24:00' : $hours['closes'];
            if (strcmp($at, $hours['opens']) < 0 || strcmp($at, $closes) > 0) {
                return Words::label('rent_time_closed', ['opens' => self::timeName($hours['opens']), 'closes' => self::timeName($hours['closes']),
                    'day' => self::dayName($day)]);
            }
        }

        return null;
    }

    /** A time of day as the site writes times (Settings → General). */
    public static function timeName(string $time): string
    {
        return \Cms\Bookings\Schedule::timeName($time);
    }

    /** The weekdays the business keeps closed, for a span with closed days free (`Pricing::days()`). @return list<string> */
    public static function closedDays(): array
    {
        $week = (array) (Business::get()['hours']['week'] ?? []);
        if (array_filter($week, static fn ($d): bool => $d !== null && $d !== []) === []) {
            return [];
        }

        return array_values(array_map('strval', array_keys(array_filter($week, static fn ($d): bool => $d === null || $d === []))));
    }

    public static function isDay(string $day): bool
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $at !== false && $at->format('Y-m-d') === $day;
    }

    public static function plusDays(string $day, int $days): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $at === false ? $day : $at->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    private static function dayName(string $day): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $at === false ? $day : Words::dayWords($at, false, true);
    }
}
