<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\Commerce\Stripe;
use Cms\Database\Database;
use Cms\Helpers\Dates;
use PDO;

/**
 * WHAT A RENTAL IS CHARGED AT RETURN, beyond its days: hours of use over what
 * its days include, at its item's extra-hour rate; each day a unit came back
 * late, at its item's late rate or else its day rate; fuel to refill, its
 * amount given by staff; and the site's own fees at return, such as cleaning
 * (Settings → Rentals, `Fees::returns()`).
 *
 * When the last unit is back and any of it could be charged, the rental is
 * returned with its charges to settle (`rentals.charges_status` due), and its
 * screen offers each as worked out, for staff to change or waive
 * (`proposed()`); the site's own fees are offered unticked. Settled
 * (`settle()`), each is kept as charged or waived (`rental_charges`), what
 * they and any damage come to is kept from the deposit where it holds it
 * (`Deposit::keep()`), the rest of the deposit let go, and what the deposit
 * could not cover is owed (`rentals.charges_owed`): taken in person
 * (`Counter::payment()`, for `return`) or charged to the card a rental paid
 * online kept (`chargeCard()`). The renter is emailed the itemized statement
 * (`RentalMail::charges()`), and the agreement is written again with it.
 * With nothing to offer, a return settles as it always has.
 *
 * Amounts at return are as staff give them, with no tax added, as damage kept
 * from a deposit is.
 */
final class Charges
{
    /** What a charge at return is for, by its kind. */
    public const KINDS = ['hours' => 'Hours over', 'late' => 'Late', 'fuel' => 'Fuel', 'fee' => 'Fee'];

    /** The Stripe metadata that names a charge at return to the card kept. */
    public const KIND = 'rental_charges';

    /**
     * WHAT THIS RETURN MAY BE CHARGED, worked out from the units as they came
     * back: each unit over its hours, each unit back late, each unit back
     * with less fuel than it went out with (its amount for staff to give),
     * and each of the site's fees at return. Each with its reason, its amount
     * (null for staff to give) and whether it is offered ticked.
     *
     * @return list<array{kind: string, reason: string, amount: ?int, charge: bool}>
     */
    public static function proposed(int $rentalId): array
    {
        $closed = Settings::closedFree() ? Availability::closedDays() : [];
        $rows   = [];
        foreach (Rental::lines($rentalId) as $line) {
            $item  = Item::find((int) $line['post_id']);
            $extra = $item['extra'] ?? ['included' => null, 'hour' => null, 'late' => null];
            $late  = $extra['late'] ?? ($item['rates']['day'] ?? null);
            $days  = max(1, (int) $line['days']);
            foreach ($line['units'] as $u) {
                $name = (string) $line['title'] . ' ' . (string) $u['number'];

                // HOURS OVER what its days include, from the meter out and back.
                if ($extra['included'] !== null && $extra['hour'] !== null && $u['out_hours'] !== null && $u['back_hours'] !== null) {
                    $allowed = round($extra['included'] * $days, 1);
                    $over    = round((float) $u['back_hours'] - (float) $u['out_hours'] - $allowed, 1);
                    if ($over > 0) {
                        $rows[] = ['kind' => 'hours', 'charge' => true, 'amount' => (int) round($over * $extra['hour']),
                            'reason' => $name . ': ' . Agreement::hoursCount($over) . ' hour' . ($over == 1.0 ? '' : 's') . ' over the ' . Agreement::hoursCount($allowed)
                                . ' included in ' . $days . ' day' . ($days === 1 ? '' : 's') . ', at ' . Money::format($extra['hour']) . ' an hour'];
                    }
                }

                // DAYS LATE: each day after its return day to the day it came
                // back, a closed day free where Settings → Rentals says so.
                $backOn = self::dayOf($u['back_at'] ?? null);
                if ($late !== null && $backOn !== null && $backOn > (string) $line['return_on']) {
                    $lateDays = Pricing::daysBetween((string) $line['return_on'], $backOn, $closed);
                    $rows[]   = ['kind' => 'late', 'charge' => true, 'amount' => $lateDays * $late,
                        'reason' => $name . ': ' . $lateDays . ' day' . ($lateDays === 1 ? '' : 's') . ' late, back ' . Basket::dayWords($backOn)
                            . ', at ' . Money::format($late) . ' a day'];
                }

                // FUEL lower than it went out with: what refilling costs, given by staff.
                $out  = self::fuelRank((string) ($u['out_fuel'] ?? ''));
                $back = self::fuelRank((string) ($u['back_fuel'] ?? ''));
                if ($out > 0 && $back > 0 && $back < $out) {
                    $rows[] = ['kind' => 'fuel', 'charge' => true, 'amount' => null,
                        'reason' => $name . ': fuel back at ' . Agreement::FUEL[(string) $u['back_fuel']] . ', out at ' . Agreement::FUEL[(string) $u['out_fuel']]];
                }
            }
        }
        // THE SITE'S OWN FEES AT RETURN, offered unticked: staff tick what applies.
        foreach (Fees::returns() as $fee) {
            $rows[] = ['kind' => 'fee', 'charge' => false, 'amount' => $fee['amount'], 'reason' => $fee['name']];
        }

        return $rows;
    }

    /**
     * SETTLE THE RETURN as staff have it: each row offered, charged or waived,
     * its reason and amount as given (`charge[n]`, `reason[n]`, `amount[n]`).
     * Null when done, else what is wrong, and nothing is kept.
     *
     * @param array<string, mixed> $rental
     * @param array<mixed>         $typed
     */
    public static function settle(array $rental, array $typed, ?int $userId): ?string
    {
        $id = (int) $rental['id'];
        if ((string) $rental['status'] !== 'returned' || (string) ($rental['charges_status'] ?? '') !== 'due') {
            return 'This rental has no charges at return to settle.';
        }
        $rows = [];
        foreach (self::proposed($id) as $n => $offer) {
            $charge = !empty(((array) ($typed['charge'] ?? []))[$n]);
            $reason = trim((string) (((array) ($typed['reason'] ?? []))[$n] ?? $offer['reason']));
            $given  = trim((string) (((array) ($typed['amount'] ?? []))[$n] ?? ''));
            $amount = $given === '' ? null : Money::parse($given);
            if ($charge) {
                $which = 'Charge ' . ($n + 1) . ', ' . self::KINDS[$offer['kind']] . ',';
                if ($reason === '') {
                    return $which . ' does not say what it is for: the renter is told.';
                }
                if ($amount === null || $amount <= 0) {
                    return $given === '' ? $which . ' has no amount: give one, or untick it to waive it.' : $which . ' is not an amount, such as 40.00.';
                }
            }
            $rows[] = ['kind' => $offer['kind'], 'reason' => mb_substr($reason !== '' ? $reason : $offer['reason'], 0, 255),
                'amount' => max(0, (int) ($amount ?? $offer['amount'] ?? 0)), 'waived' => !$charge];
        }

        $damage  = self::damage($id);
        $charged = array_sum(array_map(static fn (array $r): int => $r['waived'] ? 0 : $r['amount'], $rows));
        $total   = $damage + $charged;

        // THE DEPOSIT: what is owed kept from it, as far as it goes, the rest let go.
        $kept  = 0;
        $holds = (int) $rental['deposit_total'] > 0 && in_array((string) $rental['deposit_status'], ['held', 'charged', 'taken'], true);
        if ($holds) {
            $kept = min($total, (int) $rental['deposit_total']);
            $why  = $kept > 0
                ? Deposit::keep($rental, $kept, self::why($id, $rows), $userId, $damage > 0 ? 'for damage and the charges at return' : 'for the charges at return')
                : Deposit::release($rental, $userId);
            if ($why !== null) {
                return 'The charges were not settled, as the deposit was not: ' . $why;
            }
        }
        $owed = $total - $kept;

        $pdo = Database::getInstance();
        $add = $pdo->prepare('INSERT INTO rental_charges (rental_id, kind, reason, amount, waived, position) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($rows as $n => $r) {
            $add->execute([$id, $r['kind'], $r['reason'], $r['amount'], $r['waived'] ? 1 : 0, $n]);
        }
        $pdo->prepare("UPDATE rentals SET charges_status = 'settled', charges_owed = ? WHERE id = ?")->execute([$owed, $id]);
        $said = array_map(static fn (array $r): string => $r['reason'] . ', ' . ($r['waived'] ? 'waived' : Money::format($r['amount'])), $rows);
        Rental::log($id, 'Charges at return settled: ' . ($said !== [] ? implode('; ', $said) . '. ' : '') . 'With damage, ' . Money::format($total)
            . ($holds ? ', ' . Money::format($kept) . ' kept from the deposit' : '') . ($owed > 0 ? ', ' . Money::format($owed) . ' owed' : '') . '.', $userId);

        return null;
    }

    /**
     * WHAT IS LEFT OWED: what the deposit did not cover, less what was taken
     * against it since, in person or on the card kept.
     *
     * @param array<string, mixed> $rental
     */
    public static function owed(array $rental): int
    {
        $owed = (int) ($rental['charges_owed'] ?? 0);
        if ($owed <= 0) {
            return 0;
        }
        $stmt = Database::getInstance()->prepare("SELECT COALESCE(SUM(amount), 0) FROM rental_payments WHERE rental_id = ? AND what = 'return'");
        $stmt->execute([(int) $rental['id']]);

        return max(0, $owed - (int) $stmt->fetchColumn());
    }

    /**
     * The charges kept for a rental, in order: each its kind, reason, amount
     * and whether it was waived.
     *
     * @return list<array<string, mixed>>
     */
    public static function of(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rental_charges WHERE rental_id = ? ORDER BY position, id');
        $stmt->execute([$rentalId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * THE ITEMIZED STATEMENT, as the renter reads it: each unit's damage kept,
     * each charge (a waived one said so), the total, what the deposit covered
     * and what is owed. Empty before the charges are settled.
     *
     * @param array<string, mixed> $rental
     * @return list<array{kind: string, label: string, value: string}>
     */
    public static function statement(array $rental): array
    {
        if ((string) ($rental['charges_status'] ?? '') !== 'settled') {
            return [];
        }
        $id    = (int) $rental['id'];
        $lines = [];
        foreach (Rental::lines($id) as $line) {
            foreach ($line['units'] as $u) {
                if ((int) $u['keep'] > 0) {
                    $lines[] = ['kind' => 'damage', 'label' => (string) $line['title'] . ' ' . (string) $u['number'] . ': damage, ' . trim((string) $u['notes']), 'value' => Money::format((int) $u['keep'])];
                }
            }
        }
        $total = self::damage($id);
        foreach (self::of($id) as $c) {
            $lines[] = ['kind' => (string) $c['kind'], 'label' => (string) $c['reason'], 'value' => (int) $c['waived'] === 1 ? 'Waived' : Money::format((int) $c['amount'])];
            $total  += (int) $c['waived'] === 1 ? 0 : (int) $c['amount'];
        }
        $lines[] = ['kind' => 'total', 'label' => 'Total', 'value' => Money::format($total)];
        $kept    = (int) ($rental['deposit_kept'] ?? 0);
        if ((int) $rental['deposit_total'] > 0) {
            $lines[] = ['kind' => 'kept', 'label' => 'Kept from your deposit of ' . Money::format((int) $rental['deposit_total']), 'value' => Money::format($kept)];
        }
        $owed = (int) ($rental['charges_owed'] ?? 0);
        if ($owed > 0) {
            $lines[] = ['kind' => 'owed', 'label' => 'Owed', 'value' => Money::format($owed)];
        }

        return $lines;
    }

    /**
     * CHARGE WHAT IS OWED TO THE CARD KEPT, the card a rental paid online
     * saved with the renter's Stripe customer at the checkout
     * (`Rental::cardKept()`): a payment Stripe takes without the renter
     * there, recorded as taken for the charges at return. Null when done,
     * else why not; a card that asks the renter to approve it, or is declined,
     * is said so, and what is owed is taken in person.
     *
     * @param array<string, mixed> $rental
     */
    public static function chargeCard(array $rental, ?int $userId): ?string
    {
        $id       = (int) $rental['id'];
        $owed     = self::owed($rental);
        $customer = (string) ($rental['stripe_customer'] ?? '');
        if ($owed <= 0) {
            return 'Nothing is owed for this rental\'s return.';
        }
        if ($customer === '') {
            return 'No card was kept for this rental: take what is owed in person.';
        }
        $cards  = Stripe::call('/v1/customers/' . rawurlencode($customer) . '/payment_methods?type=card&limit=1', null, null);
        $method = (string) ($cards['body']['data'][0]['id'] ?? '');
        if ($cards['error'] !== '' || $method === '') {
            return 'Stripe did not give the card kept' . ($cards['error'] !== '' ? ': ' . $cards['error'] : '') . '. Take what is owed in person.';
        }
        $label  = 'Charges at return for rental #' . $id;
        $answer = Stripe::call('/v1/payment_intents', [
            'amount'         => (string) $owed,
            'currency'       => strtolower(Money::currency()),
            'customer'       => $customer,
            'payment_method' => $method,
            'off_session'    => 'true',
            'confirm'        => 'true',
            'description'    => $label,
            'metadata'       => ['kind' => self::KIND, 'rental_id' => (string) $id],
        ], 'rental-charges-' . (string) $rental['token'] . '-' . $owed);
        $status = (string) ($answer['body']['status'] ?? '');
        if ($answer['error'] !== '' || $status !== 'succeeded') {
            $why = $answer['error'] !== '' ? $answer['error'] : ($status === 'requires_action' ? 'the card asks the renter to approve the payment' : 'the payment is ' . str_replace('_', ' ', $status));
            Rental::log($id, 'The card kept was not charged ' . Money::format($owed) . ': ' . $why . '.', $userId);

            return 'The card kept was not charged: ' . $why . '. Take what is owed in person.';
        }
        Database::getInstance()->prepare("INSERT INTO rental_payments (rental_id, what, method, amount, reference, user_id) VALUES (?, 'return', 'kept', ?, ?, ?)")
            ->execute([$id, $owed, mb_substr((string) ($answer['body']['id'] ?? ''), 0, 120), $userId]);
        Rental::log($id, Counter::FOR['return'] . ': ' . Money::format($owed) . ' charged to the card kept.', $userId);

        return null;
    }

    /** What the units' damage kept at check-in comes to. */
    private static function damage(int $rentalId): int
    {
        $stmt = Database::getInstance()->prepare('SELECT COALESCE(SUM(lu.keep), 0) FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id WHERE l.rental_id = ?');
        $stmt->execute([$rentalId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Why the deposit is kept, for its log and the renter: the damage noted
     * at check-in, then each charge.
     *
     * @param list<array{kind: string, reason: string, amount: int, waived: bool}> $rows
     */
    private static function why(int $rentalId, array $rows): string
    {
        $words = [];
        foreach (Rental::lines($rentalId) as $line) {
            foreach ($line['units'] as $u) {
                if ((int) $u['keep'] > 0) {
                    $words[] = (string) $line['title'] . ' ' . (string) $u['number'] . ': ' . trim((string) $u['notes']);
                }
            }
        }
        foreach ($rows as $r) {
            if (!$r['waived']) {
                $words[] = $r['reason'];
            }
        }

        return implode('; ', $words);
    }

    /** Full is the most, empty the least (`Agreement::FUEL`, listed full first). */
    private static function fuelRank(string $level): int
    {
        $at = array_search($level, array_keys(Agreement::FUEL), true);

        return $at === false ? -1 : count(Agreement::FUEL) - (int) $at;
    }

    /** The site's day a time kept in UTC fell on, or null for none. */
    private static function dayOf(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(Dates::zone())->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }
}
