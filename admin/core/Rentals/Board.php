<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use PDO;

/**
 * THE RENTALS AS STAFF RUN THEM, DAY BY DAY (Rentals → Calendar, the day
 * sheet, the dashboard): each unit across days, booked, out, due back,
 * overdue or out of service; a day's pickups and returns; what is overdue; and
 * what waits on staff.
 */
final class Board
{
    /** What a unit is on a day, by the word the calendar marks it with. */
    public const MARKS = [
        'booked'   => 'Booked',
        'out'      => 'Out',
        'due'      => 'Due back',
        'overdue'  => 'Overdue',
        'service'  => 'Out of service',
    ];

    /**
     * EACH MARK AS A STATUS CHIP (`.status`, the order chip's component): its
     * glyph, and its tone, the accent's for a unit out or due back today and
     * none for the rest, so the glyph says overdue as it says every state.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const LOOKS = [
        'booked'  => ['calendar', ''],
        'out'     => ['arrow-right-arrow-left', 'status--active'],
        'due'     => ['arrow-rotate-left', 'status--active'],
        'overdue' => ['triangle-exclamation', ''],
        'service' => ['power-off', 'status--archived'],
    ];

    /**
     * EACH UNIT ACROSS `$days` DAYS FROM `$from`: its item, its number, and
     * for each day what it is then and the rental that makes it so.
     *
     * @return array{days: list<string>, units: list<array{item: string, item_id: int, unit_id: int, number: string,
     *               cells: array<string, array{mark: string, rental: ?int}>}>}
     */
    public static function calendar(string $from, int $days): array
    {
        $days  = max(1, min(62, $days));
        $list  = [];
        for ($i = 0; $i < $days; $i++) {
            $list[] = Availability::plusDays($from, $i);
        }
        $last  = end($list);
        $today = Dates::today();
        $pdo   = Database::getInstance();
        $units = $pdo->query(
            "SELECT u.id, u.number, u.post_id, p.title FROM rental_units u JOIN posts p ON p.id = u.post_id
             WHERE u.retired_at IS NULL AND p.status <> 'trash' ORDER BY p.title, p.id, u.position, u.id"
        )->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($units as $u) {
            $rows[(int) $u['id']] = ['item' => (string) $u['title'], 'item_id' => (int) $u['post_id'], 'unit_id' => (int) $u['id'],
                'number' => (string) $u['number'], 'cells' => array_fill_keys($list, ['mark' => '', 'rental' => null])];
        }

        // RENTALS that take a unit on a day of the span: confirmed or asked for
        // booked; out, its return day due and each day after it overdue.
        $stmt = $pdo->prepare(
            "SELECT lu.unit_id, l.pickup_on, l.return_on, lu.out_at, lu.back_at, r.id AS rental, r.status
             FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id JOIN rentals r ON r.id = l.rental_id
             WHERE r.status IN ('requested', 'confirmed', 'out', 'pending') AND (r.status <> 'pending' OR r.held_until > UTC_TIMESTAMP())
               AND l.pickup_on <= ? AND (l.return_on >= ? OR (r.status = 'out' AND lu.back_at IS NULL))"
        );
        $stmt->execute([$last, $from]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $unit = (int) $r['unit_id'];
            if (!isset($rows[$unit])) {
                continue;
            }
            $out  = $r['status'] === 'out' && $r['out_at'] !== null && $r['back_at'] === null;
            foreach ($list as $day) {
                $mark = '';
                if ($day >= $r['pickup_on'] && $day <= $r['return_on']) {
                    $mark = $out ? ($day === $r['return_on'] ? 'due' : 'out') : 'booked';
                } elseif ($out && $day > $r['return_on'] && $day <= $today) {
                    $mark = 'overdue';
                }
                if ($mark !== '' && $rows[$unit]['cells'][$day]['mark'] !== 'overdue') {
                    $rows[$unit]['cells'][$day] = ['mark' => $mark, 'rental' => (int) $r['rental']];
                }
            }
        }

        // OUT OF SERVICE.
        $stmt = $pdo->prepare('SELECT unit_id, starts_on, ends_on FROM rental_outages WHERE starts_on <= ? AND ends_on >= ?');
        $stmt->execute([$last, $from]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
            foreach ($list as $day) {
                if (isset($rows[(int) $o['unit_id']]) && $day >= $o['starts_on'] && $day <= $o['ends_on'] && $rows[(int) $o['unit_id']]['cells'][$day]['mark'] === '') {
                    $rows[(int) $o['unit_id']]['cells'][$day] = ['mark' => 'service', 'rental' => null];
                }
            }
        }

        return ['days' => $list, 'units' => array_values($rows)];
    }

    /**
     * A DAY'S SHEET: the rentals picked up or delivered that day, and those due
     * back, each with its renter, items and units.
     *
     * @return array{pickups: list<array<string, mixed>>, returns: list<array<string, mixed>>}
     */
    public static function sheet(string $day): array
    {
        $pdo   = Database::getInstance();
        $start = $pdo->prepare(
            "SELECT DISTINCT r.* FROM rentals r JOIN rental_lines l ON l.rental_id = r.id
             WHERE l.pickup_on = ? AND r.status IN ('requested', 'confirmed', 'out') ORDER BY r.delivery, r.name, r.id"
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
