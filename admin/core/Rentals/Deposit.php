<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\Commerce\Stripe;
use Cms\Database\Database;
use Cms\Helpers\Url;

/**
 * A RENTAL'S DEPOSIT ON THE RENTER'S CARD, through Stripe.
 *
 * ── APPROVED BY THE RENTER, AT PICKUP ───────────────────────────────────────
 * The renter opens their rental's deposit page on their own phone, from the
 * code at the counter or the link in the pickup reminder, and is sent to
 * Stripe's page for the deposit (`session()`): a hold on the card that charges
 * nothing (`capture_method` manual), approved by them so it lasts the seven
 * days a customer's own approval does; or, for a rental longer than a hold
 * lasts (`Rental::depositHow()`), a charge, refunded at check-in, Stripe
 * keeping its fee. The card a paid-online rental kept is offered there.
 *
 * ── WHAT STRIPE SAYS IS WHAT HAPPENED ───────────────────────────────────────
 * The deposit's state follows Stripe's events, each named by the metadata the
 * session carries (`kind` rental_deposit, `rental_id`), never an order's:
 * checkout.session.completed and payment_intent.amount_capturable_updated
 * (held), payment_intent.succeeded (charged, or taken in part), payment_intent
 * .canceled (released) and charge.refunded (refunded). Staff's buttons ask
 * Stripe; the event that answers moves the state, and the call's own answer
 * moves it at once when it is clear, so a lost event changes nothing.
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
    public const KIND = 'rental_deposit';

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

    /** The renter's own page for the deposit: the code at the counter, and the pickup reminder's link. */
    public static function approvalUrl(array $rental): string
    {
        return Url::page('rental/' . $rental['token'] . '/deposit');
    }

    /**
     * STRIPE'S PAGE FOR THE DEPOSIT: a new Checkout session, its address
     * returned, or null with why in `$error`.
     *
     * @param array<string, mixed> $rental
     */
    public static function session(array $rental, ?string &$error = null): ?string
    {
        $error = null;
        if (!in_array((string) $rental['deposit_how'], ['hold', 'charge'], true) || (int) $rental['deposit_total'] <= 0) {
            $error = 'This rental\'s deposit is taken in person.';
            return null;
        }
        if (!in_array((string) $rental['deposit_status'], ['due', 'asked'], true)) {
            $error = 'This rental\'s deposit is ' . strtolower(self::STATUSES[(string) $rental['deposit_status']] ?? 'settled') . ' already.';
            return null;
        }
        if (!in_array((string) $rental['status'], ['confirmed', 'out'], true)) {
            $error = 'A deposit is approved once the rental is confirmed.';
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
            'metadata'            => ['kind' => self::KIND, 'rental_id' => (string) (int) $rental['id']],
            'payment_intent_data' => [
                'metadata'       => ['kind' => self::KIND, 'rental_id' => (string) (int) $rental['id']],
                'capture_method' => (string) $rental['deposit_how'] === 'hold' ? 'manual' : 'automatic',
                'description'    => self::label($rental),
            ],
            'expires_at'          => (string) (time() + 1830),
        ];
        if ((string) ($rental['stripe_customer'] ?? '') !== '') {
            $params['customer'] = (string) $rental['stripe_customer'];
        } elseif ((string) $rental['email'] !== '') {
            $params['customer_email'] = (string) $rental['email'];
        }
        $answer = Stripe::call('/v1/checkout/sessions', $params, null);
        $url    = (string) ($answer['body']['url'] ?? '');
        if ($answer['error'] !== '' || $url === '') {
            $error = 'Stripe did not open the deposit page: ' . ($answer['error'] !== '' ? $answer['error'] : 'no address came back') . '.';
            return null;
        }
        Database::getInstance()->prepare("UPDATE rentals SET deposit_session = ?, deposit_status = 'asked' WHERE id = ? AND deposit_status IN ('due', 'asked')")
            ->execute([(string) ($answer['body']['id'] ?? ''), (int) $rental['id']]);
        Rental::log((int) $rental['id'], 'Sent to Stripe\'s page to approve the deposit of ' . Money::format((int) $rental['deposit_total'])
            . ((string) $rental['deposit_how'] === 'hold' ? ', held on the card.' : ', charged and refunded at check-in.'));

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
            'payment_intent.amount_capturable_updated' => self::set($id, ['asked', 'due'], 'held', (string) ($object['id'] ?? ''), 'Held on the card: ' . Money::format((int) ($object['amount_capturable'] ?? $rental['deposit_total'])) . '.'),
            'payment_intent.succeeded' => (string) $rental['deposit_how'] === 'hold'
                ? self::set($id, ['held', 'kept'], 'kept', (string) ($object['id'] ?? ''), Money::format((int) ($object['amount_received'] ?? 0)) . ' of the deposit taken for damage, the rest released.')
                : self::set($id, ['asked', 'due'], 'charged', (string) ($object['id'] ?? ''), 'The deposit of ' . Money::format((int) ($object['amount_received'] ?? $rental['deposit_total'])) . ' charged, to be refunded at check-in.'),
            'payment_intent.canceled' => self::set($id, ['held', 'asked'], 'released', (string) ($object['id'] ?? ''), 'The hold on the card was released.'),
            'charge.refunded' => (int) ($object['amount_refunded'] ?? 0) >= (int) ($object['amount'] ?? PHP_INT_MAX)
                ? self::set($id, ['charged', 'refunded'], 'refunded', (string) ($object['payment_intent'] ?? ''), 'The deposit was refunded.')
                : self::set($id, ['charged', 'kept'], 'kept', (string) ($object['payment_intent'] ?? ''), Money::format((int) ($object['amount_refunded'] ?? 0)) . ' of the deposit refunded, the rest kept for damage.'),
            default => 'ignored',
        };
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
            return self::set((int) $rental['id'], ['asked', 'due'], 'held', $intent, 'Held on the card: ' . Money::format((int) ($pi['body']['amount_capturable'] ?? $rental['deposit_total'])) . '.');
        }
        if ($status === 'succeeded') {
            return self::set((int) $rental['id'], ['asked', 'due'], 'charged', $intent, 'The deposit of ' . Money::format((int) ($pi['body']['amount_received'] ?? $rental['deposit_total'])) . ' charged, to be refunded at check-in.');
        }

        return 'deposit not yet held';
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
                $answer = Stripe::call('/v1/payment_intents/' . rawurlencode((string) $rental['deposit_intent']) . '/cancel', [], 'rental-release-' . $id);
                if ($answer['error'] !== '') {
                    return 'Stripe did not release the hold: ' . $answer['error'] . '.';
                }
                self::set($id, ['held'], 'released', (string) $rental['deposit_intent'], 'The hold on the card was released.', $userId);
                return null;
            case 'charged':
                $answer = Stripe::call('/v1/refunds', ['payment_intent' => (string) $rental['deposit_intent']], 'rental-refund-' . $id);
                if ($answer['error'] !== '') {
                    return 'Stripe did not refund the deposit: ' . $answer['error'] . '.';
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
                    ['amount_to_capture' => (string) $amount], 'rental-keep-' . $id);
                if ($answer['error'] !== '') {
                    return 'Stripe did not take the amount: ' . $answer['error'] . '.';
                }
                break;
            case 'charged':
                if ($amount < $total) {
                    $answer = Stripe::call('/v1/refunds', ['payment_intent' => (string) $rental['deposit_intent'], 'amount' => (string) ($total - $amount)], 'rental-keep-' . $id);
                    if ($answer['error'] !== '') {
                        return 'Stripe did not refund the rest: ' . $answer['error'] . '.';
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
