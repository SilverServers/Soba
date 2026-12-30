<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Site\Words;
use PDO;

/**
 * A RENTAL: one basket's rental lines, each an item, how many of it, and a
 * span, with the units each takes, its renter, its deposit and its history.
 * Its states are named in migration 165.
 *
 * ── HELD AT THE CHECKOUT, UNDER A LOCK (`holdFor()`) ────────────────────────
 * Before the order is written, the units of every item in the basket are
 * locked (`SELECT … FOR UPDATE`), each line is asked again whether enough of
 * its item's units are free, and the free ones it takes are named: all of a
 * basket's lines or none, so two renters cannot both take the last unit, and
 * one who took it while this one was checking out is told which line. Paid by
 * card, the rental is `pending`, its units held while its hold lasts; a
 * reservation request is `requested`, held until staff confirm or decline it.
 */
final class Rental
{
    public const STATUSES = [
        'pending'   => 'Paying',
        'requested' => 'Requested',
        'confirmed' => 'Confirmed',
        'out'       => 'Out',
        'returned'  => 'Returned',
        'declined'  => 'Declined',
        'cancelled' => 'Cancelled',
    ];

    /** What a rental's status is called, in the language of the page a visitor reads. */
    public static function statusLabel(string $status): string
    {
        return isset(self::STATUSES[$status]) ? Words::label('rental_' . $status) : $status;
    }

    /** A rental not yet over: its units are its own on its days. */
    public const LIVE = ['pending', 'requested', 'confirmed', 'out'];

    /**
     * HOLD A BASKET'S RENTAL LINES as one rental, or throw naming the line
     * that cannot be had. Returns the new rental's id.
     *
     * @param list<array{post_id: int, title: string, quantity: int, pickup: string, return: string, days: int,
     *                   unit_fee: int, fee: int, parts: list<array<string, mixed>>, deposit: int, booking: string}> $lines
     * @param array{name?: string, email?: string, phone?: string, member_id?: ?int, delivery?: bool,
     *              delivery_address?: string, delivery_notes?: string, created_by?: ?int,
     *              address?: ?string, pickup_time?: ?string, jobsite?: ?string,
     *              answers?: array<string, array{label: string, value: string}>,
     *              fees?: list<array{label: string, amount: int, taxed: bool}>} $who
     *        what its agreement needs, each as Settings → Rentals asks it: the renter's street
     *        address, a pickup's time ('HH:MM:00') and where it will be used, and the answers to
     *        the rental's own questions (`Questions`); null or left out when not asked. Its fees
     *        as its order has them, or, left out, worked out from the lines (`Fees`), as for a
     *        rental staff add
     * @param bool $card   paid by card on Stripe's page now; false for a reservation request
     * @param bool $anyway  a rental staff add past the rules (`Counter::rentAnyway()`): with too
     *                      few units free, the item's others in service are taken too
     * @param ?string $status the status it starts at, when not by `$card` (`confirmed` for staff)
     */
    public static function holdFor(array $lines, array $who, bool $card, bool $anyway = false, ?string $status = null): int
    {
        if ($lines === []) {
            throw new \InvalidArgumentException('A rental needs a line.');
        }
        $pdo = Database::getInstance();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            // EVERY UNIT OF EVERY ITEM IN THE BASKET, LOCKED, in id order, so two
            // checkouts wanting the same items queue rather than both take one.
            $posts = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['post_id'], $lines)));
            $marks = implode(',', array_fill(0, count($posts), '?'));
            $pdo->prepare("SELECT id FROM rental_units WHERE post_id IN ($marks) ORDER BY id FOR UPDATE")->execute($posts);

            $taking = [];
            foreach ($lines as $i => $line) {
                $free = array_values(array_diff(
                    Availability::freeUnits((int) $line['post_id'], (string) $line['pickup'], (string) $line['return']),
                    $taking[(int) $line['post_id']] ?? []
                ));
                if (count($free) < (int) $line['quantity'] && $anyway) {
                    $all = $pdo->prepare('SELECT id FROM rental_units WHERE post_id = ? AND retired_at IS NULL ORDER BY position, id');
                    $all->execute([(int) $line['post_id']]);
                    $free = array_values(array_unique(array_merge($free, array_diff(array_map('intval', $all->fetchAll(PDO::FETCH_COLUMN)),
                        $taking[(int) $line['post_id']] ?? []))));
                }
                if (count($free) < (int) $line['quantity']) {
                    throw new Unavailable($i, count($free) === 0
                        ? Words::label('rent_lost', ['title' => (string) $line['title']])
                        : Words::label('rent_lost_only' . (count($free) === 1 ? '_one' : '_many'), ['title' => (string) $line['title'], 'n' => count($free)]));
                }
                $lines[$i]['units'] = array_slice($free, 0, (int) $line['quantity']);
                $taking[(int) $line['post_id']] = array_merge($taking[(int) $line['post_id']] ?? [], $lines[$i]['units']);
            }

            $pickup  = min(array_column($lines, 'pickup'));
            $return  = max(array_column($lines, 'return'));
            $deposit = self::depositTotal(array_sum(array_map(static fn (array $l): int => (int) $l['deposit'], $lines)));
            $how     = self::depositHow($card, $pickup, $return);
            $pdo->prepare(
                'INSERT INTO rentals (token, status, kind, held_until, pickup_on, pickup_time, return_on, member_id, name, email, phone, address,
                                      delivery, delivery_address, delivery_notes, answers, fees, jobsite, deposit_total, deposit_how, created_by)
                 VALUES (?, ?, ?, ' . ($card && $status === null ? 'UTC_TIMESTAMP() + INTERVAL ' . Settings::holdMinutes() . ' MINUTE' : 'NULL') . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                bin2hex(random_bytes(16)), $status ?? ($card ? 'pending' : 'requested'), $card ? 'online' : 'reserve', $pickup,
                self::nullIfBlank($who['pickup_time'] ?? null), $return,
                $who['member_id'] ?? null, (string) ($who['name'] ?? ''), (string) ($who['email'] ?? ''), (string) ($who['phone'] ?? ''),
                self::nullIfBlank($who['address'] ?? null),
                !empty($who['delivery']) ? 1 : 0, (string) ($who['delivery_address'] ?? ''), (string) ($who['delivery_notes'] ?? ''),
                !empty($who['answers']) ? json_encode($who['answers'], JSON_THROW_ON_ERROR) : null,
                Fees::forStore($who['fees'] ?? Fees::forLines(array_map(static fn (array $l): array => ['post_id' => (int) $l['post_id'], 'fee' => (int) $l['fee']], $lines))),
                self::nullIfBlank($who['jobsite'] ?? null),
                $deposit, $how, $who['created_by'] ?? null,
            ]);
            $id = (int) $pdo->lastInsertId();

            $line = $pdo->prepare('INSERT INTO rental_lines (rental_id, post_id, title, quantity, pickup_on, return_on, days, unit_fee, fee, parts, deposit, booking, position)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $unit = $pdo->prepare('INSERT INTO rental_line_units (line_id, unit_id) VALUES (?, ?)');
            foreach (array_values($lines) as $position => $l) {
                $line->execute([$id, (int) $l['post_id'], mb_substr((string) $l['title'], 0, 255), (int) $l['quantity'], $l['pickup'], $l['return'],
                    (int) $l['days'], (int) $l['unit_fee'], (int) $l['fee'], json_encode($l['parts'], JSON_THROW_ON_ERROR), (int) $l['deposit'],
                    (string) $l['booking'], $position]);
                $lineId = (int) $pdo->lastInsertId();
                foreach ($l['units'] as $unitId) {
                    $unit->execute([$lineId, $unitId]);
                }
            }
            self::log($id, $status === 'confirmed' ? 'Added in the admin' . ($anyway ? ', past the rules named.' : '.')
                : ($card ? 'Held while it is paid for on Stripe\'s page.' : 'Asked for as a reservation request.'), $who['created_by'] ?? null, $pdo);
            if ($status === 'confirmed') {
                $pdo->prepare('UPDATE rentals SET confirmed_at = NOW() WHERE id = ?')->execute([$id]);
            }
            $pdo->commit();

            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** A value kept as given, or NULL for one not asked or left blank. */
    private static function nullIfBlank(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /** Let go of a rental that was held for an order never written: it is removed, nothing having named it. */
    public static function release(int $id): void
    {
        Database::getInstance()->prepare('DELETE FROM rentals WHERE id = ? AND order_id IS NULL')->execute([$id]);
    }

    /**
     * The order a held rental belongs to, and each line's order line, in the
     * order the lines were held.
     *
     * @param list<int> $orderItemIds
     */
    public static function attach(int $id, int $orderId, array $orderItemIds): void
    {
        $pdo = Database::getInstance();
        $pdo->prepare('UPDATE rentals SET order_id = ? WHERE id = ?')->execute([$orderId, $id]);
        $stmt = $pdo->prepare('SELECT id FROM rental_lines WHERE rental_id = ? ORDER BY position, id');
        $stmt->execute([$id]);
        $set = $pdo->prepare('UPDATE rental_lines SET order_item_id = ? WHERE id = ?');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $i => $lineId) {
            if (isset($orderItemIds[$i])) {
                $set->execute([(int) $orderItemIds[$i], (int) $lineId]);
            }
        }
        self::log($id, 'Order ' . '#' . $orderId . '.', null, $pdo);
    }

    /**
     * A RENTAL'S DEPOSITS, ADDED UP, and capped when the site caps them.
     */
    public static function depositTotal(int $sum): int
    {
        $cap = Settings::depositCap();

        return $cap > 0 ? min($sum, $cap) : max(0, $sum);
    }

    /**
     * HOW THE DEPOSIT IS TAKEN: a reservation's in person, unless the site
     * takes it as a paid-online rental's is; that one held on the card at
     * pickup, or, for a rental whose return day is further from its pickup
     * than a hold lasts (`Pricing::daysBetween()`), charged at pickup and
     * refunded at check-in.
     */
    public static function depositHow(bool $card, string $pickup, string $return): string
    {
        if (!$card && Settings::get('reserve_deposit') !== 'card') {
            return 'in_person';
        }

        return Pricing::daysBetween($pickup, $return) > Settings::holdDays() ? 'charge' : 'hold';
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rentals WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $stmt = Database::getInstance()->prepare('SELECT * FROM rentals WHERE token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Its lines, each with the units it takes.
     *
     * @return list<array<string, mixed>>
     */
    public static function lines(int $id): array
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM rental_lines WHERE rental_id = ? ORDER BY position, id');
        $stmt->execute([$id]);
        $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $units = $pdo->prepare('SELECT lu.*, u.number, u.serial FROM rental_line_units lu JOIN rental_units u ON u.id = lu.unit_id
                                WHERE lu.line_id = ? ORDER BY u.position, u.id');
        foreach ($lines as &$line) {
            $units->execute([(int) $line['id']]);
            $line['units'] = $units->fetchAll(PDO::FETCH_ASSOC);
            $line['parts'] = json_decode((string) ($line['parts'] ?? '[]'), true) ?: [];
        }
        unset($line);

        return $lines;
    }

    /** The customer Stripe made with the card an order's rentals were paid with (`Commerce\Stripe`). */
    public static function cardKept(int $orderId, string $customer): void
    {
        if (preg_match('/^cus_[A-Za-z0-9_]{1,100}$/', $customer) !== 1) {
            return;
        }
        Database::getInstance()->prepare('UPDATE rentals SET stripe_customer = ? WHERE order_id = ? AND stripe_customer IS NULL')
            ->execute([$customer, $orderId]);
    }

    /** @return array<string, mixed>|null the rental whose deposit is this payment */
    public static function byDepositIntent(string $intent): ?array
    {
        if ($intent === '') {
            return null;
        }
        $stmt = Database::getInstance()->prepare('SELECT * FROM rentals WHERE deposit_intent = ? LIMIT 1');
        $stmt->execute([$intent]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> an order's rentals */
    public static function forOrder(int $orderId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rentals WHERE order_id = ? ORDER BY id');
        $stmt->execute([$orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A STEP ON ITS HISTORY: who took it (a staff account, or none for the
     * renter or the site) and when.
     */
    public static function log(int $id, string $body, ?int $userId = null, ?PDO $pdo = null, string $kind = 'event'): void
    {
        ($pdo ?? Database::getInstance())->prepare('INSERT INTO rental_log (rental_id, kind, body, user_id) VALUES (?, ?, ?, ?)')
            ->execute([$id, $kind, $body, $userId]);
    }

    /**
     * Move it to `$status`, from one of `$from`, stamping what goes with it,
     * and log it. False when it was not in one of them (someone moved it
     * first): nothing changes.
     *
     * @param list<string> $from
     */
    public static function move(int $id, array $from, string $status, string $why, ?int $userId = null): bool
    {
        $marks = implode(',', array_fill(0, count($from), '?'));
        $stamp = match ($status) {
            'confirmed' => ', confirmed_at = COALESCE(confirmed_at, NOW())',
            'out'       => ', out_at = COALESCE(out_at, NOW())',
            'returned'  => ', returned_at = COALESCE(returned_at, NOW())',
            default     => '',
        };
        $stmt = Database::getInstance()->prepare(
            "UPDATE rentals SET status = ?, held_until = CASE WHEN ? = 'pending' THEN held_until ELSE NULL END $stamp
             WHERE id = ? AND status IN ($marks)"
        );
        $stmt->execute([$status, $status, $id, ...$from]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        self::log($id, $why, $userId);

        return true;
    }

    /**
     * LET GO OF A BASKET NEVER PAID: a pending rental whose hold ran out is
     * cancelled, its units free again, keeping when its hold ran out, so a
     * payment that comes after (`Lifecycle::paid()`) or another try at paying
     * (`Lifecycle::holdAgain()`) knows it was let go and not cancelled by
     * staff. Returns how many.
     */
    public static function sweep(): int
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->query("SELECT id FROM rentals WHERE status = 'pending' AND held_until IS NOT NULL AND held_until <= UTC_TIMESTAMP()");
        $let  = $pdo->prepare("UPDATE rentals SET status = 'cancelled' WHERE id = ? AND status = 'pending'");
        $done = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $let->execute([(int) $id]);
            if ($let->rowCount() === 1) {
                self::log((int) $id, 'Let go: it was not paid for while its units were held.');
                $done++;
            }
        }

        return $done;
    }

    /** Whether a cancelled rental was let go by the sweep, its hold having run out, rather than cancelled by staff. */
    public static function lapsed(array $rental): bool
    {
        return (string) $rental['status'] === 'cancelled' && $rental['held_until'] !== null;
    }
}
