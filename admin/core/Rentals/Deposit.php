<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\Commerce\Stripe;
use Cms\Database\Database;
use Cms\Helpers\Url;
use Cms\Site\Words;

/**
 * A RENTAL'S DEPOSIT ON THE RENTER'S CARD, through Stripe.
 *
 * ── APPROVED BY THE RENTER, AT PICKUP ───────────────────────────────────────
 * The renter opens their rental's deposit page on their own phone, from the
 * code at the counter or the link in the pickup reminder, and is sent to
 * Stripe's page for the deposit (`session()`): a hold on the card that charges
 * nothing (`capture_method` manual), approved by them so it lasts the seven
 * days a customer's own approval does, or up to thirty where the card allows
 * extended authorization (`request_extended_authorization` if_available).
 * The rental keeps when Stripe says the hold runs out (`capture_before`,
 * `held()`). A rental longer than a hold lasts (`Rental::depositHow()`) stays
 * a hold only when Stripe's date reaches past its return day; otherwise it is
 * charged at once, refunded at check-in, Stripe keeping its fee.
 *
 * ── THE CARD THE RENTAL WAS PAID WITH ───────────────────────────────────────
 * A rental paid on Stripe's page keeps its card with the customer Stripe made
 * for that order (`Commerce\Stripe::checkout()`), saved as Stripe saves a card
 * kept for later (`allow_redisplay` limited). The deposit's page is for that
 * same customer and asks Stripe to offer such a card too
 * (`allow_redisplay_filters`), so the renter approves it in one step and types
 * no card at the counter. A renter with no kept card types one.
 *
 * ── WHAT STRIPE SAYS IS WHAT HAPPENED ───────────────────────────────────────
 * The deposit's state follows Stripe's events, each named by the metadata the
 * session carries (`kind` rental_deposit, `rental_id`, `token`), never an
 * order's: checkout.session.completed and payment_intent.amount_capturable_updated
 * (held), payment_intent.succeeded (charged, or taken in part), payment_intent
 * .canceled (released) and charge.refunded (refunded). The admin's buttons ask
 * Stripe; the event that answers moves the state, and the call's own answer
 * moves it at once when it is clear, so a lost event changes nothing.
 *
 * ── THIS SITE'S RENTAL, NOT ONE WITH THE SAME NUMBER ────────────────────────
 * Every site that takes one Stripe account's events is told of every deposit
 * on it, and another site has a rental #12 too. An event moves a rental only
 * when its metadata carries that rental's own token (`ours()`), as an order's
 * payment carries the order's key; a deposit page opened before the token was
 * sent is known by its session, or by the payment the rental holds.
 *
 * ── `deposit_status` ────────────────────────────────────────────────────────
 * due       not yet taken
 * asked     the renter has been sent to Stripe's page
 * held      held on the card
 * charged   charged on the card, to be refunded at check-in
 * taken     taken in person (`rental_payments`)
 * released  the hold let go, or an in-person deposit given back
 * kept      part or all kept, for damage or the charges at return
 *           (`Charges`), the rest released or refunded
 * refunded  a charged deposit refunded in full
 */
final class Deposit
{
    /** The events a deposit needs from Stripe beyond an order's (`handle()`), named in the help (`Commerce\Stripe::events()`). */
    public const EVENTS = ['checkout.session.completed', 'payment_intent.amount_capturable_updated', 'payment_intent.succeeded',
        'payment_intent.canceled', 'charge.refunded'];

    public const KIND = 'rental_deposit';

    /** How long a hold the renter approved lasts on their card, in days, where Stripe gives no date of its own. */
    public const LASTS_DAYS = 7;

    public const STATUSES = [
        'due'      => 'Not yet taken',
        'asked'    => 'Sent to the card page',
        'held'     => 'Held on the card',
        'charged'  => 'Charged on the card',
        'taken'    => 'Taken in person',
        'released' => 'Released',
        'kept'     => 'Kept in part',
        'refunded' => 'Refunded',
    ];

    /** What a deposit's state is called, in the language of the page a visitor reads. */
    public static function statusLabel(string $status): string
    {
        return Words::label(isset(self::STATUSES[$status]) ? 'deposit_' . $status : 'deposit_settled');
    }

    /** The same inside a sentence: "held on the card". */
    public static function statusInline(string $status): string
    {
        $label = self::statusLabel($status);

        return mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
    }

    /** The renter's own page for the deposit: the code at the counter, and the pickup reminder's link. */
    public static function approvalUrl(array $rental): string
    {
        return Url::page('rental/' . $rental['token'] . '/deposit');
    }

    /**
     * STRIPE'S PAGE FOR THE DEPOSIT: a new Checkout session, its address
     * returned, or null with why in `$error`. One page at a time: a page
     * opened before and still open is closed first. Extended authorization
     * is asked for, and asked again without when the account is not eligible.
     *
     * @param array<string, mixed> $rental
     */
    public static function session(array $rental, ?string &$error = null): ?string
    {
        $error = null;
        if (!in_array((string) $rental['deposit_how'], ['hold', 'charge'], true) || (int) $rental['deposit_total'] <= 0) {
            $error = Words::label('rental_deposit_person');
            return null;
        }
        if (!in_array((string) $rental['deposit_status'], ['due', 'asked'], true)) {
            $error = Words::label('rental_deposit_already', ['status' => self::statusInline((string) $rental['deposit_status'])]);
            return null;
        }
        if (!in_array((string) $rental['status'], ['confirmed', 'out'], true)) {
            $error = Words::label('rental_deposit_early');
            return null;
        }
        $page   = Url::page('rental/' . $rental['token']);
        $params = [
            'mode'                => 'payment',
            'client_reference_id' => 'rental-' . (int) $rental['id'],
            'success_url'         => $page . '?deposit=1&session={CHECKOUT_SESSION_ID}',
            'cancel_url'          => $page . '?deposit=0',
            'line_items'          => [[
                'quantity'   => 1,
                'price_data' => [
                    'currency'     => strtolower(Money::currency()),
                    'unit_amount'  => (int) $rental['deposit_total'],
                    'product_data' => ['name' => self::label($rental)],
                ],
            ]],
            'metadata'            => self::metadata($rental),
            // ALWAYS A HOLD FIRST, as long as the card allows: a long rental's is
            // charged once Stripe says how long it lasts (`held()`).
            'payment_intent_data' => [
                'metadata'       => self::metadata($rental),
                'capture_method' => 'manual',
                'description'    => self::label($rental),
            ],
            // A HOLD ON A CARD, Apple Pay and Google Pay among them, never a
            // payment that settles later or a loan to pay it with.
            'allowed_payment_method_types' => ['card'],
            'payment_method_options' => ['card' => ['request_extended_authorization' => 'if_available']],
            'expires_at'          => (string) (time() + 1830),
        ];
        if ((string) ($rental['stripe_customer'] ?? '') !== '') {
            $params['customer'] = (string) $rental['stripe_customer'];
            // THE CARD THE RENTAL WAS PAID WITH, offered: kept for this rental
            // (`limited`), as well as any its renter chose to save (`always`).
            $params['saved_payment_method_options'] = ['allow_redisplay_filters' => ['always', 'limited']];
        } elseif ((string) $rental['email'] !== '') {
            $params['customer_email'] = (string) $rental['email'];
        }
        // ONE DEPOSIT PAGE AT A TIME: one opened before and still open is
        // closed first, so it cannot be approved as well.
        if ((string) $rental['deposit_status'] === 'asked' && (string) ($rental['deposit_session'] ?? '') !== '') {
            Stripe::call('/v1/checkout/sessions/' . rawurlencode((string) $rental['deposit_session']) . '/expire', [], null);
        }
        $answer = Stripe::call('/v1/checkout/sessions', $params, null);
        if ($answer['status'] === 400) {
            // AN ACCOUNT NOT ELIGIBLE FOR EXTENDED AUTHORIZATION has the whole
            // page refused, not the hold shortened: asked again without it, the
            // hold lasts as an ordinary one does.
            unset($params['payment_method_options']);
            $answer = Stripe::call('/v1/checkout/sessions', $params, null);
        }
        $url    = (string) ($answer['body']['url'] ?? '');
        if ($answer['error'] !== '' || $url === '') {
            $error = Words::label('rental_deposit_stripe', ['why' => $answer['error'] !== '' ? rtrim($answer['error'], '.') : 'no address came back']);
            return null;
        }
        Database::getInstance()->prepare("UPDATE rentals SET deposit_session = ?, deposit_status = 'asked' WHERE id = ? AND deposit_status IN ('due', 'asked')")
            ->execute([(string) ($answer['body']['id'] ?? ''), (int) $rental['id']]);
        Rental::log((int) $rental['id'], 'Sent to Stripe\'s page to approve the deposit of ' . Money::format((int) $rental['deposit_total'])
            . ((string) $rental['deposit_how'] === 'hold' ? ', held on the card.' : ', held on the card where the hold lasts past the return day, else charged and refunded at check-in.'));

        return $url;
    }

    /** "Deposit for rental #12 at Site", as Stripe's page and the card statement say it. */
    public static function label(array $rental): string
    {
        $site = trim((string) (\Cms\Models\Option::get('site_name', '') ?? ''));

        return 'Deposit for rental #' . (int) $rental['id'] . ($site !== '' ? ' at ' . $site : '');
    }

    /**
     * ONE OF STRIPE'S EVENTS ABOUT A DEPOSIT, by the metadata it carries: what
     * it did, for the webhook's answer, or null when it is not a deposit's.
     *
     * @param array<string, mixed> $event
     */
    public static function handle(array $event): ?string
    {
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $type   = (string) ($event['type'] ?? '');
        $meta   = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        if (($meta['kind'] ?? '') === self::KIND) {
            $rental = Rental::find((int) ($meta['rental_id'] ?? 0));
            if ($rental === null) {
                return 'deposit of an unknown rental';
            }
            if (!self::ours($rental, $meta, $object, $type)) {
                return 'deposit of another site\'s rental';
            }
        } else {
            // A REFUND'S CHARGE names its payment, whatever its metadata: a
            // deposit's when a rental holds that payment.
            $rental = $type === 'charge.refunded' ? Rental::byDepositIntent((string) ($object['payment_intent'] ?? '')) : null;
            if ($rental === null) {
                return null;
            }
        }
        $id = (int) $rental['id'];

        return match ($type) {
            'checkout.session.completed' => self::sessionDone($rental, $object),
            'payment_intent.amount_capturable_updated' => self::held($rental, (string) ($object['id'] ?? '')),
            // A LONG RENTAL'S, charged at once from its hold (`held()`), or one
            // charged by a page opened before deposits were always held first.
            'payment_intent.succeeded' => (string) $rental['deposit_how'] === 'hold'
                ? self::set($id, ['held', 'kept'], 'kept', (string) ($object['id'] ?? ''), Money::format((int) ($object['amount_received'] ?? 0)) . ' of the deposit taken for damage, the rest released.')
                : self::set($id, ['asked', 'due', 'held'], 'charged', (string) ($object['id'] ?? ''), 'The deposit of ' . Money::format((int) ($object['amount_received'] ?? $rental['deposit_total'])) . ' charged, to be refunded at check-in.'),
            // ONE LET GO FOR NEW DAYS (`again()`) is not the page opened since.
            'payment_intent.canceled' => self::before($rental, (string) ($object['id'] ?? '')) ? 'a hold let go before'
                : self::set($id, ['held', 'asked'], 'released', (string) ($object['id'] ?? ''), 'The hold on the card was released.'),
            'charge.refunded' => (int) ($object['amount_refunded'] ?? 0) >= (int) ($object['amount'] ?? PHP_INT_MAX)
                ? self::set($id, ['charged', 'refunded'], 'refunded', (string) ($object['payment_intent'] ?? ''), 'The deposit was refunded.')
                : self::set($id, ['charged', 'kept'], 'kept', (string) ($object['payment_intent'] ?? ''), Money::format((int) ($object['amount_refunded'] ?? 0)) . ' of the deposit refunded, the rest kept for damage.'),
            default => 'ignored',
        };
    }

    /**
     * What a deposit's session and payment carry, to be known again by: the
     * rental's number, and its own token, which no other site's rental has.
     *
     * @param array<string, mixed> $rental
     * @return array<string, string>
     */
    private static function metadata(array $rental): array
    {
        return ['kind' => self::KIND, 'rental_id' => (string) (int) $rental['id'], 'token' => (string) $rental['token']];
    }

    /**
     * Whether a deposit's event is this rental's: its metadata carries the
     * rental's token; or, for a deposit page opened before the token was sent,
     * it is the rental's own session, or the payment the rental holds.
     *
     * @param array<string, mixed> $rental
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $object
     */
    private static function ours(array $rental, array $meta, array $object, string $type): bool
    {
        $token = (string) ($meta['token'] ?? '');
        if ($token !== '') {
            return (string) $rental['token'] !== '' && hash_equals((string) $rental['token'], $token);
        }
        $id   = (string) ($object['id'] ?? '');
        $own  = $type === 'checkout.session.completed' ? (string) ($rental['deposit_session'] ?? '') : (string) ($rental['deposit_intent'] ?? '');

        return $id !== '' && $own !== '' && hash_equals($own, $id);
    }

    /**
     * The renter came back from, or Stripe told of, a finished deposit page:
     * its payment named, and held or charged as it says.
     *
     * @param array<string, mixed> $rental
     * @param array<string, mixed> $session
     */
    public static function sessionDone(array $rental, array $session): string
    {
        $intent = (string) ($session['payment_intent'] ?? '');
        if ($intent === '') {
            return 'deposit session with no payment';
        }
        $pi = Stripe::call('/v1/payment_intents/' . rawurlencode($intent), null, null);
        $status = (string) ($pi['body']['status'] ?? '');
        if ($status === 'requires_capture') {
            return self::held($rental, $intent);
        }
        if ($status === 'succeeded') {
            return self::set((int) $rental['id'], ['asked', 'due'], 'charged', $intent, 'The deposit of ' . Money::format((int) ($pi['body']['amount_received'] ?? $rental['deposit_total'])) . ' charged, to be refunded at check-in.');
        }

        return 'deposit not yet held';
    }

    /**
     * HELD ON THE CARD, with when Stripe says the hold runs out (its charge's
     * `capture_before`), kept on the rental. A long rental's deposit
     * (`deposit_how` charge) stays a hold only where the card gave extended
     * authorization and Stripe's date is after the return day; otherwise it is
     * charged at once, to be refunded at check-in, as without it. What it did.
     *
     * @param array<string, mixed> $rental
     */
    private static function held(array $rental, string $intent): string
    {
        $id = (int) $rental['id'];
        if ($intent === '') {
            return 'deposit with no payment';
        }
        $pi     = Stripe::call('/v1/payment_intents/' . rawurlencode($intent) . '?expand%5B%5D=latest_charge', null, null);
        $card   = (array) ($pi['body']['latest_charge']['payment_method_details']['card'] ?? []);
        $until  = is_numeric($card['capture_before'] ?? null) ? (int) $card['capture_before'] : null;
        $longer = (string) ($card['extended_authorization']['status'] ?? '') === 'enabled';
        $day    = $until !== null ? (new \DateTimeImmutable('@' . $until))->setTimezone(\Cms\Helpers\Dates::zone())->format('Y-m-d') : null;
        $did    = self::set($id, ['asked', 'due'], 'held', $intent, 'Held on the card: ' . Money::format((int) ($pi['body']['amount_capturable'] ?? $rental['deposit_total']))
            . ($day !== null ? ', until ' . Basket::dayWords($day) . ($longer ? ' (extended authorization)' : '') : '') . '.');
        if ($did === 'unchanged') {
            return $did;
        }
        if ($until !== null) {
            Database::getInstance()->prepare('UPDATE rentals SET deposit_capture_before = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', $until), $id]);
        }
        // CANCELLED WHILE ITS DEPOSIT PAGE WAS OPEN, and approved there before
        // Stripe closed the page (`cancelled()`): let go at once, never charged.
        $now = Rental::find($id) ?? $rental;
        if ((string) $now['status'] === 'cancelled') {
            $why = self::letGo($now, null);
            if ($why !== null) {
                Rental::log($id, 'The deposit was not let go: ' . rtrim($why, '.') . '. Release it from this rental\'s screen.');

                return $did;
            }

            return 'deposit released';
        }
        if ((string) $rental['deposit_how'] !== 'charge') {
            return $did;
        }
        if ($longer && $day !== null && $day > (string) $rental['return_on']) {
            Rental::log($id, 'The hold lasts past the return day, so it stays a hold and is released at check-in: nothing is charged.');

            return $did;
        }
        $answer = Stripe::call('/v1/payment_intents/' . rawurlencode($intent) . '/capture', [], 'rental-capture-' . (string) $rental['token']);
        if ($answer['error'] !== '') {
            Rental::log($id, 'Stripe did not charge the deposit held for a rental longer than its hold: ' . rtrim($answer['error'], '.') . '. It stays a hold until ' . ($day !== null ? Basket::dayWords($day) : 'Stripe lets it go') . '.');

            return $did;
        }

        return self::set($id, ['held'], 'charged', $intent, 'The deposit of ' . Money::format((int) ($answer['body']['amount_received'] ?? $rental['deposit_total'])) . ' charged, to be refunded at check-in: the hold would not last past the return day.');
    }

    /**
     * RELEASE IT, returned in good order: a hold let go, a charge refunded in
     * full, a deposit taken in person given back (recorded). Null when done,
     * else why not.
     *
     * @param array<string, mixed> $rental
     */
    public static function release(array $rental, ?int $userId): ?string
    {
        $id = (int) $rental['id'];
        switch ((string) $rental['deposit_status']) {
            case 'held':
                $answer = Stripe::call('/v1/payment_intents/' . rawurlencode((string) $rental['deposit_intent']) . '/cancel', [], 'rental-release-' . (string) $rental['token']);
                if ($answer['error'] !== '') {
                    return 'Stripe did not release the hold: ' . rtrim($answer['error'], '.') . '.';
                }
                self::set($id, ['held'], 'released', (string) $rental['deposit_intent'], 'The hold on the card was released.', $userId);
                return null;
            case 'charged':
                $answer = Stripe::call('/v1/refunds', ['payment_intent' => (string) $rental['deposit_intent']], 'rental-refund-' . (string) $rental['token']);
                if ($answer['error'] !== '') {
                    return 'Stripe did not refund the deposit: ' . rtrim($answer['error'], '.') . '.';
                }
                self::set($id, ['charged'], 'refunded', (string) $rental['deposit_intent'], 'The deposit was refunded.', $userId);
                return null;
            case 'taken':
                self::set($id, ['taken'], 'released', '', 'The deposit taken in person was given back.', $userId);
                return null;
            default:
                return 'There is no deposit held or taken to release.';
        }
    }

    /**
     * LET IT GO AND TELL THE RENTER: `release()`, then the deposit email that
     * fits, released or refunded. Null when done, else why not.
     *
     * @param array<string, mixed> $rental
     */
    public static function letGo(array $rental, ?int $userId): ?string
    {
        $why = self::release($rental, $userId);
        if ($why !== null) {
            return $why;
        }
        $after = Rental::find((int) $rental['id']) ?? $rental;
        (string) $after['deposit_status'] === 'refunded' ? RentalMail::depositRefunded($after) : RentalMail::depositReleased($after);

        return null;
    }

    /**
     * A RENTAL CANCELLED BEFORE IT WENT OUT, in the admin or with its order,
     * lets go of its deposit as Release does (`letGo()`), the renter told
     * once. Refused, the rental stays cancelled, its history says why, and
     * Release the deposit is still offered on its screen. A deposit page still
     * open at Stripe is closed, so it cannot be approved now. What became of
     * the deposit, in words for whoever cancelled it ('' when there was none
     * to let go), and whether Stripe refused.
     *
     * @param array<string, mixed> $rental
     * @return array{said: string, refused: bool}
     */
    public static function cancelled(array $rental, ?int $userId): array
    {
        $rental = Rental::find((int) $rental['id']) ?? $rental;
        $status = (string) $rental['deposit_status'];
        if ($status === 'asked' && (string) ($rental['deposit_session'] ?? '') !== '') {
            Stripe::call('/v1/checkout/sessions/' . rawurlencode((string) $rental['deposit_session']) . '/expire', [], null);

            return ['said' => '', 'refused' => false];
        }
        if (!in_array($status, ['held', 'charged', 'taken'], true)) {
            return ['said' => '', 'refused' => false];
        }
        $why = self::letGo($rental, $userId);
        if ($why !== null) {
            Rental::log((int) $rental['id'], 'The deposit was not let go: ' . rtrim($why, '.') . '. Release it from this rental\'s screen.', $userId);

            return ['said' => 'The deposit was not let go: ' . $why, 'refused' => true];
        }
        $after = Rental::find((int) $rental['id']) ?? $rental;

        return ['said' => match ((string) $after['deposit_status']) {
            'refunded' => 'The deposit was refunded to the card, and the renter told.',
            'released' => $status === 'taken' ? 'The deposit taken in person is recorded as given back, and the renter told.' : 'The hold on the card was released, and the renter told.',
            default    => '',
        }, 'refused' => false];
    }

    /** What is still to be taken as a rental's deposit, in cents: none once it is held, charged or taken. @param array<string, mixed> $rental */
    public static function toTake(array $rental): int
    {
        return in_array((string) ($rental['deposit_status'] ?? 'due'), ['due', 'asked'], true) ? (int) $rental['deposit_total'] : 0;
    }

    /**
     * The day a held deposit's hold runs out (Y-m-d), by Stripe's own date
     * where it gave one (`held()`, extended authorization's thirty days among
     * them), else `LASTS_DAYS` from the hold. Null when it is not held.
     *
     * @param array<string, mixed> $rental
     */
    public static function runsOut(array $rental): ?string
    {
        $until = (string) ($rental['deposit_capture_before'] ?? '');
        $held  = (string) ($rental['deposit_held_at'] ?? '');
        if ((string) $rental['deposit_status'] !== 'held' || ($until === '' && $held === '')) {
            return null;
        }
        $utc  = new \DateTimeZone('UTC');
        $ends = $until !== '' ? new \DateTimeImmutable($until, $utc) : (new \DateTimeImmutable($held, $utc))->modify('+' . self::LASTS_DAYS . ' days');

        return $ends->setTimezone(\Cms\Helpers\Dates::zone())->format('Y-m-d');
    }

    /**
     * A HOLD LET GO TO BE APPROVED AGAIN: a rental moved to days its hold would
     * not last through (`Move`) goes back to a deposit not yet taken, so the
     * renter approves it at the new pickup. What became of it, in a sentence;
     * refused by Stripe, the hold stands as it was, saying so.
     *
     * @param array<string, mixed> $rental held
     */
    public static function again(array $rental, ?int $userId): string
    {
        $id     = (int) $rental['id'];
        $intent = (string) $rental['deposit_intent'];
        $when   = !empty($rental['delivery']) ? 'on delivery' : 'at pickup';
        // NOT YET TAKEN FIRST, so Stripe's event for the hold let go finds nothing held.
        $due = Database::getInstance()->prepare("UPDATE rentals SET deposit_status = 'due', deposit_session = NULL, deposit_held_at = NULL, deposit_capture_before = NULL
                                                 WHERE id = ? AND deposit_status = 'held'");
        $due->execute([$id]);
        if ($due->rowCount() !== 1) {
            return '';
        }
        $answer = Stripe::call('/v1/payment_intents/' . rawurlencode($intent) . '/cancel', [], 'rental-again-' . $rental['token'] . '-' . $intent);
        if ($answer['error'] !== '') {
            Database::getInstance()->prepare("UPDATE rentals SET deposit_status = 'held', deposit_session = ?, deposit_held_at = ?, deposit_capture_before = ? WHERE id = ?")
                ->execute([$rental['deposit_session'], $rental['deposit_held_at'], $rental['deposit_capture_before'], $id]);
            Rental::log($id, 'The hold on the card, which ends before the new return day, was not released: ' . rtrim($answer['error'], '.') . '.', $userId);

            return 'Stripe did not release the hold on the card, which ends before the new return day: ' . rtrim($answer['error'], '.') . '.';
        }
        Rental::log($id, 'The hold on the card was released: it would have ended before the new return day. The deposit is approved again ' . $when . '.', $userId);

        return 'The hold on the card was released, and the deposit is approved again ' . $when . '.';
    }

    /** Whether a payment is one the rental held before the deposit page it has open now (`again()`). @param array<string, mixed> $rental */
    private static function before(array $rental, string $intent): bool
    {
        return in_array((string) $rental['deposit_status'], ['due', 'asked'], true) && $intent !== '' && $intent === (string) ($rental['deposit_intent'] ?? '');
    }

    /**
     * The day a held deposit's hold runs out, as Stripe gave it ("Mon, Dec
     * 28"), for the rental's screen; '' when it is not held or Stripe gave none.
     *
     * @param array<string, mixed> $rental
     */
    public static function heldUntil(array $rental): string
    {
        return (string) ($rental['deposit_capture_before'] ?? '') === '' ? '' : (($day = self::runsOut($rental)) !== null ? Basket::dayWords($day) : '');
    }

    /**
     * What cancelling does to this rental's deposit, for the cancel button's
     * confirmation; '' when it has none to let go.
     *
     * @param array<string, mixed> $rental
     */
    public static function onCancel(array $rental): string
    {
        return match ((string) $rental['deposit_status']) {
            'held'    => 'The hold on the renter\'s card is released.',
            'charged' => 'The deposit charged to the renter\'s card is refunded.',
            'taken'   => 'The deposit taken in person is recorded as given back, so give it back to the renter.',
            'asked'   => 'Its deposit page at Stripe is closed.',
            default   => '',
        };
    }

    /**
     * KEEP PART OF IT, once, with a reason: that much of a hold is taken and
     * the rest released, or that much of a charge kept and the rest refunded.
     * For damage, or what `$for` says (the charges at return, `Charges`).
     * Null when done, else why not.
     *
     * @param array<string, mixed> $rental
     */
    public static function keep(array $rental, int $amount, string $reason, ?int $userId, string $for = 'for damage'): ?string
    {
        $id     = (int) $rental['id'];
        $total  = (int) $rental['deposit_total'];
        $reason = trim($reason);
        if ($amount <= 0 || $amount > $total) {
            return 'Keep from ' . Money::format(1) . ' to the whole deposit of ' . Money::format($total) . '.';
        }
        if ($reason === '') {
            return 'Say why part of the deposit is kept: the renter is told.';
        }
        $pdo = Database::getInstance();
        switch ((string) $rental['deposit_status']) {
            case 'held':
                $answer = Stripe::call('/v1/payment_intents/' . rawurlencode((string) $rental['deposit_intent']) . '/capture',
                    ['amount_to_capture' => (string) $amount], 'rental-keep-' . (string) $rental['token']);
                if ($answer['error'] !== '') {
                    return 'Stripe did not take the amount: ' . rtrim($answer['error'], '.') . '.';
                }
                break;
            case 'charged':
                if ($amount < $total) {
                    $answer = Stripe::call('/v1/refunds', ['payment_intent' => (string) $rental['deposit_intent'], 'amount' => (string) ($total - $amount)], 'rental-keep-' . (string) $rental['token']);
                    if ($answer['error'] !== '') {
                        return 'Stripe did not refund the rest: ' . rtrim($answer['error'], '.') . '.';
                    }
                }
                break;
            case 'taken':
                break;
            default:
                return 'There is no deposit held or taken to keep part of.';
        }
        $pdo->prepare('UPDATE rentals SET deposit_kept = ?, deposit_reason = ? WHERE id = ?')->execute([$amount, $reason, $id]);
        self::set($id, ['held', 'charged', 'taken'], 'kept', (string) ($rental['deposit_intent'] ?? ''),
            Money::format($amount) . ' of the deposit kept ' . $for . ': ' . $reason, $userId);

        return null;
    }

    /**
     * Move the deposit to `$to` from one of `$from`, naming its payment, and
     * log it. 'unchanged' when it had moved on already (an event and the
     * call's answer both telling of one thing).
     *
     * @param list<string> $from
     */
    private static function set(int $id, array $from, string $to, string $intent, string $why, ?int $userId = null): string
    {
        $marks = implode(',', array_fill(0, count($from), '?'));
        $stmt  = Database::getInstance()->prepare(
            "UPDATE rentals SET deposit_status = ?, deposit_intent = COALESCE(NULLIF(?, ''), deposit_intent),
                    deposit_held_at = CASE WHEN ? = 'held' THEN COALESCE(deposit_held_at, UTC_TIMESTAMP()) ELSE deposit_held_at END
             WHERE id = ? AND deposit_status IN ($marks)"
        );
        $stmt->execute([$to, $intent, $to, $id, ...$from]);
        if ($stmt->rowCount() !== 1) {
            return 'unchanged';
        }
        Rental::log($id, $why, $userId);

        return 'deposit ' . $to;
    }
}
