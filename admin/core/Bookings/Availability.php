<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Option;
use PDO;

/**
 * HOW MANY PEOPLE CAN STILL BOOK A TIME: one engine for the customer's Book
 * form, the checkout and staff, so the rule a customer is held to is the rule
 * staff see named when they book past it.
 *
 * ── GROUPS ──────────────────────────────────────────────────────────────────
 * Settings → Bookings says how bookings fill a time (`MODES`): each booking
 * its own group, as many groups at once as the time starts; everyone booked
 * at a time one shared group, up to the offering's most people; or one
 * booking for each offering at a time. A group is out from its start for its
 * minutes and the set gap after, its staff and kit with it.
 *
 * ── THE BUSIEST MOMENT ──────────────────────────────────────────────────────
 * What limits a new group is the busiest moment while it would be out, not
 * every group that touches its window: a 9:00 and a 12:30 that never overlap
 * never tie up two teams. The moments worth counting are the new group's start
 * and the start of each group out beside it. At that moment the groups out
 * must leave room under the time's own groups at once, and under the least of
 * those of the groups already out; and the people out, with the new party,
 * must fit the site's pool of people out at once (Settings → Bookings, or a
 * smaller pool a schedule change sets for a span of days; 0 is no limit).
 *
 * ── HELD AND LET GO ─────────────────────────────────────────────────────────
 * A booking holds its place while confirmed or requested, and while pending
 * only until its hold runs out (`Schedule::LIVE`): one left unpaid frees its
 * place by the clock, before any sweep tidies its status.
 */
final class Availability
{
    /** How bookings fill a time. */
    public const EACH   = 'each';
    public const SHARED = 'shared';
    public const ONE    = 'one';

    public const MODES = [
        self::EACH   => 'Each booking is its own group',
        self::SHARED => 'Everyone booked at a time is one group',
        self::ONE    => 'One booking for each offering at a time',
    ];

    /** How long before a start booking closes online, in minutes. */
    public const CLOSES = [120 => '2 hours before', 240 => '4 hours before', 1440 => 'A day before', 2880 => 'Two days before',
                           4320 => 'Three days before', 10080 => 'A week before'];

    /** Options keys, so Settings → Bookings and this class cannot disagree. */
    public const MODE_KEY   = 'booking_mode';
    public const GAP_KEY    = 'booking_gap_minutes';
    public const POOL_KEY   = 'booking_pool';
    public const CLOSES_KEY = 'booking_closes_minutes';
    public const HOLD_KEY   = 'booking_hold_minutes';

    /** The least a pending booking holds its place: Stripe's page lasts 30 minutes at least, and a card is never paid after its hold. */
    public const LEAST_HOLD = 35;

    public const MOST_GAP = 180;

    /** @var array{mode: string, gap: int, pool: int, closes: int, hold: int}|null read once a request */
    private static ?array $rules = null;

    /**
     * The rules as Settings → Bookings has them.
     *
     * @return array{mode: string, gap: int, pool: int, closes: int, hold: int}
     */
    public static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        $o = Option::getMany([self::MODE_KEY => self::EACH, self::GAP_KEY => '0', self::POOL_KEY => '0',
                              self::CLOSES_KEY => '1440', self::HOLD_KEY => (string) self::LEAST_HOLD]);
        $mode   = (string) $o[self::MODE_KEY];
        $closes = (int) $o[self::CLOSES_KEY];

        return self::$rules = [
            'mode'   => isset(self::MODES[$mode]) ? $mode : self::EACH,
            'gap'    => max(0, min(self::MOST_GAP, (int) $o[self::GAP_KEY])),
            'pool'   => max(0, (int) $o[self::POOL_KEY]),
            'closes' => isset(self::CLOSES[$closes]) ? $closes : 1440,
            'hold'   => max(self::LEAST_HOLD, (int) $o[self::HOLD_KEY]),
        ];
    }

    /**
     * The bookings holding a place on a day, each with its time.
     *
     * @return list<array{booking_id: int, time_id: int, offering_id: int, starts_at: string, minutes: int, at_once: int, party: int}>
     */
    public static function liveOn(string $day, ?int $except = null): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT b.id AS booking_id, b.time_id, b.offering_id, b.party, t.starts_at, t.minutes, t.at_once
               FROM bookings b JOIN booking_times t ON t.id = b.time_id
              WHERE t.day = ? AND t.status <> \'' . Request::STATUS . '\' AND ' . Schedule::LIVE . ($except !== null ? ' AND b.id <> ?' : '') . '
              ORDER BY t.starts_at, b.id'
        );
        $stmt->execute($except !== null ? [$day, $except] : [$day]);

        return array_map(static fn (array $r): array => [
            'booking_id'  => (int) $r['booking_id'],
            'time_id'     => (int) $r['time_id'],
            'offering_id' => (int) $r['offering_id'],
            'starts_at'   => (string) $r['starts_at'],
            'minutes'     => (int) $r['minutes'],
            'at_once'     => max(1, (int) $r['at_once']),
            'party'       => (int) $r['party'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Who is out around a time: the groups and people on it already, and at
     * the busiest moment while a new group on it would be out, the groups and
     * people out and the least groups at once among the groups out then.
     *
     * @param  array{id: int, day: string, starts_at: string, minutes: int, at_once: int} $time
     * @param  list<array<string, mixed>> $live from `liveOn()`, that day
     * @return array{groups_here: int, people_here: int, groups_out: int, people_out: int, least_at_once: int}
     */
    public static function load(array $time, array $live, int $gap, string $mode): array
    {
        $gap   *= 60;
        $start  = self::at($time['day'], $time['starts_at']);
        $end    = $start + max(0, $time['minutes']) * 60;

        // A GROUP IS A BOOKING, or where everyone at a time is one group,
        // everyone booked at that time.
        $groups = [];
        foreach ($live as $b) {
            $key = $mode === self::SHARED ? 't' . $b['time_id'] : 'b' . $b['booking_id'];
            $groups[$key] ??= ['time_id' => $b['time_id'], 'from' => self::at($time['day'], $b['starts_at']),
                               'minutes' => $b['minutes'], 'at_once' => $b['at_once'], 'people' => 0];
            $groups[$key]['people'] += $b['party'];
        }

        $here   = 0;
        $people = 0;
        $busy   = [];
        foreach ($groups as $g) {
            if ($g['time_id'] === $time['id']) {
                $here++;
                $people += $g['people'];
            }
            $until = $g['from'] + $g['minutes'] * 60 + $gap;
            if ($start < $until && $g['from'] < $end + $gap) {
                $busy[] = ['from' => $g['from'], 'until' => $until, 'people' => $g['people'], 'at_once' => $g['at_once']];
            }
        }

        $groupsOut = 0;
        $peopleOut = 0;
        foreach (array_merge([$start], array_column($busy, 'from')) as $moment) {
            if ($moment < $start || $moment >= $end + $gap) {
                continue;
            }
            $g = 0;
            $p = 0;
            foreach ($busy as $b) {
                if ($b['from'] <= $moment && $moment < $b['until']) {
                    $g++;
                    $p += $b['people'];
                }
            }
            $groupsOut = max($groupsOut, $g);
            $peopleOut = max($peopleOut, $p);
        }

        return ['groups_here' => $here, 'people_here' => $people, 'groups_out' => $groupsOut, 'people_out' => $peopleOut,
                'least_at_once' => $busy === [] ? PHP_INT_MAX : min(array_column($busy, 'at_once'))];
    }

    /**
     * How many people can still book a time, or 0 and why: 'taken' (one
     * booking for each offering at a time, and it has one), 'groups' (no
     * group can start then), 'people' (the pool, or the shared group, is full).
     *
     * @param  array{id: int, day: string, starts_at: string, minutes: int, at_once: int} $time
     * @param  list<array<string, mixed>> $live
     * @param  int $most the most people in one group that day
     * @param  int $pool the most people out at once that day, 0 for no limit
     * @return array{people: int, why: string}
     */
    public static function fits(array $time, array $live, string $mode, int $gap, int $most, int $pool): array
    {
        $l   = self::load($time, $live, $gap, $mode);
        $cap = static function (int $people) use ($pool, $l): array {
            if ($pool > 0) {
                $people = min($people, $pool - $l['people_out']);
            }

            return $people > 0 ? ['people' => $people, 'why' => ''] : ['people' => 0, 'why' => 'people'];
        };

        if ($l['groups_here'] > 0 && $mode === self::ONE) {
            return ['people' => 0, 'why' => 'taken'];
        }
        if ($l['groups_here'] > 0 && $mode === self::SHARED) {
            // JOINING THE GROUP ALREADY GOING takes no group of its own.
            return $cap($most - $l['people_here']);
        }
        if ($l['groups_out'] >= min(max(1, $time['at_once']), $l['least_at_once'])) {
            return ['people' => 0, 'why' => 'groups'];
        }

        return $cap($most);
    }

    /**
     * Every rule a party would break at a time, in words with the numbers,
     * so staff booking past them know exactly what they do (Book anyway): the
     * time closed or begun, another booking on it where each offering takes
     * one, no group free to start, more people than a group takes, more out
     * at once than the pool. [] when it fits. Booking online's closing is not
     * among them: staff book until a time starts.
     *
     * @param  array{id: int, day: string, starts_at: string, minutes: int, at_once: int, status: string, note: string} $time
     * @param  list<array<string, mixed>> $live that day's, the booking moved or restored left out
     * @return list<array{code: string, text: string}>
     */
    public static function broken(array $time, string $title, array $live, string $mode, int $gap, int $most, int $pool, int $party): array
    {
        $l   = self::load($time, $live, $gap, $mode);
        $at  = Schedule::timeName($time['starts_at']);
        $n   = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
        $out = [];
        // A REQUEST'S TIME (`Request`) holds no one else's places: only its day
        // gone and its party within the day's most are rules it can break.
        if ($time['status'] === Request::STATUS) {
            if ($time['day'] < Dates::today()) {
                $out[] = ['code' => 'past', 'text' => 'This day has gone.'];
            }
            if ($party > $most) {
                $out[] = ['code' => 'most', 'text' => $title . ' takes up to ' . $n($most, 'person', 'people') . ' in a group; this party is ' . $party . '.'];
            }

            return $out;
        }
        if ($time['status'] !== 'open') {
            $out[] = ['code' => 'closed', 'text' => 'This time is closed' . (trim($time['note']) !== '' ? ' (' . trim($time['note']) . ')' : '') . '.'];
        }
        $start = new \DateTimeImmutable($time['day'] . ' ' . $time['starts_at'], Dates::zone());
        if ($start <= new \DateTimeImmutable('now', Dates::zone())) {
            $out[] = ['code' => 'past', 'text' => 'This time has already started.'];
        }
        $joining = $l['groups_here'] > 0 && $mode === self::SHARED;
        if ($l['groups_here'] > 0 && $mode === self::ONE) {
            $out[] = ['code' => 'taken', 'text' => 'Another booking has ' . $title . ' at ' . $at . ', and each offering takes one booking at a time.'];
        }
        if (!$joining) {
            $own   = max(1, $time['at_once']);
            $limit = min($own, $l['least_at_once']);
            if ($l['groups_out'] >= $limit) {
                $out[] = ['code' => 'groups', 'text' => $n($l['groups_out'], 'group is', 'groups are') . ' out then already, and '
                    . ($limit === $own ? $at : 'a group out then') . ' is set for ' . $n($limit, 'group', 'groups') . ' at once. This would make '
                    . ($l['groups_out'] + 1) . '.'];
            }
        }
        $inGroup = $joining ? $l['people_here'] + $party : $party;
        if ($inGroup > $most) {
            $out[] = ['code' => 'most', 'text' => $title . ' takes up to ' . $n($most, 'person', 'people') . ' in a group; '
                . ($joining ? 'with this party it would have ' . $inGroup . '.' : 'this party is ' . $party . '.')];
        }
        if ($pool > 0 && $l['people_out'] + $party > $pool) {
            $out[] = ['code' => 'pool', 'text' => 'That puts ' . ($l['people_out'] + $party) . ' people out at once, and ' . $pool . ' can be out then.'];
        }

        return $out;
    }

    /** A day and a time of it as one moment, counted the same way for every time compared. */
    private static function at(string $day, string $time): int
    {
        return (int) strtotime($day . ' ' . $time . ' UTC');
    }

    /** When booking online closes for a time, as the site counts: its start less the rules' `closes`. */
    public static function closedOnline(string $day, string $time, int $closes): bool
    {
        $start = new \DateTimeImmutable($day . ' ' . $time, Dates::zone());

        return $start->modify('-' . $closes . ' minutes') <= new \DateTimeImmutable('now', Dates::zone());
    }
}
