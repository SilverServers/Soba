<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\Database\Database;
use Cms\Documents\Documents;
use Cms\Documents\Signing;
use Cms\Models\Order;
use PDO;

/**
 * THE COUNTER'S STEPS on a rental, as staff take them on its screen (`Admin\
 * RentalController`), each one null when done or the words of why not, and
 * each on the rental's history with who took it and when.
 *
 * ── CHECK OUT, ONLY WHEN EVERYTHING IS IN HAND ──────────────────────────────
 * A rental goes out once it is confirmed, every document that applies is
 * signed (refused naming those that are not), photo ID has been examined (a
 * tick and the staff member's initials, never a scan), and its deposit is
 * held, charged or taken; each unit going out is one free for its line's
 * span. Check-in takes each unit back, good or damaged, with what to keep;
 * when the last is back the deposit is released, or what is kept for damage
 * is taken and the rest let go.
 */
final class Counter
{
    /** How money is taken in person. */
    public const METHODS = ['card' => 'Card', 'cash' => 'Cash', 'cheque' => 'Cheque'];

    /** What money taken in person is for. */
    public const FOR = ['fee' => 'The rental fee', 'deposit' => 'The deposit', 'delivery' => 'The delivery'];

    /** @param array<string, mixed> $rental */
    public static function confirm(array $rental, ?int $userId): ?string
    {
        if ((string) $rental['status'] !== 'requested') {
            return 'Only a reservation request waiting on staff can be confirmed.';
        }
        if (!Rental::move((int) $rental['id'], ['requested'], 'confirmed', 'Confirmed by staff.', $userId)) {
            return 'It changed while you were looking: open it again.';
        }
        RentalMail::reservationConfirmed(Rental::find((int) $rental['id']) ?? $rental);

        return null;
    }

    /** @param array<string, mixed> $rental */
    public static function decline(array $rental, string $reason, ?int $userId): ?string
    {
        if ((string) $rental['status'] !== 'requested') {
            return 'Only a reservation request waiting on staff can be declined.';
        }
        if (!Rental::move((int) $rental['id'], ['requested'], 'declined', 'Declined by staff' . ($reason !== '' ? ': ' . $reason : '.'), $userId)) {
            return 'It changed while you were looking: open it again.';
        }
        self::orderGoes($rental, 'The reservation request was declined.');
        RentalMail::reservationDeclined(Rental::find((int) $rental['id']) ?? $rental, $reason);

        return null;
    }

    /** @param array<string, mixed> $rental */
    public static function cancel(array $rental, string $reason, ?int $userId): ?string
    {
        if (!in_array((string) $rental['status'], ['pending', 'requested', 'confirmed'], true)) {
            return 'Only a rental not yet out can be cancelled.';
        }
        if (!Rental::move((int) $rental['id'], ['pending', 'requested', 'confirmed'], 'cancelled', 'Cancelled by staff' . ($reason !== '' ? ': ' . $reason : '.'), $userId)) {
            return 'It changed while you were looking: open it again.';
        }

        return null;
    }

    /**
     * EACH LINE'S UNITS TO CHOOSE FROM at check-out: the ones it holds, and
     * the item's others free for its span, by unit id, each named by its
     * number and serial number (staff alone see this screen).
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $lines `Rental::lines()`
     * @return array<int, array<int, string>> line id => unit id => its name
     */
    public static function unitChoices(array $rental, array $lines): array
    {
        $pdo   = Database::getInstance();
        $names = $pdo->prepare('SELECT id, number, serial FROM rental_units WHERE post_id = ? AND retired_at IS NULL ORDER BY position, id');
        $out   = [];
        foreach ($lines as $line) {
            $free = array_merge(
                array_map(static fn (array $u): int => (int) $u['unit_id'], $line['units']),
                Availability::freeUnits((int) $line['post_id'], (string) $line['pickup_on'], (string) $line['return_on'], (int) $rental['id'])
            );
            $names->execute([(int) $line['post_id']]);
            $out[(int) $line['id']] = [];
            foreach ($names->fetchAll(PDO::FETCH_ASSOC) as $u) {
                if (in_array((int) $u['id'], $free, true)) {
                    $out[(int) $line['id']][(int) $u['id']] = (string) $u['number'] . ((string) $u['serial'] !== '' ? ' (' . $u['serial'] . ')' : '');
                }
            }
        }

        return $out;
    }

    /**
     * CHECK IT OUT.
     *
     * @param array<string, mixed> $rental
     * @param array{units: array<mixed>, id_seen: bool, initials: string} $in `units` line id => list of unit ids
     * @param list<int> $photos condition photos already kept
     */
    public static function checkOut(array $rental, array $in, array $photos, ?int $userId): ?string
    {
        $id = (int) $rental['id'];
        if ((string) $rental['status'] !== 'confirmed') {
            return (string) $rental['status'] === 'requested'
                ? 'Confirm the reservation first.'
                : 'Only a confirmed rental can be checked out.';
        }
        $missing = [];
        $unsigned = Documents::unsignedFor($id);
        if ($unsigned !== []) {
            $missing[] = 'not every document is signed (' . implode(', ', array_column($unsigned, 'title')) . ')';
        }
        if (!$in['id_seen'] || $in['initials'] === '') {
            $missing[] = 'photo ID has not been ticked as examined, with your initials';
        }
        if ((int) $rental['deposit_total'] > 0 && !in_array((string) $rental['deposit_status'], ['held', 'charged', 'taken'], true)) {
            $missing[] = (string) $rental['deposit_how'] === 'in_person'
                ? 'the deposit has not been taken (record it below)'
                : 'the deposit has not been approved on the renter\'s card yet';
        }
        if ($missing !== []) {
            return 'Not checked out: ' . implode('; ', $missing) . '.';
        }

        $lines = Rental::lines($id);
        $pdo   = Database::getInstance();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM rentals WHERE id = ? FOR UPDATE')->execute([$id]);
            foreach ($lines as $line) {
                $chosen = array_values(array_unique(array_map('intval', (array) ($in['units'][(int) $line['id']] ?? []))));
                $have   = array_map(static fn (array $u): int => (int) $u['unit_id'], $line['units']);
                if ($chosen === [] || $chosen === $have) {
                    continue;
                }
                if (count($chosen) !== (int) $line['quantity']) {
                    throw new \RuntimeException('Choose ' . (int) $line['quantity'] . ' unit' . ((int) $line['quantity'] === 1 ? '' : 's') . ' for ' . $line['title'] . '.');
                }
                $free = array_merge($have, Availability::freeUnits((int) $line['post_id'], (string) $line['pickup_on'], (string) $line['return_on'], $id));
                foreach ($chosen as $unitId) {
                    if (!in_array($unitId, $free, true)) {
                        throw new \RuntimeException('A unit chosen for ' . $line['title'] . ' is not free for its days.');
                    }
                }
                $pdo->prepare('DELETE FROM rental_line_units WHERE line_id = ?')->execute([(int) $line['id']]);
                $add = $pdo->prepare('INSERT INTO rental_line_units (line_id, unit_id) VALUES (?, ?)');
                foreach ($chosen as $unitId) {
                    $add->execute([(int) $line['id'], $unitId]);
                }
            }
            $pdo->prepare('UPDATE rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id SET lu.out_at = NOW() WHERE l.rental_id = ? AND lu.out_at IS NULL')->execute([$id]);
            $pdo->prepare('UPDATE rentals SET id_checked_by = ?, id_checked_at = NOW() WHERE id = ?')->execute([mb_substr($in['initials'], 0, 40), $id]);
            self::keepPhotos($id, $photos, 'out', $userId, $pdo);
            $pdo->commit();
        } catch (\RuntimeException $e) {
            $pdo->rollBack();

            return 'Not checked out: ' . $e->getMessage();
        }
        Rental::log($id, 'Photo ID examined by ' . $in['initials'] . '.', $userId);
        $units = array_merge(...array_map(static fn (array $l): array => array_map(static fn (array $u): string => $l['title'] . ' ' . $u['number'], $l['units']),
            Rental::lines($id))) ?: [];
        Rental::move($id, ['confirmed'], 'out', 'Checked out: ' . implode(', ', $units) . ($photos !== [] ? ', with ' . count($photos) . ' condition photo' . (count($photos) === 1 ? '' : 's') : '') . '.', $userId);

        return null;
    }

    /**
     * CHECK UNITS IN: each `back[unit id]` good or damaged, with notes and,
     * for one damaged, what of the deposit to keep. When the last unit is
     * back the rental is returned and its deposit released, or what is kept
     * taken and the rest let go, the renter told either way.
     *
     * @param array<string, mixed> $rental
     * @param array<mixed>         $back
     * @param list<int>            $photos
     */
    public static function checkIn(array $rental, array $back, array $photos, ?int $userId): ?string
    {
        $id = (int) $rental['id'];
        if ((string) $rental['status'] !== 'out') {
            return 'Only a rental that is out can be checked in.';
        }
        $pdo   = Database::getInstance();
        $units = [];
        foreach (Rental::lines($id) as $line) {
            foreach ($line['units'] as $u) {
                $units[(int) $u['unit_id']] = $u + ['title' => $line['title']];
            }
        }
        $keep   = 0;
        $notes  = [];
        $taking = [];
        foreach ($back as $unitId => $row) {
            $unitId = (int) $unitId;
            if (!is_array($row) || !isset($units[$unitId]) || $units[$unitId]['back_at'] !== null || !in_array($row['as'] ?? '', ['good', 'damaged'], true)) {
                continue;
            }
            $amount = 0;
            if ($row['as'] === 'damaged' && trim((string) ($row['keep'] ?? '')) !== '') {
                $amount = Money::parse((string) $row['keep']);
                if ($amount === null || $amount < 0) {
                    return 'What to keep for ' . $units[$unitId]['title'] . ' ' . $units[$unitId]['number'] . ' is not an amount.';
                }
            }
            $note = trim((string) ($row['notes'] ?? ''));
            if ($row['as'] === 'damaged' && $note === '') {
                return 'Say what is damaged on ' . $units[$unitId]['title'] . ' ' . $units[$unitId]['number'] . ': the renter is told.';
            }
            $taking[$unitId] = ['as' => (string) $row['as'], 'keep' => (int) $amount, 'notes' => $note];
            $keep += (int) $amount;
            if ($note !== '') {
                $notes[] = $units[$unitId]['title'] . ' ' . $units[$unitId]['number'] . ': ' . $note;
            }
        }
        if ($taking === []) {
            return 'Choose good or damaged for each unit that is back.';
        }
        if ($keep > (int) $rental['deposit_total'] && (int) $rental['deposit_total'] > 0) {
            return 'More is kept than the deposit of ' . Money::format((int) $rental['deposit_total']) . '.';
        }

        $set = $pdo->prepare('UPDATE rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id SET lu.back_at = NOW(), lu.back_as = ?, lu.keep = ?, lu.notes = ?
                              WHERE l.rental_id = ? AND lu.unit_id = ? AND lu.back_at IS NULL');
        foreach ($taking as $unitId => $t) {
            $set->execute([$t['as'], $t['keep'], $t['notes'], $id, $unitId]);
            Rental::log($id, $units[$unitId]['title'] . ' ' . $units[$unitId]['number'] . ' back, ' . ($t['as'] === 'good' ? 'in good order' : 'damaged: ' . $t['notes'])
                . ($t['keep'] > 0 ? ', ' . Money::format($t['keep']) . ' to keep' : '') . '.', $userId);
        }
        self::keepPhotos($id, $photos, 'back', $userId, $pdo);

        $left = $pdo->prepare('SELECT COUNT(*) FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id WHERE l.rental_id = ? AND lu.back_at IS NULL');
        $left->execute([$id]);
        if ((int) $left->fetchColumn() > 0) {
            return null;   // more to come back: the deposit waits for the last
        }
        Rental::move($id, ['out'], 'returned', 'Every unit is back.', $userId);

        // THE DEPOSIT: what is kept for damage, the rest let go; or all of it let go.
        $now  = Rental::find($id) ?? $rental;
        $kept = $pdo->prepare('SELECT COALESCE(SUM(lu.keep), 0) FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id WHERE l.rental_id = ?');
        $kept->execute([$id]);
        $keepAll = (int) $kept->fetchColumn();
        if ((int) $now['deposit_total'] <= 0 || !in_array((string) $now['deposit_status'], ['held', 'charged', 'taken'], true)) {
            return null;
        }
        if ($keepAll > 0) {
            $why = Deposit::keep($now, min($keepAll, (int) $now['deposit_total']), implode('; ', $notes), $userId);
            if ($why !== null) {
                return 'Checked in, but the deposit was not settled: ' . $why;
            }
            RentalMail::depositKept(Rental::find($id) ?? $now);

            return null;
        }
        $why = Deposit::release($now, $userId);
        if ($why !== null) {
            return 'Checked in, but the deposit was not released: ' . $why;
        }
        $after = Rental::find($id) ?? $now;
        (string) $after['deposit_status'] === 'refunded' ? RentalMail::depositRefunded($after) : RentalMail::depositReleased($after);

        return null;
    }

    /**
     * MONEY TAKEN IN PERSON, recorded on the rental: the fee, the deposit or
     * the delivery, by card, cash or cheque, with a reference. A deposit taken
     * so is the rental's deposit; a reservation's fee taken in full marks its
     * order paid.
     *
     * @param array<string, mixed> $rental
     */
    public static function payment(array $rental, string $what, string $method, string $amount, string $reference, ?int $userId): ?string
    {
        if (!isset(self::FOR[$what])) {
            return 'Say what the money is for.';
        }
        if (!isset(self::METHODS[$method])) {
            return 'Say how it was paid: card, cash or cheque.';
        }
        $minor = Money::parse($amount);
        if ($minor === null || $minor <= 0) {
            return 'The amount is not an amount.';
        }
        $id  = (int) $rental['id'];
        $pdo = Database::getInstance();
        $pdo->prepare('INSERT INTO rental_payments (rental_id, what, method, amount, reference, user_id) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $what, $method, $minor, mb_substr($reference, 0, 120), $userId]);
        Rental::log($id, self::FOR[$what] . ': ' . Money::format($minor) . ' taken in person by ' . strtolower(self::METHODS[$method])
            . ($reference !== '' ? ' (' . $reference . ')' : '') . '.', $userId);

        if ($what === 'deposit') {
            $pdo->prepare("UPDATE rentals SET deposit_status = 'taken' WHERE id = ? AND deposit_status IN ('due', 'asked')")->execute([$id]);
        }
        if ($what === 'fee' && (int) ($rental['order_id'] ?? 0) > 0) {
            $order = Order::find((int) $rental['order_id']);
            $paid  = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM rental_payments WHERE rental_id = ? AND what = 'fee'");
            $paid->execute([$id]);
            if ($order !== null && !in_array((string) $order['status'], Order::PAID, true) && (int) $paid->fetchColumn() >= (int) $order['total']) {
                Order::setStatus((int) $order['id'], 'processing', 'Rental #' . $id . ': paid in person');
            }
        }

        return null;
    }

    /**
     * A DELIVERY'S FEE, quoted by staff and added to the rental; taken in
     * person (`payment()`), as the site's delivery terms say.
     *
     * @param array<string, mixed> $rental
     */
    public static function quoteDelivery(array $rental, string $fee, ?int $userId): ?string
    {
        if (empty($rental['delivery'])) {
            return 'This rental is picked up, not delivered.';
        }
        $minor = Money::parse($fee);
        if ($minor === null || $minor < 0) {
            return 'The fee is not an amount.';
        }
        Database::getInstance()->prepare('UPDATE rentals SET delivery_fee = ? WHERE id = ?')->execute([$minor, (int) $rental['id']]);
        Rental::log((int) $rental['id'], 'Delivery fee quoted: ' . Money::format($minor) . '.', $userId);

        return null;
    }

    /**
     * SIGNED AT THE COUNTER: each of the rental's unsigned documents with its
     * typed name, drawn signature and I agree (`doc[id][name|signature|agree|
     * version]`). All or none; the signed copies emailed to the renter.
     * Returns what is wrong, by document id, or [] when all were signed.
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $documents `Documents::unsignedFor()`
     * @param array<mixed>               $typed
     * @return array<int, string>
     */
    public static function sign(array $rental, array $documents, array $typed, string $ip, ?int $userId): array
    {
        $errors = [];
        $ready  = [];
        foreach ($documents as $doc) {
            $in   = is_array($typed[(int) $doc['id']] ?? null) ? $typed[(int) $doc['id']] : [];
            $name = trim((string) ($in['name'] ?? ''));
            $why  = null;
            $png  = Signing::admit((string) ($in['signature'] ?? ''), $why);
            if ((string) ($in['version'] ?? '') !== (string) $doc['version']) {
                $errors[(int) $doc['id']] = $doc['title'] . ' changed while it was open: read it again.';
            } elseif ($name === '') {
                $errors[(int) $doc['id']] = 'Type the full name for ' . $doc['title'] . '.';
            } elseif ($png === null) {
                $errors[(int) $doc['id']] = $why . ' (' . $doc['title'] . ')';
            } elseif (empty($in['agree'])) {
                $errors[(int) $doc['id']] = 'Tick I agree for ' . $doc['title'] . '.';
            } else {
                $ready[] = [$doc, $name, $png];
            }
        }
        if ($errors !== [] || $ready === []) {
            return $errors !== [] ? $errors : [0 => 'There is nothing left to sign.'];
        }
        $covers = self::covers((int) $rental['id']);
        $ids    = [];
        foreach ($ready as [$doc, $name, $png]) {
            $ids[] = Signing::sign($doc, (int) $rental['id'], null, $name, $png, $ip, 'counter', $userId, $covers, 'Rental #' . (int) $rental['id']);
        }
        RentalMail::signedCopies(Rental::find((int) $rental['id']) ?? $rental, $ids);

        return [];
    }

    /**
     * What a rental's documents cover, a line each: "Mini excavator × 1, Mon,
     * Jan 4 to Thu, Jan 7".
     *
     * @return list<string>
     */
    public static function covers(int $rentalId): array
    {
        return array_map(static fn (array $l): string => $l['title'] . ' × ' . (int) $l['quantity'] . ', '
            . Basket::spanWords((string) $l['pickup_on'], (string) $l['return_on']), Rental::lines($rentalId));
    }

    /**
     * A RENTAL STAFF ADD, held to the same rules as one made online, each rule
     * it breaks named with its code: a pickup day passed (`past`), longer than
     * a rental online (`longest`), a day the business is closed (`closed`),
     * too few units free (`taken`). Some things are never passed: days that are
     * not days, a return before the pickup, an item gone or with no day rate.
     *
     * @param list<array{post_id: int, quantity: int}> $want
     * @return array{hard: list<string>, broken: array<string, string>, lines: list<array<string, mixed>>}
     */
    public static function staffRules(array $want, string $pickup, string $return): array
    {
        $hard   = [];
        $broken = [];
        $lines  = [];
        if (!Availability::isDay($pickup) || !Availability::isDay($return)) {
            return ['hard' => ['Choose a pickup day and a return day.'], 'broken' => [], 'lines' => []];
        }
        if ($return < $pickup) {
            return ['hard' => ['The return day is before the pickup day.'], 'broken' => [], 'lines' => []];
        }
        if ($pickup < \Cms\Helpers\Dates::today()) {
            $broken['past'] = 'The pickup day has passed.';
        }
        if (Pricing::days($pickup, $return) > Settings::mostDays()) {
            $broken['longest'] = 'It is longer than ' . Settings::mostDays() . ' days, the most a rental online is.';
        }
        if (Settings::openDaysOnly()) {
            foreach (['pickup' => $pickup, 'return' => $return] as $what => $day) {
                if (!Availability::opensOn($day)) {
                    $broken['closed'] = 'The business is closed on the ' . $what . ' day.';
                }
            }
        }
        if ($want === []) {
            $hard[] = 'Choose an item.';
        }
        foreach ($want as $w) {
            $item = Item::find((int) $w['post_id']);
            if ($item === null) {
                $hard[] = 'An item chosen is gone.';
                continue;
            }
            $quote = Basket::quote($item, $pickup, $return, (int) $w['quantity']);
            if ($quote === null) {
                $hard[] = $item['title'] . ' has no day rate, so it cannot be priced.';
                continue;
            }
            if ($quote['free'] < (int) $w['quantity']) {
                $broken['taken'] = ($broken['taken'] ?? '') . ($quote['free'] === 0 ? $item['title'] . ' is booked for those days. '
                    : 'Only ' . $quote['free'] . ' of ' . $item['title'] . ' ' . ($quote['free'] === 1 ? 'is' : 'are') . ' free for those days. ');
            }
            $lines[] = ['post_id' => $item['id'], 'title' => $item['title'], 'quantity' => (int) $w['quantity'], 'pickup' => $pickup, 'return' => $return,
                'days' => $quote['days'], 'unit_fee' => $quote['unit_fee'], 'fee' => $quote['fee'], 'parts' => $quote['parts'],
                'deposit' => $quote['deposit'], 'booking' => $item['booking']];
        }
        if (isset($broken['taken'])) {
            $broken['taken'] = trim($broken['taken']);
        }

        return ['hard' => $hard, 'broken' => $broken, 'lines' => $lines];
    }

    /**
     * RENT ANYWAY'S TOKEN: for these items, days and numbers, past exactly
     * these rules, so it passes nothing else.
     *
     * @param list<array{post_id: int, quantity: int}> $want
     * @param list<string>                             $codes
     */
    public static function anywayToken(array $want, string $pickup, string $return, array $codes): string
    {
        sort($codes);
        $items = array_map(static fn (array $w): string => (int) $w['post_id'] . 'x' . (int) $w['quantity'], $want);

        return \Cms\Forms\Guard::mac('rent-anyway|' . $pickup . '|' . $return . '|' . implode(',', $items) . '|' . implode(',', $codes));
    }

    /** @param list<int> $photos */
    private static function keepPhotos(int $id, array $photos, string $stage, ?int $userId, PDO $pdo): void
    {
        $add = $pdo->prepare('INSERT INTO rental_photos (rental_id, attachment_id, stage, user_id) VALUES (?, ?, ?, ?)');
        foreach ($photos as $attachmentId) {
            $add->execute([$id, $attachmentId, $stage, $userId]);
        }
    }

    /** A declined request's order is cancelled, saying why. @param array<string, mixed> $rental */
    private static function orderGoes(array $rental, string $why): void
    {
        $orderId = (int) ($rental['order_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }
        Order::addNote($orderId, $why, false, 'Rentals');
        Order::setStatus($orderId, 'cancelled', 'Rentals', false);
    }
}
