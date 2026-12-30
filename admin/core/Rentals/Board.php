<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use PDO;

/**
 * THE RENTALS AS STAFF RUN THEM, DAY BY DAY (Rentals → Calendar, the day
 * sheet, the dashboard): each item and its units across days, each rental a
 * bar across the days it holds a unit; a day's pickups and returns; what is
 * overdue; and what waits on staff.
 */
final class Board
{
    /**
     * EACH SHAPE A BAR ON THE CALENDAR TAKES, by its kind: its glyph and its
     * name, as the key above the calendar draws them.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const SHAPES = [
        'requested' => ['hourglass', 'Asked for'],
        'booked'    => ['calendar', 'Booked'],
        'out'       => ['arrow-right-arrow-left', 'Out'],
        'due'       => ['arrow-rotate-left', 'Due back today'],
        'late'      => ['triangle-exclamation', 'Overdue'],
        'service'   => ['power-off', 'Out of service'],
    ];
    /**
     * THE CALENDAR AS A COUNTER PLANS ON IT: `$days` days from `$from`, each
     * item with its units under it, and on a unit's row each rental as one bar
     * across the days it holds the unit, and each span out of service as one.
     *
     * A bar is a `kind` (requested, booked, out, due, late, service), where it
     * starts among the days (`at`, 0 first), how many days it covers, whether
     * it began before the first day shown or goes on past the last, and for a
     * rental the rental's row. A rental out past its return day is two bars:
     * its days, as out, and the days since as late. On each day the item's row
     * counts its units free. A day the business does not open is closed.
     *
     * @return array<string, mixed>
     */
    public static function timeline(string $from, int $days, int $itemId = 0, string $find = ''): array
    {
        $days  = max(7, min(28, $days));
        $list  = [];
        for ($i = 0; $i < $days; $i++) {
            $list[] = Availability::plusDays($from, $i);
        }
        $last  = end($list);
        $today = Dates::today();
        $pdo   = Database::getInstance();
        $index = array_flip($list);

        $where  = "u.retired_at IS NULL AND p.status <> 'trash'";
        $params = [];
        if ($itemId > 0) {
            $where   .= ' AND p.id = ?';
            $params[] = $itemId;
        }
        $stmt = $pdo->prepare("SELECT u.id, u.number, u.post_id, p.title, p.post_type FROM rental_units u JOIN posts p ON p.id = u.post_id
                               WHERE $where ORDER BY p.title, p.id, u.position, u.id");
        $stmt->execute($params);
        $items = [];
        $units = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $post = (int) $u['post_id'];
            $items[$post] ??= ['id' => $post, 'title' => (string) $u['title'], 'type' => (string) $u['post_type'], 'units' => [], 'free' => []];
            $units[(int) $u['id']] = $post;
            $items[$post]['units'][(int) $u['id']] = ['id' => (int) $u['id'], 'number' => (string) $u['number'], 'bars' => [], 'taken' => []];
        }

        $bar = static function (string $kind, string $a, string $z, ?array $rental, string $reason = '') use ($list, $index, $from, $last): ?array {
            if ($z < $from || $a > $last) {
                return null;
            }
            $start = $a < $from ? $from : $a;
            $end   = $z > $last ? $last : $z;

            return ['kind' => $kind, 'at' => $index[$start], 'days' => $index[$end] - $index[$start] + 1,
                    'before' => $a < $from, 'after' => $z > $last, 'from' => $a, 'to' => $z, 'rental' => $rental, 'reason' => $reason];
        };

        $stmt = $pdo->prepare(
            "SELECT lu.unit_id, lu.out_at, lu.back_at, l.title AS line, l.id AS line_id, l.pickup_on AS line_pickup, l.return_on AS line_return, r.*
               FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id JOIN rentals r ON r.id = l.rental_id
              WHERE r.status IN ('requested', 'confirmed', 'out', 'pending') AND (r.status <> 'pending' OR r.held_until > UTC_TIMESTAMP())
                AND l.pickup_on <= ? AND (l.return_on >= ? OR (r.status = 'out' AND lu.back_at IS NULL))"
        );
        $stmt->execute([$last, $from]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $who  = [];
        foreach ($rows as $r) {
            $who[(int) $r['id']][(string) $r['line']][] = (string) ($items[$units[(int) $r['unit_id']] ?? 0]['units'][(int) $r['unit_id']]['number'] ?? '');
        }
        foreach ($rows as $r) {
            $unit = (int) $r['unit_id'];
            if (!isset($units[$unit])) {
                continue;
            }
            $r['units'] = $who[(int) $r['id']] ?? [];
            // A SEARCH CHOOSES THE BARS, never what is free: a unit is taken by every rental, found or not.
            $shown = $find === '' || self::found($r, $find);
            $out  = $r['status'] === 'out' && $r['out_at'] !== null && $r['back_at'] === null;
            // THE DAYS OF ITS OWN LINE, which can be fewer than the whole rental's.
            [$first, $back] = [(string) $r['line_pickup'], (string) $r['line_return']];
            $kind = match (true) {
                $out && $back === $today     => 'due',
                $out                         => 'out',
                $r['status'] === 'requested' => 'requested',
                default                      => 'booked',
            };
            // HOW FAR THROUGH IT IS, for a rental out: its days gone by over all of them.
            $span = max(1, (int) ((new \DateTimeImmutable($back))->diff(new \DateTimeImmutable($first))->days) + 1);
            $gone = $out ? min($span, max(0, (int) ((new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($first))->days) + 1)) : 0;
            $r['done'] = (int) round(100 * $gone / $span);
            $r['day_of'] = [$gone, $span];
            $post = $units[$unit];
            if ($shown && ($b = $bar($kind, $first, $back, $r)) !== null) {
                // ITS LINE RUNS THROUGH TODAY across the days in view: all of a bar that ended before them, none of one after.
                $through = $today < $from ? -1 : ($today > $last ? PHP_INT_MAX : $index[$today]);
                $b['done'] = (int) round(100 * max(0, min($b['days'], $through - $b['at'] + 1)) / $b['days']);
                $items[$post]['units'][$unit]['bars'][] = $b;
            }
            if ($shown && $out && $back < $today && ($b = $bar('late', Availability::plusDays($back, 1), $today, $r)) !== null) {
                $items[$post]['units'][$unit]['bars'][] = $b;
            }
            $through = $out && $back < $today ? $today : $back;
            foreach ($list as $day) {
                if ($day >= $first && $day <= $through) {
                    $items[$post]['units'][$unit]['taken'][$day] = true;
                }
            }
        }

        $stmt = $pdo->prepare('SELECT unit_id, starts_on, ends_on, reason FROM rental_outages WHERE starts_on <= ? AND ends_on >= ?');
        $stmt->execute([$last, $from]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $unit = (int) $o['unit_id'];
            if (!isset($units[$unit])) {
                continue;
            }
            if ($find === '' && ($b = $bar('service', (string) $o['starts_on'], (string) $o['ends_on'], null, (string) $o['reason'])) !== null) {
                $items[$units[$unit]]['units'][$unit]['bars'][] = $b;
            }
            foreach ($list as $day) {
                if ($day >= (string) $o['starts_on'] && $day <= (string) $o['ends_on']) {
                    $items[$units[$unit]]['units'][$unit]['taken'][$day] = true;
                }
            }
        }

        foreach ($items as &$item) {
            $item['all'] = count($item['units']);
            foreach ($list as $day) {
                $item['free'][$day] = count(array_filter($item['units'], static fn (array $u): bool => empty($u['taken'][$day])));
            }
            foreach ($item['units'] as &$u) {
                usort($u['bars'], static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            }
            unset($u);
            $item['units'] = array_values($item['units']);
        }
        unset($item);
        if ($find !== '') {
            foreach ($items as &$item) {
                $item['units'] = array_values(array_filter($item['units'], static fn (array $u): bool => $u['bars'] !== []));
            }
            unset($item);
            $items = array_filter($items, static fn (array $i): bool => $i['units'] !== []);
        }

        // Each month over its days: its name, and its short one for a month
        // with too few days in the window to hold the name.
        $months = [];
        foreach ($list as $day) {
            $date = new \DateTimeImmutable($day);
            $name = $date->format('F Y');
            if ($months !== [] && $months[count($months) - 1]['name'] === $name) {
                $months[count($months) - 1]['days']++;
            } else {
                $months[] = ['name' => $name, 'short' => $date->format('M'), 'days' => 1];
            }
        }

        return [
            'days'    => array_map(static fn (string $d): array => ['day' => $d, 'today' => $d === $today, 'closed' => !Availability::opensOn($d),
                                                                     'past' => $d < $today], $list),
            'months'  => $months,
            'items'   => array_values($items),
            'overdue' => self::overdue(),
        ];
    }

    /** Whether a rental answers a search: its renter, its number or a unit it holds. */
    private static function found(array $r, string $find): bool
    {
        $find = mb_strtolower(trim($find));
        $hay  = mb_strtolower(implode(' ', [(string) $r['name'], (string) $r['phone'], (string) $r['email'], '#' . (int) $r['id'], implode(' ', array_map(static fn (string $line, array $n): string => $line . ' ' . implode(' ', $n), array_keys($r['units']), $r['units']))]));

        // "#7" is that rental's number and nothing else; a bare number may be a telephone's digits as well.
        if (preg_match('/^#\s*(\d+)$/', $find, $m) === 1) {
            return (int) $m[1] === (int) $r['id'];
        }

        return str_contains($hay, $find) || $find === (string) (int) $r['id'];
    }

    /**
     * A DAY'S SHEET: the rentals picked up or delivered that day, those picked
     * up at a time in its order first, and those due back, each with its
     * renter, items and units.
     *
     * @return array{pickups: list<array<string, mixed>>, returns: list<array<string, mixed>>}
     */
    public static function sheet(string $day): array
    {
        $pdo   = Database::getInstance();
        $start = $pdo->prepare(
            "SELECT DISTINCT r.* FROM rentals r JOIN rental_lines l ON l.rental_id = r.id
             WHERE l.pickup_on = ? AND r.status IN ('requested', 'confirmed', 'out') ORDER BY r.delivery, r.pickup_time IS NULL, r.pickup_time, r.name, r.id"
        );
        $start->execute([$day]);
        $back = $pdo->prepare(
            "SELECT DISTINCT r.* FROM rentals r JOIN rental_lines l ON l.rental_id = r.id
             WHERE l.return_on = ? AND r.status IN ('confirmed', 'out', 'returned') ORDER BY r.delivery, r.name, r.id"
        );
        $back->execute([$day]);
        $with = static fn (array $rows): array => array_map(static fn (array $r): array => $r + ['lines' => Rental::lines((int) $r['id'])], $rows);

        return ['pickups' => $with($start->fetchAll(PDO::FETCH_ASSOC)), 'returns' => $with($back->fetchAll(PDO::FETCH_ASSOC))];
    }

    /** @return list<array<string, mixed>> rentals out past their return day, oldest first */
    public static function overdue(): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT DISTINCT r.* FROM rentals r JOIN rental_lines l ON l.rental_id = r.id JOIN rental_line_units lu ON lu.line_id = l.id
             WHERE r.status = 'out' AND lu.back_at IS NULL AND l.return_on < ? ORDER BY r.return_on, r.id"
        );
        $stmt->execute([Dates::today()]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> reservation requests waiting on staff, oldest first */
    public static function requested(): array
    {
        return Database::getInstance()->query("SELECT * FROM rentals WHERE status = 'requested' ORDER BY created_at, id")->fetchAll(PDO::FETCH_ASSOC);
    }
}
