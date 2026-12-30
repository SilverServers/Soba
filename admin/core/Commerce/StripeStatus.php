<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Models\Option;
use Cms\Models\Order;

/**
 * WHAT THE STRIPE KEYS CONNECT TO, AND WHETHER STRIPE'S EVENTS ARRIVE.
 *
 * A site often runs first on a developer's Stripe sandbox and moves to its
 * owner's account by a change to config.php, and either can go wrong with
 * nothing to see: a key of the wrong account, one revoked, a webhook that
 * never reaches the site. This says which, on Settings → Shop, in Tools →
 * System health and in `php admin/bin/health.php`.
 *
 * ── THE ACCOUNT, ASKED OF STRIPE ────────────────────────────────────────────
 * A key's prefix says its mode and nothing more. `account()` asks Stripe with
 * the key whose account it is (GET /v1/account) and keeps the answer for an
 * hour beside a mark of the key, so a key changed in config.php is asked
 * about at once, and Settings → Shop's Check again asks at once. A refused key
 * is told in words of this class's own: Stripe's message names part of the
 * key, and no part of a key is shown.
 *
 * ── THE LAST EVENT, AND THE LAST ONE REFUSED ────────────────────────────────
 * Each signed event at /webhooks/stripe is kept, the newest only: when, its
 * type and what it did (`heard()`). So is the newest refused for its
 * signature (`refused()`): signed, but not with this endpoint's secret for
 * the mode, or signed too long before it came. A POST with no signature at
 * all is anyone's, and is not kept.
 *
 * ── PAID ON RETURN, WITH NO EVENT AFTER IT ──────────────────────────────────
 * A card order is marked paid by whichever comes first, Stripe's event or the
 * customer's return (`Stripe::returned()`), so a webhook that never arrives
 * does not show in a plain payment: it shows in what only the webhook brings,
 * a refund made in Stripe's dashboard, a delayed payment, a rental's deposit.
 * An order paid on return keeps when (`orders.stripe_returned_at`), and one
 * whose own event came keeps that (`stripe_event_at`, migration 179). Paid on
 * return more than `QUIET` ago, with no event of its own and no signed event
 * of any kind since, it is flagged (`unheard()`): on the order, on Settings →
 * Shop and in health. Once events arrive, the flag is gone.
 */
final class StripeStatus
{
    /** How long Stripe's answer about the account is kept, in seconds. */
    public const KEEP = 3600;

    /** How long a payment marked paid on the customer's return waits for Stripe's event, in seconds. */
    public const QUIET = 900;

    private const ACCOUNT = 'stripe_account';
    private const HEARD   = 'stripe_event_last';
    private const REFUSED = 'stripe_event_refused';

    // ── The account ──────────────────────────────────────────────────────────

    /**
     * Whose the key is, as Stripe last said: null while config.php's stripe
     * is not whole. Asked again when `$fresh`, when the key has changed, or
     * when the answer kept is older than `KEEP`.
     *
     * @return array{mark: string, at: int, mode: string, ok: bool, id: string, name: string,
     *               charges: bool, payouts: bool, refused: string}|null
     */
    public static function account(bool $fresh = false): ?array
    {
        if (!Stripe::ready()) {
            return null;
        }
        $kept = self::kept();
        if (!$fresh && $kept !== null && time() - $kept['at'] < self::KEEP) {
            return $kept;
        }
        $answer = Stripe::call('/v1/account', null);
        $known  = ['mark' => Stripe::keyMark(), 'at' => time(), 'mode' => Stripe::mode()] + self::read($answer);
        Option::set(self::ACCOUNT, json_encode($known, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $known;
    }

    /**
     * The account's id as last asked with this key, however long ago, or ''
     * when it was never asked: what View in Stripe opens the payment in
     * (`Stripe::dashboardUrl()`). Stripe is not asked here.
     */
    public static function accountId(): string
    {
        return Stripe::ready() ? (string) (self::kept()['id'] ?? '') : '';
    }

    /**
     * The account in a line, for a screen: its name, its id and the mode, or
     * the key refused and why.
     *
     * @param array<string, mixed> $account as `account()` gives it
     */
    public static function sentence(array $account): string
    {
        $mode = (string) $account['mode'] . ' mode';
        if (!$account['ok']) {
            return 'Refused' . ((string) $account['id'] !== '' ? ' by ' . $account['id'] : '') . ': ' . $account['refused'] . '.';
        }
        $named = (string) $account['name'] !== '' ? $account['name'] . ' (' . $account['id'] . ')' : (string) $account['id'];

        return $named . ', ' . $mode . '.';
    }

    /**
     * What a live account cannot do yet, in words: '' for a test key, or an
     * account that takes charges and pays out.
     *
     * @param array<string, mixed> $account as `account()` gives it
     */
    public static function notYet(array $account): string
    {
        if (!$account['ok'] || (string) $account['mode'] !== 'live') {
            return '';
        }
        $cannot = array_keys(array_filter(['take charges' => !$account['charges'], 'pay out' => !$account['payouts']]));

        return $cannot === [] ? '' : 'Stripe cannot ' . implode(' or ', $cannot) . ' on this account yet: finish activating it in Stripe\'s dashboard.';
    }

    /** @return array<string, mixed>|null the answer kept, when it was asked with the key config.php names now */
    private static function kept(): ?array
    {
        $kept = json_decode((string) Option::get(self::ACCOUNT, ''), true);

        return is_array($kept) && ($kept['mark'] ?? '') === Stripe::keyMark() && isset($kept['at'], $kept['ok'], $kept['mode']) ? $kept : null;
    }

    /**
     * Stripe's answer to GET /v1/account, read: the account, or why the key
     * was refused, in words that name no part of it.
     *
     * @param array{status: int, body: array<string, mixed>, error: string} $answer
     * @return array{ok: bool, id: string, name: string, charges: bool, payouts: bool, refused: string}
     */
    private static function read(array $answer): array
    {
        $body = $answer['body'];
        if ($answer['status'] === 200) {
            $name = trim((string) ($body['settings']['dashboard']['display_name'] ?? ''))
                ?: trim((string) ($body['business_profile']['name'] ?? ''))
                ?: trim((string) ($body['email'] ?? ''));

            return ['ok' => true, 'id' => (string) ($body['id'] ?? ''), 'name' => $name,
                'charges' => ($body['charges_enabled'] ?? false) === true, 'payouts' => ($body['payouts_enabled'] ?? false) === true, 'refused' => ''];
        }
        $said = is_array($body['error'] ?? null) ? (string) ($body['error']['message'] ?? '') : '';
        $code = is_array($body['error'] ?? null) ? (string) ($body['error']['code'] ?? '') : '';
        // A RESTRICTED KEY WITHOUT THE PERMISSION: Stripe names the account, and
        // the permission as its key editor does, with its code ("Enabling
        // Accounts Read ('connected_account_read') permissions on this key …").
        $id   = preg_match("~account '(acct_[A-Za-z0-9]+)'~", $said, $a) === 1 ? $a[1] : '';
        $why  = match (true) {
            $answer['status'] === 0   => 'Stripe could not be reached (' . self::quiet($answer['error']) . ')',
            $code === 'api_key_expired' => 'the key has expired (it was rolled in Stripe\'s dashboard)',
            $answer['status'] === 401 => 'Stripe knows no such key (mistyped, revoked or rolled)',
            $answer['status'] === 403 && preg_match("~Enabling (.{1,60}?) \\('([a-z0-9_]+)'\\) permission~", $said, $p) === 1
                => 'this restricted key lacks ' . $p[1] . ' (' . $p[2] . '), which reading the account needs',
            $answer['status'] === 403 => 'this key may not read the account (Stripe answered HTTP 403)',
            default => 'Stripe answered HTTP ' . $answer['status'] . ($said !== '' ? ': ' . rtrim(self::quiet($said), '.') : ''),
        };

        return ['ok' => false, 'id' => $id, 'name' => '', 'charges' => false, 'payouts' => false, 'refused' => $why];
    }

    /** Text of Stripe's or curl's with any key in it taken out. */
    private static function quiet(string $text): string
    {
        return (string) preg_replace('~\b(?:sk|rk|pk|whsec)_[^\s\'",]*~', '(a key)', $text);
    }

    // ── The events ───────────────────────────────────────────────────────────

    /**
     * A signed event has arrived, and done what `$did` says: kept as the
     * newest, and, when it is a Checkout Session's of a card order, kept on
     * that order.
     *
     * @param array<string, mixed> $event
     */
    public static function heard(array $event, string $did): void
    {
        // TO THE MICROSECOND, so an event and a refusal of the same second are told apart.
        Option::set(self::HEARD, json_encode(['at' => microtime(true), 'type' => (string) ($event['type'] ?? ''), 'did' => $did,
            'mode' => Stripe::mode()], JSON_UNESCAPED_SLASHES));
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $order  = (int) ($object['metadata']['order_id'] ?? 0);
        // THIS SITE'S ORDER, BY ITS ID AND ITS KEY: sites can share an account,
        // and Stripe sends each of its endpoints every event of the account.
        if ($order > 0 && str_starts_with((string) ($event['type'] ?? ''), 'checkout.session.')) {
            Database::getInstance()->prepare('UPDATE orders SET stripe_event_at = COALESCE(stripe_event_at, NOW()) WHERE id = ? AND order_key = ? AND payment_method = ?')
                ->execute([$order, (string) ($object['metadata']['order_key'] ?? ''), Stripe::ID]);
        }
    }

    /**
     * A webhook refused: kept as the newest refused when it carried a
     * signature of Stripe's form and was refused for it (`Stripe::refusal()`).
     */
    public static function refused(string $why): void
    {
        if (in_array($why, ['secret', 'old'], true)) {
            Option::set(self::REFUSED, json_encode(['at' => microtime(true), 'why' => $why, 'mode' => Stripe::mode()]));
        }
    }

    /** @return array{at: float, type: string, did: string, mode: string}|null the newest signed event, `at` in seconds to the microsecond */
    public static function lastHeard(): ?array
    {
        $kept = json_decode((string) Option::get(self::HEARD, ''), true);

        return is_array($kept) && isset($kept['at'], $kept['type']) ? $kept + ['did' => '', 'mode' => ''] : null;
    }

    /** @return array{at: float, why: string, mode: string}|null the newest refused for its signature, `at` in seconds to the microsecond */
    public static function lastRefused(): ?array
    {
        $kept = json_decode((string) Option::get(self::REFUSED, ''), true);

        return is_array($kept) && isset($kept['at'], $kept['why']) ? $kept + ['mode' => ''] : null;
    }

    /** The newest event in a line: its type, when, and what it did. */
    public static function heardSentence(array $heard): string
    {
        return $heard['type'] . ', ' . Dates::stamp((int) $heard['at']) . ($heard['did'] !== '' ? ': ' . $heard['did'] : '') . '.';
    }

    /** The newest refused in a line: when, and why. */
    public static function refusedSentence(array $refused): string
    {
        $mode = $refused['mode'] !== '' ? $refused['mode'] : Stripe::mode();

        return Dates::stamp((int) $refused['at']) . ': ' . ($refused['why'] === 'old'
            ? 'it was signed more than five minutes before it arrived; check this server\'s clock'
            : 'its signature is not this endpoint\'s. config.php\'s ' . $mode . '_webhook_secret is another endpoint\'s, or the other mode\'s') . '.';
    }

    /** Whether the newest refused came after the newest signed event: a refusal still standing. */
    public static function refusalStands(): bool
    {
        $refused = self::lastRefused();

        return $refused !== null && (float) $refused['at'] >= (float) (self::lastHeard()['at'] ?? 0);
    }

    // ── Paid on return, with no event after it ───────────────────────────────

    /** A payment marked paid on the customer's return: kept on its order, unless Stripe's event came first. */
    public static function paidOnReturn(int $orderId): void
    {
        Database::getInstance()->prepare('UPDATE orders SET stripe_returned_at = NOW() WHERE id = ? AND stripe_event_at IS NULL')
            ->execute([$orderId]);
    }

    /**
     * The card orders paid on return more than `QUIET` ago with no event of
     * their own, and no signed event of any kind since: newest first.
     *
     * @return list<array{id: int, number: string, at: string}>
     */
    public static function unheard(?int $orderId = null): array
    {
        $since = gmdate('Y-m-d H:i:s', (int) (self::lastHeard()['at'] ?? 0));
        $stmt  = Database::getInstance()->prepare(
            'SELECT * FROM orders WHERE payment_method = ? AND stripe_returned_at IS NOT NULL AND stripe_event_at IS NULL
                AND stripe_returned_at <= NOW() - INTERVAL ' . self::QUIET . ' SECOND AND stripe_returned_at >= ?'
            . ($orderId !== null ? ' AND id = ?' : '') . ' ORDER BY stripe_returned_at DESC, id DESC LIMIT 20');
        $stmt->execute(array_merge([Stripe::ID, $since], $orderId !== null ? [$orderId] : []));

        return array_map(static fn (array $o): array => ['id' => (int) $o['id'], 'number' => Order::number($o), 'at' => (string) $o['stripe_returned_at']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** What to check when events do not arrive, in a sentence. */
    public static function whatToCheck(): string
    {
        return 'In Stripe\'s dashboard, check the endpoint\'s address is ' . Url::page('webhooks/stripe')
            . ' and its signing secret is config.php\'s ' . Stripe::mode() . '_webhook_secret; and check that nothing in front of the site, a login or a firewall, refuses Stripe\'s POST.';
    }

    // ── For health ───────────────────────────────────────────────────────────

    /**
     * System health's Card payments rows (`php admin/bin/health.php`, Tools →
     * System health): none for a site whose config.php names no Stripe and
     * whose checkout does not offer a card.
     *
     * @return array<string, array{label: string, value: string, status: string, hint: string, items?: list<array{text: string, url: string}>}>
     */
    public static function rows(bool $fresh = false): array
    {
        if (Stripe::config() === null) {
            return PaymentMethods::ticked(Stripe::ID) ? ['stripe_keys' => ['label' => 'Stripe keys', 'value' => 'None', 'status' => 'warning',
                'hint' => 'Card is ticked under How customers pay, but config.php names no Stripe keys, so the checkout does not offer it.']] : [];
        }
        if (!Stripe::ready()) {
            return ['stripe_keys' => ['label' => 'Stripe keys', 'value' => 'Not whole', 'status' => 'error', 'hint' => ucfirst((string) Stripe::problem()) . '.']];
        }
        $account = self::account($fresh);
        $notYet  = $account !== null ? self::notYet($account) : '';
        $rows    = ['stripe_account' => ['label' => 'Stripe account', 'value' => $account !== null ? self::sentence($account) : '',
            'status' => $account !== null && !$account['ok'] ? 'error' : ($notYet !== '' ? 'warning' : 'ok'), 'hint' => $notYet]];

        $heard   = self::lastHeard();
        $refused = self::lastRefused();
        $quiet   = self::unheard();
        $rows['stripe_events'] = ['label' => 'Stripe\'s events', 'value' => $heard !== null ? 'Last: ' . self::heardSentence($heard) : 'None has arrived yet.',
            'status' => $quiet !== [] || self::refusalStands() ? 'warning' : 'ok', 'hint' => ''];
        if ($refused !== null && self::refusalStands()) {
            $rows['stripe_events']['hint'] = 'Last refused ' . self::refusedSentence($refused);
        }
        if ($quiet !== []) {
            $rows['stripe_unheard'] = ['label' => 'Paid with no event from Stripe', 'value' => (string) count($quiet), 'status' => 'warning',
                'hint' => 'Marked paid when the customer came back, and no event from Stripe has arrived since. ' . self::whatToCheck(),
                'items' => array_map(static fn (array $o): array => ['text' => 'Order ' . $o['number'], 'url' => Url::admin('orders/' . $o['id'])], $quiet)];
        }

        return $rows;
    }
}
