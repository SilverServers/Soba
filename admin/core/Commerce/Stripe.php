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
 * A refund recorded here is made at Stripe (`refundRecorded()`); one made in
 * Stripe's dashboard arrives as `charge.refunded` and is recorded here, for
 * what Stripe has refunded beyond what this order records already.
 *
 * ── THE KEYS ────────────────────────────────────────────────────────────────
 * config.php's `stripe`: its `mode`, test or live, and each mode's secret key
 * and webhook secret. Nowhere else. `api_url` points the calls at a stand-in
 * for a test, and is left out of config.example.php: a site has no reason
 * to set it.
 */
final class Stripe
{
    /** The payment method's id (`PaymentMethods`). */
    public const ID = 'stripe';

    private const API = 'https://api.stripe.com';

    /** How old a webhook's signature may be, in seconds, as Stripe's own libraries allow. */
    public const TOLERANCE = 300;

    private const TIMEOUT         = 20;
    private const CONNECT_TIMEOUT = 8;

    /** How long Stripe's page lasts for an order holding places, in seconds: the least Stripe allows, and a little. */
    public const PAGE_LASTS = 1830;

    /** How long news of a payment waits, in seconds, for the order's other news to be done with it. */
    private const WAIT = 5;

    /** @var array<string, mixed>|null|false config.php's `stripe`, read once a request */
    private static array|null|false $config = false;

    /** A refund Stripe made, being recorded here: not to be made at Stripe again. */
    private static bool $fromStripe = false;

    private static string $error = '';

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

    /** Why the last call to Stripe did not do what it was asked, in words. */
    public static function error(): string
    {
        return self::$error;
    }

    /** A payment's page in Stripe's dashboard, in the mode it was made in. */
    public static function dashboardUrl(string $reference): string
    {
        return 'https://dashboard.stripe.com/' . (self::mode() === 'test' ? 'test/' : '') . 'payments/' . rawurlencode($reference);
    }

    // ── Paying ───────────────────────────────────────────────────────────────

    /**
     * Stripe's page to pay this order on (a Checkout Session for its total,
     * one line naming the order), or null, with `error()` saying why. The
     * order is unchanged either way: it is paid when Stripe says so. Stripe
     * sends the customer back with the session's id in place of
     * `{CHECKOUT_SESSION_ID}`, for `returned()`.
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
            // `Rentals\Settings::LEAST_HOLD`).
            ? ['expires_at' => time() + self::PAGE_LASTS]
            : []));
        $url = $answer['body']['url'] ?? null;
        if ($answer['status'] < 200 || $answer['status'] >= 300 || !is_string($url) || !preg_match('~^https?://~', $url)) {
            self::$error = $answer['error'] !== '' ? $answer['error'] : 'Stripe answered HTTP ' . $answer['status'];
            Order::addNote((int) $order['id'], 'Stripe could not start a card payment: ' . self::$error . '.', false, 'Stripe');
            return null;
        }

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
            || preg_match('~^cs_(?:test|live)_[A-Za-z0-9]{1,250}$~', $session) !== 1) {
            return 'nothing to ask';
        }
        $answer = self::get('/v1/checkout/sessions/' . $session);
        if ($answer['status'] !== 200) {
            return 'not reached';
        }

        return self::sessionPaid($answer['body']);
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
        if ($time === null || !ctype_digit($time) || $sigs === [] || abs(($now ?? time()) - (int) $time) > self::TOLERANCE) {
            return null;
        }
        $expected = hash_hmac('sha256', $time . '.' . $payload, $secret);
        foreach ($sigs as $sig) {
            if (hash_equals($expected, $sig)) {
                $event = json_decode($payload, true);

                return is_array($event) ? $event : null;
            }
        }

        return null;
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
                return 'already paid';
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
     * A refund just recorded on a card order, made at Stripe too, and the
     * order told how it went. Nothing for an order not paid by card, or a
     * refund Stripe made itself.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $refund a row of `order_refunds`
     */
    public static function refundRecorded(array $order, array $refund, string $by): void
    {
        if (self::$fromStripe || (string) $order['payment_method'] !== self::ID) {
            return;
        }
        $reference = (string) $order['transaction_ref'];
        $amount    = Money::format((int) $refund['amount'], (string) $order['currency']);
        if (!str_starts_with($reference, 'pi_')) {
            Order::addNote((int) $order['id'], 'Stripe has no payment on this order to refund ' . $amount . ' from: refund it in Stripe\'s dashboard if it was paid there.', false, 'Stripe');
            return;
        }
        $answer = self::post('/v1/refunds', [
            'payment_intent' => $reference,
            'amount'         => (int) $refund['amount'],
            'metadata'       => ['order_id' => (string) $order['id'], 'refund_id' => (string) $refund['id']],
        ], 'refund-' . (int) $refund['id']);
        if ($answer['status'] >= 200 && $answer['status'] < 300) {
            Order::addNote((int) $order['id'], 'Refunded ' . $amount . ' to the card through Stripe (' . (string) ($answer['body']['id'] ?? '') . ').', false, 'Stripe');
            return;
        }
        Order::addNote((int) $order['id'], 'Stripe did not refund ' . $amount . ': ' . ($answer['error'] !== '' ? $answer['error'] : 'it answered HTTP ' . $answer['status'])
            . '. Refund it in Stripe\'s dashboard.', false, 'Stripe');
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
        $headers = ['Authorization: Bearer ' . self::secretKey()];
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
