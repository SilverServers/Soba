<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Database\Database;
use Cms\Helpers\Url;
use Cms\Models\Order;
use Cms\SEO\Head;
use Cms\Site\ConfigFile;

/**
 * CARD PAYMENTS ON STRIPE'S OWN PAGE (Stripe Checkout).
 *
 * ── NOTHING OF STRIPE'S ON A PAGE OF OURS ───────────────────────────────────
 * The customer leaves for Stripe's hosted page, types their card there and
 * comes back: no Stripe script, no card number through this server, no
 * library. The server speaks to Stripe's API over plain HTTPS (curl), as the
 * mail and the backups do.
 *
 * ── PAID WHEN STRIPE SAYS SO ────────────────────────────────────────────────
 * The order's address proves nothing. The order is marked paid from Stripe's
 * own account of the payment: its webhook, signed with the endpoint's secret
 * (`verify()`), or, as the customer comes back, the Checkout Session they paid
 * in, asked of Stripe with the key (`returned()`). Both are `sessionPaid()`,
 * one at a time for an order (`alone()`), through `Order::setStatus()`, so the
 * paid email, `order.paid` and a course's access follow from the one path;
 * whichever comes first marks it paid, and the other changes nothing more.
 * The payment's reference goes on the order (`transaction_ref`), linked to
 * Stripe's dashboard.
 *
 * ── REFUNDS, BOTH WAYS ──────────────────────────────────────────────────────
 * A refund asked for here is made at Stripe before it is recorded
 * (`refundFirst()`): refused, nothing is recorded, put back or sent. One made
 * in Stripe's dashboard arrives as `charge.refunded` and is recorded here, for
 * what Stripe has refunded beyond what this order records already.
 *
 * ── A KEY NO OTHER SITE REPEATS ─────────────────────────────────────────────
 * Every call that moves money carries an idempotency key, so the same call
 * sent twice is made once. Stripe keeps a key for a day across the whole
 * account, and sites can share one account, so a key is built on what only
 * this payment or rental has (the payment's own id, a rental's token), never
 * on a number of this database's alone.
 *
 * ── ONE VERSION OF STRIPE'S API ─────────────────────────────────────────────
 * Every call names the version this code is written against (`VERSION`), so
 * an account made years ago and a sandbox made today answer alike. Stripe
 * sends a webhook's events in its endpoint's own version.
 *
 * ── THE KEYS ────────────────────────────────────────────────────────────────
 * config.php's `stripe`: its `mode`, test or live, and each mode's secret key
 * and webhook secret. Nowhere else. `api_url` points the calls at a stand-in
 * for a test, and is left out of config.example.php: a site has no reason
 * to set it. Whose account the key is, and whether Stripe's events reach
 * the site, is `StripeStatus`'s.
 */
final class Stripe
{
    /** The payment method's id (`PaymentMethods`). */
    public const ID = 'stripe';

    private const API = 'https://api.stripe.com';

    /**
     * The version of Stripe's API every call names (`Stripe-Version`): the one
     * this code is written against, so an account whose own default version is
     * older or newer answers in the same shape.
     */
    public const VERSION = '2026-11-18.endive';

    /**
     * The events an order's payment needs from Stripe (`handle()`); a site
     * with rentals needs a deposit's too (`events()`).
     */
    public const EVENTS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed', 'charge.refunded'];

    /**
     * WHAT A RESTRICTED KEY NEEDS in place of the secret key: each permission
     * by its name and its code, as Stripe's key editor finds them, and what it
     * is asked for. A call a key lacks one for is refused with 403, Stripe's
     * answer naming it.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    public const PERMISSIONS = [
        ['Checkout Sessions Write', 'checkout_session_write', 'Stripe\'s page for an order or a deposit'],
        ['PaymentIntents Write', 'payment_intent_write', 'a deposit held, kept in part or released, and the charges at return'],
        ['Charges Write', 'charge_write', 'refunds'],
        ['PaymentMethods Read', 'payment_method_read', 'the card a rental kept'],
        ['Accounts Read', 'connected_account_read', 'naming the account here and in System health'],
    ];

    /** How old a webhook's signature may be, in seconds, as Stripe's own libraries allow. */
    public const TOLERANCE = 300;

    private const TIMEOUT         = 20;
    private const CONNECT_TIMEOUT = 8;

    /** How long Stripe's page lasts for an order holding places, in seconds: the least Stripe allows, and a little. */
    public const PAGE_LASTS = 1830;

    /** A Checkout Session's id, as Stripe writes one. */
    private const SESSION = '~^cs_(?:test|live)_[A-Za-z0-9]{1,250}$~';

    /** How long news of a payment waits, in seconds, for the order's other news to be done with it. */
    private const WAIT = 5;

    /** @var array<string, mixed>|null|false config.php's `stripe`, read once a request */
    private static array|null|false $config = false;

    /** A refund Stripe made, being recorded here: not to be made at Stripe again. */
    private static bool $fromStripe = false;

    /** @var array{0: int, 1: string}|null the card refund Stripe has just made, for its note: the order's id and Stripe's refund id */
    private static ?array $made = null;

    private static string $error = '';

    private static string $refusal = '';

    // ── The keys ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null config.php's `stripe`, or null when it names none */
    public static function config(): ?array
    {
        if (self::$config === false) {
            $all          = defined('ROOT_PATH') ? ConfigFile::read(ROOT_PATH . '/config/config.php') : null;
            $block        = is_array($all) ? ($all['stripe'] ?? null) : null;
            self::$config = is_array($block) && $block !== [] ? $block : null;
        }

        return self::$config;
    }

    /** 'live' when config.php says so; otherwise 'test'. */
    public static function mode(): string
    {
        return strtolower(trim((string) (self::config()['mode'] ?? ''))) === 'live' ? 'live' : 'test';
    }

    private static function secretKey(): string
    {
        return trim((string) (self::config()[self::mode() . '_secret_key'] ?? ''));
    }

    private static function webhookSecret(): string
    {
        return trim((string) (self::config()[self::mode() . '_webhook_secret'] ?? ''));
    }

    /**
     * A mark of the key and where it is sent, which tells one key from another
     * and gives no part of it back: what `StripeStatus` keeps an answer of
     * Stripe's beside, so a key changed in config.php is asked about afresh.
     */
    public static function keyMark(): string
    {
        return substr(hash('sha256', self::mode() . "\n" . self::secretKey() . "\n" . trim((string) (self::config()['api_url'] ?? ''))), 0, 20);
    }

    /** What config.php's `stripe` lacks for its mode, in words; null when whole, or when it names none. */
    public static function problem(): ?string
    {
        if (self::config() === null) {
            return null;
        }
        $mode    = self::mode();
        $missing = array_values(array_filter([$mode . '_secret_key', $mode . '_webhook_secret'],
            static fn (string $k): bool => trim((string) (self::config()[$k] ?? '')) === ''));
        if ($missing !== []) {
            return "config.php's stripe has no " . implode(' or ', $missing);
        }
        $prefix = $mode === 'live' ? 'sk_live_' : 'sk_test_';
        if (!str_starts_with(self::secretKey(), $prefix) && !str_starts_with(self::secretKey(), 'rk_' . $mode . '_')) {
            return "config.php's stripe " . $mode . '_secret_key is not a ' . $mode . ' key (it starts ' . $prefix . ')';
        }
        if (!function_exists('curl_init')) {
            return "this server's PHP has no curl, which card payments need";
        }

        return null;
    }

    /** Whether cards can be taken: config.php names Stripe, whole, for its mode. */
    public static function ready(): bool
    {
        return self::config() !== null && self::problem() === null;
    }

    /**
     * The events this site needs Stripe to send its endpoint: an order's,
     * and with rentals a deposit's too (`Rentals\Deposit::EVENTS`).
     *
     * @return list<string>
     */
    public static function events(): array
    {
        return \Cms\Rentals\Item::types() !== []
            ? array_values(array_unique(array_merge(self::EVENTS, \Cms\Rentals\Deposit::EVENTS)))
            : self::EVENTS;
    }

    /** Why the last call to Stripe did not do what it was asked, in words. */
    public static function error(): string
    {
        return self::$error;
    }

    /**
     * A payment's page in Stripe's dashboard, in the mode it was made in and
     * in its own account (`StripeStatus::accountId()`), whichever account or
     * sandbox the person last had open: without the account, the dashboard
     * looks in that one. Before the account was ever asked, the page without.
     */
    public static function dashboardUrl(string $reference): string
    {
        $account = StripeStatus::accountId();

        return 'https://dashboard.stripe.com/' . ($account !== '' ? rawurlencode($account) . '/' : '')
            . (self::mode() === 'test' ? 'test/' : '') . 'payments/' . rawurlencode($reference);
    }

    /**
     * Escaped text, an order's note, with each Stripe payment it names
     * (pi_…) a link to that payment in Stripe's dashboard: a second payment
     * to refund, the payment a refund came from.
     */
    public static function paymentsLinked(string $html): string
    {
        return preg_replace_callback('~\bpi_[A-Za-z0-9]{8,}\b~', static fn (array $m): string =>
            '<a href="' . htmlspecialchars(self::dashboardUrl($m[0]), ENT_QUOTES) . '" class="link" target="_blank" rel="noopener" data-order-note-payment>' . $m[0] . '</a>', $html) ?? $html;
    }

    // ── Paying ───────────────────────────────────────────────────────────────

    /**
     * Stripe's page to pay this order on (a Checkout Session for its total,
     * one line naming the order), or null, with `error()` saying why. The
     * order is unchanged either way: it is paid when Stripe says so. Stripe
     * sends the customer back with the session's id in place of
     * `{CHECKOUT_SESSION_ID}`, for `returned()`.
     *
     * ONE PAGE AT A TIME: the order keeps the session it is sent to
     * (`orders.stripe_session`), and the one it had is closed at Stripe first
     * (`close()`), so an old tab, or Back to an old page, cannot pay it as
     * well. Opened one at a time for an order, beside its payments
     * (`alone()`), and only while it waits for one.
     *
     * @param array<string, mixed> $order
     */
    public static function checkout(array $order): ?string
    {
        self::$error = '';
        if (!self::ready()) {
            self::$error = self::problem() ?? "config.php names no stripe";
            return null;
        }
        $url = null;
        $did = self::alone((int) $order['id'], static function (array $order) use (&$url): string {
            if ((string) $order['status'] !== 'pending') {
                return 'not waiting';
            }
            self::close((string) ($order['stripe_session'] ?? ''));
            $url = self::open($order);

            return 'asked';
        });
        if ($did !== 'asked') {
            self::$error = $did === 'busy' ? 'another payment of this order is under way' : 'this order is not waiting for a payment';
        }

        return $url;
    }

    /**
     * The customer back from Stripe's page without paying: the page they left
     * closed at Stripe, so a tab still open on it cannot pay the order later.
     * An order not waiting for a card payment asks Stripe nothing.
     *
     * @param array<string, mixed> $order
     */
    public static function cancelled(array $order): void
    {
        if ((string) $order['payment_method'] === self::ID && (string) $order['status'] === 'pending' && self::ready()) {
            self::close((string) ($order['stripe_session'] ?? ''));
        }
    }

    /**
     * An order's Stripe page closed at Stripe (its Checkout Session expired),
     * so it cannot be paid. One already paid, closed or lapsed answers an
     * error, and nothing changes.
     */
    private static function close(string $session): void
    {
        if (preg_match(self::SESSION, $session) === 1) {
            self::post('/v1/checkout/sessions/' . $session . '/expire', []);
        }
    }

    /**
     * A new Checkout Session for the order, kept on it: its page's address,
     * or null, with `error()` saying why and a note on the order.
     *
     * @param array<string, mixed> $order
     */
    private static function open(array $order): ?string
    {
        $key     = (string) $order['order_key'];
        $rentals = \Cms\Rentals\Rental::forOrder((int) $order['id']) !== [];
        $answer  = self::post('/v1/checkout/sessions', [
            'mode'                => 'payment',
            'client_reference_id' => (string) $order['id'],
            'customer_email'      => (string) $order['email'],
            'success_url'         => Url::page('order/' . $key) . '?paid=1&session={CHECKOUT_SESSION_ID}',
            'cancel_url'          => Url::page('order/' . $key) . '?cancelled=1',
            'line_items'          => [[
                'quantity'   => 1,
                'price_data' => [
                    'currency'     => strtolower((string) $order['currency']),
                    'unit_amount'  => (int) $order['total'],
                    'product_data' => ['name' => self::site() . ': order ' . Order::number($order)],
                ],
            ]],
            'metadata'            => ['order_id' => (string) $order['id'], 'order_key' => $key],
            'payment_intent_data' => ['metadata' => ['order_id' => (string) $order['id'], 'order_key' => $key]]
                // A RENTAL'S ORDER KEEPS THE CARD for the rental (`Rentals\Deposit`):
                // its customer made, and the card saved with them.
                + ($rentals ? ['setup_future_usage' => 'off_session'] : []),
        ] + ($rentals ? ['customer_creation' => 'always'] : []) + (\Cms\Bookings\Booking::forOrder((int) $order['id']) !== [] || $rentals
            // AN ORDER HOLDING PLACES OR UNITS: Stripe's page closes in the least
            // time Stripe allows, inside the hold (`Bookings\Availability::LEAST_HOLD`,
            // `Rentals\Settings::LEAST_HOLD`), and takes a card, Apple Pay and
            // Google Pay among them, never a payment that settles days later,
            // once the hold has let the places go.
            ? ['expires_at' => time() + self::PAGE_LASTS, 'allowed_payment_method_types' => ['card']]
            : []));
        $url = $answer['body']['url'] ?? null;
        if ($answer['status'] < 200 || $answer['status'] >= 300 || !is_string($url) || !preg_match('~^https?://~', $url)) {
            self::$error = $answer['error'] !== '' ? $answer['error'] : 'Stripe answered HTTP ' . $answer['status'];
            Order::addNote((int) $order['id'], 'Stripe could not start a card payment: ' . self::$error . '.', false, 'Stripe');
            return null;
        }
        Database::getInstance()->prepare('UPDATE orders SET stripe_session = ? WHERE id = ?')
            ->execute([mb_substr((string) ($answer['body']['id'] ?? ''), 0, 255), (int) $order['id']]);

        return $url;
    }

    /**
     * The customer back from Stripe's page with the Checkout Session they
     * paid in: the order settled now, from Stripe's own account of that
     * session, asked with the key, so the address names a session and proves
     * nothing. What it did, in a word or two; an order not waiting for its
     * payment asks Stripe nothing.
     *
     * @param array<string, mixed> $order
     */
    public static function returned(array $order, string $session): string
    {
        if ((string) $order['payment_method'] !== self::ID || (string) $order['status'] !== 'pending'
            || preg_match(self::SESSION, $session) !== 1) {
            return 'nothing to ask';
        }
        $answer = self::get('/v1/checkout/sessions/' . $session);
        if ($answer['status'] !== 200) {
            return 'not reached';
        }
        $did = self::sessionPaid($answer['body']);
        if ($did === 'paid') {
            // PAID BEFORE STRIPE'S EVENT CAME, which should follow (`StripeStatus::unheard()`).
            StripeStatus::paidOnReturn((int) $order['id']);
        }

        return $did;
    }

    // ── What Stripe tells us ─────────────────────────────────────────────────

    /**
     * The event a webhook carries, when its `Stripe-Signature` is this
     * endpoint's and no older than `TOLERANCE`; else null.
     *
     * @return array<string, mixed>|null
     */
    public static function verify(string $payload, string $header, ?int $now = null): ?array
    {
        self::$refusal = 'unsigned';
        $secret = self::webhookSecret();
        if ($secret === '' || trim($header) === '' || $payload === '') {
            return null;
        }
        $time = null;
        $sigs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't') {
                $time = $v;
            } elseif ($k === 'v1') {
                $sigs[] = $v;
            }
        }
        if ($time === null || !ctype_digit($time) || $sigs === []) {
            return null;
        }
        $expected = hash_hmac('sha256', $time . '.' . $payload, $secret);
        $matched  = false;
        foreach ($sigs as $sig) {
            $matched = $matched || hash_equals($expected, $sig);
        }
        if (!$matched) {
            self::$refusal = 'secret';
            return null;
        }
        if (abs(($now ?? time()) - (int) $time) > self::TOLERANCE) {
            self::$refusal = 'old';
            return null;
        }
        $event = json_decode($payload, true);
        self::$refusal = is_array($event) ? '' : 'unsigned';

        return is_array($event) ? $event : null;
    }

    /**
     * Why `verify()` last refused an event: 'secret' when it was signed, but
     * not with this endpoint's secret for the mode; 'old' when signed with it
     * more than `TOLERANCE` before; 'unsigned' when it carried no signature
     * of Stripe's form; '' when it was taken.
     */
    public static function refusal(): string
    {
        return self::$refusal;
    }

    /**
     * Act on a verified event, once: what it did, in a word or two.
     *
     * @param array<string, mixed> $event
     */
    public static function handle(array $event): string
    {
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        // A RENTAL'S DEPOSIT (`Rentals\Deposit::handle()`), named by its own
        // metadata or its payment: held, charged, taken, released or refunded.
        $deposit = \Cms\Rentals\Deposit::handle($event);
        if ($deposit !== null) {
            return $deposit;
        }

        return match ((string) ($event['type'] ?? '')) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => self::sessionPaid($object),
            'checkout.session.async_payment_failed' => self::sessionFailed($object),
            'charge.refunded' => self::chargeRefunded($object),
            default           => 'ignored',
        };
    }

    /** @param array<string, mixed> $session */
    private static function sessionPaid(array $session): string
    {
        if ((string) ($session['payment_status'] ?? '') !== 'paid') {
            return 'not paid yet';
        }
        $named = self::orderOf((array) ($session['metadata'] ?? []));
        if ($named === null) {
            return 'no such order';
        }

        return self::alone((int) $named['id'], static function (array $order) use ($session): string {
            $id = (int) $order['id'];
            if (in_array((string) $order['status'], Order::PAID, true) || (string) $order['status'] === 'refunded') {
                return self::paidTwice($order, (string) ($session['payment_intent'] ?? '')) ? 'paid twice' : 'already paid';
            }
            // THE ORDER'S OWN TOTAL, IN ITS OWN CURRENCY, or it is not this order's payment.
            if ((int) ($session['amount_total'] ?? -1) !== (int) $order['total']
                || strtolower((string) ($session['currency'] ?? '')) !== strtolower((string) $order['currency'])) {
                Order::addNote($id, 'Stripe reported a payment of ' . Money::format((int) ($session['amount_total'] ?? 0), strtoupper((string) ($session['currency'] ?? '')))
                    . ', which is not this order\'s total; it was not marked paid.', false, 'Stripe');
                return 'amount differs';
            }
            $reference = (string) ($session['payment_intent'] ?? '');
            if ((string) $order['status'] === 'cancelled') {
                Order::addNote($id, 'Stripe took payment for this order after it was cancelled' . ($reference !== '' ? ' (' . $reference . ')' : '')
                    . ': refund it in Stripe\'s dashboard, or move the order back to Processing.', false, 'Stripe');
                return 'cancelled';
            }
            if ($reference !== '') {
                Order::setPaymentRef($id, $reference, 'Stripe');
            }
            // THE CARD KEPT FOR ITS RENTALS: the customer Stripe made with it.
            \Cms\Rentals\Rental::cardKept($id, (string) ($session['customer'] ?? ''));
            Order::setStatus($id, 'processing', 'Stripe');

            return 'paid';
        });
    }

    /**
     * A DELAYED PAYMENT THAT DID NOT GO THROUGH (checkout.session
     * .async_payment_failed): a bank debit or the like, which Stripe confirms
     * days later, failed. The order stays Pending payment, so `Lapse` still
     * cancels it unpaid in time; it gets a note, once for the session, and the
     * customer an email with the link back to the order's page to pay again
     * (`OrderMail::paymentFailed()`). An order no longer waiting is left as it is.
     *
     * @param array<string, mixed> $session
     */
    private static function sessionFailed(array $session): string
    {
        $named = self::orderOf((array) ($session['metadata'] ?? []));
        if ($named === null) {
            return 'no such order';
        }

        return self::alone((int) $named['id'], static function (array $order) use ($session): string {
            if ((string) $order['status'] !== 'pending') {
                return 'not waiting';
            }
            $id   = (int) $order['id'];
            $note = 'The card payment did not go through (' . (string) ($session['id'] ?? '') . ')';
            $told = Database::getInstance()->prepare('SELECT COUNT(*) FROM order_notes WHERE order_id = ? AND LOCATE(?, body) = 1');
            $told->execute([$id, $note]);
            if ((int) $told->fetchColumn() > 0) {
                return 'already told';
            }
            $sent = OrderMail::paymentFailed($order);
            Order::addNote($id, $note . ': Stripe could not take it, so the order is still waiting for its payment. '
                . ($sent ? 'The customer was emailed the link to pay again.' : 'The email to the customer could not be sent: check Settings → Email.'), false, 'Stripe');

            return 'payment failed';
        });
    }

    /**
     * PAID TWICE: a payment of Stripe's for an order already paid by another,
     * from a page opened for it before (an old tab, or a page Stripe could not
     * close), told in a note on the order, once, and never to the customer.
     * Whether it is one: the order's own payment, told again, is not.
     *
     * @param array<string, mixed> $order
     */
    private static function paidTwice(array $order, string $reference): bool
    {
        if ($reference === '' || $reference === (string) $order['transaction_ref']) {
            return false;
        }
        $note = 'Paid twice: refund ' . $reference . ' in Stripe.';
        $told = Database::getInstance()->prepare('SELECT COUNT(*) FROM order_notes WHERE order_id = ? AND LOCATE(?, body) = 1');
        $told->execute([(int) $order['id'], $note]);
        if ((int) $told->fetchColumn() === 0) {
            $was = (string) $order['transaction_ref'];
            Order::addNote((int) $order['id'], $note . ' This order was already paid' . ($was !== '' ? ' (' . $was . ')' : '')
                . ', and Stripe took this payment for it as well.', false, 'Stripe');
        }

        return true;
    }

    /** @param array<string, mixed> $charge */
    private static function chargeRefunded(array $charge): string
    {
        $reference = (string) ($charge['payment_intent'] ?? '');
        $named     = $reference !== '' ? self::orderByReference($reference) : null;
        if ($named === null) {
            return 'no such order';
        }

        return self::alone((int) $named['id'], static function (array $order) use ($charge): string {
            $recorded = (int) $order['total'] - (int) Refund::left($order)['amount'];
            $more     = (int) ($charge['amount_refunded'] ?? 0) - $recorded;
            if ($more <= 0) {
                return 'already recorded';
            }
            self::$fromStripe = true;
            try {
                $why = Refund::record((int) $order['id'], [], '', Money::edit($more, (string) $order['currency']), false, 'Refunded in Stripe', 'Stripe');
            } finally {
                self::$fromStripe = false;
            }
            if ($why !== null) {
                Order::addNote((int) $order['id'], 'Stripe refunded ' . Money::format($more, (string) $order['currency'])
                    . ', which could not be recorded here: ' . $why, false, 'Stripe');
                return 'refund not recorded';
            }

            return 'refund recorded';
        });
    }

    /**
     * A CARD ORDER'S REFUND, MADE AT STRIPE BEFORE ANYTHING IS RECORDED: null
     * when Stripe made it, or when there is nothing to ask Stripe (an order not
     * paid by card, one with no payment of Stripe's, a refund Stripe made
     * itself); else why not, in a sentence, and nothing is to be recorded.
     * `$number` is the refund's place among the order's refunds: with the
     * payment's own id and the amount it is the idempotency key, which no
     * other site and no other refund of this order can repeat, while this one
     * sent again, after an answer that never came, is made once. Stripe keeps
     * a refusal under its key for a day, so the amount is in it too: asked
     * again for another amount, it is a new request, not one Stripe refuses
     * for not matching the first.
     *
     * @param array<string, mixed> $order
     */
    public static function refundFirst(array $order, int $amount, int $number): ?string
    {
        self::$made = null;
        $reference  = (string) $order['transaction_ref'];
        if (self::$fromStripe || (string) $order['payment_method'] !== self::ID || !str_starts_with($reference, 'pi_')) {
            return null;
        }
        $answer = self::post('/v1/refunds', [
            'payment_intent' => $reference,
            'amount'         => $amount,
            'metadata'       => ['order_id' => (string) $order['id'], 'refund' => (string) $number],
        ], 'refund-' . $reference . '-' . $number . '-' . $amount);
        if ($answer['status'] >= 200 && $answer['status'] < 300) {
            self::$made = [(int) $order['id'], (string) ($answer['body']['id'] ?? '')];
            return null;
        }

        return 'Stripe did not refund ' . Money::format($amount, (string) $order['currency']) . ': '
            . rtrim($answer['error'] !== '' ? $answer['error'] : 'it answered HTTP ' . $answer['status'], '.') . '. Nothing was recorded.';
    }

    /**
     * The order's note for a card refund just recorded: made at Stripe, with
     * Stripe's refund, or, for an order with no payment of Stripe's, where to
     * refund it. Nothing for an order not paid by card, or a refund Stripe
     * made itself.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $refund a row of `order_refunds`
     */
    public static function refundNoted(array $order, array $refund): void
    {
        $made       = self::$made;
        self::$made = null;
        if (self::$fromStripe || (string) $order['payment_method'] !== self::ID) {
            return;
        }
        $amount = Money::format((int) $refund['amount'], (string) $order['currency']);
        if ($made !== null && $made[0] === (int) $order['id']) {
            Order::addNote((int) $order['id'], 'Refunded ' . $amount . ' to the card through Stripe (' . $made[1] . ').', false, 'Stripe');
        } elseif (!str_starts_with((string) $order['transaction_ref'], 'pi_')) {
            Order::addNote((int) $order['id'], 'Stripe has no payment on this order to refund ' . $amount . ' from: refund it in Stripe\'s dashboard if it was paid there.', false, 'Stripe');
        }
    }

    // ── Plumbing ─────────────────────────────────────────────────────────────

    /**
     * An order named by its id and its key together, as the payment carries them.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>|null
     */
    private static function orderOf(array $metadata): ?array
    {
        $order = Order::find((int) ($metadata['order_id'] ?? 0));

        return $order !== null && hash_equals((string) $order['order_key'], (string) ($metadata['order_key'] ?? ''))
            && (string) $order['payment_method'] === self::ID ? $order : null;
    }

    /** @return array<string, mixed>|null the card order with this payment */
    private static function orderByReference(string $reference): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT id FROM orders WHERE payment_method = :m AND transaction_ref = :r LIMIT 1');
        $stmt->execute([':m' => self::ID, ':r' => $reference]);
        $id = $stmt->fetchColumn();

        return $id !== false ? Order::find((int) $id) : null;
    }

    /**
     * `$work` on the order, read again with the order to itself as far as
     * Stripe's news goes: the webhook and the customer's return can come in
     * the same second, and Stripe sends an event again when it likes. The
     * lock is the database's own (`GET_LOCK`), let go when the work is done
     * however it ends; 'busy' when another holds it past `WAIT`, and the
     * webhook asks Stripe to send that event again later.
     *
     * @param callable(array<string, mixed>): string $work
     */
    private static function alone(int $orderId, callable $work): string
    {
        $db   = Database::getInstance();
        $name = 'cms_stripe_' . substr(md5((string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 12) . '_' . $orderId;
        $take = $db->prepare('SELECT GET_LOCK(?, ?)');
        $take->execute([$name, self::WAIT]);
        if ((int) $take->fetchColumn() !== 1) {
            return 'busy';
        }
        try {
            $order = Order::find($orderId);

            return $order !== null ? $work($order) : 'no such order';
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    /**
     * ONE CALL TO STRIPE'S API for another part of the CMS (`Rentals\Deposit`):
     * a POST of `$fields`, a GET when they are null, with `$once` as its
     * idempotency key when given.
     *
     * @param array<string, mixed>|null $fields
     * @return array{status: int, body: array<string, mixed>, error: string}
     */
    public static function call(string $path, ?array $fields, ?string $once = null): array
    {
        return $fields === null ? self::get($path) : self::post($path, $fields, $once);
    }

    /**
     * A POST to Stripe's API, form-encoded as it takes them.
     *
     * @param array<string, mixed> $fields
     * @return array{status: int, body: array<string, mixed>, error: string}
     */
    private static function post(string $path, array $fields, ?string $once = null): array
    {
        return self::request($path, http_build_query($fields, '', '&'), $once);
    }

    /**
     * A GET from Stripe's API.
     *
     * @return array{status: int, body: array<string, mixed>, error: string}
     */
    private static function get(string $path): array
    {
        return self::request($path, null, null);
    }

    /**
     * One call to Stripe's API with the key: a POST of `$form`, or a GET
     * when there is none.
     *
     * @return array{status: int, body: array<string, mixed>, error: string}
     */
    private static function request(string $path, ?string $form, ?string $once): array
    {
        if (!self::ready()) {
            return ['status' => 0, 'body' => [], 'error' => (string) self::problem()];
        }
        $base   = rtrim(trim((string) (self::config()['api_url'] ?? '')) ?: self::API, '/');
        $handle = curl_init($base . $path);
        if ($handle === false) {
            return ['status' => 0, 'body' => [], 'error' => 'curl could not start a request to Stripe'];
        }
        $headers = ['Authorization: Bearer ' . self::secretKey(), 'Stripe-Version: ' . self::VERSION];
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        if ($once !== null) {
            // THE SAME REQUEST ONCE, however often it is sent (Stripe's idempotency key).
            $headers[] = 'Idempotency-Key: ' . self::mode() . '-' . $once;
        }
        curl_setopt_array($handle, ($form !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $form] : [CURLOPT_HTTPGET => true]) + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            // The key goes with the request: the certificate is checked.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw    = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($handle);
        $body   = json_decode(is_string($raw) ? $raw : '', true);
        $body   = is_array($body) ? $body : [];
        if ($raw === false || $status === 0) {
            return ['status' => 0, 'body' => [], 'error' => 'Stripe could not be reached: ' . ($error !== '' ? $error : 'no answer')];
        }
        $said = is_array($body['error'] ?? null) ? trim((string) ($body['error']['message'] ?? '')) : '';

        return ['status' => $status, 'body' => $body, 'error' => $status >= 300 ? ($said !== '' ? $said : 'Stripe answered HTTP ' . $status) : ''];
    }

    private static function site(): string
    {
        return (string) (Head::globalTokens()['site_name'] ?? '');
    }
}
