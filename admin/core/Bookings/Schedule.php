<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Option;
use Cms\Site\Words;
use PDO;

/**
 * WHEN THINGS RUN, AND THE TIMES THAT MAKES (`booking_times`, migration 157).
 *
 * ── SEASONS, AND CHANGES OVER THEM ──────────────────────────────────────────
 * A season is a span of dates, the weekdays in it, and the times each of those
 * days starts something, each with how many groups can start at once. Seasons
 * never overlap. A change covers a span of days too: `times` runs those days
 * at its own times, on its own weekdays or the season's, inside a season, the
 * change over the fewest days winning where two cover one day, as one day's
 * change inside a summer's does; `closed` closes every time on those days, or
 * some of their times, or one offering's, and says why; `pool` lets fewer
 * people out at once across the site than Settings → Bookings does, and
 * `most` lets fewer into a group of one offering, or of every one, than
 * its own most (`poolOn()`, `mostOn()`), the smallest winning.
 *
 * ── THE TIMES, KEPT IN STEP ─────────────────────────────────────────────────
 * Each offering on the site (`Offering::scheduled()`) has a time at each of a
 * day's times. `apply()` runs an edit to the schedule and then keeps the
 * times in step in the same transaction, every time from today on locked
 * first, so a booking being written finishes before the schedule is read and
 * a second save waits for the first. A wanted time that is missing is added;
 * one that is there is changed to match (its length, its groups at once,
 * opened, or closed with its reason); one no longer wanted is deleted when
 * nobody has ever booked it. A time anyone has booked is never moved or
 * deleted: it is closed, and its note says why. A one-off time staff added
 * is theirs: it goes only when nobody booked it and its offering is off the
 * site, and a closed day closes it too. With `$dryRun` all of it is rolled
 * back, and what it would have done is the preview.
 */
final class Schedule
{
    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public const KINDS = ['closed' => 'Closed', 'times' => 'Other times', 'pool' => 'Fewer people out', 'most' => 'Smaller groups'];

    /** The kinds that change no time, only how many people a time takes: they carry an amount. */
    public const COUNTED = ['pool', 'most'];

    /** The most groups one time can start at once, and the most times in a day. */
    public const MOST_AT_ONCE = 20;
    public const MOST_TIMES   = 24;

    /** How far ahead a season or a change may end, in days from today. */
    public const AHEAD = 730;

    /** Why a booked time the schedule no longer wants is closed. */
    public const OFF_SCHEDULE = 'No longer on the schedule';
    public const OFFERING_OFF = 'Its offering is not on the site';

    /** A closed time with no reason given. */
    public const CLOSED = 'Closed';

    /** The offerings as the times were last kept in step with them (`inStep()`). */
    private const SEEN = 'booking_offerings_seen';

    /**
     * A booking that holds its place: confirmed, requested, or pending while
     * its hold lasts. `held_until` is a moment, kept in UTC.
     */
    public const LIVE = "(b.status IN ('confirmed', 'requested') OR (b.status = 'pending' AND b.held_until > UTC_TIMESTAMP()))";

    /** @var array{seasons: list<array<string, mixed>>, changes: list<array<string, mixed>>}|null */
    private static ?array $loaded = null;

    // ── Reading ──────────────────────────────────────────────────────────────

    /**
     * Every season, by its first day, each with its weekdays and its times
     * ('HH:MM:SS' => groups at once).
     *
     * @return list<array{id: int, opens_on: string, closes_on: string, weekdays: list<int>, times: array<string, int>}>
     */
    public static function seasons(): array
    {
        return self::load()['seasons'];
    }

    /**
     * Every change, by its first day.
     *
     * @return list<array{id: int, kind: string, starts_on: string, ends_on: string, weekdays: list<int>, offering_id: int|null, reason: string, times: array<string, int>}>
     */
    public static function changes(): array
    {
        return self::load()['changes'];
    }

    /** @return array<string, mixed>|null */
    public static function season(int $id): ?array
    {
        foreach (self::seasons() as $season) {
            if ($season['id'] === $id) {
                return $season;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function change(int $id): ?array
    {
        foreach (self::changes() as $change) {
            if ($change['id'] === $id) {
                return $change;
            }
        }

        return null;
    }

    /**
     * The one-off times staff added, from a day on, with their offering's
     * title and whether anyone has booked each.
     *
     * @return list<array<string, mixed>>
     */
    public static function oneOffs(string $from): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT t.*, p.title, (SELECT COUNT(*) FROM bookings b WHERE b.time_id = t.id) AS booked
               FROM booking_times t JOIN posts p ON p.id = t.offering_id
              WHERE t.one_off = 1 AND t.day >= ? ORDER BY t.day, t.starts_at, p.title'
        );
        $stmt->execute([$from]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ── A day's plan ─────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null the season a day is in */
    public static function seasonOn(string $day): ?array
    {
        foreach (self::seasons() as $season) {
            if ($season['opens_on'] <= $day && $season['closes_on'] >= $day) {
                return $season;
            }
        }

        return null;
    }

    /**
     * The `times` change in force on a day: of those covering it, the one
     * over the fewest days, and the newest of those.
     *
     * @return array<string, mixed>|null
     */
    public static function timesChangeOn(string $day): ?array
    {
        $best = null;
        foreach (self::changes() as $change) {
            if ($change['kind'] !== 'times' || $change['starts_on'] > $day || $change['ends_on'] < $day) {
                continue;
            }
            $span = self::span($change['starts_on'], $change['ends_on']);
            if ($best === null || $span < $best[0] || ($span === $best[0] && $change['id'] > $best[1]['id'])) {
                $best = [$span, $change];
            }
        }

        return $best[1] ?? null;
    }

    /**
     * The `closed` changes covering a day, on its weekday.
     *
     * @return list<array<string, mixed>>
     */
    public static function closuresOn(string $day): array
    {
        $weekday = self::weekday($day);

        return array_values(array_filter(self::changes(), static fn (array $c): bool => $c['kind'] === 'closed'
            && $c['starts_on'] <= $day && $c['ends_on'] >= $day
            && ($c['weekdays'] === [] || in_array($weekday, $c['weekdays'], true))));
    }

    /** @return array<string, mixed>|null the closed change that closes this offering's time, if one does */
    public static function closureFor(string $day, string $time, int $offeringId): ?array
    {
        foreach (self::closuresOn($day) as $change) {
            if (($change['times'] === [] || isset($change['times'][$time]))
                && ($change['offering_id'] === null || $change['offering_id'] === $offeringId)) {
                return $change;
            }
        }

        return null;
    }

    /**
     * The most people out at once on a day: the smallest `pool` change
     * covering it, else `$usual` (Settings → Bookings); 0 is no limit.
     */
    public static function poolOn(string $day, int $usual): int
    {
        $least = null;
        foreach (self::countedOn($day, 'pool') as $change) {
            $least = min($least ?? PHP_INT_MAX, (int) $change['amount']);
        }

        return $least !== null ? ($usual > 0 ? min($usual, $least) : $least) : $usual;
    }

    /**
     * The most people in one group of an offering on a day: its own, or the
     * smallest `most` change covering the day for it or every offering.
     */
    public static function mostOn(string $day, int $offeringId, int $own): int
    {
        $most = $own;
        foreach (self::countedOn($day, 'most') as $change) {
            if ($change['offering_id'] === null || $change['offering_id'] === $offeringId) {
                $most = min($most, (int) $change['amount']);
            }
        }

        return $most;
    }

    /** @return list<array<string, mixed>> the changes of a counted kind covering a day, on its weekday */
    private static function countedOn(string $day, string $kind): array
    {
        $weekday = self::weekday($day);

        return array_values(array_filter(self::changes(), static fn (array $c): bool => $c['kind'] === $kind
            && $c['starts_on'] <= $day && $c['ends_on'] >= $day
            && ($c['weekdays'] === [] || in_array($weekday, $c['weekdays'], true))));
    }

    /**
     * What the schedule says of one day: its season, the change to its times
     * in force, whether it runs, its times and the closures over it.
     *
     * @return array{day: string, season: array<string, mixed>|null, change: array<string, mixed>|null, runs: bool, times: array<string, int>, closures: list<array<string, mixed>>}
     */
    public static function dayPlan(string $day): array
    {
        $season = self::seasonOn($day);
        $change = $season !== null ? self::timesChangeOn($day) : null;
        $days   = $change !== null && $change['weekdays'] !== [] ? $change['weekdays'] : (array) ($season['weekdays'] ?? []);
        $runs   = $season !== null && in_array(self::weekday($day), $days, true);
        $times  = $runs ? ($change !== null ? $change['times'] : $season['times']) : [];
        ksort($times);

        return ['day' => $day, 'season' => $season, 'change' => $change, 'runs' => $runs && $times !== [],
                'times' => $times, 'closures' => self::closuresOn($day)];
    }

    /**
     * Every time the schedule wants between two days for these offerings,
     * keyed "offering|day|time".
     *
     * @param  list<array{id: int, minutes: int}> $offerings
     * @return array<string, array{offering_id: int, day: string, starts_at: string, minutes: int, at_once: int, status: string, note: string}>
     */
    public static function wanted(string $from, string $to, array $offerings): array
    {
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $day  = $d->format('Y-m-d');
            $plan = self::dayPlan($day);
            if (!$plan['runs']) {
                continue;
            }
            foreach ($plan['times'] as $time => $atOnce) {
                foreach ($offerings as $offering) {
                    $closure = self::closureFor($day, $time, $offering['id']);
                    $out[$offering['id'] . '|' . $day . '|' . $time] = [
                        'offering_id' => $offering['id'],
                        'day'         => $day,
                        'starts_at'   => $time,
                        'minutes'     => $offering['minutes'],
                        'at_once'     => max(1, $atOnce),
                        'status'      => $closure !== null ? 'closed' : 'open',
                        'note'        => $closure !== null ? self::reasonOf($closure) : '',
                    ];
                }
            }
        }

        return $out;
    }

    // ── Reading what was typed ───────────────────────────────────────────────

    /**
     * A season as its form posted it.
     *
     * @param  array<string, mixed> $post
     * @return array{opens_on: string, closes_on: string, weekdays: list<int>, times: array<string, int>, typed: list<array{at: string, groups: string}>, bad: list<string>}
     */
    public static function readSeason(array $post): array
    {
        $rows = self::readTimes($post['times'] ?? [], true);

        return [
            'opens_on'  => trim((string) ($post['opens_on'] ?? '')),
            'closes_on' => trim((string) ($post['closes_on'] ?? '')),
            'weekdays'  => self::readDays($post['weekdays'] ?? []),
            'times'     => $rows['times'],
            'typed'     => $rows['typed'],
            'bad'       => $rows['bad'],
        ];
    }

    /**
     * A change as its form posted it.
     *
     * @param  array<string, mixed> $post
     * @return array{kind: string, starts_on: string, ends_on: string, weekdays: list<int>, offering_id: int|null, reason: string, times: array<string, int>, typed: list<array{at: string, groups: string}>, bad: list<string>}
     */
    public static function readChange(array $post): array
    {
        $kind = (string) ($post['kind'] ?? '');
        $rows = self::readTimes($post['times'] ?? [], $kind === 'times');
        $offering = (int) ($post['offering_id'] ?? 0);

        return [
            'kind'        => $kind,
            'starts_on'   => trim((string) ($post['starts_on'] ?? '')),
            'ends_on'     => trim((string) ($post['ends_on'] ?? '')),
            'weekdays'    => self::readDays($post['weekdays'] ?? []),
            'offering_id' => in_array($kind, ['closed', 'most'], true) && $offering > 0 ? $offering : null,
            'amount'      => in_array($kind, self::COUNTED, true) ? trim((string) ($post['amount'] ?? '')) : '',
            'reason'      => mb_substr(trim((string) ($post['reason'] ?? '')), 0, 255),
            'times'       => in_array($kind, self::COUNTED, true) ? [] : $rows['times'],
            'typed'       => $rows['typed'],
            'bad'         => $rows['bad'],
        ];
    }

    /**
     * What is wrong with a season, by field; [] when nothing is.
     *
     * @param  array<string, mixed> $season from `readSeason()`
     * @return array<string, string>
     */
    public static function seasonProblems(array $season, ?int $id = null): array
    {
        $errors = self::spanProblems($season['opens_on'], $season['closes_on'], 'opens_on', 'closes_on', 'It closes');
        if ($season['weekdays'] === []) {
            $errors['weekdays'] = 'Tick the days it runs on.';
        }
        $times = self::timesProblem($season, true);
        if ($times !== null) {
            $errors['times'] = $times;
        }
        if (!isset($errors['opens_on']) && !isset($errors['closes_on'])) {
            foreach (self::seasons() as $other) {
                if ($other['id'] !== $id && $other['opens_on'] <= $season['closes_on'] && $other['closes_on'] >= $season['opens_on']) {
                    $errors['opens_on'] = 'It overlaps the season from ' . self::dayName($other['opens_on']) . ' to ' . self::dayName($other['closes_on'])
                        . ': seasons never overlap, so change that one or use a change for these days.';
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * What is wrong with a change, by field; [] when nothing is.
     *
     * @param  array<string, mixed> $change from `readChange()`
     * @return array<string, string>
     */
    public static function changeProblems(array $change): array
    {
        if (!isset(self::KINDS[$change['kind']])) {
            return ['kind' => 'Choose what the change is.'];
        }
        $errors = self::spanProblems($change['starts_on'], $change['ends_on'], 'starts_on', 'ends_on', 'It ends');
        $times  = self::timesProblem($change, $change['kind'] === 'times');
        if ($times !== null) {
            $errors['times'] = $times;
        }
        if ($change['offering_id'] !== null && Offering::find($change['offering_id']) === null) {
            $errors['offering_id'] = 'That offering is not there any more.';
        }
        if (in_array($change['kind'], self::COUNTED, true) && (!ctype_digit((string) $change['amount']) || (int) $change['amount'] < 1)) {
            $errors['amount'] = $change['kind'] === 'pool' ? 'Give how many people can be out at once, 1 or more.' : 'Give the most people in a group, 1 or more.';
        }

        return $errors;
    }

    // ── Writing, each through apply() ────────────────────────────────────────

    /**
     * A season added or changed, and the times kept in step.
     *
     * @param  array<string, mixed> $season from `readSeason()`, without problems
     * @return array<string, mixed> what `apply()` did
     */
    public static function saveSeason(?int $id, array $season, bool $dryRun = false): array
    {
        return self::apply(static function (PDO $db) use ($id, $season): void {
            if ($id === null) {
                $db->prepare('INSERT INTO booking_seasons (opens_on, closes_on, weekdays) VALUES (?, ?, ?)')
                    ->execute([$season['opens_on'], $season['closes_on'], implode(',', $season['weekdays'])]);
                $id = (int) $db->lastInsertId();
            } else {
                $db->prepare('UPDATE booking_seasons SET opens_on = ?, closes_on = ?, weekdays = ? WHERE id = ?')
                    ->execute([$season['opens_on'], $season['closes_on'], implode(',', $season['weekdays']), $id]);
                $db->prepare('DELETE FROM booking_season_times WHERE season_id = ?')->execute([$id]);
            }
            $add = $db->prepare('INSERT INTO booking_season_times (season_id, starts_at, at_once) VALUES (?, ?, ?)');
            foreach ($season['times'] as $time => $atOnce) {
                $add->execute([$id, $time, $atOnce]);
            }
        }, $dryRun);
    }

    /** @return array<string, mixed> what `apply()` did */
    public static function deleteSeason(int $id, bool $dryRun = false): array
    {
        return self::apply(static function (PDO $db) use ($id): void {
            $db->prepare('DELETE FROM booking_seasons WHERE id = ?')->execute([$id]);
        }, $dryRun);
    }

    /**
     * A change added or changed, and the times kept in step.
     *
     * @param  array<string, mixed> $change from `readChange()`, without problems
     * @return array<string, mixed> what `apply()` did
     */
    public static function saveChange(?int $id, array $change, bool $dryRun = false): array
    {
        return self::apply(static function (PDO $db) use ($id, $change): void {
            $amount = in_array($change['kind'], self::COUNTED, true) ? (int) $change['amount'] : null;
            $row    = [$change['kind'], $change['starts_on'], $change['ends_on'], implode(',', $change['weekdays']), $change['offering_id'], $amount, $change['reason']];
            if ($id === null) {
                $db->prepare('INSERT INTO booking_changes (kind, starts_on, ends_on, weekdays, offering_id, amount, reason) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($row);
                $id = (int) $db->lastInsertId();
            } else {
                $db->prepare('UPDATE booking_changes SET kind = ?, starts_on = ?, ends_on = ?, weekdays = ?, offering_id = ?, amount = ?, reason = ? WHERE id = ?')
                    ->execute([...$row, $id]);
                $db->prepare('DELETE FROM booking_change_times WHERE change_id = ?')->execute([$id]);
            }
            $add = $db->prepare('INSERT INTO booking_change_times (change_id, starts_at, at_once) VALUES (?, ?, ?)');
            foreach ($change['times'] as $time => $atOnce) {
                $add->execute([$id, $time, $atOnce]);
            }
        }, $dryRun);
    }

    /** @return array<string, mixed> what `apply()` did */
    public static function deleteChange(int $id, bool $dryRun = false): array
    {
        return self::apply(static function (PDO $db) use ($id): void {
            $db->prepare('DELETE FROM booking_changes WHERE id = ?')->execute([$id]);
        }, $dryRun);
    }

    // ── From the calendar: a day or a time closed, reopened, or its groups ──

    /**
     * A day closed, every time of every offering, or some start times of it
     * (`$times`, none for the whole day): a closed change over that day alone,
     * with its reason. Booked times stay booked, closed, and are said in
     * `affected`.
     *
     * @param  list<string> $times
     * @return array<string, mixed> what `apply()` did
     */
    public static function closeOn(string $day, array $times, string $reason, bool $dryRun = false): array
    {
        return self::saveChange(null, ['kind' => 'closed', 'starts_on' => $day, 'ends_on' => $day, 'weekdays' => [], 'offering_id' => null,
            'amount' => '', 'reason' => mb_substr(trim($reason), 0, 255), 'times' => array_fill_keys($times, 1)], $dryRun);
    }

    /**
     * A day reopened, or one start time of it, by lifting what closes it on
     * that day alone. A day: its own closures (every offering, every time),
     * or with none, every closure over it; an offering's longer closure stays
     * when the day has one of its own. A time: the closures naming it, never
     * a whole day's. A closure over that day alone goes; a longer one gives up
     * that day, split in two around it when it is inside; one that closed
     * other times that day still closes them.
     *
     * @return array<string, mixed> what `apply()` did
     */
    public static function reopen(string $day, ?string $time): array
    {
        $over = self::closuresOn($day);
        if ($time === null) {
            $own  = array_values(array_filter($over, static fn (array $c): bool => $c['offering_id'] === null && $c['times'] === []));
            $over = $own !== [] ? $own : $over;
        } else {
            $over = array_values(array_filter($over, static fn (array $c): bool => isset($c['times'][$time])));
        }
        $before = (new \DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $after  = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');

        return self::apply(static function (PDO $db) use ($over, $day, $time, $before, $after): void {
            $copy = $db->prepare('INSERT INTO booking_changes (kind, starts_on, ends_on, weekdays, offering_id, amount, reason) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $copyTimes = $db->prepare('INSERT INTO booking_change_times (change_id, starts_at, at_once) VALUES (?, ?, ?)');
            foreach ($over as $c) {
                $row = ['closed', null, null, implode(',', $c['weekdays']), $c['offering_id'], null, $c['reason']];
                if ($c['starts_on'] === $day && $c['ends_on'] === $day) {
                    $db->prepare('DELETE FROM booking_changes WHERE id = ?')->execute([$c['id']]);
                } elseif ($c['starts_on'] === $day) {
                    $db->prepare('UPDATE booking_changes SET starts_on = ? WHERE id = ?')->execute([$after, $c['id']]);
                } elseif ($c['ends_on'] === $day) {
                    $db->prepare('UPDATE booking_changes SET ends_on = ? WHERE id = ?')->execute([$before, $c['id']]);
                } else {
                    // INSIDE IT: this change keeps the days before, a copy the days after.
                    $db->prepare('UPDATE booking_changes SET ends_on = ? WHERE id = ?')->execute([$before, $c['id']]);
                    $copy->execute(['closed', $after, $c['ends_on'], ...array_slice($row, 3)]);
                    $id = (int) $db->lastInsertId();
                    foreach ($c['times'] as $at => $n) {
                        $copyTimes->execute([$id, $at, $n]);
                    }
                }
                // ONE TIME REOPENED: that day keeps the other times this one closed.
                if ($time !== null && count($c['times']) > 1) {
                    $copy->execute(['closed', $day, $day, '', $c['offering_id'], null, $c['reason']]);
                    $id = (int) $db->lastInsertId();
                    foreach ($c['times'] as $at => $n) {
                        if ($at !== $time) {
                            $copyTimes->execute([$id, $at, $n]);
                        }
                    }
                }
            }
        });
    }

    /**
     * How many groups can start at one time on one day, that day alone: a
     * one-day `times` change from the times the day has, that time's groups
     * changed; the day's own such change is changed instead when it has one.
     * What `apply()` did, or why not.
     *
     * @return array<string, mixed>|string
     */
    public static function groupsOn(string $day, string $time, int $groups): array|string
    {
        $plan = self::dayPlan($day);
        if (!isset($plan['times'][$time])) {
            return 'That time is not on the schedule that day.';
        }
        if ($groups < 1 || $groups > self::MOST_AT_ONCE) {
            return 'Groups at once is from 1 to ' . self::MOST_AT_ONCE . '.';
        }
        $times        = $plan['times'];
        $times[$time] = $groups;
        $own          = $plan['change'] !== null && $plan['change']['starts_on'] === $day && $plan['change']['ends_on'] === $day ? $plan['change'] : null;

        return self::saveChange($own !== null ? (int) $own['id'] : null, ['kind' => 'times', 'starts_on' => $day, 'ends_on' => $day,
            'weekdays' => $plan['change']['weekdays'] ?? [], 'offering_id' => null, 'amount' => '',
            'reason' => $own !== null ? (string) $own['reason'] : 'Just this day', 'times' => $times]);
    }

    /**
     * A one-off time staff add for an offering, or why it cannot be.
     *
     * @return int|string the new time's id, or the problem in words
     */
    public static function addOneOff(int $offeringId, string $day, string $time, int $atOnce): int|string
    {
        $offering = Offering::find($offeringId);
        $start    = self::time($time);
        $problem  = match (true) {
            $offering === null                         => 'Choose an offering.',
            !Offering::isScheduled($offering)          => '"' . $offering['title'] . '" is not on the site with its minutes, so it has no times.',
            !self::isDay($day)                         => 'Give the day as a date.',
            $day < Dates::today()                      => 'That day has passed.',
            $day > self::ahead()                       => 'A time can be at most two years ahead.',
            $start === null                            => 'Give the time it starts, such as 14:30.',
            $atOnce < 1 || $atOnce > self::MOST_AT_ONCE => 'Groups at once is from 1 to ' . self::MOST_AT_ONCE . '.',
            default                                    => null,
        };
        if ($problem !== null) {
            return $problem;
        }
        $closure = self::closureFor($day, (string) $start, $offeringId);
        if ($closure !== null) {
            return 'That time is closed: ' . self::reasonOf($closure) . '.';
        }
        $db   = Database::getInstance();
        $have = $db->prepare('SELECT COUNT(*) FROM booking_times WHERE offering_id = ? AND day = ? AND starts_at = ?');
        $have->execute([$offeringId, $day, $start]);
        if ((int) $have->fetchColumn() > 0) {
            return '"' . $offering['title'] . '" already has a time then.';
        }
        $db->prepare("INSERT INTO booking_times (offering_id, day, starts_at, minutes, at_once, status, note, one_off) VALUES (?, ?, ?, ?, ?, 'open', '', 1)")
            ->execute([$offeringId, $day, $start, $offering['minutes'], $atOnce]);

        return (int) $db->lastInsertId();
    }

    /** A one-off time taken away, or why it cannot be. */
    public static function removeOneOff(int $timeId): ?string
    {
        $db   = Database::getInstance();
        $stmt = $db->prepare('SELECT t.one_off, (SELECT COUNT(*) FROM bookings b WHERE b.time_id = t.id) AS booked FROM booking_times t WHERE t.id = ?');
        $stmt->execute([$timeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['one_off'] !== 1) {
            return 'That one-off time is not there any more.';
        }
        if ((int) $row['booked'] > 0) {
            return 'Someone has booked that time, so it stays.';
        }
        $db->prepare('DELETE FROM booking_times WHERE id = ? AND one_off = 1')->execute([$timeId]);

        return null;
    }

    // ── Keeping the times in step ────────────────────────────────────────────

    /**
     * The times kept in step with the schedule and the offerings as they are,
     * the schedule unchanged.
     *
     * @return array<string, mixed> what `apply()` did
     */
    public static function sync(bool $dryRun = false): array
    {
        return self::apply(null, $dryRun);
    }

    /**
     * The times kept in step if an offering changed since they last were:
     * one put on the site or taken off it, its minutes changed, one added or
     * gone. However it changed (its own screen, a bulk action, a scheduled
     * publish, an import), whatever reads the times asks this first, so no
     * path that saves an entry has to remember to.
     */
    public static function inStep(): void
    {
        if (Option::get(self::SEEN) !== self::offeringsSeen()) {
            self::sync();
        }
    }

    /** The offerings on the schedule and their minutes, in one string. */
    private static function offeringsSeen(): string
    {
        return md5((string) json_encode(array_map(static fn (array $o): array => [$o['id'], $o['minutes']], Offering::scheduled())));
    }

    /**
     * An edit to the schedule, then the times kept in step, in one
     * transaction; with `$dryRun`, rolled back. What was done: the times
     * added, removed, changed, closed, reopened and kept closed for their
     * bookings, and the bookings holding a place on a time it closed.
     *
     * @param  (callable(PDO): void)|null $edit
     * @return array{added: int, removed: int, changed: int, closed: int, reopened: int, kept: int, affected: list<array<string, mixed>>}
     */
    public static function apply(?callable $edit, bool $dryRun = false): array
    {
        $db = Database::getInstance();
        if ($db->inTransaction()) {
            throw new \LogicException('Schedule::apply() runs its own transaction.');
        }
        $db->beginTransaction();
        try {
            $today = Dates::today();
            // THE TIMES FROM TODAY ON, LOCKED FIRST: a booking being written
            // finishes before the schedule is read, and a second save waits.
            $lock = $db->prepare('SELECT id FROM booking_times WHERE day >= ? FOR UPDATE');
            $lock->execute([$today]);
            $lock->fetchAll();
            if ($edit !== null) {
                $edit($db);
            }
            self::forget();
            $result = self::syncRows($today, self::horizon($today));
            if ($dryRun) {
                $db->rollBack();
            } else {
                Option::set(self::SEEN, self::offeringsSeen());
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            self::forget();
            throw $e;
        }
        self::forget();

        return $result;
    }

    /**
     * What a result did, in a sentence.
     *
     * @param array<string, mixed> $result from `apply()`
     */
    public static function said(array $result, bool $would = false): string
    {
        $n     = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
        $parts = [];
        foreach ([['added', 'time added', 'times added'], ['removed', 'time removed', 'times removed'],
                  ['changed', 'time changed', 'times changed'], ['closed', 'time closed', 'times closed'],
                  ['reopened', 'time opened again', 'times opened again'],
                  ['kept', 'booked time kept, closed', 'booked times kept, closed']] as [$key, $one, $many]) {
            if ((int) $result[$key] > 0) {
                $parts[] = $n((int) $result[$key], $one, $many);
            }
        }
        if ($parts === []) {
            return $would ? 'Saving this changes no times.' : 'No times changed.';
        }
        $line = implode(', ', $parts);

        return ($would ? 'Saving this: ' : '') . $line . '.';
    }

    /**
     * @return array{added: int, removed: int, changed: int, closed: int, reopened: int, kept: int, affected: list<array<string, mixed>>}
     */
    private static function syncRows(string $from, string $to): array
    {
        $db     = Database::getInstance();
        $result = ['added' => 0, 'removed' => 0, 'changed' => 0, 'closed' => 0, 'reopened' => 0, 'kept' => 0, 'affected' => []];
        $stmt   = $db->prepare(
            'SELECT t.id, t.offering_id, t.day, t.starts_at, t.minutes, t.at_once, t.status, t.note, t.one_off,
                    (SELECT COUNT(*) FROM bookings b WHERE b.time_id = t.id) AS ever_booked,
                    (SELECT COUNT(*) FROM bookings b WHERE b.time_id = t.id AND ' . self::LIVE . ') AS live
               FROM booking_times t
              WHERE t.day BETWEEN ? AND ? AND t.status <> \'' . Request::STATUS . '\'
                FOR UPDATE'
        );
        $stmt->execute([$from, $to]);
        $have = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $have[(int) $row['offering_id'] . '|' . $row['day'] . '|' . $row['starts_at']] = $row;
        }

        $offerings = Offering::scheduled();
        $onSite    = array_column($offerings, null, 'id');
        $insert    = $db->prepare('INSERT INTO booking_times (offering_id, day, starts_at, minutes, at_once, status, note, one_off) VALUES (?, ?, ?, ?, ?, ?, ?, 0)');
        $update    = $db->prepare('UPDATE booking_times SET minutes = ?, at_once = ?, status = ?, note = ?, one_off = 0 WHERE id = ?');
        $remove    = $db->prepare('DELETE FROM booking_times WHERE id = ?');
        $set       = $db->prepare('UPDATE booking_times SET minutes = ?, status = ?, note = ? WHERE id = ?');
        $closedNow = [];

        // AN OFFERING BOOKED BY REQUEST has no times of the schedule's (`Request`).
        foreach (self::wanted($from, $to, array_values(array_filter($offerings, static fn (array $o): bool => empty($o['requests'])))) as $key => $want) {
            if (!isset($have[$key])) {
                $insert->execute([$want['offering_id'], $want['day'], $want['starts_at'], $want['minutes'], $want['at_once'], $want['status'], $want['note']]);
                $result['added']++;
                continue;
            }
            $row = $have[$key];
            unset($have[$key]);
            if ($row['status'] === $want['status'] && (string) $row['note'] === $want['note'] && (int) $row['at_once'] === $want['at_once']
                && (int) $row['minutes'] === $want['minutes'] && (int) $row['one_off'] === 0) {
                continue;
            }
            $update->execute([$want['minutes'], $want['at_once'], $want['status'], $want['note'], (int) $row['id']]);
            if ($row['status'] !== $want['status']) {
                $want['status'] === 'closed' ? $result['closed']++ : $result['reopened']++;
                if ($want['status'] === 'closed' && (int) $row['live'] > 0) {
                    $closedNow[] = (int) $row['id'];
                }
            } else {
                $result['changed']++;
            }
        }

        // THE TIMES IT DOES NOT WANT, OR NO LONGER.
        foreach ($have as $row) {
            $id       = (int) $row['id'];
            $booked   = (int) $row['ever_booked'] > 0;
            $offering = $onSite[(int) $row['offering_id']] ?? null;
            $closure  = self::closureFor((string) $row['day'], (string) $row['starts_at'], (int) $row['offering_id']);
            if ((int) $row['one_off'] === 1) {
                // STAFF'S OWN: kept while its offering is on the site, or
                // while anyone has booked it; a closed day closes it.
                if ($offering === null && !$booked) {
                    $remove->execute([$id]);
                    $result['removed']++;
                    continue;
                }
                $note    = $offering === null ? self::OFFERING_OFF : ($closure !== null ? self::reasonOf($closure) : '');
                $status  = $note === '' ? 'open' : 'closed';
                $minutes = $offering['minutes'] ?? (int) $row['minutes'];
                if ($row['status'] === $status && (string) $row['note'] === $note && (int) $row['minutes'] === $minutes) {
                    continue;
                }
                $set->execute([$minutes, $status, $note, $id]);
                if ($row['status'] !== $status) {
                    $status === 'closed' ? $result['closed']++ : $result['reopened']++;
                    if ($status === 'closed' && (int) $row['live'] > 0) {
                        $closedNow[] = $id;
                    }
                } else {
                    $result['changed']++;
                }
                continue;
            }
            if (!$booked) {
                $remove->execute([$id]);
                $result['removed']++;
                continue;
            }
            // SOMEONE BOOKED IT: it stays at its time, closed, saying why.
            $note = $closure !== null ? self::reasonOf($closure) : ($offering !== null ? self::OFF_SCHEDULE : self::OFFERING_OFF);
            if ($row['status'] !== 'closed' || (string) $row['note'] !== $note) {
                $set->execute([(int) $row['minutes'], 'closed', $note, $id]);
                $result['kept']++;
                if ((int) $row['live'] > 0 && $row['status'] !== 'closed') {
                    $closedNow[] = $id;
                }
            }
        }

        $result['affected'] = self::holdingOn($closedNow);

        return $result;
    }

    /**
     * The bookings holding a place on these times, with their time and offering.
     *
     * @param  list<int> $timeIds
     * @return list<array<string, mixed>>
     */
    private static function holdingOn(array $timeIds): array
    {
        if ($timeIds === []) {
            return [];
        }
        $in   = implode(', ', array_fill(0, count($timeIds), '?'));
        $stmt = Database::getInstance()->prepare(
            "SELECT b.id, b.name, b.email, b.phone, b.party, b.status, t.day, t.starts_at, t.note, p.title
               FROM bookings b JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id
              WHERE b.time_id IN ($in) AND " . self::LIVE . '
              ORDER BY t.day, t.starts_at, b.id'
        );
        $stmt->execute($timeIds);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The last day anything is scheduled or left on the books, for keeping in step. */
    private static function horizon(string $from): string
    {
        $days = [$from];
        foreach (self::seasons() as $season) {
            $days[] = $season['closes_on'];
        }
        $last = Database::getInstance()->query('SELECT MAX(day) FROM booking_times')->fetchColumn();
        if (is_string($last) && $last !== '') {
            $days[] = $last;
        }

        return max($days);
    }

    // ── Plumbing ─────────────────────────────────────────────────────────────

    /** @return array{seasons: list<array<string, mixed>>, changes: list<array<string, mixed>>} */
    private static function load(): array
    {
        if (self::$loaded === null) {
            $db      = Database::getInstance();
            $seasons = [];
            foreach ($db->query('SELECT id, opens_on, closes_on, weekdays FROM booking_seasons ORDER BY opens_on, id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $seasons[(int) $r['id']] = ['id' => (int) $r['id'], 'opens_on' => (string) $r['opens_on'], 'closes_on' => (string) $r['closes_on'],
                                            'weekdays' => self::days((string) $r['weekdays']), 'times' => []];
            }
            foreach ($db->query('SELECT season_id, starts_at, at_once FROM booking_season_times ORDER BY starts_at')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($seasons[(int) $r['season_id']])) {
                    $seasons[(int) $r['season_id']]['times'][(string) $r['starts_at']] = (int) $r['at_once'];
                }
            }
            $changes = [];
            foreach ($db->query('SELECT id, kind, starts_on, ends_on, weekdays, offering_id, amount, reason FROM booking_changes ORDER BY starts_on, id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $changes[(int) $r['id']] = ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'starts_on' => (string) $r['starts_on'],
                                            'ends_on' => (string) $r['ends_on'], 'weekdays' => self::days((string) $r['weekdays']),
                                            'offering_id' => $r['offering_id'] !== null ? (int) $r['offering_id'] : null,
                                            'amount' => $r['amount'] !== null ? (string) $r['amount'] : '',
                                            'reason' => (string) $r['reason'], 'times' => []];
            }
            foreach ($db->query('SELECT change_id, starts_at, at_once FROM booking_change_times ORDER BY starts_at')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($changes[(int) $r['change_id']])) {
                    $changes[(int) $r['change_id']]['times'][(string) $r['starts_at']] = (int) $r['at_once'];
                }
            }
            self::$loaded = ['seasons' => array_values($seasons), 'changes' => array_values($changes)];
        }

        return self::$loaded;
    }

    private static function forget(): void
    {
        self::$loaded = null;
    }

    /** The reason a closed change gives, or Closed. */
    private static function reasonOf(array $change): string
    {
        return trim((string) $change['reason']) !== '' ? trim((string) $change['reason']) : self::CLOSED;
    }

    /**
     * Time rows as posted, `[['at' => '09:00', 'groups' => '2'], …]`: blank rows
     * skipped, each time once, groups at once 1 unless asked for.
     *
     * @return array{times: array<string, int>, typed: list<array{at: string, groups: string}>, bad: list<string>}
     */
    private static function readTimes(mixed $rows, bool $withGroups): array
    {
        $times = [];
        $typed = [];
        $bad   = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $at     = trim((string) ($row['at'] ?? ''));
            $groups = trim((string) ($row['groups'] ?? ''));
            if ($at === '') {
                continue;
            }
            $typed[] = ['at' => $at, 'groups' => $groups];
            $time    = self::time($at);
            if ($time === null) {
                $bad[] = $at . ' is not a time';
                continue;
            }
            if (isset($times[$time])) {
                $bad[] = substr($time, 0, 5) . ' is there twice';
                continue;
            }
            $n = $withGroups ? ($groups === '' ? 1 : (ctype_digit($groups) ? (int) $groups : -1)) : 1;
            if ($n < 1 || $n > self::MOST_AT_ONCE) {
                $bad[] = 'groups at once at ' . substr($time, 0, 5) . ' is not from 1 to ' . self::MOST_AT_ONCE;
                continue;
            }
            $times[$time] = $n;
        }
        ksort($times);

        return ['times' => $times, 'typed' => $typed, 'bad' => $bad];
    }

    /**
     * @param  array<string, mixed> $typed a read season or change
     */
    private static function timesProblem(array $typed, bool $needed): ?string
    {
        if ($typed['bad'] !== []) {
            return ucfirst(implode('; ', $typed['bad'])) . '.';
        }
        if ($needed && $typed['times'] === []) {
            return 'Give at least one time it starts.';
        }
        if (count($typed['times']) > self::MOST_TIMES) {
            return 'A day can have at most ' . self::MOST_TIMES . ' times.';
        }

        return null;
    }

    /** @return array<string, string> */
    private static function spanProblems(string $from, string $to, string $fromKey, string $toKey, string $ends): array
    {
        $errors = [];
        if (!self::isDay($from)) {
            $errors[$fromKey] = 'Give its first day as a date.';
        }
        if (!self::isDay($to)) {
            $errors[$toKey] = 'Give its last day as a date.';
        }
        if ($errors !== []) {
            return $errors;
        }
        if ($to < $from) {
            $errors[$toKey] = $ends . ' before it starts.';
        } elseif ($to < Dates::today()) {
            $errors[$toKey] = $ends . ' before today, so it changes nothing.';
        } elseif ($to > self::ahead()) {
            $errors[$toKey] = $ends . ' more than two years ahead; make it end by ' . self::dayName(self::ahead()) . '.';
        }

        return $errors;
    }

    /** The last day a season or a change may reach. */
    private static function ahead(): string
    {
        return (new \DateTimeImmutable(Dates::today()))->modify('+' . self::AHEAD . ' days')->format('Y-m-d');
    }

    /** @return list<int> the weekdays ticked, 1 to 7, each once, in order */
    private static function readDays(mixed $posted): array
    {
        $out = [];
        foreach (is_array($posted) ? $posted : [] as $day) {
            $day = (int) $day;
            if (isset(self::DAYS[$day]) && !in_array($day, $out, true)) {
                $out[] = $day;
            }
        }
        sort($out);

        return $out;
    }

    /** @return list<int> '1,3,5' as weekdays */
    private static function days(string $csv): array
    {
        return self::readDays($csv === '' ? [] : explode(',', $csv));
    }

    /** 'HH:MM' or 'HH:MM:SS' as 'HH:MM:00', or null. */
    public static function time(string $typed): ?string
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($typed), $m) !== 1) {
            return null;
        }

        return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
    }

    public static function isDay(string $day): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $d !== false && $d->format('Y-m-d') === $day;
    }

    /** ISO weekday of a day: 1 for Monday to 7 for Sunday. */
    public static function weekday(string $day): int
    {
        return (int) (new \DateTimeImmutable($day))->format('N');
    }

    /** A day as the site writes dates. */
    public static function dayName(string $day): string
    {
        $at = new \DateTimeImmutable($day);

        return $at->format(Words::plain() ? Dates::dateFormat() : Words::dateFormat(Dates::dateFormat(), $at));
    }

    /** A span of days in words: one day, or from one to another. */
    public static function spanName(string $from, string $to): string
    {
        return $from === $to ? self::dayName($from) : self::dayName($from) . ' to ' . self::dayName($to);
    }

    /**
     * Weekdays in words: every day, Monday to Friday, or Monday, Wednesday
     * and Friday.
     *
     * @param list<int> $days
     */
    public static function daysName(array $days): string
    {
        if (count($days) === 7) {
            return 'Every day';
        }
        if ($days === []) {
            return 'Every day of the season';
        }
        $last = $days[count($days) - 1];
        if (count($days) >= 3 && $days === range($days[0], $last)) {
            return self::DAYS[$days[0]] . ' to ' . self::DAYS[$last];
        }
        $names = array_map(static fn (int $d): string => self::DAYS[$d], $days);

        return count($names) === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[count($names) - 1];
    }

    /**
     * Times in words, each with its groups at once when more than one.
     *
     * @param array<string, int> $times
     */
    public static function timesName(array $times, bool $groups = true): string
    {
        $parts = [];
        foreach ($times as $time => $atOnce) {
            $parts[] = self::timeName($time) . ($groups && $atOnce > 1 ? ' (' . $atOnce . ' at once)' : '');
        }

        return implode(', ', $parts);
    }

    /**
     * A booking's span as the site writes it, "9:00 am to 10:30 am"; a
     * request's stand-in time (`Request`) its part of the day alone, "morning".
     */
    public static function hoursName(string $startsAt, int $minutes): string
    {
        if (Request::partOf($startsAt) !== null) {
            return self::timeName($startsAt);
        }
        $start = new \DateTimeImmutable('2000-01-01 ' . $startsAt);

        return Words::label('span_time', ['from' => self::timeName($start->format('H:i:s')),
            'to' => self::timeName($start->modify('+' . max(1, $minutes) . ' minutes')->format('H:i:s'))]);
    }

    /** A time of day as the site writes times. */
    public static function timeName(string $time): string
    {
        // A REQUEST'S STAND-IN START (`Request`): its part of the day, never a clock time.
        $part = Request::partOf($time);
        if ($part !== null) {
            return Request::partName($part);
        }

        return (new \DateTimeImmutable('2000-01-01 ' . $time))->format(Dates::timeFormat());
    }

    private static function span(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;
    }
}
