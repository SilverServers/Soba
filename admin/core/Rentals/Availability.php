<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Site\Business;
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
        $stmt  = Database::getInstance()->prepare('SELECT id FROM rental_units WHERE post_id = ? AND retired_at IS NULL ORDER BY position, id');
        $stmt->execute([$postId]);

        return array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), static fn (int $id): bool => !isset($taken[$id])));
    }

    /** How many of the item's units are free for the span. */
    public static function free(int $postId, string $pickup, string $return, ?int $except = null): int
    {
        return count(self::freeUnits($postId, $pickup, $return, $except));
    }

    /**
     * How many units of each item are free for the span, by item id: an
     * archive told a span marks or filters its items by it.
     *
     * @param list<int> $postIds
     * @return array<int, int>
     */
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
        $pickup = is_string($_GET['pickup'] ?? null) ? trim($_GET['pickup']) : '';
        $return = is_string($_GET['return'] ?? null) ? trim($_GET['return']) : '';
        if ($pickup === '' || $return === '' || self::spanRefused($pickup, $return) !== null) {
            return null;
        }
        $ids = [];
        foreach ($posts as $post) {
            if (Item::isType((string) ($post['post_type'] ?? ''))) {
                $ids[] = (int) $post['id'];
            }
        }

        return $ids === [] ? null : ['pickup' => $pickup, 'return' => $return, 'words' => Basket::spanWords($pickup, $return),
            'free' => self::freeFor($ids, $pickup, $return)];
    }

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
        $gap   = Settings::gapDays();
        $today = Dates::today();
        // THE DAYS THE SPAN TAKES: its pickup through its return and the gap.
        $last  = self::plusDays($return, $gap);
        $marks = implode(',', array_fill(0, count($postIds), '?'));
        $pdo   = Database::getInstance();

        // A RENTAL TAKES A UNIT from its line's pickup through the day it is
        // back (its return day while it is not; today while it is out and
        // overdue), and then the gap: a span starting on or before that last
        // day, and ending (with its own gap) on or after the pickup, meets it.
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
            if ($pickup <= self::plusDays($until, $gap) && $last >= (string) $row['pickup_on']) {
                $taken[(int) $row['unit_id']] = true;
            }
        }

        // OUT OF SERVICE on a day the span takes.
        $stmt = $pdo->prepare(
            "SELECT o.unit_id FROM rental_outages o JOIN rental_units u ON u.id = o.unit_id
             WHERE u.post_id IN ($marks) AND o.starts_on <= ? AND o.ends_on >= ?"
        );
        $stmt->execute([...$postIds, $last, $pickup]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $unitId) {
            $taken[(int) $unitId] = true;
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
        $span = self::spanRefused($pickup, $return);
        if ($span !== null) {
            return $span;
        }
        if ($item === null || !in_array($item['status'], ['published', \Cms\Models\Post::UNLISTED], true)) {
            return 'That item is not on the site.';
        }
        if ($item['rates']['day'] === null) {
            return $item['title'] . ' has no day rate yet, so it cannot be rented online.';
        }
        if ($quantity < 1) {
            return 'Rent at least one.';
        }
        $free = self::free($item['id'], $pickup, $return);
        if ($free < $quantity) {
            return $free === 0
                ? $item['title'] . ' is booked for those days.'
                : 'Only ' . $free . ' of ' . $item['title'] . ' ' . ($free === 1 ? 'is' : 'are') . ' free for those days.';
        }

        return null;
    }

    /** What is wrong with the span itself, or null. */
    public static function spanRefused(string $pickup, string $return): ?string
    {
        if (!self::isDay($pickup) || !self::isDay($return)) {
            return 'Choose a pickup day and a return day.';
        }
        if ($pickup < Dates::today()) {
            return 'The pickup day has passed.';
        }
        if ($return < $pickup) {
            return 'The return day is before the pickup day.';
        }
        if (Pricing::days($pickup, $return) > Settings::mostDays()) {
            return 'A rental online is at most ' . Settings::mostDays() . ' days.';
        }
        if (Settings::openDaysOnly()) {
            foreach (['pickup' => $pickup, 'return' => $return] as $what => $day) {
                if (!self::opensOn($day)) {
                    return 'We are closed on ' . self::dayName($day) . ', so the ' . $what . ' cannot be then.';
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

    /**
     * What is wrong with a pickup's time on its day, or null: a time of day,
     * from the day's opening to its closing (`hoursOn()`); midnight closes the
     * day it opened.
     */
    public static function pickupTimeProblem(string $day, string $typed): ?string
    {
        $time = \Cms\Bookings\Schedule::time($typed);
        if ($time === null) {
            return 'Give the time you will pick up.';
        }
        $hours = self::hoursOn($day);
        if ($hours !== null) {
            $at     = substr($time, 0, 5);
            $closes = $hours['closes'] === '00:00' ? '24:00' : $hours['closes'];
            if (strcmp($at, $hours['opens']) < 0 || strcmp($at, $closes) > 0) {
                return 'We are open from ' . self::timeName($hours['opens']) . ' to ' . self::timeName($hours['closes'])
                    . ' on ' . self::dayName($day) . ': choose a time then.';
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

        return $at === false ? $day : $at->format('l, F j');
    }
}
