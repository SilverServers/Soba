<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Documents\Documents;
use Cms\Helpers\Dates;
use Cms\Models\Order;
use PDO;

/**
 * A RENTAL MOVED to other days, to other units of the same items, or both:
 * one set of rules for the calendar, where it is dragged, and for its own
 * screen's Change days or unit.
 *
 * ── WHAT CAN MOVE, AND WHERE ────────────────────────────────────────────────
 * A rental requested or confirmed, never one paying, out, back or let go. A
 * move keeps its number of days: every line goes by as many days as its pickup
 * does. The new days are held to the rules a renter's are (`Availability`):
 * not passed, and open for the pickup and the return where Settings → Rentals
 * asks it; how long it is was settled when it was made. Every unit it takes
 * has to be in service and free on the new days, its turnaround included, and
 * a unit is changed only for another of the same item. One that cannot is
 * refused whole, saying why (`plan()`), and nothing changes.
 *
 * ── WHAT STAYS, AND WHAT IS ASKED AGAIN ─────────────────────────────────────
 * The price is the one its renter agreed to. `plan()` says what the new days
 * would come to where they would cost something else, as they do on a site
 * that charges nothing for the days it is closed. A document signed for the
 * earlier days is kept as it was signed and no longer counts
 * (`superseded_at`), so it is signed again, on the rental's page or at the
 * counter. A deposit's hold that would run out before the new return day is
 * let go, to be approved again at pickup (`Deposit::again()`). The pickup's
 * reminder goes again, for the new day.
 *
 * ── SHOWN, THEN DONE ────────────────────────────────────────────────────────
 * `plan()` is what the box before a move shows, and `make()` asks it again
 * with the units locked, as a checkout does (`Rental::holdFor()`), so two
 * people cannot put two rentals on one unit. The box carries the rental as it
 * was shown (`state()`): one that changed since is refused.
 */
final class Move
{
    /** The statuses a rental can be moved in. */
    public const FROM = ['requested', 'confirmed'];

    /**
     * What was asked for: its pickup day (`pickup`), a unit in place of each
     * (`unit[line id][unit id]`), and a pickup time where the new day needs
     * one (`time`). What is left out stays as it is.
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $lines `Rental::lines()`
     * @param array<mixed>               $in
     * @return array{pickup: string, units: array<int, array<int, int>>, time: ?string}
     */
    public static function read(array $rental, array $lines, array $in): array
    {
        $units = [];
        foreach ($lines as $line) {
            foreach ($line['units'] as $u) {
                $typed = is_array($in['unit'] ?? null) ? ($in['unit'][(int) $line['id']] ?? null) : null;
                $typed = is_array($typed) ? ($typed[(int) $u['unit_id']] ?? null) : null;
                $units[(int) $line['id']][(int) $u['unit_id']] = is_scalar($typed) && (int) $typed > 0 ? (int) $typed : (int) $u['unit_id'];
            }
        }
        $time = is_string($in['time'] ?? null) ? trim($in['time']) : '';

        return ['pickup' => is_string($in['pickup'] ?? null) ? trim($in['pickup']) : (string) $rental['pickup_on'],
            'units' => $units, 'time' => $time !== '' ? $time : null];
    }

    /**
     * WHAT THE MOVE WOULD DO, or why it cannot be made.
     *
     *   why     each reason it is refused, a sentence; [] when it can be made
     *   change  whether anything changes at all, and `days` whether its days do
     *   by      how many days it goes by, back when below nothing
     *   to      the rental as it would be: `pickup_on`, `return_on`, `pickup_time`
     *   lines   each line's id, title and days as they would be, and its units,
     *           each with the unit it is and the one it would be
     *   time    a pickup time the new day's hours refuse: why, and the time the
     *           day opens, for the box to ask for another; null when it stands
     *   price   its rental fee, which stays; `now`, what the new days would come
     *           to at today's rates, null where they would come to the same
     *   deposit whether the hold on the card is let go to be approved again
     *   sign    the titles of the documents to be signed again
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $lines `Rental::lines()`
     * @param array{pickup: string, units: array<int, array<int, int>>, time: ?string} $asked `read()`
     * @return array{why: list<string>, change: bool, days: bool, by: int, to: array<string, mixed>, lines: list<array<string, mixed>>,
     *               time: array{why: string, opens: string}|null, price: int, now: ?int, deposit: bool, sign: list<string>}
     */
    public static function plan(array $rental, array $lines, array $asked): array
    {
        $plan = ['why' => [], 'change' => false, 'days' => false, 'by' => 0, 'to' => $rental, 'lines' => [], 'time' => null,
            'price' => array_sum(array_map(static fn (array $l): int => (int) $l['fee'], $lines)), 'now' => null, 'deposit' => false, 'sign' => []];
        if (!in_array((string) $rental['status'], self::FROM, true)) {
            $plan['why'][] = self::fixed((string) $rental['status']);

            return $plan;
        }
        if (!Availability::isDay($asked['pickup'])) {
            $plan['why'][] = 'Choose a pickup day.';

            return $plan;
        }
        $by = (int) (new \DateTimeImmutable((string) $rental['pickup_on']))->diff(new \DateTimeImmutable($asked['pickup']))->format('%r%a');
        $plan['by']   = $by;
        $plan['days'] = $by !== 0;
        $plan['to']   = ['pickup_on' => $asked['pickup'], 'return_on' => Availability::plusDays((string) $rental['return_on'], $by)] + $rental;

        $taking = [];
        foreach ($lines as $line) {
            $first = Availability::plusDays((string) $line['pickup_on'], $by);
            $last  = Availability::plusDays((string) $line['return_on'], $by);
            $names = self::numbers((int) $line['post_id']);
            $units = [];
            foreach ($line['units'] as $u) {
                $was = (int) $u['unit_id'];
                $is  = $asked['units'][(int) $line['id']][$was] ?? $was;
                $units[] = ['was' => $was, 'is' => $is, 'was_number' => (string) $u['number'], 'is_number' => $names[$is] ?? ($is === $was ? (string) $u['number'] : '')];
                $plan['change'] = $plan['change'] || $is !== $was;
                $taking[] = ['line' => $line, 'unit' => $is, 'was' => $was, 'number' => $names[$is] ?? '', 'first' => $first, 'last' => $last];
            }
            $plan['lines'][] = ['id' => (int) $line['id'], 'title' => (string) $line['title'], 'quantity' => (int) $line['quantity'],
                'pickup_on' => $first, 'return_on' => $last, 'units' => $units];
        }
        $plan['change'] = $plan['change'] || $plan['days'];
        if (!$plan['change']) {
            return $plan;
        }

        if ($plan['days']) {
            array_push($plan['why'], ...self::daysRefused($plan['lines'], !empty($rental['delivery'])));
        }
        array_push($plan['why'], ...self::unitsRefused($taking, (int) $rental['id'], $plan['days']));

        if ($plan['days'] && $plan['why'] === []) {
            $plan = self::daysChanged($plan, $rental, $lines, $asked['time']);
        }

        return $plan;
    }

    /**
     * MOVE IT, as the box showed it: null when done, else why not. What was
     * done is left in `$said`, in a sentence.
     *
     * @param array<string, mixed> $rental
     * @param array{pickup: string, units: array<int, array<int, int>>, time: ?string} $asked `read()`
     * @param string $seen `state()` as the box had it
     * @param bool   $tell whether the renter is emailed the new days; never for a unit alone
     */
    public static function make(array $rental, array $asked, string $seen, bool $tell, ?int $userId, string &$said = ''): ?string
    {
        $id  = (int) $rental['id'];
        $pdo = Database::getInstance();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            // EVERY UNIT OF ITS ITEMS, LOCKED in the order a checkout locks them, then the rental itself.
            $pdo->prepare('SELECT u.id FROM rental_units u WHERE u.post_id IN (SELECT l.post_id FROM rental_lines l WHERE l.rental_id = ?) ORDER BY u.id FOR UPDATE')->execute([$id]);
            $pdo->prepare('SELECT id FROM rentals WHERE id = ? FOR UPDATE')->execute([$id]);
            $rental = Rental::find($id) ?? $rental;
            $lines  = Rental::lines($id);
            $plan   = self::plan($rental, $lines, $asked);
            $why    = !hash_equals(self::state($rental, $lines), $seen) ? ['It changed while you were looking. This is how it stands now.']
                : ($plan['time'] !== null ? [$plan['time']['why']] : $plan['why']);
            if ($why !== [] || !$plan['change']) {
                $pdo->rollBack();

                return $why !== [] ? implode(' ', $why) : 'Nothing was changed: choose another day or another unit.';
            }

            $was = Basket::spanWords((string) $rental['pickup_on'], (string) $rental['return_on']);
            $now = Basket::spanWords((string) $plan['to']['pickup_on'], (string) $plan['to']['return_on']);
            $log = $plan['days'] ? ['Moved to ' . $now . '. It was ' . $was . '.'] : [];
            if ($plan['days']) {
                self::writeDays($pdo, $rental, $lines, $plan);
                if ((string) $plan['to']['pickup_time'] !== (string) $rental['pickup_time']) {
                    $log[] = 'Its pickup is at ' . Availability::timeName((string) $plan['to']['pickup_time']) . ', where it was at ' . Availability::timeName((string) $rental['pickup_time']) . '.';
                }
            }
            array_push($log, ...self::writeUnits($pdo, $plan['lines']));
            if ($plan['sign'] !== []) {
                $log[] = 'To be signed again for the new days: ' . implode(', ', $plan['sign']) . '.';
            }
            if ($plan['days'] && !$tell) {
                $log[] = 'The renter was not emailed.';
            }
            Rental::log($id, implode(' ', $log), $userId, $pdo);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $said = $plan['days'] ? 'Moved to ' . $now . '.' : 'Moved.';
        if ($plan['deposit']) {
            $said .= ' ' . Deposit::again(Rental::find($id) ?? $rental, $userId);
        }
        if ($plan['days'] && (int) ($rental['order_id'] ?? 0) > 0) {
            Order::addNote((int) $rental['order_id'], 'Rental #' . $id . ' moved to ' . $now . '. It was ' . $was . '.', false, 'Rentals');
        }
        if ($plan['days'] && $tell) {
            $said .= RentalMail::moved(Rental::find($id) ?? $rental, $was) ? ' The renter was emailed the new days.' : ' The renter was not emailed: its history says why.';
        }

        return null;
    }

    /**
     * The rental as a box shows it: its status, its days and its units, so a
     * move asked for from an older view is refused.
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $lines
     */
    public static function state(array $rental, array $lines): string
    {
        return sha1(implode('|', [(int) $rental['id'], (string) $rental['status'], (string) $rental['pickup_on'], (string) $rental['return_on'], (string) $rental['pickup_time'],
            ...array_map(static fn (array $l): string => (int) $l['id'] . ':' . implode(',', array_map(static fn (array $u): int => (int) $u['unit_id'], $l['units'])), $lines)]));
    }

    /**
     * Every unit in service of an item, id => number, for choosing one.
     *
     * @return array<int, string>
     */
    public static function numbers(int $postId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT id, number FROM rental_units WHERE post_id = ? AND retired_at IS NULL ORDER BY position, id');
        $stmt->execute([$postId]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Why a rental in this status is not moved. */
    private static function fixed(string $status): string
    {
        return match ($status) {
            'out'      => 'This rental is out, so its days and units stay as they are.',
            'returned' => 'This rental is back, so its days and units stay as they are.',
            'pending'  => 'This rental is still being paid for.',
            default    => 'This rental is ' . mb_strtolower(Rental::STATUSES[$status] ?? $status) . '.',
        };
    }

    /**
     * What is wrong with the new days themselves: a pickup that has passed, or
     * a day it is closed.
     *
     * @param list<array<string, mixed>> $lines as they would be
     * @return list<string>
     */
    private static function daysRefused(array $lines, bool $delivered): array
    {
        $why   = [];
        $today = Dates::today();
        $open  = Settings::openDaysOnly();
        foreach ($lines as $line) {
            if ((string) $line['pickup_on'] < $today) {
                $why[] = Basket::dayWords((string) $line['pickup_on']) . ' has passed.';
                continue;
            }
            foreach ($open ? ['pickup_on' => $delivered ? 'delivery' : 'pickup', 'return_on' => 'return'] : [] as $what => $name) {
                if (!Availability::opensOn((string) $line[$what])) {
                    $why[] = 'It is closed on ' . Basket::dayWords((string) $line[$what]) . ', the new ' . $name . ' day.';
                }
            }
        }

        return array_values(array_unique($why));
    }

    /**
     * Each unit it cannot have: one of another item or not in service, one
     * chosen twice, and one taken, saying by what and which are free.
     *
     * @param list<array<string, mixed>> $taking
     * @param bool $days whether its days change, and so every unit is asked for again
     * @return list<string>
     */
    private static function unitsRefused(array $taking, int $id, bool $days): array
    {
        $why = [];
        foreach ($taking as $i => $t) {
            if ($t['number'] === '') {
                $why[] = $t['unit'] === $t['was'] ? 'A unit of ' . $t['line']['title'] . ' it has is not in service any more: choose another.'
                    : 'Choose a unit of ' . $t['line']['title'] . ' that is in service.';
                continue;
            }
            foreach (array_slice($taking, 0, $i) as $other) {
                if ($other['unit'] === $t['unit'] && $t['first'] <= $other['last'] && $t['last'] >= $other['first']) {
                    $why[] = $t['number'] . ' is in this rental already.';
                    continue 2;
                }
            }
            if (!$days && $t['unit'] === $t['was']) {
                continue;
            }
            $free = Availability::freeUnits((int) $t['line']['post_id'], $t['first'], $t['last'], $id);
            if (!in_array($t['unit'], $free, true)) {
                $names  = array_intersect_key(self::numbers((int) $t['line']['post_id']), array_flip(array_diff($free, array_column($taking, 'unit'))));
                $why[]  = $t['line']['title'] . ' ' . $t['number'] . ' is not free ' . Basket::spanWords($t['first'], $t['last']) . ': '
                    . self::holder($t['unit'], $t['first'], $t['last'], $id) . '.'
                    . ($names !== [] ? ' Free then: ' . implode(', ', array_slice($names, 0, 6)) . '.' : ' None of its other units is free then.');
            }
        }

        return array_values(array_unique($why));
    }

    /** What has a unit on some of these days, in words: "rental #14 has it Fri, Jan 8 to Sun, Jan 10". */
    private static function holder(int $unitId, string $first, string $last, int $except): string
    {
        $gap  = Settings::gapDays();
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('SELECT starts_on, ends_on FROM rental_outages WHERE unit_id = ? AND starts_on <= ? AND ends_on >= ? ORDER BY starts_on LIMIT 1');
        $stmt->execute([$unitId, Availability::plusDays($last, $gap), $first]);
        if (is_array($out = $stmt->fetch(PDO::FETCH_ASSOC))) {
            return 'it is out of service ' . Units::spanWords((string) $out['starts_on'], (string) $out['ends_on']);
        }
        $stmt = $pdo->prepare(
            "SELECT r.id, r.status, l.pickup_on, l.return_on FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id JOIN rentals r ON r.id = l.rental_id
              WHERE lu.unit_id = ? AND r.id <> ? AND r.status IN ('pending', 'requested', 'confirmed', 'out') AND (r.status <> 'pending' OR r.held_until > UTC_TIMESTAMP())
                AND l.pickup_on <= ? AND (l.return_on >= ? OR r.status = 'out') ORDER BY l.pickup_on LIMIT 1"
        );
        $stmt->execute([$unitId, $except, Availability::plusDays($last, $gap), Availability::plusDays($first, -$gap)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return 'something else has it';
        }

        return 'rental #' . (int) $row['id'] . ' has it ' . Basket::spanWords((string) $row['pickup_on'], (string) $row['return_on'])
            . ($gap > 0 ? ', with ' . $gap . ($gap === 1 ? ' day' : ' days') . ' for turnaround' : '');
    }

    /**
     * What goes with new days: a pickup time their hours refuse, what they
     * would come to, a deposit's hold too short for them, and what is signed again.
     *
     * @param array<string, mixed>       $plan
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private static function daysChanged(array $plan, array $rental, array $lines, ?string $time): array
    {
        if ((string) ($rental['pickup_time'] ?? '') !== '' && empty($rental['delivery'])) {
            $at  = $time ?? substr((string) $rental['pickup_time'], 0, 5);
            $why = Availability::pickupTimeProblem((string) $plan['to']['pickup_on'], $at);
            if ($why !== null) {
                $plan['time'] = ['why' => $why, 'opens' => (string) (Availability::hoursOn((string) $plan['to']['pickup_on'])['opens'] ?? $at)];
            } elseif ($time !== null) {
                $plan['to']['pickup_time'] = (string) \Cms\Bookings\Schedule::time($at);
            }
        }

        // THE NEW DAYS' PRICE BESIDE THE OLD ONES', both at today's rates, so a
        // rate changed since it was agreed is not taken for the move's doing.
        $was = $now = 0;
        foreach ($lines as $i => $line) {
            $item = Item::find((int) $line['post_id']);
            $old  = $item !== null ? Basket::quote($item, (string) $line['pickup_on'], (string) $line['return_on'], (int) $line['quantity']) : null;
            $new  = $item !== null ? Basket::quote($item, (string) $plan['lines'][$i]['pickup_on'], (string) $plan['lines'][$i]['return_on'], (int) $line['quantity']) : null;
            if ($old === null || $new === null) {
                $was = $now = 0;
                break;
            }
            $was += $old['fee'];
            $now += $new['fee'];
        }
        $plan['now'] = $now !== $was && $now !== $plan['price'] ? $now : null;

        $ends            = Deposit::runsOut($rental);
        $plan['deposit'] = $ends !== null && $ends <= (string) $plan['to']['return_on'];
        $plan['sign']    = array_column(Documents::signedNow((int) $rental['id']), 'title');

        return $plan;
    }

    /**
     * THE DAYS, WRITTEN: every line by as many days, the rental's own, its
     * pickup's reminder to go again, what was signed for the days it had, and
     * its order's lines, which name their days.
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>       $plan
     */
    private static function writeDays(PDO $pdo, array $rental, array $lines, array $plan): void
    {
        $id   = (int) $rental['id'];
        $line = $pdo->prepare('UPDATE rental_lines SET pickup_on = ?, return_on = ? WHERE id = ?');
        $item = $pdo->prepare('UPDATE order_items SET name = ? WHERE id = ? AND order_id = ?');
        foreach ($plan['lines'] as $i => $l) {
            $line->execute([$l['pickup_on'], $l['return_on'], $l['id']]);
            if ((int) ($lines[$i]['order_item_id'] ?? 0) > 0) {
                // As the checkout wrote it (`Basket`), in the site's own words.
                $item->execute([mb_substr($l['title'] . ' — ' . Times::span((string) $l['pickup_on'], (string) $l['return_on'])['words'], 0, 255), (int) $lines[$i]['order_item_id'], (int) $rental['order_id']]);
            }
        }
        $pdo->prepare('UPDATE rentals SET pickup_on = ?, return_on = ?, pickup_time = ?, pickup_reminded_at = NULL WHERE id = ?')
            ->execute([$plan['to']['pickup_on'], $plan['to']['return_on'], $plan['to']['pickup_time'], $id]);
        $pdo->prepare('UPDATE document_signatures SET superseded_at = NOW() WHERE rental_id = ? AND superseded_at IS NULL')->execute([$id]);
    }

    /**
     * The units, written, and each one changed said.
     *
     * @param list<array<string, mixed>> $lines `plan()`'s
     * @return list<string>
     */
    private static function writeUnits(PDO $pdo, array $lines): array
    {
        $said = [];
        $drop = $pdo->prepare('DELETE FROM rental_line_units WHERE line_id = ? AND unit_id = ?');
        $add  = $pdo->prepare('INSERT INTO rental_line_units (line_id, unit_id) VALUES (?, ?)');
        foreach ($lines as $line) {
            $changed = array_values(array_filter($line['units'], static fn (array $u): bool => $u['is'] !== $u['was']));
            foreach ($changed as $u) {
                $drop->execute([$line['id'], $u['was']]);
            }
            foreach ($changed as $u) {
                $add->execute([$line['id'], $u['is']]);
                $said[] = $line['title'] . ': ' . $u['is_number'] . ' in place of ' . $u['was_number'] . '.';
            }
        }

        return $said;
    }
}
