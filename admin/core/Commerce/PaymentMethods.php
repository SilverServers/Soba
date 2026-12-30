<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Models\Option;
use Cms\Site\Words as Phrases;

/**
 * HOW A CUSTOMER SAYS THEY WILL PAY.
 *
 * ── WHY THERE IS NO CARD FIELD, AND WHY THAT IS NOT A GAP ───────────────────
 * Nothing is fetched from a third party at runtime, and no third-party script
 * runs on a page of ours. Stripe Elements and PayPal Buttons are exactly that —
 * a `<script src>` from another host, executing inside our checkout, with our
 * customer's card in it.
 *
 * Authoring a card field HERE instead is not the alternative it sounds like.
 * A form that posts a PAN to our own server puts this install inside PCI DSS
 * scope, and that is a compliance regime, not a feature — it is not something
 * that can be satisfied by writing careful PHP.
 *
 * So the OFFLINE METHODS are bank transfer, cheque and cash on delivery: the
 * order is taken, the customer is told how to pay, the owner marks it paid.
 *
 * ── AND CARDS, ON STRIPE'S OWN PAGE ─────────────────────────────────────────
 * A REDIRECT gateway runs no third-party script here and stays out of PCI
 * scope: the customer leaves for the processor's own hosted page, types their
 * card THERE, and comes back. `Commerce\Stripe` is that gateway: offered
 * once config.php names its keys, the one method that is not offline
 * (`isOffline()`), so the checkout sends the customer to Stripe's page in
 * place of the order-received page, and Stripe's webhook marks it paid.
 *
 * ── AND THE TITLE IS COPIED ONTO THE ORDER ──────────────────────────────────
 * `orders.payment_method_title` stores what the method was CALLED at the time.
 * Renaming "Direct bank transfer" to "e-Transfer" in settings must not rewrite
 * the instructions on a receipt already sent. Same rule as the line items.
 */
final class PaymentMethods
{
    /**
     * The methods this install can offer, in the order they are drawn.
     *
     * `instructions_default` is what the customer is shown after ordering,
     * unless the owner has written their own in settings. Blank is not an
     * option: a customer told "pay by bank transfer" and given no account
     * number cannot pay, and will email instead.
     */
    public const METHODS = [
        'bacs' => [
            'title'        => 'Direct bank transfer',
            'description'  => 'Pay by transfer to our bank account.',
            'instructions' => 'Your order will not ship until the funds have cleared.',
        ],
        'cheque' => [
            'title'        => 'Cheque',
            'description'  => 'Send a cheque by post.',
            'instructions' => 'Please post your cheque, quoting your order number.',
        ],
        'cod' => [
            'title'        => 'Cash on delivery',
            'description'  => 'Pay in cash when your order arrives.',
            'instructions' => 'Please have the exact amount ready for the driver.',
        ],
        // ON STRIPE'S PAGE (`Commerce\Stripe`), offered once config.php names its keys.
        'stripe' => [
            'title'        => 'Card',
            'description'  => 'Pay by card on Stripe\'s own secure page.',
            'instructions' => 'Your order is paid once Stripe confirms the card payment.',
        ],
    ];

    /**
     * THE SAME, FOR AN ORDER WITH NOTHING TO DELIVER OR COLLECT — courses or
     * bookings alone (`Cart::hasDeliverable()`, `Order::delivers()`): no word
     * of shipping, a driver or arriving. The owner's own instructions, where
     * they wrote some, are said to every order as written.
     */
    private const NOTHING_TO_DELIVER = [
        'bacs' => ['instructions' => 'Your order is complete once the funds have cleared.'],
        'cod'  => ['description' => 'Pay in cash, in person.', 'instructions' => 'Please have the exact amount ready.'],
    ];

    /** Option key holding the enabled ids, comma separated. */
    private const ENABLED_KEY = 'commerce_payment_methods';

    /**
     * A REQUEST'S METHOD, paid in person: never offered at the checkout or
     * ticked on Settings → Payments, but set on the order of a basket that
     * checks out as a request (`Rentals\Checkout::method()`): a rental's, paid
     * at pickup once staff record the fee taken (`Rentals\Counter::payment()`),
     * or a booking asked for on a day (`Bookings\Request`).
     */
    public const IN_PERSON = 'in_person';

    private const IN_PERSON_WORDS = [
        'title'        => 'Paid in person',
        'description'  => 'A request: nothing is paid online.',
        'instructions' => 'Nothing has been charged. What is owed is taken in person, once the request is confirmed.',
    ];

    /** Per-method overrides live under these prefixes. */
    private const TITLE_PREFIX        = 'commerce_pay_title_';
    private const INSTRUCTIONS_PREFIX = 'commerce_pay_instructions_';

    /**
     * The methods a customer may choose from, as configured.
     *
     * ── AN EMPTY SETTING MEANS BANK TRANSFER, NOT "NO WAY TO PAY" ───────────
     * A fresh install has never visited the commerce settings screen, so the
     * option is unset. Treating that as "nothing enabled" gives a checkout with
     * no payment methods on it — a shop that cannot take an order, presented as
     * if that were a decision somebody made. One sensible default, changeable
     * on the settings screen, is the honest reading of "not configured yet".
     *
     * Turning them ALL off, on the other hand, is a decision, and it is
     * respected: `Checkout` refuses and the settings screen says so.
     *
     * @param bool $delivers whether the basket has anything to deliver or collect (`describe()`)
     * @return array<string, array{title: string, description: string, instructions: string}>
     */
    public static function enabled(bool $delivers = true): array
    {
        $ids = self::tickedIds();
        $out = [];
        foreach (self::METHODS as $id => $default) {
            // A CARD ONLY WITH STRIPE'S KEYS: ticked without them, it is not offered.
            if (in_array($id, $ids, true) && ($id !== Stripe::ID || Stripe::ready())) {
                $out[$id] = self::describe($id, $delivers);
            }
        }

        return $out;
    }

    /** Whether the owner ticked this method under How customers pay, whether or not it can be offered. */
    public static function ticked(string $id): bool
    {
        return in_array($id, self::tickedIds(), true);
    }

    /** @return list<string> the methods ticked under How customers pay */
    private static function tickedIds(): array
    {
        $raw = Option::get(self::ENABLED_KEY, null);

        // Never configured: bank transfer alone.
        return $raw === null ? ['bacs'] : array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /** Is this id one the customer may actually pick right now? */
    public static function isEnabled(string $id): bool
    {
        return isset(self::enabled()[$id]);
    }

    /**
     * One method, with the owner's wording where they have written some; for
     * an order with nothing to deliver or collect (`$delivers` false), the
     * defaults that do not speak of shipping (`NOTHING_TO_DELIVER`).
     *
     * @return array{title: string, description: string, instructions: string}
     */
    public static function describe(string $id, bool $delivers = true): array
    {
        $default = self::METHODS[$id] ?? ($id === self::IN_PERSON ? self::IN_PERSON_WORDS : ['title' => $id, 'description' => '', 'instructions' => '']);
        if (!$delivers) {
            $default = (self::NOTHING_TO_DELIVER[$id] ?? []) + $default;
        }

        // THE DEFAULTS IN THE SITE'S WORDS (`Site\Words`), and on a screen of
        // the admin's own the English they are written in above.
        foreach (isset(self::METHODS[$id]) || $id === self::IN_PERSON ? ['title' => '', 'description' => '_about', 'instructions' => '_how'] : [] as $part => $suffix) {
            $key            = 'pay_' . $id . $suffix;
            $default[$part] = Phrases::label(!$delivers && isset(self::NOTHING_TO_DELIVER[$id][$part]) ? $key . '_no_delivery' : $key);
        }

        $title = trim((string) Option::get(self::TITLE_PREFIX . $id, ''));
        $instr = trim((string) Option::get(self::INSTRUCTIONS_PREFIX . $id, ''));

        return [
            'title'        => $title !== '' ? $title : $default['title'],
            'description'  => $default['description'],
            'instructions' => $instr !== '' ? $instr : $default['instructions'],
        ];
    }

    /**
     * Whether a method is paid away from the site, the owner marking it paid:
     * every one but a card, which is paid on Stripe's page (`Commerce\Stripe`).
     */
    public static function isOffline(string $id): bool
    {
        return $id === self::IN_PERSON || (isset(self::METHODS[$id]) && $id !== Stripe::ID);
    }

    /** Store the enabled set. Ids not in METHODS are dropped, not stored. */
    public static function setEnabled(array $ids): void
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if (isset(self::METHODS[$id]) && !in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }

        Option::set(self::ENABLED_KEY, implode(',', $clean));
    }

    public static function titleOptionKey(string $id): string
    {
        return self::TITLE_PREFIX . $id;
    }

    public static function instructionsOptionKey(string $id): string
    {
        return self::INSTRUCTIONS_PREFIX . $id;
    }
}
