<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Order;
use PDO;

/**
 * THE BOOKINGS AS STAFF RUN THEM, DAY BY DAY (Bookings → Calendar): a day's
 * start times, each with every offering's time then and the bookings on it;
 * a week of days; what needs staff; the day sheet; and the people booked on a
 * day, or at one time of it, to message.
 *
 * A START TIME IS THE SITE'S, as a season's times are: every offering on the
 * schedule has its own time then (`booking_times`), and the groups at once
 * are counted across all of them (`Availability`). So a day is drawn by its
 * start times, each with its offerings under it, as the schedule says it.
 */
final class Board
{
    /** What the calendar and the day sheet show: a place held, or a no-show marked. */
    public const SHOWN = ['pending', 'requested', 'confirmed', 'no_show'];

    /**
     * A day: its plan, its start times (each with its offerings' times, their
     * places, and the bookings on them, `Staff::dayTimes()`), whether the day
     * itself is closed and why, and what is booked on it.
     *
     * @return array{day: string, plan: array<string, mixed>, times: list<array<string, mixed>>, closed_day: bool, reasons: list<string>,
     *               groups: int, people: int, to_confirm: int, pool: int, online_closed: bool}
     */
    public static function day(string $day): array
    {
        $plan     = Schedule::dayPlan($day);
        $bookings = self::bookingsOn($day);
        $rules    = Availability::rules();
        $times    = [];
        foreach (Staff::dayTimes($day) as $row) {
            $at = (string) $row['starts_at'];
            $times[$at] ??= ['starts_at' => $at, 'label' => Schedule::timeName($at), 'at_once' => (int) ($plan['times'][$at] ?? $row['at_once']),
                             'scheduled' => isset($plan['times'][$at]), 'offerings' => [], 'bookings' => [], 'closed' => true, 'reason' => '',
                             'started' => (bool) $row['started'], 'closed_here' => false, 'request' => false];
            $row['bookings'] = $bookings[(int) $row['id']] ?? [];
            $times[$at]['offerings'][] = $row;
            array_push($times[$at]['bookings'], ...$row['bookings']);
            if ($row['status'] === 'open') {
                $times[$at]['closed'] = false;
            } elseif ($times[$at]['reason'] === '') {
                $times[$at]['reason'] = (string) $row['note'];
            }
        }
        // AND THE DAY'S REQUESTS (`Request`), each part of the day with the
        // bookings asked for then: not a time of the schedule's, so there is
        // nothing there to close, change or book.
        foreach ($bookings as $list) {
            foreach ($list as $b) {
                $at = (string) $b['starts_at'];
                if (Request::partOf($at) === null) {
                    continue;
                }
                $times[$at] ??= ['starts_at' => $at, 'label' => Schedule::timeName($at), 'at_once' => 0, 'scheduled' => false, 'offerings' => [],
                                 'bookings' => [], 'closed' => false, 'reason' => '', 'started' => false, 'closed_here' => false, 'request' => true];
                $times[$at]['bookings'][] = $b;
            }
        }
        ksort($times);
        // WHAT CLOSES THE DAY ITSELF: a closure of every offering, every time.
        $whole   = array_values(array_filter($plan['closures'], static fn (array $c): bool => $c['offering_id'] === null && $c['times'] === []));
        $reasons = array_values(array_unique(array_filter(array_map(static fn (array $c): string => trim((string) $c['reason']), $whole))));
        foreach ($times as $at => $t) {
            // A TIME CLOSED THAT DAY BY NAME, which its own Reopen lifts.
            $times[$at]['closed_here'] = array_filter($plan['closures'], static fn (array $c): bool => isset($c['times'][$at])) !== [];
        }
        $all    = array_merge(...array_values(array_map(static fn (array $t): array => $t['bookings'], $times)) ?: [[]]);
        $live   = array_values(array_filter($all, static fn (array $b): bool => (string) $b['status'] !== 'no_show'));
        $open   = array_merge(...array_values(array_map(static fn (array $t): array => array_filter($t['offerings'], static fn (array $o): bool => $o['status'] === 'open' && !$o['started']), $times)) ?: [[]]);

        return [
            'day'           => $day,
            'plan'          => $plan,
            'times'         => array_values($times),
            'closed_day'    => $whole !== [] && $times !== [],
            'reasons'       => $reasons,
            'groups'        => count($live),
            'people'        => (int) array_sum(array_map(static fn (array $b): int => (int) $b['party'], $live)),
            'to_confirm'    => count(array_filter($live, static fn (array $b): bool => in_array((string) $b['status'], ['requested', 'pending'], true))),
            'pool'          => Schedule::poolOn($day, $rules['pool']),
            // EVERY TIME STILL OPEN IS PAST BOOKING ONLINE'S CLOSING: staff still book them.
            'online_closed' => $open !== [] && array_filter($open, static fn (array $o): bool => !Availability::closedOnline($day, (string) $o['starts_at'], $rules['closes'])) === [],
        ];
    }

    /**
     * The seven days from the Monday of a day's week, each as `day()` has it.
     *
     * @return array<string, array<string, mixed>> day => its board
     */
    public static function week(string $day): array
    {
        $monday = (new \DateTimeImmutable($day))->modify('-' . (Schedule::weekday($day) - 1) . ' days');
        $out    = [];
        for ($i = 0; $i < 7; $i++) {
            $d       = $monday->modify('+' . $i . ' days')->format('Y-m-d');
            $out[$d] = self::day($d);
        }

        return $out;
    }

    /**
     * What waits on staff: every request to confirm or decline, soonest
     * first; and the bookings from today on that hold a place on a closed time.
     *
     * @return array{requests: list<array<string, mixed>>, closed: list<array<string, mixed>>}
     */
    public static function needsYou(): array
    {
        $db       = Database::getInstance();
        $requests = $db->query(
            "SELECT b.id, b.name, b.party, t.day, t.starts_at, p.title FROM bookings b
               JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id
              WHERE b.status = 'requested' ORDER BY t.day, t.starts_at, b.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $db->prepare(
            "SELECT b.id, b.name, b.party, t.day, t.starts_at, t.note, p.title FROM bookings b
               JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id
              WHERE t.status = 'closed' AND t.day >= ? AND " . Schedule::LIVE . ' ORDER BY t.day, t.starts_at, b.id'
        );
        $stmt->execute([Dates::today()]);

        return ['requests' => $requests, 'closed' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    /**
     * The day sheet: a day's start times, each with its bookings that hold a
     * place or were marked a no-show, with their answers, whether their order
     * is paid, and staff's two latest notes.
     *
     * @return array{times: list<array{starts_at: string, label: string, people: int, bookings: list<array<string, mixed>>}>,
     *               groups: int, people: int, here: int, to_confirm: int}
     */
    public static function sheet(string $day): array
    {
        $byTime = [];
        foreach (self::bookingsOn($day) as $list) {
            foreach ($list as $b) {
                $byTime[(string) $b['starts_at']][] = $b;
            }
        }
        ksort($byTime);
        $notes = Database::getInstance()->prepare("SELECT body FROM booking_log WHERE booking_id = ? AND kind = 'note' ORDER BY id DESC LIMIT 2");
        $times = [];
        $sum   = ['groups' => 0, 'people' => 0, 'here' => 0, 'to_confirm' => 0];
        foreach ($byTime as $at => $list) {
            usort($list, static fn (array $a, array $b): int => [(string) $a['title'], (int) $a['id']] <=> [(string) $b['title'], (int) $b['id']]);
            $people = 0;
            foreach ($list as $i => $b) {
                $notes->execute([(int) $b['id']]);
                $answers = json_decode((string) ($b['answers'] ?? ''), true);
                $list[$i]['answer_list'] = array_values(array_filter(is_array($answers) ? $answers : [], 'is_array'));
                $list[$i]['notes']       = $notes->fetchAll(PDO::FETCH_COLUMN);
                $list[$i]['paid']        = $b['order_status'] !== null && in_array((string) $b['order_status'], Order::PAID, true);
                if ((string) $b['status'] !== 'no_show') {
                    $people += (int) $b['party'];
                    $sum['groups']++;
                    $sum['here']       += $b['arrived_at'] !== null ? 1 : 0;
                    $sum['to_confirm'] += in_array((string) $b['status'], ['requested', 'pending'], true) ? 1 : 0;
                }
            }
            $sum['people'] += $people;
            $times[] = ['starts_at' => $at, 'label' => Schedule::timeName($at), 'people' => $people, 'bookings' => $list];
        }

        return ['times' => $times] + $sum;
    }

    /**
     * The bookings holding a place on a day, or at one start time of it, to
     * message: each with its offering, its time and whether its order is paid.
     *
     * @return list<array<string, mixed>>
     */
    public static function people(string $day, ?string $time = null): array
    {
        $out = [];
        foreach (self::bookingsOn($day) as $list) {
            foreach ($list as $b) {
                if ((string) $b['status'] !== 'no_show' && ($time === null || (string) $b['starts_at'] === $time)) {
                    $b['paid'] = $b['order_status'] !== null && in_array((string) $b['order_status'], Order::PAID, true);
                    $out[]     = $b;
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => [(string) $a['starts_at'], (string) $a['title'], (int) $a['id']] <=> [(string) $b['starts_at'], (string) $b['title'], (int) $b['id']]);

        return $out;
    }

    /**
     * A day's bookings that hold a place, or were marked a no-show, by their
     * time's id; a pending one whose hold ran out holds nothing and is left out.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private static function bookingsOn(string $day): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT b.*, t.day, t.starts_at, t.minutes, p.title, o.status AS order_status
               FROM bookings b JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id
               LEFT JOIN orders o ON o.id = b.order_id
              WHERE t.day = ? AND (" . Schedule::LIVE . " OR b.status = 'no_show')
              ORDER BY t.starts_at, b.id"
        );
        $stmt->execute([$day]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $out[(int) $b['time_id']][] = $b;
        }

        return $out;
    }
}
