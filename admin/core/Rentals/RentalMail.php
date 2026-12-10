<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\Documents\Signing;
use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Mail\Mailer;
use Cms\SEO\Head;

/**
 * A RENTAL'S EMAILS TO ITS RENTER, each worded on Settings → Email as the
 * others are (`Mail\Emails`, the group Rentals), and the request told to
 * staff. Each says what is rented and when, what happens next, and the
 * renter's own page; the pickup reminder carries the deposit's approval link
 * and what to bring. A signed copy goes with the email that follows its
 * signing. Each one's sending is on the rental's history. A delivered rental
 * is never sent to a pickup: its deposit is taken on delivery.
 *
 *   rental-confirmed         paid online and confirmed
 *   rental-request-received  a reservation request, waiting on staff
 *   rental-request-confirmed a request staff confirmed
 *   rental-request-declined  a request staff declined
 *   rental-pickup-reminder   the day before pickup
 *   rental-return-reminder   the day it is due back
 *   rental-deposit-released  returned in good order, the deposit let go
 *   rental-deposit-kept      part kept for damage, with the reason
 *   rental-deposit-refunded  a charged deposit refunded
 *   rental-signed            copies signed at the counter
 *   rental-delivery-fee      a delivery's fee, quoted by staff or changed
 *   rental-agreement         the agreement written at check-out, then again
 *                            with everything back (`Agreement`), the renter's
 *                            copy attached
 *   rental-charges           the charges at return settled (`Charges`): the
 *                            itemized statement, the agreement written then
 *                            attached
 */
final class RentalMail
{
    public const KEYS = ['rental-confirmed', 'rental-request-received', 'rental-request-confirmed', 'rental-request-declined',
        'rental-pickup-reminder', 'rental-return-reminder', 'rental-deposit-released', 'rental-deposit-kept', 'rental-deposit-refunded', 'rental-signed', 'rental-delivery-fee', 'rental-agreement', 'rental-charges'];

    /** @param array<string, mixed> $rental */
    public static function confirmed(array $rental): bool
    {
        return self::send($rental, 'rental-confirmed', 'that it is confirmed', self::signedIds((int) $rental['id']));
    }

    /** @param array<string, mixed> $rental */
    public static function requestReceived(array $rental): bool
    {
        return self::send($rental, 'rental-request-received', 'that the request was received', self::signedIds((int) $rental['id']));
    }

    /** @param array<string, mixed> $rental */
    public static function reservationConfirmed(array $rental): bool
    {
        return self::send($rental, 'rental-request-confirmed', 'that the request is confirmed');
    }

    /** @param array<string, mixed> $rental */
    public static function reservationDeclined(array $rental, string $reason = ''): bool
    {
        return self::send($rental, 'rental-request-declined', 'that the request was declined', [], ['reason' => $reason]);
    }

    /** @param array<string, mixed> $rental */
    public static function pickupReminder(array $rental): bool
    {
        return self::send($rental, 'rental-pickup-reminder', 'a reminder of the pickup');
    }

    /** @param array<string, mixed> $rental */
    public static function returnReminder(array $rental): bool
    {
        return self::send($rental, 'rental-return-reminder', 'a reminder of the return');
    }

    /** @param array<string, mixed> $rental */
    public static function depositReleased(array $rental): bool
    {
        return self::send($rental, 'rental-deposit-released', 'that the deposit was released');
    }

    /** @param array<string, mixed> $rental */
    public static function depositKept(array $rental): bool
    {
        return self::send($rental, 'rental-deposit-kept', 'what of the deposit was kept, and why');
    }

    /** @param array<string, mixed> $rental */
    public static function depositRefunded(array $rental): bool
    {
        return self::send($rental, 'rental-deposit-refunded', 'that the deposit was refunded');
    }

    /**
     * @param array<string, mixed> $rental
     * @param list<int>            $signatureIds the copies just signed
     */
    public static function signedCopies(array $rental, array $signatureIds): bool
    {
        return self::send($rental, 'rental-signed', 'the signed copies', $signatureIds);
    }

    /**
     * A delivery's fee told to its renter, as staff quote it or change it.
     *
     * @param array<string, mixed> $rental with the fee as it now stands
     */
    public static function deliveryFee(array $rental): bool
    {
        return self::send($rental, 'rental-delivery-fee', 'the delivery\'s fee');
    }

    /**
     * THE RENTAL AGREEMENT, the renter's copy attached: written at check-out,
     * or again with everything back. Never the business's copy, which names
     * each unit's serial.
     *
     * @param array<string, mixed> $rental
     * @param array<string, mixed> $agreement `Agreement::find()`
     */
    public static function agreement(array $rental, array $agreement): bool
    {
        $bytes = Agreement::pdfBytes($agreement);
        if ($bytes === null) {
            Rental::log((int) $rental['id'], 'The rental agreement could not be read, so it was not emailed.');

            return false;
        }

        return self::send($rental, 'rental-agreement', (string) $agreement['stage'] === 'back' ? 'the rental agreement, with everything back' : 'the rental agreement',
            [], ['stage' => (string) $agreement['stage']], [['name' => Agreement::fileName($agreement), 'bytes' => $bytes, 'type' => 'application/pdf']]);
    }

    /**
     * THE CHARGES AT RETURN, settled: the itemized statement, the agreement
     * written then attached (`Counter::settled()`).
     *
     * @param array<string, mixed>      $rental
     * @param array<string, mixed>|null $agreement `Agreement::find()`, null when it could not be written
     */
    public static function charges(array $rental, ?array $agreement): bool
    {
        $bytes = $agreement !== null ? Agreement::pdfBytes($agreement) : null;

        return self::send($rental, 'rental-charges', 'what was charged at its return', [], [],
            $bytes !== null ? [['name' => Agreement::fileName($agreement), 'bytes' => $bytes, 'type' => 'application/pdf']] : []);
    }

    /**
     * THE ITEMIZED STATEMENT in words (`Charges::statement()`, or a preview's
     * own `statement`), then what became of the deposit and what is owed.
     *
     * @param array<string, mixed> $rental
     */
    private static function chargesWords(array $rental): string
    {
        $lines   = is_array($rental['statement'] ?? null) ? $rental['statement'] : Charges::statement($rental);
        $words   = array_map(static fn (array $l): string => $l['label'] . ': ' . $l['value'], $lines);
        $deposit = (int) ($rental['deposit_total'] ?? 0);
        $kept    = (int) ($rental['deposit_kept'] ?? 0);
        $owed    = (int) ($rental['charges_owed'] ?? 0);
        $after   = [];
        if ($deposit > 0) {
            $after[] = $kept <= 0 ? 'Your deposit of ' . Money::format($deposit) . ' was released.'
                : ($kept < $deposit ? 'The rest of your deposit was ' . ((string) $rental['deposit_how'] === 'charge' ? 'refunded to your card.' : 'released.') : '');
        }
        if ($owed > 0) {
            $after[] = Money::format($owed) . ' is still owed' . ((string) ($rental['stripe_customer'] ?? '') !== ''
                ? ', which we will charge to the card you paid with.' : '. Please pay it in person.');
        }
        $after[] = 'Your rental agreement is attached, with the readings and condition each unit came back in.';

        return implode("\n", $words) . "\n\n" . implode(' ', array_filter($after));
    }

    /**
     * One of a rental's emails as it is sent, worded as Settings → Email has
     * it, its middle the rental's own facts.
     *
     * @param array<string, mixed>           $rental
     * @param array<string, string>          $extra `reason` for a decline, `stage` for an agreement
     * @param list<array<string, mixed>>|null $lines its lines, else read (`Mail\Samples` gives its own)
     * @return array{subject: string, heading: string, text: string}
     */
    public static function compose(string $key, array $rental, array $extra = [], ?array $lines = null): array
    {
        if (!in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException('Not one of a rental\'s emails: ' . $key);
        }
        $lines ??= Rental::lines((int) $rental['id']);
        $what  = implode("\n", array_map(static fn (array $l): string => $l['title'] . ((int) $l['quantity'] > 1 ? ' × ' . (int) $l['quantity'] : '')
            . ', ' . Basket::spanWords((string) $l['pickup_on'], (string) $l['return_on']), $lines));
        $page    = Url::page('rental/' . $rental['token']);
        $deposit = (int) $rental['deposit_total'];
        $next = match ($key) {
            'rental-confirmed', 'rental-request-confirmed' => self::nextSteps($rental),
            'rental-request-received' => 'We will confirm it or say why we cannot, by email. Nothing has been charged: the fee and the deposit are taken '
                . (!empty($rental['delivery']) ? 'on delivery.' : 'when you pick up.'),
            'rental-request-declined' => ($extra['reason'] ?? '') !== '' ? 'Why: ' . $extra['reason'] : '',
            'rental-pickup-reminder' => self::pickupWords($rental),
            'rental-return-reminder' => 'Please bring ' . (count($lines) === 1 ? 'it' : 'them') . ' back today' . (!empty($rental['delivery']) ? ', or have them ready for collection' : '') . '.',
            'rental-deposit-released' => 'Everything came back in good order, so the deposit of ' . Money::format($deposit) . ' was released'
                . ((string) $rental['deposit_how'] === 'hold' ? ': the hold on your card is let go, and nothing was charged.' : '.'),
            'rental-deposit-kept' => Money::format((int) $rental['deposit_kept']) . ' of the deposit of ' . Money::format($deposit) . ' was kept for damage. Why: '
                . (string) $rental['deposit_reason'] . "\n" . 'The rest was ' . ((string) $rental['deposit_how'] === 'charge' ? 'refunded to your card.' : 'released.'),
            'rental-deposit-refunded' => 'The deposit of ' . Money::format($deposit) . ' was refunded to your card. It can take a few days to show.',
            'rental-signed' => 'Your signed copies are attached.',
            'rental-delivery-fee' => 'Delivery on ' . Basket::dayWords((string) $rental['pickup_on']) . ' to:' . "\n"
                . trim((string) ($rental['delivery_address'] ?? '')) . "\n\n" . self::feeWords($rental),
            'rental-charges' => self::chargesWords($rental),
            'rental-agreement' => ($extra['stage'] ?? '') === 'back'
                ? 'Everything is back. Your rental agreement is attached, with the readings and condition each unit came back in.'
                : 'Your rental agreement is attached: what went out, as it went out, and what you signed. It is due back ' . Agreement::due($rental) . '.',
        };
        // WHAT THE RENTER TOLD US (`Questions::details()`), in the emails that confirm what they asked
        // for; the time is in the next steps where they are said.
        $told   = in_array($key, ['rental-confirmed', 'rental-request-received', 'rental-request-confirmed'], true)
            ? Questions::text(Questions::details($rental, $key === 'rental-request-received')) : '';
        $middle = 'Rental #' . (int) $rental['id'] . "\n" . $what . ($told !== '' ? "\n\n" . $told : '') . ($next !== '' ? "\n\n" . $next : '')
            . "\n\n" . 'Your rental\'s page:' . "\n" . $page;
        $site   = (string) (Head::globalTokens()['site_name'] ?? '');
        $name   = trim((string) $rental['name']);
        $filled = Emails::fill($key, ['site' => $site, 'name' => $name, 'first name' => Emails::firstName($name), 'rental' => '#' . (int) $rental['id'],
            'pickup' => Basket::dayWords((string) $rental['pickup_on']), 'return' => Basket::dayWords((string) $rental['return_on'])]);

        return ['subject' => $filled['subject'], 'heading' => $filled['heading'], 'text' => Emails::text($filled, $middle, $site)];
    }

    /**
     * WHAT HAPPENS NEXT, for a confirmed rental: the pickup or the delivery,
     * the deposit and how it is taken, and the return. A delivery names its
     * fee once staff have quoted one, and says it is to come only until then;
     * its deposit is taken on delivery, where a pickup's is taken at pickup.
     *
     * @param array<string, mixed> $rental
     */
    public static function nextSteps(array $rental): string
    {
        $deposit   = (int) $rental['deposit_total'];
        $delivered = !empty($rental['delivery']);
        $fee       = self::feeWords($rental);
        $steps     = [];
        $steps[]   = $delivered
            ? 'Delivery on ' . Basket::dayWords((string) $rental['pickup_on']) . ' to the address you gave' . ($fee !== '' ? '. ' . $fee : '; we will tell you its fee.')
            : 'Pickup on ' . Basket::dayWords((string) $rental['pickup_on'])
                . ((string) ($rental['pickup_time'] ?? '') !== '' ? ' at ' . Availability::timeName((string) $rental['pickup_time']) : '') . '. Bring photo ID.';
        if ($deposit > 0) {
            $when    = $delivered ? 'On delivery' : 'At pickup';
            $steps[] = match ((string) $rental['deposit_how']) {
                'hold'   => $when . ' you approve a hold of ' . Money::format($deposit) . ' on your card for the deposit, from your phone. Nothing is charged, and it is released when everything is back in good order.',
                'charge' => $when . ' the deposit of ' . Money::format($deposit) . ' is charged to your card, from your phone, and refunded when everything is back in good order.',
                default  => 'The deposit of ' . Money::format($deposit) . ' is taken in person ' . ($delivered ? 'on delivery.' : 'at pickup.'),
            };
        }
        $steps[] = 'Return on ' . Basket::dayWords((string) $rental['return_on']) . '.';

        return implode("\n", $steps);
    }

    /**
     * A DELIVERY'S FEE IN A SENTENCE, and '' while staff have quoted none. A
     * fee of nothing is a delivery at no charge, which is not the same as no
     * fee yet.
     *
     * @param array<string, mixed> $rental
     */
    public static function feeWords(array $rental): string
    {
        $fee = $rental['delivery_fee'] ?? null;
        if ($fee === null) {
            return '';
        }

        return (int) $fee === 0 ? 'Delivery is at no charge.' : 'The delivery fee is ' . Money::format((int) $fee) . ', paid in person.';
    }

    /** @param array<string, mixed> $rental */
    private static function pickupWords(array $rental): string
    {
        $words = self::nextSteps($rental);
        if ((int) $rental['deposit_total'] > 0 && in_array((string) $rental['deposit_how'], ['hold', 'charge'], true)) {
            $words .= "\n\n" . 'Approve the deposit from your phone, here or from the code '
                . (!empty($rental['delivery']) ? 'shown to you on delivery:' : 'at the counter:') . "\n" . Deposit::approvalUrl($rental);
        }

        return $words;
    }

    /**
     * THE REQUEST TOLD TO STAFF, at Settings → Rentals' address or the site's:
     * who, what and when, and one-tap links to confirm or decline it.
     *
     * @param array<string, mixed> $rental
     */
    public static function alert(array $rental): bool
    {
        $to = trim(Settings::get('alert_email'));
        $to = $to !== '' ? $to : Mailer::adminAddress();
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            Rental::log((int) $rental['id'], 'Staff were not emailed about the request: there is no address to send it to. Set one on Settings → Rentals.');

            return false;
        }
        $lines = Rental::lines((int) $rental['id']);
        $site  = (string) (Head::globalTokens()['site_name'] ?? '');
        $name  = trim((string) $rental['name']) !== '' ? trim((string) $rental['name']) : 'Rental #' . (int) $rental['id'];
        $body  = 'A reservation request waits for you to confirm or decline it.' . "\n\n"
               . implode("\n", array_map(static fn (array $l): string => $l['title'] . ' × ' . (int) $l['quantity'] . ', '
                   . Basket::spanWords((string) $l['pickup_on'], (string) $l['return_on']), $lines)) . "\n"
               . $name . "\n" . implode(' · ', array_filter([trim((string) $rental['email']), trim((string) $rental['phone'])])) . "\n"
               . (!empty($rental['delivery']) ? 'Delivery to: ' . trim((string) $rental['delivery_address']) . "\n" : '')
               . (($told = Questions::text(Questions::details($rental))) !== '' ? $told . "\n" : '')
               . "\n" . 'Confirm it: ' . Alert::url($rental, 'confirm') . "\n"
               . 'Decline it: ' . Alert::url($rental, 'decline') . "\n"
               . 'Each link asks before it does anything, works for 72 hours, and stops working once the rental changes.' . "\n\n"
               . 'Its screen:' . "\n" . Url::admin('rentals/' . (int) $rental['id']) . "\n";
        $email = trim((string) $rental['email']);
        $sent  = Mailer::send([$to], ($site !== '' ? $site . ' — ' : '') . 'reservation request #' . (int) $rental['id'] . ': ' . $name, $body,
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? ['reply_to' => $email, 'reply_to_name' => $name] : []);
        Rental::log((int) $rental['id'], $sent ? 'Emailed staff at ' . $to . ' to confirm or decline it.'
            : 'The email asking staff at ' . $to . ' to confirm or decline it could not be sent. Check Settings → Email.');

        return $sent;
    }

    /**
     * An email to the renter; its history says whether it went.
     *
     * @param array<string, mixed>  $rental
     * @param list<int>             $signatureIds signed copies to attach
     * @param array<string, string> $extra
     * @param list<array{name: string, bytes: string, type: string}> $more other files to attach, named in `$said`
     */
    private static function send(array $rental, string $key, string $said, array $signatureIds = [], array $extra = [], array $more = []): bool
    {
        $email = trim((string) $rental['email']);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $mail  = self::compose($key, $rental, $extra);
        $files = [];
        foreach ($signatureIds as $sid) {
            $signature = Signing::find((int) $sid);
            $bytes     = $signature !== null ? Signing::pdfBytes($signature) : null;
            if ($bytes !== null) {
                $files[] = ['name' => Signing::fileName($signature), 'bytes' => $bytes, 'type' => 'application/pdf'];
            }
        }
        $sent = Mailer::send([$email], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading'], 'attachments' => array_merge($files, $more)]);
        Rental::log((int) $rental['id'], $sent ? 'Emailed ' . $email . ' ' . $said . ($files !== [] ? ', with ' . count($files) . ' signed cop' . (count($files) === 1 ? 'y' : 'ies') : '') . '.'
            : 'The email telling ' . $email . ' ' . $said . ' could not be sent. Check Settings → Email.');

        return $sent;
    }

    /** @return list<int> a rental's signed copies, for the email that follows its checkout */
    private static function signedIds(int $rentalId): array
    {
        return array_map(static fn (array $s): int => (int) $s['id'], Signing::forRental($rentalId));
    }
}
