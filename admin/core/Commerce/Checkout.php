<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Content\Courses;
use Cms\Members\Access;
use Cms\Members\Member;
use Cms\Models\Order;
use Cms\Site\Words as Phrases;

/**
 * TURNING A CART AND A FORM INTO AN ORDER — and refusing to, when it should.
 *
 * ── THE CONTROLLER DOES NOT VALIDATE, THIS DOES ─────────────────────────────
 * Not tidiness. A checkout is the one page on a public site where getting it
 * wrong costs real money, and the validation has to be somewhere that can be
 * called without a browser, a session or a POST. `Public\ShopController` calls
 * it that way.
 *
 * ── THE CART IS RE-READ, NOT TRUSTED ────────────────────────────────────────
 * `place()` calls `Cart::items()` itself rather than accepting lines from the
 * caller. Between the checkout page rendering and the button being pressed, a
 * product can be trashed, unpublished, repriced or sold out — a form left open
 * over lunch is enough. The prices that go on the order are the ones read at
 * THIS moment, and the customer is shown them before they confirm.
 *
 * ── AND THE FIELDS ARE A LIST, DECLARED ONCE ────────────────────────────────
 * `FIELDS` drives the validator, the form and the order write. A field added to
 * the form but not the list would be silently dropped by `Order::place()`'s
 * whitelist — the same failure `FormController::parseFieldsJson()` has a
 * comment about, where the builder posted conditional logic, the editor showed
 * it, and the reload showed it gone.
 */
final class Checkout
{
    /**
     * Why the last `place()` returned null, when it was not a validation error.
     *
     * `place()` can fail for a reason `validate()` cannot see — the last one
     * sold out between the two calls. Returning null with no explanation would
     * put the customer back on the checkout page with nothing marked and
     * nothing to fix.
     */
    private static string $lastError = '';

    public static function lastError(): string
    {
        return self::$lastError;
    }

    /**
     * key => [label, required?]
     *
     * `billing_region` is not required here because plenty of countries do not
     * have one, and a required field a customer cannot fill is a checkout they
     * abandon; `validate()` requires it for a country `Regions` lists, where it
     * decides the tax. `billing_post` IS required: it is what a courier routes
     * on.
     */
    public const FIELDS = [
        'email'           => ['Email address',   true],
        'phone'           => ['Phone',           false],
        'billing_name'    => ['Full name',       true],
        'billing_line1'   => ['Address',         true],
        'billing_line2'   => ['Apartment, suite, etc.', false],
        'billing_city'    => ['Town or city',    true],
        'billing_region'  => ['Province or state', false],
        'billing_post'    => ['Postal code',     true],
        'billing_country' => ['Country',         true],
    ];

    /**
     * Fields that take the whole row rather than half of one.
     *
     * ── NAMED, NOT COUNTED ─────────────────────────────────────────────────
     * The stylesheet did this with `:nth-child(3), :nth-child(4)`, which is
     * correct only for the exact order `FIELDS` happens to have today. Insert
     * one field above them and two unrelated boxes go full width while the
     * street address goes back to half — silently, because nothing is
     * malformed and every guard stays green. A name is a name whatever
     * position it is in.
     */
    public const WIDE_FIELDS = [
        'billing_name', 'billing_line1',
        'shipping_name', 'shipping_line1',
    ];

    /** Each field's label, as the site says it (`Site\Words`); `FIELDS` names them in English. */
    private const LABELS = [
        'email' => 'field_email', 'phone' => 'field_phone', 'name' => 'field_full_name', 'line1' => 'field_address', 'line2' => 'field_address_2',
        'city'  => 'field_city', 'region' => 'field_region', 'post' => 'field_postcode', 'country' => 'field_country',
    ];

    /** A field's label in the language of the page: 'billing_city', 'shipping_city', 'email'. */
    public static function label(string $key): string
    {
        $which = self::LABELS[(string) preg_replace('/^(?:billing|shipping)_/', '', $key)] ?? null;

        return $which === null ? $key : Phrases::of($which);
    }

    /** The same shape again for a separate delivery address. None required. */
    public const SHIPPING_FIELDS = [
        'shipping_name'    => 'Full name',
        'shipping_line1'   => 'Address',
        'shipping_line2'   => 'Apartment, suite, etc.',
        'shipping_city'    => 'Town or city',
        'shipping_region'  => 'Province or state',
        'shipping_post'    => 'Postal code',
        'shipping_country' => 'Country',
    ];

    /**
     * Read the posted form into a clean array. No validation here — this is
     * what gets handed BACK to the template when validation fails, so the
     * customer does not retype an address because one field was wrong.
     *
     * @param array<string, mixed> $post
     * @return array<string, string>
     */
    public static function readForm(array $post): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $out[$key] = trim((string) ($post[$key] ?? ''));
        }
        foreach (array_keys(self::SHIPPING_FIELDS) as $key) {
            $out[$key] = trim((string) ($post[$key] ?? ''));
        }

        // ── A PROVINCE FROM ITS LIST WHERE THE COUNTRY HAS ONE ─────────────
        // Canada and the United States get a select (`Regions`), whose code
        // is what the order keeps and what decides its tax; anywhere else
        // keeps the free-text box, posted under its own name so the hidden
        // one of the two never overwrites the other.
        $out['rental_delivery_country'] = trim((string) ($post['rental_delivery_country'] ?? ''));
        foreach (['billing', 'shipping', 'rental_delivery'] as $who) {
            $country = strtoupper($out[$who . '_country']);
            $out[$who . '_region'] = Regions::listed($country)
                ? Regions::code($country, (string) ($post[$who . '_region'] ?? ''))
                : trim((string) ($post[$who . '_region_text'] ?? ''));
        }
        // A RENTAL'S DELIVERY STARTS AT THE SHOP'S OWN PLACE, and stays there on
        // a form that does not ask for one (`Rentals\Checkout::asksPlace()`).
        if (!isset($post['rental_delivery_country'])) {
            ['country' => $out['rental_delivery_country'], 'region' => $out['rental_delivery_region']] = TaxRates::home();
        }

        // DELIVERED OR COLLECTED. Anything but "pickup" is delivery, which is
        // what a checkout without the choice has always meant.
        $out['delivery_method'] = (string) ($post['delivery_method'] ?? '') === Shipping::PICKUP
            ? Shipping::PICKUP : Shipping::DELIVERY;

        // WHAT THE CUSTOMER AGREED TO AND ASKED FOR, each a tick.
        $out['accept_terms']     = !empty($post['accept_terms']) ? '1' : '';
        // A RENTAL'S DELIVERY, asked for at the checkout (`Rentals\*`), and its terms agreed to.
        $out['rental_delivery']         = (string) ($post['rental_delivery'] ?? '') === '1' ? '1' : '';
        $out['rental_delivery_address'] = trim((string) ($post['rental_delivery_address'] ?? ''));
        $out['rental_delivery_notes']   = trim((string) ($post['rental_delivery_notes'] ?? ''));
        $out['rental_terms']            = !empty($post['rental_terms']) ? '1' : '';
        // ITS PICKUP'S TIME, WHERE IT WILL BE USED, AND ITS QUESTIONS' ANSWERS
        // (`Rentals\Checkout`), each answer as typed, kept as one string.
        $out['rental_pickup_time']      = trim((string) ($post['rental_pickup_time'] ?? ''));
        $out['rental_jobsite']          = trim(str_replace("\r\n", "\n", (string) ($post['rental_jobsite'] ?? '')));
        $out['rental_answers']          = json_encode(array_map(static fn ($v): string => trim(str_replace("\r\n", "\n", (string) $v)),
            array_filter(is_array($post['answers'] ?? null) ? $post['answers'] : [], 'is_scalar')), JSON_THROW_ON_ERROR);
        $out['marketing_opt_in'] = !empty($post['marketing_opt_in']) ? '1' : '';

        $out['payment_method'] = trim((string) ($post['payment_method'] ?? ''));
        $out['customer_note']  = trim((string) ($post['customer_note'] ?? ''));
        $out['ship_elsewhere'] = !empty($post['ship_elsewhere']) ? '1' : '';

        return $out;
    }

    /**
     * The page a customer agrees to at the checkout — Settings → Shop's choice,
     * if it still exists and a visitor can read it: published, or Unlisted.
     *
     * @return array{id: int, title: string, url: string}|null
     */
    public static function termsPage(): ?array
    {
        $id = (int) (\Cms\Models\Option::get('commerce_terms_page', '0') ?? 0);
        $page = $id > 0 ? \Cms\Models\Page::find($id) : null;
        if ($page === null || !\Cms\Models\Post::reachable($page)) {
            return null;
        }

        return [
            'id'    => (int) $page['id'],
            'title' => (string) $page['title'],
            'url'   => \Cms\Helpers\Url::pageOf($page),
        ];
    }

    /** Does the checkout offer a box for news and offers? */
    public static function offersSignup(): bool
    {
        return \Cms\Models\Option::get('commerce_offer_signup', '0') === '1';
    }

    /**
     * Delivered or collected. Collected only when the shop offers it and the
     * basket has something to collect; a basket of memberships is neither.
     *
     * @param array<string, string> $form from `readForm()`
     */
    public static function method(array $form): string
    {
        return ($form['delivery_method'] ?? '') === Shipping::PICKUP && Shipping::pickup() && Cart::hasDeliverable()
            ? Shipping::PICKUP : Shipping::DELIVERY;
    }

    /**
     * Where this order is taxed: with a rental or a booking in it, where that
     * happens (`taxesHere()`), whoever it is for: the shop's own place, or
     * where a rental is delivered (`Rentals\Checkout::taxPlace()`). Otherwise
     * where the shop is, for an order collected there, or where it is
     * delivered (`deliveryPlace()`).
     *
     * @param  array<string, string> $form from `readForm()`
     * @return array{country: string, region: string}|null
     */
    public static function taxPlace(array $form): ?array
    {
        if (self::taxesHere()) {
            return \Cms\Rentals\Checkout::taxPlace($form);
        }

        return self::method($form) === Shipping::PICKUP ? TaxRates::home() : self::deliveryPlace($form);
    }

    /** Whether a line of the basket is a rental or a booking: used at the shop, or where a rental is delivered. */
    private static function isHere(array $line): bool
    {
        return isset($line['rental']) || ($line['time'] ?? null) !== null;
    }

    /**
     * Whether the basket is taxed by where its rentals and bookings happen:
     * with any in it, once the shop has said where it is. Rates that go by
     * province charge nothing for a shop with none set (Settings → Shop), so
     * until it is, the billing address decides, as it does for everything else.
     */
    public static function taxesHere(): bool
    {
        $home = TaxRates::home();

        return ($home['region'] !== '' || !TaxRates::dependOnRegion(TaxRates::all(), $home['country']))
            && array_filter(Cart::items(), self::isHere(...)) !== [];
    }

    /**
     * Where this order goes: the delivery address when the customer gave one,
     * else the billing address. Null while a country that needs a province has
     * none chosen yet, which the checkout shows as an estimate for the shop's
     * own place.
     *
     * @param  array<string, string> $form from `readForm()`
     * @return array{country: string, region: string}|null
     */
    public static function deliveryPlace(array $form): ?array
    {
        $who     = ($form['ship_elsewhere'] ?? '') === '1' ? 'shipping' : 'billing';
        $country = strtoupper(trim((string) ($form[$who . '_country'] ?? '')));
        if ($country === '' || !Countries::isValid($country)) {
            return null;
        }
        $region = Regions::code($country, (string) ($form[$who . '_region'] ?? ''));
        // NO PROVINCE YET MATTERS ONLY WHERE A PROVINCE CHANGES THE RATES: an
        // American address before its state is chosen is already known to be
        // charged what the United States is.
        if ($region === '' && TaxRates::dependOnRegion(TaxRates::all(), $country)) {
            return null;
        }

        return ['country' => $country, 'region' => $region];
    }

    /**
     * What is wrong with this checkout, as field => message.
     *
     * An EMPTY array means it may be placed. Returning the reasons rather than
     * a bool is what lets the form mark the offending fields rather than saying
     * "something was wrong" above a page of correct answers.
     *
     * @param array<string, string> $form from readForm()
     * @return array<string, string>
     */
    /** The street address: asked only of a basket with something to deliver (`asksStreet()`). */
    public const STREET_FIELDS = ['billing_line1', 'billing_line2', 'billing_city', 'billing_post'];

    /**
     * Whether the checkout asks for a street address: for a basket with
     * something to deliver, and for one with a rental while Settings → Rentals
     * asks a renter's (`Rentals\Settings::asksStreet()`). A basket of
     * courses, say, gives its country and province alone, which still decide
     * its tax.
     */
    public static function asksStreet(): bool
    {
        return Cart::hasDeliverable() || (\Cms\Rentals\Settings::asksStreet() && \Cms\Rentals\Basket::stored() !== []);
    }

    /** The billing country and its province, asked where something needs them (`asksPlace()`). */
    public const PLACE_FIELDS = ['billing_region', 'billing_country'];

    /**
     * Whether the checkout asks for a country and a province. They decide the
     * tax and the delivery of everything but a rental or a booking, which are
     * taxed where they happen: a basket of those alone is asked for them only
     * with a street address, with a rental in it when Settings → Rentals says
     * to, or when the shop has not said where it is (`taxesHere()`).
     */
    public static function asksPlace(): bool
    {
        return self::asksStreet() || (\Cms\Rentals\Settings::asksPlace() && \Cms\Rentals\Basket::stored() !== []) || !self::taxesHere()
            || array_filter(Cart::items(), static fn (array $line): bool => !self::isHere($line)) !== [];
    }

    /** Whether the checkout asks this basket for one of `FIELDS`. */
    public static function asks(string $key): bool
    {
        return (!in_array($key, self::STREET_FIELDS, true) || self::asksStreet())
            && (!in_array($key, self::PLACE_FIELDS, true) || self::asksPlace());
    }

    /**
     * The billing address as typed, its lines in the order written, the
     * country named: what a rental keeps as its renter's (`rentals.address`).
     *
     * @param array<string, string> $form from `readForm()`
     */
    public static function streetOf(array $form): string
    {
        $country = strtoupper((string) ($form['billing_country'] ?? ''));
        $town    = trim(implode(' ', array_filter([(string) ($form['billing_city'] ?? ''), (string) ($form['billing_region'] ?? ''), (string) ($form['billing_post'] ?? '')],
            static fn (string $part): bool => trim($part) !== '')));

        return implode("\n", array_filter([trim((string) ($form['billing_line1'] ?? '')), trim((string) ($form['billing_line2'] ?? '')), $town,
            $country !== '' && Countries::isValid($country) ? Countries::name($country) : ''], static fn (string $line): bool => $line !== ''));
    }

    /**
     * Whether a field must be filled: as `FIELDS` says, and the telephone
     * too for a basket with a booking or a rental in it, which staff call
     * about the day (`Bookings\Book`, `Rentals\Basket`).
     */
    public static function requires(string $key): bool
    {
        return (self::FIELDS[$key][1] ?? false)
            || ($key === 'phone' && (Cart::hasBooking() || \Cms\Rentals\Basket::stored() !== []));
    }

    /**
     * The first course in the basket while no member is signed in, which only
     * a member buys; else null. The checkout asks them to sign in first.
     *
     * @return array<string, mixed>|null the course's row
     */
    public static function accountNeeded(): ?array
    {
        if (Member::currentId() !== null) {
            return null;
        }
        foreach (Cart::items() as $line) {
            if (Courses::isCourseType((string) $line['product']['post_type'])) {
                return $line['product'];
            }
        }

        return null;
    }

    public static function validate(array $form): array
    {
        $errors = [];

        // THE CART FIRST. Every other message is noise on an empty cart, and a
        // checkout that validates an address before noticing there is nothing
        // to buy has told the customer to fix the wrong thing.
        if (Cart::isEmpty()) {
            $errors['cart'] = Phrases::of('checkout_basket_empty');

            return $errors;
        }

        // ── A COURSE IS BOUGHT BY A MEMBER SIGNED IN (`Members\Access`) ─────
        // The order is theirs, and the course too once it is paid; one they
        // can open already is not bought again. Called what its type calls it.
        if (($course = self::accountNeeded()) !== null) {
            $errors['cart'] = Phrases::of('checkout_course_account', ['thing' => Courses::aNoun((string) $course['post_type']), 'title' => (string) $course['title']]);

            return $errors;
        }
        foreach (Cart::items() as $line) {
            $product = $line['product'];
            if (Courses::isCourseType((string) $product['post_type']) && Access::has((int) Member::currentId(), (int) $product['id'])) {
                $errors['cart'] = Phrases::of('checkout_course_open', ['title' => (string) $product['title']]);

                return $errors;
            }
        }

        foreach (array_keys(self::FIELDS) as $key) {
            if (!self::asks($key)) {
                continue;
            }
            if (self::requires($key) && ($form[$key] ?? '') === '') {
                $errors[$key] = Phrases::of('field_required', ['field' => self::label($key)]);
            }
        }

        // ── AT MOST SO MANY BOOKINGS WAITING FOR ONE PERSON (`Bookings\Booking`):
        // waiting on payment or on staff, by their email or their telephone.
        $bookings = count(array_filter(Cart::items(), static fn (array $l): bool => $l['time'] !== null));
        if ($bookings > 0 && ($form['email'] ?? '') !== ''
            && \Cms\Bookings\Booking::waiting((string) $form['email'], (string) ($form['phone'] ?? '')) + $bookings > \Cms\Bookings\Booking::MOST_WAITING) {
            $errors['email'] = Phrases::of('book_most_waiting', ['n' => \Cms\Bookings\Booking::MOST_WAITING]);
        }

        $email = $form['email'] ?? '';
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = Phrases::of('email_wrong');
        }

        $country = $form['billing_country'] ?? '';
        if ($country !== '' && !Countries::isValid($country)) {
            $errors['billing_country'] = Phrases::of('choose_country_please');
        }
        // REQUIRED WHERE IT DECIDES THE TAX: a Canadian or American address
        // without its province cannot be charged the right rate.
        if (self::asksPlace() && Regions::listed($country) && ($form['billing_region'] ?? '') === '') {
            $errors['billing_region'] = Phrases::of('choose_region_' . strtolower($country));
        }

        // A DELIVERY ADDRESS THAT IS HALF FILLED IN IS THE DANGEROUS ONE. Left
        // blank entirely it means "same as billing" and is fine; a street with
        // no town is a parcel that does not arrive, and it is the customer's
        // own typing, so they can fix it if we say so.
        if (($form['ship_elsewhere'] ?? '') === '1') {
            foreach (['shipping_name', 'shipping_line1', 'shipping_city', 'shipping_post', 'shipping_country'] as $key) {
                if (($form[$key] ?? '') === '') {
                    $errors[$key] = Phrases::of('field_required_delivery', ['field' => self::label($key)]);
                }
            }
            $sc = $form['shipping_country'] ?? '';
            if ($sc !== '' && !Countries::isValid($sc)) {
                $errors['shipping_country'] = Phrases::of('choose_country_please');
            }
            if (Regions::listed($sc) && ($form['shipping_region'] ?? '') === '') {
                $errors['shipping_region'] = Phrases::of('choose_region_' . strtolower($sc) . '_delivery');
            }
        }

        // ── DELIVERED WHERE THE SHOP DELIVERS, OR COLLECTED WHERE IT OFFERS ──
        if (Cart::hasDeliverable()) {
            $place = self::deliveryPlace($form);
            if (($form['delivery_method'] ?? '') === Shipping::PICKUP && !Shipping::pickup()) {
                $errors['delivery_method'] = Phrases::of('checkout_no_collect');
            } elseif (self::method($form) === Shipping::DELIVERY && $place !== null
                      && !Shipping::deliversTo($place['country'], $place['region'])) {
                $errors['delivery_method'] = Shipping::notDelivered($place['country'], $place['region']);
            }
        }

        // ── THE SHOP'S TERMS, AGREED TO ─────────────────────────────────────
        $terms = self::termsPage();
        if ($terms !== null && ($form['accept_terms'] ?? '') !== '1') {
            $errors['accept_terms'] = Phrases::of('checkout_terms_tick', ['terms' => $terms['title']]);
        }

        // ── A CODE THIS CUSTOMER HAS ALREADY SPENT ──────────────────────────
        // Known only now, with the email: refused with its reason rather than
        // dropped from the order without a word.
        $code = Cart::coupon();
        if ($code !== '' && filter_var($form['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            $coupon = Coupon::find($code);
            if ($coupon !== null && (int) ($coupon['per_customer'] ?? 0) > 0
                && Coupon::usedBy($code, (string) $form['email']) >= (int) $coupon['per_customer']) {
                $errors['coupon'] = Phrases::of('coupon_used_checkout', ['code' => $code]);
            }
        }

        $method = $form['payment_method'] ?? '';
        // A BASKET WITH RENTALS IS PAID ONE OF TWO WAYS (`Rentals\Checkout::method()`):
        // a reservation request in person, the rest by card on Stripe's page.
        // And the documents its rentals and bookings are signed with, and a rental's terms and delivery.
        $rentalMethod = \Cms\Rentals\Checkout::method(Cart::items());
        foreach (\Cms\Rentals\Checkout::problems(Cart::items(), $form) as $field => $problem) {
            $errors[$field] = $problem;
        }
        if ($rentalMethod !== null && $method === $rentalMethod) {
            // the method the basket's rentals ask for, whatever is ticked
        } elseif ($method === '') {
            $errors['payment_method'] = Phrases::of('checkout_choose_payment');
        } elseif (!PaymentMethods::isEnabled($method)) {
            // NOT "invalid". A method that was enabled when the page rendered
            // and disabled before it was submitted is not the customer's
            // mistake, and there is no useful difference to them between that
            // and a hand-made POST.
            $errors['payment_method'] = Phrases::of('checkout_payment_gone');
        }

        if (PaymentMethods::enabled() === [] && $method !== PaymentMethods::IN_PERSON) {
            $errors['payment_method'] = Phrases::of('checkout_no_payment_short');
        }

        return $errors;
    }

    /**
     * Place the order and empty the cart.
     *
     * Returns the order row, or null when `validate()` would have refused —
     * which it re-runs itself, because "the caller checked" is how a checkout
     * ends up placeable by anyone who skips the check.
     *
     * @param array<string, string> $form from readForm()
     */
    public static function place(array $form): ?array
    {
        // CLEARED FIRST. Left over from a previous attempt it would explain
        // this failure with the last one's reason — a customer told the wrong
        // product sold out.
        self::$lastError = '';

        if (self::validate($form) !== []) {
            return null;
        }

        // RE-READ. See the class header — this is the price list that goes on
        // the order, not the one the page was rendered with.
        $items = Cart::items();
        if ($items === []) {
            return null;
        }

        $lines = [];
        foreach ($items as $line) {
            $variation = $line['variation'];

            // ── THE VARIANT'S LABEL IS COPIED ONTO THE LINE ────────────────
            // Migration 046's header: the fifth thing in this subsystem that is
            // copied rather than joined. "Associate" on an order that was
            // actually "Associate — Large" is a parcel packed wrong, and a
            // variant renamed next year must not rewrite a packing slip printed
            // today.
            $lines[] = [
                'post_id'         => (int) $line['product']['id'],
                'variation_id'    => $variation !== null ? (int) $variation['id'] : null,
                'variation_label' => $variation !== null ? (string) $variation['label'] : '',
                // A BOOKING'S LINE NAMES ITS TIME, copied as the variant's label
                // is: the receipt says when, whatever the schedule does later.
                'name'            => (string) $line['product']['title']
                                     . ($line['time'] !== null ? ' — ' . \Cms\Bookings\Book::when($line['time']) : '')
                                     // A RENTAL LINE NAMES ITS SPAN (`Rentals\Basket`).
                                     . (isset($line['rental']) ? ' — ' . (string) $line['rental']['words'] : ''),
                // THE VARIANT'S SKU WHEN IT HAS ONE: that is the code on the
                // shelf, and the product's is the family it belongs to.
                'sku'             => $variation !== null && (string) $variation['sku'] !== ''
                                        ? (string) $variation['sku']
                                        : (string) $line['product']['sku'],
                'quantity'        => (int) $line['quantity'],
                // THE LINE'S OWN PRICE, which `Cart::items()` already resolved
                // — a variant may cost more than the product it belongs to, and
                // reading the product's here would sell a large at a small's
                // price on every order.
                'unit_price'      => (int) $line['unit_price'],
            ];
        }

        $method = (string) $form['payment_method'];
        $fields = $form;

        // A DELIVERY ADDRESS IS ONLY STORED WHEN THERE IS ONE. Copying the
        // billing address into the shipping columns would make every order look
        // like it had a separate delivery address, and the order screen could
        // no longer tell the difference — so it would draw the same address
        // twice, on every order, forever. And none for a basket with nothing
        // to deliver, whose checkout asks for none: its order has no Delivery.
        if (($form['ship_elsewhere'] ?? '') !== '1' || !Cart::hasDeliverable()) {
            foreach (array_keys(self::SHIPPING_FIELDS) as $key) {
                $fields[$key] = '';
            }
        }

        // A MEMBER SIGNED IN places it as theirs (`Members\Member::orders()`).
        $fields['member_id'] = \Cms\Members\Member::currentId();

        $fields['billing_country']  = Countries::code($form['billing_country'] ?? '');
        $fields['shipping_country'] = Countries::code($fields['shipping_country'] ?? '');

        // ── TAXED WHERE IT GOES ────────────────────────────────────────────
        // The delivery address when there is one, else the billing address:
        // the place `Order::place()` charges the rates of, and keeps.
        $place = self::taxPlace($form) ?? ['country' => $fields['billing_country'], 'region' => ''];
        $fields['tax_country'] = $place['country'];
        $fields['tax_region']  = $place['region'];

        // ── DELIVERY IS RE-READ TOO, NOT CARRIED FROM THE FORM ─────────────
        // Same reasoning as the prices above: between the checkout rendering
        // and the button being pressed the owner can change the rate, or the
        // customer can open a second tab and empty the basket of the one
        // deliverable thing in it. What goes on the order is what is true at
        // THIS moment, and `Order::place()` recomputes the tax on top of it.
        // ── AND HOW IT REACHES THEM, with what it cost ──────────────────────
        $how      = self::method($form);
        $delivery = self::deliveryPlace($form) ?? $place;
        $fields['shipping_total']        = Totals::cartShipping($delivery, $how, (string) ($form['email'] ?? ''));
        $fields['shipping_method']       = Cart::hasDeliverable() ? $how : '';
        $fields['shipping_method_title'] = Cart::hasDeliverable() ? Shipping::methodTitle($how, $delivery) : '';
        // ── AND THE RENTALS' FEES, each its own line (`Rentals\Fees`) ─────────
        $fields['fees'] = \Cms\Rentals\Fees::forLines(\Cms\Rentals\Fees::linesOf($items));

        // ── AND THE CODE, with what it is measured on ───────────────────────
        $code   = Cart::coupon();
        $coupon = $code !== '' ? Coupon::find($code) : null;
        $subtotalNow = Cart::subtotal();
        $cartLines   = Coupon::cartLines();
        $usedBy      = $coupon !== null ? Coupon::usedBy((string) $coupon['code'], (string) ($form['email'] ?? '')) : 0;

        // ── THE STOCK COMES OFF THE SHELF BEFORE THE ORDER IS WRITTEN ──────
        // In that order because an order that exists without its stock reserved
        // is an oversell nobody notices, whereas stock taken for an order that
        // then fails to write is put straight back below.
        //
        // `takeForOrder()` is all-or-nothing: a basket of three where the third
        // ran out must not leave the first two reserved. The database decides —
        // see `Stock`'s header on why "read then write" is a race.
        //
        // AND AFTER THE BASKET HAS BEEN READ FOR THE LAST TIME. It never offers
        // more than the shelf has, so the last of something, once this order has
        // taken it, is gone from the basket too: read after that, the order was
        // written with no code, no delivery and no address to send it to.
        $names = array_map(static fn (array $l): string => (string) $l['name'], $lines);
        $stock = StockLog::during('sold', null, 'Customer', static fn (): array => Stock::takeForOrder($lines, $names));
        if (!$stock['ok']) {
            self::$lastError = $stock['short'] !== '' ? Phrases::of('stock_sold_out', ['title' => $stock['short']]) : Phrases::of('stock_sold_out_any');

            return null;
        }
        // EACH LINE WITH WHAT CAME OFF THE SHELF FOR IT, kept on the order and
        // all that goes back if the order is not written.
        $lines = Stock::counted($lines, $stock['taken']);

        // ── THE CODE IS SPENT BEFORE THE ORDER IS WRITTEN ──────────────────
        // Same order and the same reason as the stock above: a code counted
        // against an order that then fails to write is a use nobody can get
        // back, and an order written without its use counted is a limit that
        // does not hold.
        //
        // A code that has been spent to its limit BETWEEN the checkout
        // rendering and the button being pressed does not silently drop the
        // discount and charge more than the page said — it refuses, the same
        // way a sold-out product does, so the customer sees the new total
        // before they agree to it rather than after.
        $fields['coupon_code']     = '';
        $fields['coupon_redeemed'] = 0;

        // SPENT WHEN IT DOES ANYTHING — money off, or free delivery.
        if ($coupon !== null && Coupon::applies($coupon, $subtotalNow, $cartLines, $usedBy)) {
            if (!Coupon::redeem((int) $coupon['id'])) {
                // BACK TO THE SHELF EACH CAME OFF: the lines keep their
                // option, which a list of products and counts alone lost, and
                // an option's units went back to its product, or nowhere.
                StockLog::during('cancelled', null, 'Customer', static fn () => Stock::giveForOrder($lines));
                self::$lastError = Phrases::of('coupon_ran_out', ['code' => $code]);
                Cart::clearCoupon();

                return null;
            }

            $fields['discount_total']  = Coupon::discountOn($coupon, $subtotalNow, null, $cartLines, $usedBy);
            // THE LINES IT CAME OFF, so each keeps its own part of it
            // (`Order::place()`) and what was paid for one is known.
            foreach (array_values(Coupon::linesOf($items)) as $i => $line) {
                $lines[$i]['reached'] = Coupon::reaches($coupon, $line);
            }
            $fields['coupon_code']     = (string) $coupon['code'];
            $fields['coupon_redeemed'] = 1;
        } elseif ($code !== '') {
            // APPLIED, THEN STOPPED APPLYING — expired, withdrawn, or the
            // basket shrank below its minimum. Not an error: the customer is
            // not being refused, they are being charged the price the checkout
            // showed them, which already had no discount on it.
            Cart::clearCoupon();
        }

        // WHAT WAS AGREED TO, by the title it had, and what was asked for.
        $terms = self::termsPage();
        $fields['terms_agreed']     = $terms !== null && ($form['accept_terms'] ?? '') === '1' ? $terms['title'] : '';
        $fields['marketing_opt_in'] = self::offersSignup() && ($form['marketing_opt_in'] ?? '') === '1' ? 1 : 0;

        $fields['payment_method'] = $method;
        // The TITLE as it reads today, copied onto the order. Renaming the
        // method in settings tomorrow must not rewrite this receipt.
        $fields['payment_method_title'] = PaymentMethods::describe($method)['title'];
        // A RESERVATION REQUEST'S ORDER WAITS ON STAFF (`Rentals\Counter::confirm()`),
        // on hold, so the unpaid-order reminder and its lapse never touch it.
        $fields['status'] = $method === PaymentMethods::IN_PERSON ? 'on-hold' : 'pending';

        $fields['stock_reduced'] = 1;

        // ── THE PLACES ARE HELD LAST, JUST BEFORE THE ORDER IS WRITTEN ────────
        // Under each day's lock, the rules asked again (`Bookings\Booking::
        // holdFor()`), all of the basket's or none. Last, because once they
        // are held the basket read again would count them against itself;
        // and like the stock and the code, given back if the order fails.
        $bookingLines = [];
        foreach ($items as $i => $line) {
            if ($line['time'] !== null) {
                $bookingLines[$i] = $line + ['details' => Cart::bookingDetails((string) $line['key'])];
            }
        }
        $held = \Cms\Bookings\Booking::holdFor(array_values($bookingLines), [
            'name'      => (string) ($form['billing_name'] ?? ''),
            'email'     => (string) ($form['email'] ?? ''),
            'phone'     => (string) ($form['phone'] ?? ''),
            'member_id' => $fields['member_id'],
        ], !PaymentMethods::isOffline($method));
        if (!$held['ok']) {
            StockLog::during('cancelled', null, 'Customer', static fn () => Stock::giveForOrder($lines));
            if ($fields['coupon_redeemed'] === 1) {
                Coupon::release((string) $fields['coupon_code']);
            }
            self::$lastError = $held['short'] . ' filled while you were checking out: choose another time on its page.';

            return null;
        }

        // ── AND EACH RENTAL LINE'S UNITS (`Rentals\Rental::holdFor()`) ───────────
        // Under a lock on the items' units, each line asked again, all of the
        // basket's or none: one taken while this renter was checking out is
        // named, and the stock, the code and the bookings' places go back.
        $rentalId    = null;
        $rentalLines = \Cms\Rentals\Basket::forHold($items);
        if ($rentalLines !== []) {
            try {
                $rentalId = \Cms\Rentals\Rental::holdFor($rentalLines, [
                    'name'             => (string) ($form['billing_name'] ?? ''),
                    'email'            => (string) ($form['email'] ?? ''),
                    'phone'            => (string) ($form['phone'] ?? ''),
                    'member_id'        => $fields['member_id'],
                    'delivery'         => ($form['rental_delivery'] ?? '') === '1',
                    'delivery_address' => \Cms\Rentals\Checkout::deliveryAddress($form),
                    'delivery_notes'   => (string) ($form['rental_delivery_notes'] ?? ''),
                    // WHAT ITS AGREEMENT NEEDS, as Settings → Rentals asks it (`Rentals\Checkout::problems()`).
                    'address'          => \Cms\Rentals\Settings::asksStreet() ? self::streetOf($form) : null,
                    'pickup_time'      => ($form['rental_delivery'] ?? '') !== '1' && \Cms\Rentals\Settings::asksTime()
                        ? \Cms\Bookings\Schedule::time((string) ($form['rental_pickup_time'] ?? '')) : null,
                    'jobsite'          => ($form['rental_delivery'] ?? '') !== '1' && \Cms\Rentals\Settings::asksJobsite()
                        ? (string) ($form['rental_jobsite'] ?? '') : null,
                    'answers'          => \Cms\Rentals\Checkout::answers($items, $form)['answers'],
                    'fees'             => $fields['fees'],
                ], $method === Stripe::ID);
            } catch (\Cms\Rentals\Unavailable $e) {
                StockLog::during('cancelled', null, 'Customer', static fn () => Stock::giveForOrder($lines));
                if ($fields['coupon_redeemed'] === 1) {
                    Coupon::release((string) $fields['coupon_code']);
                }
                \Cms\Bookings\Booking::release($held['ids']);
                self::$lastError = $e->getMessage() . ' Choose other days on its page.';

                return null;
            }
        }

        try {
            $placed = Order::place($fields, $lines);
        } catch (\Throwable $e) {
            // THE SHELF IS PUT BACK. `Order::place()` is one transaction, so a
            // throw means no order row exists — and stock reserved for an order
            // that does not exist is stock nobody can ever sell. The places
            // held for it are let go the same way.
            StockLog::during('cancelled', null, 'Customer', static fn () => Stock::giveForOrder($lines));
            \Cms\Bookings\Booking::release($held['ids']);
            if ($rentalId !== null) {
                \Cms\Rentals\Rental::release($rentalId);
            }
            throw $e;
        }
        // THE LINES THE STOCK WROTE BEFORE THERE WAS AN ORDER ARE ITS NOW.
        StockLog::claimFor((int) $placed['id']);

        // AND THE BOOKINGS ARE ITS, each its line's (`Order::items()` keeps the lines' order).
        if ($held['ids'] !== []) {
            $orderItems = Order::items((int) $placed['id']);
            $itemIds    = [];
            foreach (array_keys($bookingLines) as $i) {
                $itemIds[] = isset($orderItems[$i]) ? (int) $orderItems[$i]['id'] : null;
            }
            \Cms\Bookings\Booking::attach($held['ids'], (int) $placed['id'], $itemIds, Order::number(Order::find((int) $placed['id']) ?? $placed));
        }

        // AND THE RENTAL IS ITS, each line its order line's.
        if ($rentalId !== null) {
            $orderItems = Order::items((int) $placed['id']);
            $itemIds    = [];
            foreach (array_values($items) as $i => $line) {
                if (isset($line['rental'])) {
                    $itemIds[] = isset($orderItems[$i]) ? (int) $orderItems[$i]['id'] : 0;
                }
            }
            \Cms\Rentals\Rental::attach($rentalId, (int) $placed['id'], $itemIds);
        }

        Order::addNote(
            $placed['id'],
            'Order placed by the customer. Payment method: '
                . $fields['payment_method_title'] . '.',
            false,
            'Shop'
        );

        Cart::clear();

        $order = Order::find($placed['id']);

        // ── SENT LAST, AND AFTER THE CART IS CLEARED ───────────────────────
        // Everything that can fail has already succeeded by this point. If mail
        // were sent BEFORE the order row existed there would be nothing to
        // attach a failure note to, and if it were sent before `Cart::clear()`
        // a slow mail server would hold the customer on the checkout page with
        // a full basket and a placed order — the exact state that produces a
        // second order.
        //
        // `afterOrder()` never throws; a failure becomes a note on the order.
        if ($order !== null) {
            OrderMail::afterOrder($order);
            // A BOOKING THAT WAITS FOR STAFF, TOLD TO THEM (`Bookings\Alert`),
            // after the customer's own emails and for the same reasons; never thrown.
            try {
                \Cms\Bookings\Alert::forOrder((int) $order['id']);
            } catch (\Throwable $e) {
                error_log('Bookings: the request email for order ' . (int) $order['id'] . ' failed: ' . $e->getMessage());
            }
        }

        return $order;
    }
}
