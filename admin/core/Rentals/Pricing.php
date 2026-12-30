<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Site\Words;

/**
 * WHAT A SPAN OF DAYS COSTS, from an item's own three rates.
 *
 * ── THE DAYS A SPAN IS CHARGED FOR (`days()`) ───────────────────────────────
 * A span runs from its pickup day to its return day, whole days in the site's
 * time zone, and is charged for every day from the pickup day through the
 * return day, both counted: back the same day is one day, out on Monday and
 * back on Thursday four, Monday to Sunday seven, a week. With closed days free
 * (Settings → Rentals), a day of the span the business is closed (Business
 * details' week) is not charged, and a span is never less than one. The
 * longest a rental may be is counted the same way.
 *
 * ── THE DAYS FROM ONE DAY TO ANOTHER (`daysBetween()`) ──────────────────────
 * Days late and a deposit's hold are measured from one day to the other, the
 * first counted and the last not: back the day after its return day is one
 * day late, and Monday to Sunday ends six days after its pickup, within a
 * card hold of six.
 *
 * ── THE RULE (Settings → Rentals) ───────────────────────────────────────────
 * `cheapest`, the default: the cheapest mix of whole months (28 days), whole
 * weeks and days that covers the span, so no part ever costs more than the
 * next rate up. Four days that would cost more than a week are a week. The
 * rates are the business's own, typed, and never derived from each other: one
 * that breaks a 4x or 10x pattern is still the rate. `daily`: every day at
 * the day rate. A weekly or monthly rate left empty is not offered; with no
 * day rate an item cannot be priced at all.
 *
 * Money is in minor units (`Commerce\Money`), as everywhere in the shop.
 */
final class Pricing
{
    public const MONTH_DAYS = 28;
    public const WEEK_DAYS  = 7;

    /** The rules a site can price a span by, by key, with their words. */
    public const RULES = [
        'cheapest' => 'The cheapest mix of months (28 days), weeks and days',
        'daily'    => 'Every day at the day rate',
    ];

    /** Day names as Business details keeps its week (`Site\Business`), Monday first. */
    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * The days a span is charged for: the pickup day through the return day.
     *
     * @param string       $pickup     Y-m-d
     * @param string       $return     Y-m-d, on or after the pickup
     * @param list<string> $closedDays weekdays not charged (`monday`…), [] to charge every day
     */
    public static function days(string $pickup, string $return, array $closedDays = []): int
    {
        return self::count($pickup, $return, $closedDays, true);
    }

    /**
     * The days from one day to a later one, the first counted and the last
     * not: from a return day to the day it came back is the days late, and
     * from a pickup day to its return day is how long a card hold must last.
     *
     * @param string       $from       Y-m-d
     * @param string       $to         Y-m-d, on or after $from
     * @param list<string> $closedDays weekdays not counted (`monday`…), [] to count every day
     */
    public static function daysBetween(string $from, string $to, array $closedDays = []): int
    {
        return self::count($from, $to, $closedDays, false);
    }

    /** @param list<string> $closedDays */
    private static function count(string $first, string $last, array $closedDays, bool $lastCounted): int
    {
        $from = self::day($first);
        $to   = self::day($last);
        if ($from === null || $to === null || $to < $from) {
            return 0;
        }

        $days = 0;
        for ($at = $from; $lastCounted ? $at <= $to : $at < $to; $at = $at->modify('+1 day')) {
            if (!in_array(self::WEEKDAYS[(int) $at->format('N') - 1], $closedDays, true)) {
                $days++;
            }
        }

        return max(1, $days);
    }

    /**
     * What `$days` cost from these rates, and how: the parts the fee is made
     * of, largest first, each with its count and rate. Null when the item has
     * no day rate, or the span no days.
     *
     * @param array{day?: ?int, week?: ?int, month?: ?int} $rates minor units; null or absent when the item has none
     * @return array{fee: int, days: int, parts: list<array{unit: string, count: int, rate: int, amount: int}>}|null
     */
    public static function quote(int $days, array $rates, string $rule = 'cheapest'): ?array
    {
        $day   = self::rate($rates['day'] ?? null);
        $week  = self::rate($rates['week'] ?? null);
        $month = self::rate($rates['month'] ?? null);
        if ($day === null || $days < 1) {
            return null;
        }

        if ($rule === 'daily') {
            return ['fee' => $days * $day, 'days' => $days, 'parts' => [self::part('day', $days, $day)]];
        }

        // EVERY MIX THAT COVERS THE SPAN, months then weeks then days; the
        // cheapest wins. A tie goes to the mix that covers exactly the span,
        // then to the one with fewer parts, so the renter reads "4 days", not a
        // week they did not ask for, when the two cost the same.
        $best = null;
        $maxMonths = $month !== null ? intdiv($days + self::MONTH_DAYS - 1, self::MONTH_DAYS) : 0;
        for ($m = 0; $m <= $maxMonths; $m++) {
            $rest     = max(0, $days - $m * self::MONTH_DAYS);
            $maxWeeks = $week !== null ? intdiv($rest + self::WEEK_DAYS - 1, self::WEEK_DAYS) : 0;
            for ($w = 0; $w <= $maxWeeks; $w++) {
                $d       = max(0, $rest - $w * self::WEEK_DAYS);
                $fee     = $m * (int) $month + $w * (int) $week + $d * $day;
                $over    = $m * self::MONTH_DAYS + $w * self::WEEK_DAYS + $d - $days;
                $parts   = ($m > 0 ? 1 : 0) + ($w > 0 ? 1 : 0) + ($d > 0 ? 1 : 0);
                $rank    = [$fee, $over, $parts];
                if ($best === null || $rank < $best['rank']) {
                    $best = ['rank' => $rank, 'mix' => [$m, $w, $d]];
                }
            }
        }

        [$m, $w, $d] = $best['mix'];
        $parts = [];
        if ($m > 0) {
            $parts[] = self::part('month', $m, (int) $month);
        }
        if ($w > 0) {
            $parts[] = self::part('week', $w, (int) $week);
        }
        if ($d > 0) {
            $parts[] = self::part('day', $d, $day);
        }

        return ['fee' => $best['rank'][0], 'days' => $days, 'parts' => $parts];
    }

    /**
     * How a fee was made, in words: "1 week and 2 days".
     *
     * @param list<array{unit: string, count: int}> $parts
     */
    public static function describe(array $parts): string
    {
        return Words::listed(array_values(array_map(static fn (array $p): string => self::inUnits($p['unit'], $p['count']), $parts)));
    }

    /** So many days, weeks or months: "2 days". */
    public static function inUnits(string $unit, int $n): string
    {
        return Words::label('rent_' . $unit . 's' . ($n === 1 ? '_one' : '_many'), ['n' => $n]);
    }

    /** @return array{unit: string, count: int, rate: int, amount: int} */
    private static function part(string $unit, int $count, int $rate): array
    {
        return ['unit' => $unit, 'count' => $count, 'rate' => $rate, 'amount' => $count * $rate];
    }

    private static function rate(mixed $minor): ?int
    {
        return is_int($minor) && $minor >= 0 ? $minor : null;
    }

    private static function day(string $ymd): ?\DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));

        return $at !== false && $at->format('Y-m-d') === $ymd ? $at : null;
    }
}
