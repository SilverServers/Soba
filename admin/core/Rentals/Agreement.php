<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\Commerce\Tax;
use Cms\Commerce\TaxRates;
use Cms\Database\Database;
use Cms\Documents\Pdf;
use Cms\Documents\Signing;
use Cms\Helpers\Dates;
use Cms\Models\Option;
use PDO;

/**
 * A RENTAL'S AGREEMENT, WRITTEN WHOLE AT THE COUNTER (migration 173): one PDF
 * at check-out, and again once every unit is back with what came back, the
 * first kept. It holds the business and the renter, as the signed copies are
 * headed (`Signing::parties()`); the rental: pickup or delivery, the day and
 * time out and the day it is due back, each line's rate and how it was made,
 * the delivery's fee, the deposit and an estimated total with its taxes; each
 * unit by its number with its readings and its condition out, and back; each
 * document signed, by whom, when and with what initials; and staff's name and
 * signature.
 *
 * ── TWO COPIES ───────────────────────────────────────────────────────────────
 * The renter's copy names each unit by its number, and is emailed to them. A
 * serial number is never shown to the public, so the business's copy, the
 * same agreement with each unit's serial beside its number, is kept on the
 * rental for staff alone.
 *
 * ── DUE BACK ─────────────────────────────────────────────────────────────────
 * A rental is whole days, so it is due back by the business's closing time on
 * its return day (Business details); a return day with no hours, by
 * appointment or with none set, is printed as the day alone.
 */
final class Agreement
{
    /** A fuel gauge's readings, as a paper agreement's are, by stored value. */
    public const FUEL = ['full' => 'Full', '3/4' => '3/4', '1/2' => '1/2', '1/4' => '1/4', 'empty' => 'Empty'];

    /** The highest an hour meter is taken to read. */
    public const MOST_HOURS = 9999999.9;

    /**
     * WRITE IT: both copies, kept as private library files and listed on the
     * rental. Returns the agreement's id.
     *
     * @param 'out'|'back' $stage
     */
    public static function write(int $rentalId, string $stage): int
    {
        $rental = Rental::find($rentalId);
        if ($rental === null) {
            throw new \RuntimeException('No rental #' . $rentalId . '.');
        }
        $stage  = $stage === 'back' ? 'back' : 'out';
        $name   = 'rental-' . $rentalId . '-agreement' . ($stage === 'back' ? '-back' : '');
        $label  = 'Rental #' . $rentalId . ' agreement' . ($stage === 'back' ? ', back in' : '');
        $pdfId  = Signing::keep(self::pdf($rental, $stage, false), 'pdf', 'application/pdf', $name . '.pdf', $label);
        $office = Signing::keep(self::pdf($rental, $stage, true), 'pdf', 'application/pdf', $name . '-business.pdf', $label . ', the owner\'s copy');

        $pdo = Database::getInstance();
        $pdo->prepare('INSERT INTO rental_agreements (rental_id, stage, pdf_id, office_pdf_id) VALUES (?, ?, ?, ?)')
            ->execute([$rentalId, $stage, $pdfId, $office]);
        $id = (int) $pdo->lastInsertId();
        Rental::log($rentalId, $stage === 'back' ? 'The rental agreement was written again with everything back.' : 'The rental agreement was written at check-out.');

        return $id;
    }

    /**
     * A rental's agreements, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function forRental(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rental_agreements WHERE rental_id = ? ORDER BY id');
        $stmt->execute([$rentalId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null one agreement */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rental_agreements WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** An agreement's title, as it is listed and attached: "Rental agreement, at check-out". */
    public static function title(array $agreement, bool $office = false): string
    {
        return 'Rental agreement, ' . ((string) $agreement['stage'] === 'back' ? 'back in' : 'at check-out') . ($office ? ', the owner\'s copy' : '');
    }

    /** Its file name as it is saved: "rental-12-agreement.pdf". */
    public static function fileName(array $agreement, bool $office = false): string
    {
        return 'rental-' . (int) $agreement['rental_id'] . '-agreement' . ((string) $agreement['stage'] === 'back' ? '-back' : '') . ($office ? '-business' : '') . '.pdf';
    }

    /** A copy's PDF as kept; null when its file is gone. */
    public static function pdfBytes(array $agreement, bool $office = false): ?string
    {
        return Signing::fileBytes((int) ($office ? $agreement['office_pdf_id'] : $agreement['pdf_id']));
    }

    /** When it is due back: "Tue, Dec 22, by 5:00 PM", or the day alone (`Times::dueWords()`). */
    public static function due(array $rental): string
    {
        return Times::dueWords((string) $rental['return_on']);
    }

    /**
     * An hour meter's reading as typed, to one place: "1,250.5" is 1250.5.
     * Null when it is not a number from 0 to `MOST_HOURS`.
     */
    public static function hours(string $typed): ?float
    {
        $typed = str_replace([',', ' '], '', trim($typed));
        if ($typed === '' || preg_match('/^\d+(\.\d+)?$/', $typed) !== 1 || (float) $typed > self::MOST_HOURS) {
            return null;
        }

        return round((float) $typed, 1);
    }

    /** A reading as it is printed: "1,250.5". */
    public static function hoursWords(string|float|null $hours): string
    {
        return $hours === null || $hours === '' ? '' : number_format((float) $hours, 1);
    }

    /** A number of hours as it is said: "8", "7.5", "1,250". */
    public static function hoursCount(float $hours): string
    {
        $words = number_format($hours, 1);

        return str_ends_with($words, '.0') ? substr($words, 0, -2) : $words;
    }

    /**
     * THE AGREEMENT, as a PDF.
     *
     * @param array<string, mixed> $rental
     */
    private static function pdf(array $rental, string $stage, bool $office): string
    {
        $id    = (int) $rental['id'];
        $site  = trim((string) (Option::get('site_name', '') ?? ''));
        $now   = new \DateTimeImmutable('now', Dates::zone());
        $lines = Rental::lines($id);
        $pdf   = new Pdf('Rental agreement, rental #' . $id, $site, $site !== '' ? $site : 'Website', $now);

        // WHAT IS SIGNED FOR THE DAYS IT IS RENTED: not what was signed for days
        // it was moved from. A name it has no letters for prints as its signer's
        // browser drew it.
        $signed   = array_values(array_filter(Signing::forRental($id), static fn (array $s): bool => $s['superseded_at'] === null));
        $pictures = Signing::drawn($signed);
        $pdf->draws($pictures)
            ->heading('Rental agreement')
            ->fields([
                'Rental'  => '#' . $id,
                'Written' => ($stage === 'back' ? 'With everything back, ' : 'At check-out, ') . Dates::stamp($now->getTimestamp()),
                'Copy'    => $office ? 'The owner\'s, with each unit\'s serial number' : 'The renter\'s',
            ])
            ->rule();
        foreach (Signing::parties($id, $site) as $party => $fields) {
            $pdf->subheading($party)->fields($fields);
        }

        // ── THE RENTAL: when, where, and what it costs, in one column ───────
        $delivered = !empty($rental['delivery']);
        $time      = (string) ($rental['pickup_time'] ?? '') !== '' ? ' at ' . Availability::timeName(substr((string) $rental['pickup_time'], 0, 5)) : '';
        $rows      = [
            $delivered ? 'Delivered to' : 'Picked up' => $delivered ? trim((string) $rental['delivery_address']) : 'At the counter',
            'Out'      => Basket::dayWords((string) $rental['pickup_on']) . $time,
            'Due back' => self::due($rental),
        ];
        $fees = 0;
        foreach ($lines as $line) {
            $made     = $line['parts'] !== [] ? Basket::partsWords($line['parts']) : '';
            $days     = (int) $line['days'];
            $quantity = (int) $line['quantity'];
            self::row($rows, (string) $line['title'] . ($quantity > 1 ? ' × ' . $quantity : ''),
                Basket::spanWords((string) $line['pickup_on'], (string) $line['return_on']) . ', ' . $days . ' day' . ($days === 1 ? '' : 's') . "\n"
                . Money::format((int) $line['fee']) . ($quantity > 1 ? ', ' . Money::format((int) $line['unit_fee']) . ' each' : '') . ($made !== '' ? ': ' . $made : ''));
            $fees += (int) $line['fee'];
        }
        foreach (self::money($rental, $fees) as $label => $value) {
            self::row($rows, $label, $value);
        }
        $pdf->rule()->subheading('The rental')->fields($rows);

        // ── WHAT MAY BE CHARGED AT RETURN, as each item and the site set it,
        // and once settled, what was (`Charges`) ────────────────────────────
        $atReturn = self::atReturn($lines);
        if ($atReturn !== []) {
            $pdf->rule()->subheading('What may be charged at return')->fields($atReturn);
        }
        $statement = Charges::statement($rental);
        if ($statement !== []) {
            $rows = [];
            // A CHARGE UNDER ITS KIND, its reason and amount beside it: a
            // reason is a sentence, too long for the column of labels.
            foreach ($statement as $line) {
                $kind = (string) ($line['kind'] ?? '');
                if ($kind === 'damage' || isset(Charges::KINDS[$kind])) {
                    self::row($rows, $kind === 'damage' ? 'Damage' : Charges::KINDS[$kind], $line['label'] . ': ' . $line['value']);
                } else {
                    self::row($rows, $line['label'], $line['value']);
                }
            }
            $pdf->rule()->subheading('Charged at return')->fields($rows);
        }

        // ── EACH UNIT, out and back ─────────────────────────────────────────
        $pdf->rule()->subheading('Each unit');
        foreach ($lines as $line) {
            foreach ($line['units'] as $u) {
                $unit = (string) $line['title'] . ', unit ' . (string) $u['number'] . ($office && (string) $u['serial'] !== '' ? ', serial number ' . (string) $u['serial'] : '');
                $rows = ['Unit' => $unit];
                if ($u['out_hours'] !== null) {
                    $rows['Hours out'] = self::hoursWords($u['out_hours']);
                }
                if ($u['out_fuel'] !== null) {
                    $rows['Fuel out'] = self::FUEL[(string) $u['out_fuel']] ?? (string) $u['out_fuel'];
                }
                if (trim((string) ($u['out_condition'] ?? '')) !== '') {
                    $rows['Condition out'] = trim((string) $u['out_condition']);
                }
                if ($u['back_at'] !== null) {
                    if ($u['back_hours'] !== null) {
                        $rows['Hours back'] = self::hoursWords($u['back_hours']);
                    }
                    if ($u['back_fuel'] !== null) {
                        $rows['Fuel back'] = self::FUEL[(string) $u['back_fuel']] ?? (string) $u['back_fuel'];
                    }
                    $notes        = trim((string) $u['notes']);
                    $rows['Back'] = ((string) $u['back_as'] === 'damaged' ? 'Damaged' : 'In good order') . ($notes !== '' ? ': ' . $notes : '');
                }
                $pdf->fields($rows);
            }
        }

        // ── WHAT WAS SIGNED, by whom, when and with what initials ───────────
        if ($signed !== []) {
            $rows = [];
            foreach ($signed as $s) {
                $marks  = json_decode((string) ($s['initials'] ?? ''), true);
                $marks  = is_array($marks) ? $marks : [];
                $name   = (string) $s['name'];
                $prints = Pdf::prints($name);
                // INITIALS IT HAS NO LETTERS FOR are on the signed copy itself, beside what they are for.
                $given  = array_map(static fn (array $m): string => $m['label'] . (Pdf::prints((string) $m['initials']) ? ' ' . $m['initials'] : ''), $marks);
                self::row($rows, (string) $s['title'], 'Version ' . (string) $s['version'] . ', signed' . ($prints ? ' by ' . $name : '')
                    . ' ' . Signing::where((string) $s['signed_where']) . ', ' . Dates::stamp((string) $s['signed_at'])
                    . ($given !== [] ? "\n" . 'Initialled: ' . implode('; ', $given) : ''));
                if (!$prints) {
                    self::row($rows, 'Signed by', isset($pictures[$name]) ? $name : Pdf::KEPT);
                }
            }
            $pdf->rule()->subheading('Signed')->fields($rows);
        }

        // ── FOR THE BUSINESS: staff's name and signature ────────────────────
        $staff = trim((string) ($rental['staff_name'] ?? ''));
        if ($staff !== '') {
            $pdf->rule()->subheading('For the owner')
                ->paragraph('Checked out by ' . $staff . ', ' . Dates::stamp((string) $rental['staff_signed_at']) . ', who drew this signature.');
            $png = Signing::fileBytes((int) ($rental['staff_signature_id'] ?? 0));
            if ($png !== null) {
                $pdf->image($png, 200.0, 'The site\'s signature, as drawn.');
            }
        }
        if ($pdf->lossy()) {
            $pdf->paragraph(Signing::NUMBERS);
        }

        return $pdf->output();
    }

    /**
     * WHAT MAY BE CHARGED AT RETURN, beyond the days: for each item, the
     * hours a day includes and each hour over, a day late (its late rate, or
     * its day rate), and fuel to refill where it takes fuel; then each of the
     * site's fees at return; then the statement promised. Empty for a
     * rental none of it reaches.
     *
     * @param list<array<string, mixed>> $lines `Rental::lines()`
     * @return array<string, string>
     */
    private static function atReturn(array $lines): array
    {
        $rows = [];
        $seen = [];
        foreach ($lines as $line) {
            $postId = (int) $line['post_id'];
            $item   = isset($seen[$postId]) ? null : Item::find($postId);
            $seen[$postId] = true;
            if ($item === null) {
                continue;
            }
            $parts = [];
            if ($item['extra']['included'] !== null && $item['extra']['hour'] !== null) {
                $parts[] = self::hoursCount($item['extra']['included']) . ' hours a day on its meter included, then ' . Money::format($item['extra']['hour']) . ' an hour';
            }
            $late = $item['extra']['late'] ?? $item['rates']['day'];
            if ($late !== null) {
                $parts[] = Money::format($late) . ' a day late';
            }
            if ($item['reads']['fuel']) {
                $parts[] = 'fuel to refill it to the level it went out at';
            }
            if ($parts !== []) {
                self::row($rows, (string) $line['title'], ucfirst(implode('; ', $parts)) . '.');
            }
        }
        foreach (Fees::returns() as $fee) {
            self::row($rows, $fee['name'], Money::format($fee['amount']) . ', where it applies.');
        }
        if ($rows !== []) {
            $rows['Statement'] = 'Each charge is itemized and emailed once everything is back. It is kept from the deposit as far as the deposit goes, and the rest is owed.';
        }

        return $rows;
    }

    /**
     * A row under a label of its own: a second line or signature with the
     * same title is listed beside the first, never in its place.
     *
     * @param array<string, string> $rows
     */
    private static function row(array &$rows, string $label, string $value): void
    {
        $key = $label;
        for ($n = 2; isset($rows[$key]); $n++) {
            $key = $label . ' (' . $n . ')';
        }
        $rows[$key] = $value;
    }

    /**
     * WHAT IT COSTS: the rental's fees, the delivery's once it is quoted, the
     * taxes as the shop's rates have them for where its order was taxed (where
     * the business is, for a rental staff added), the estimated total, and the
     * deposit apart from it.
     *
     * @param array<string, mixed> $rental
     * @return array<string, string>
     */
    private static function money(array $rental, int $fees): array
    {
        $rows     = ['Rental fees' => Money::format($fees)];
        $delivery = !empty($rental['delivery']) && $rental['delivery_fee'] !== null ? (int) $rental['delivery_fee'] : 0;
        if (!empty($rental['delivery'])) {
            $rows['Delivery'] = $rental['delivery_fee'] === null ? 'Its fee is not set yet' : ($delivery === 0 ? 'At no charge' : Money::format($delivery));
        }
        // ITS FEES, each its own line as its order has them (`Fees`): one the
        // site taxes is taxed with the rental fee, one it does not is not.
        $taxedFees = 0;
        $otherFees = 0;
        foreach (Fees::ofRental($rental) as $fee) {
            self::row($rows, $fee['label'], Money::format($fee['amount']));
            if ($fee['taxed']) {
                $taxedFees += $fee['amount'];
            } else {
                $otherFees += $fee['amount'];
            }
        }
        $place = TaxRates::home();
        $order = (int) ($rental['order_id'] ?? 0) > 0 ? \Cms\Models\Order::find((int) $rental['order_id']) : null;
        if ($order !== null && (string) ($order['tax_country'] ?? '') !== '') {
            $place = ['country' => (string) $order['tax_country'], 'region' => (string) ($order['tax_region'] ?? '')];
        }
        $inclusive = Tax::isInclusive();
        $taxes     = Tax::lines($fees + $delivery + $taxedFees, TaxRates::forPlace(TaxRates::all(), $place['country'], $place['region']), $inclusive);
        $taxed     = 0;
        foreach ($taxes as $t) {
            if ($t['amount'] > 0) {
                $rows[$t['label'] . ($inclusive ? ', included' : '')] = Money::format($t['amount']);
                $taxed += $t['amount'];
            }
        }
        $rows['Estimated total'] = Money::format($fees + $delivery + $taxedFees + ($inclusive ? 0 : $taxed) + $otherFees);
        if ((int) $rental['deposit_total'] > 0) {
            $rows['Deposit'] = Money::format((int) $rental['deposit_total']) . ', given back when everything is returned as it went out';
        }

        return $rows;
    }
}
