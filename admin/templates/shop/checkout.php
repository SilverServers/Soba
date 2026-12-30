<?php

declare(strict_types=1);

use Cms\Commerce\Checkout;
use Cms\Commerce\Money;
use Cms\Commerce\Regions;
use Cms\Security\Csrf;
use Cms\Site\Words;

/**
 * CHECKOUT — the address, how they will pay, and what they are buying.
 *
 * ── THE ORDER SUMMARY IS ON THE PAGE, NOT A LINK BACK TO THE BASKET ─────────
 * A customer about to type an address wants to see what they are paying for
 * without losing what they have typed. The summary is rendered from the same
 * `Cart::items()` the order will be built from, so the figures they confirm are
 * the figures that get written.
 *
 * ── A FAILED SUBMIT DOES NOT CLEAR THE FORM ─────────────────────────────────
 * Every field re-renders from `$form`, which is what was posted. The first
 * version of any checkout throws the address away when one field is wrong, and
 * it is the single most common reason a shop loses a sale it had already made.
 *
 * @var array<string, string> $form
 * @var array<string, string> $errors     field => message
 * @var list<array{product: array, quantity: int, line_total: int}> $items
 * @var int                   $subtotal
 * @var array<string, array>  $methods    enabled payment methods
 * @var array<string, string> $countries
 * @var string|null           $signInFor  a course in the basket while no member is signed in
 * @var string|null           $signInNoun what its type calls it, as a sentence begins ("An online workshop")
 * @var string                $signInAt   the sign-in page, back here after
 * @var string|null           $joinAt     the page to make an account, when anyone may
 * @var array<string, mixed>|null $rentals the basket's rentals (`Rentals\Basket::summary()`): the
 *                            documents to sign, pickup or delivery, the deposits, what happens next
 * @var list<array<string, mixed>> $documents what its rentals and bookings are signed with
 *                            (`Rentals\Checkout::shown()`): id, title, version, wording, parts, covers
 * @var bool                  $bookingRequest without rentals, a booking in the basket is asked
 *                            for on a day (`Bookings\Request`): sent as a request, paid in person
 */

/** A field's error message, or ''. */
$err = static fn (string $key): string => $errors[$key] ?? '';

/**
 * One text field, with its label, its error and what was typed.
 *
 * A CLOSURE RATHER THAN NINE COPIES. The nine address fields differ only in
 * name and label, and nine hand-written blocks is nine places for the error
 * markup to be forgotten on one of them — which is how a field ends up
 * rejecting silently.
 */
$field = static function (string $key, string $label, bool $required, array $form, array $errors): void {
    $id      = 'co-' . $key;
    $message = $errors[$key] ?? '';
    ?>
    <div class="shop-field<?= in_array($key, Checkout::WIDE_FIELDS, true) ? ' shop-field--wide' : '' ?><?= $message !== '' ? ' shop-field--error' : '' ?>">
        <label class="shop-field__label" for="<?= htmlspecialchars($id) ?>">
            <?= htmlspecialchars($label) ?><?php if ($required): ?><span class="shop-field__req" aria-hidden="true">*</span><?php endif; ?>
        </label>
        <input class="shop-field__input" type="<?= $key === 'email' ? 'email' : ($key === 'phone' ? 'tel' : 'text') ?>"
               id="<?= htmlspecialchars($id) ?>" name="<?= htmlspecialchars($key) ?>"
               value="<?= htmlspecialchars($form[$key] ?? '') ?>"
               <?= $required ? 'required' : '' ?>
               <?= $message !== '' ? 'aria-invalid="true" aria-describedby="' . htmlspecialchars($id) . '-err"' : '' ?>>
        <?php if ($message !== ''): ?>
            <p class="shop-field__error" id="<?= htmlspecialchars($id) ?>-err"><?= htmlspecialchars($message) ?></p>
        <?php endif; ?>
    </div>
    <?php
};

/**
 * The province or state, twice — billing and delivery.
 *
 * A LIST WHERE THE COUNTRY HAS ONE (`Commerce\Regions`), because a Canadian
 * order's tax is its province's; a box anywhere else. Both are drawn and one
 * is hidden: `checkout.js` shows the one the chosen country needs, and
 * without it the server reads whichever the country calls for.
 */
$regionField = static function (string $key, bool $required, array $form, array $errors): void {
    $who     = substr($key, 0, -strlen('_region'));
    $country = strtoupper((string) ($form[$who . '_country'] ?? ''));
    $listed  = Regions::listed($country);
    // NEVER `required` ON THE DELIVERY ADDRESS'S, like every other field of
    // it: that block is hidden until its box is ticked, and a hidden required
    // field stops the browser sending the form at all. The server asks for it
    // when it is needed (`Checkout::validate()`).
    $words   = [];
    foreach (array_keys(Regions::ALL) as $listCountry) {
        $words[$listCountry] = Regions::word($listCountry);
    }
    $id      = 'co-' . $key;
    $message = $errors[$key] ?? '';
    ?>
    <div class="shop-field<?= $message !== '' ? ' shop-field--error' : '' ?>" data-region-field="<?= htmlspecialchars($who) ?>"
         data-region-words="<?= htmlspecialchars((string) json_encode($words)) ?>" data-region-default="<?= htmlspecialchars(Regions::word('')) ?>"
         <?= $required ? 'data-region-required' : '' ?>>
        <label class="shop-field__label" for="<?= htmlspecialchars($id) ?>">
            <span data-region-word><?= htmlspecialchars(Regions::word($country)) ?></span><?php if ($required): ?><span class="shop-field__req" aria-hidden="true" data-region-star<?= $listed ? '' : ' hidden' ?>>*</span><?php endif; ?>
        </label>
        <select class="shop-field__input" id="<?= htmlspecialchars($id) ?>" name="<?= htmlspecialchars($key) ?>"
                data-region-select<?= $listed ? ($required ? ' required' : '') : ' hidden' ?>
                <?= $message !== '' ? 'aria-invalid="true" aria-describedby="' . htmlspecialchars($id) . '-err"' : '' ?>>
            <option value=""><?= Words::say('choose') ?></option>
            <?php foreach (Regions::ALL as $listCountry => $list): ?>
                <optgroup label="<?= htmlspecialchars(\Cms\Commerce\Countries::name($listCountry)) ?>" data-region-country="<?= htmlspecialchars($listCountry) ?>">
                    <?php foreach ($list as $code => $name): ?>
                        <option value="<?= htmlspecialchars($code) ?>"<?= $listCountry === $country && ($form[$key] ?? '') === $code ? ' selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <input class="shop-field__input" type="text" id="<?= htmlspecialchars($id) ?>-text"
               name="<?= htmlspecialchars($key) ?>_text" aria-label="<?= htmlspecialchars(Regions::word('')) ?>"
               value="<?= $listed ? '' : htmlspecialchars($form[$key] ?? '') ?>"
               data-region-text<?= $listed ? ' hidden' : '' ?>>
        <?php if ($message !== ''): ?>
            <p class="shop-field__error" id="<?= htmlspecialchars($id) ?>-err"><?= htmlspecialchars($message) ?></p>
        <?php endif; ?>
    </div>
    <?php
};

/** The country select, twice — billing and delivery. */
$countryField = static function (string $key, bool $required, array $form, array $errors, array $countries): void {
    $id      = 'co-' . $key;
    $message = $errors[$key] ?? '';
    ?>
    <div class="shop-field<?= $message !== '' ? ' shop-field--error' : '' ?>">
        <label class="shop-field__label" for="<?= htmlspecialchars($id) ?>">
            <?= Words::say('field_country') ?><?php if ($required): ?><span class="shop-field__req" aria-hidden="true">*</span><?php endif; ?>
        </label>
        <select class="shop-field__input" id="<?= htmlspecialchars($id) ?>" name="<?= htmlspecialchars($key) ?>"
                <?= $required ? 'required' : '' ?>>
            <option value=""><?= Words::say('choose_country') ?></option>
            <?php foreach ($countries as $code => $name): ?>
                <option value="<?= htmlspecialchars($code) ?>"
                    <?= ($form[$key] ?? '') === $code ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($message !== ''): ?>
            <p class="shop-field__error"><?= htmlspecialchars($message) ?></p>
        <?php endif; ?>
    </div>
    <?php
};
?>
<?php // THE STREET ADDRESS, for a basket with something to deliver or a rental's renter
      // while Settings → Rentals asks it; the delivery's own section, for the first alone. ?>
<?php $street = Checkout::asksStreet(); $ships = \Cms\Commerce\Cart::hasDeliverable(); ?>
<div class="shop">
    <h1 class="shop__title"><?= Words::say('checkout') ?></h1>

    <?php if (($signInFor ?? null) !== null): ?>
        <?php // A COURSE IS BOUGHT BY A MEMBER (`Members\Access`): asked
              // before the form, so nobody types an address to be refused. ?>
        <section class="shop-panel" data-checkout-sign-in>
            <h2 class="shop-panel__title"><?= Words::say('checkout_sign_in', ['title' => (string) $signInFor]) ?></h2>
            <p><?= Words::say('checkout_sign_in_why', ['thing' => (string) $signInNoun]) ?><?= $joinAt !== null ? ' ' . Words::say('checkout_new_here') : '' ?></p>
            <p class="shop-add">
                <a class="shop-btn" href="<?= htmlspecialchars((string) $signInAt) ?>" data-checkout-sign-in-link><?= Words::say('sign_in') ?></a>
                <?php if ($joinAt !== null): ?>
                    <a class="shop__link" href="<?= htmlspecialchars((string) $joinAt) ?>" data-checkout-join-link><?= Words::say('make_account') ?></a>
                <?php endif; ?>
            </p>
        </section>
    <?php elseif (isset($errors['cart'])): ?>
        <div class="<?= htmlspecialchars('cms-alert cms-alert--error') ?>"><?= htmlspecialchars($errors['cart']) ?></div>
        <p><a class="shop__link" href="<?= htmlspecialchars(BASE_URL . '/cart') ?>"><?= Words::say('checkout_back') ?></a></p>
    <?php elseif ($items === []): ?>
        <div class="shop-empty">
            <p class="shop-empty__title"><?= Words::say('checkout_empty') ?></p>
            <p><a class="shop__link" href="<?= htmlspecialchars(BASE_URL . '/') ?>"><?= Words::say('shop_continue') ?></a></p>
        </div>
    <?php else: ?>

        <?php if ($errors !== []): ?>
            <?php // A SUMMARY AT THE TOP AND A MESSAGE ON EACH FIELD. The
                  // summary is what a person reading from the top sees; the
                  // per-field message is what they need when they get there.
                  // One without the other means either scrolling to find the
                  // problem or being told there is one and not where. ?>
            <div class="<?= htmlspecialchars('cms-alert cms-alert--error') ?>">
                <?= Words::say('checkout_fix') ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('checkout')) ?>" class="shop-checkout" data-logic-prefix="answers[">
            <?= Csrf::field() ?>

            <div class="shop-checkout__main">
                <section class="shop-panel">
                    <h2 class="shop-panel__title"><?= Words::say('checkout_details') ?></h2>
                    <div class="shop-fields">
                        <?php foreach (Checkout::FIELDS as $key => [, $required]): ?>
                            <?php // NO STREET ADDRESS FOR A BASKET WITH NOTHING TO DELIVER, and no country or
                                  // province for one of rentals and bookings alone (`Checkout::asks()`). ?>
                            <?php if (!Checkout::asks($key)) { continue; } ?>
                            <?php if ($key === 'billing_country'): ?>
                                <?php $countryField($key, $required, $form, $errors, $countries); ?>
                            <?php elseif ($key === 'billing_region'): ?>
                                <?php $regionField($key, true, $form, $errors); ?>
                            <?php else: ?>
                                <?php // A TELEPHONE FOR A BOOKING (`Checkout::requires()`). ?>
                                <?php $field($key, Checkout::label($key), Checkout::requires($key), $form, $errors); ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </section>

                <?php if (($rentals ?? null) !== null): ?>
                    <?php // ── YOUR RENTAL: its days, and pickup or delivery (`Rentals\Checkout`) ──
                          // The address and notes stay in the page whichever is
                          // chosen, so nothing typed is lost; `rental.js` hides
                          // them while pickup is, and without it they show. ?>
                    <section class="shop-panel" data-checkout-rental>
                        <h2 class="shop-panel__title"><?= Words::say('rental_yours') ?></h2>
                        <?php if ($rentals['span'] !== null): ?>
                            <p class="rent-dates__title"><?= Words::html('rental_dates', ['dates' => '<strong>' . htmlspecialchars((string) $rentals['span']['words']) . '</strong>']) ?> · <a class="shop__link" href="<?= htmlspecialchars(BASE_URL . '/cart') ?>"><?= Words::say('rental_change') ?></a></p>
                        <?php endif; ?>
                        <?php if ($rentals['delivery']): ?>
                            <fieldset class="shop-choice" data-rental-delivery>
                                <legend class="shop-field__label"><?= Words::say('rental_how') ?></legend>
                                <label class="shop-check">
                                    <input type="radio" name="rental_delivery" value="" <?= ($form['rental_delivery'] ?? '') !== '1' ? 'checked' : '' ?>>
                                    <span><?= Words::say('rental_pick_up') ?></span>
                                </label>
                                <label class="shop-check">
                                    <input type="radio" name="rental_delivery" value="1" <?= ($form['rental_delivery'] ?? '') === '1' ? 'checked' : '' ?>>
                                    <span><?= Words::say('rental_deliver') ?></span>
                                </label>
                                <?php if ($rentals['delivery_terms'] !== ''): ?>
                                    <p class="shop-choice__where u-text-muted u-text-sm"><?= nl2br(htmlspecialchars((string) $rentals['delivery_terms'])) ?></p>
                                <?php endif; ?>
                            </fieldset>
                            <?php if ($err('rental_delivery') !== ''): ?>
                                <p class="shop-field__error"><?= htmlspecialchars($err('rental_delivery')) ?></p>
                            <?php endif; ?>
                            <div class="shop-fields" data-rental-delivery-fields>
                                <div class="shop-field shop-field--wide<?= $err('rental_delivery_address') !== '' ? ' shop-field--error' : '' ?>">
                                    <label class="shop-field__label" for="co-rental_delivery_address"><?= Words::say('rental_deliver_to') ?></label>
                                    <textarea class="shop-field__input" id="co-rental_delivery_address" name="rental_delivery_address" rows="2"
                                              <?= $err('rental_delivery_address') !== '' ? 'aria-invalid="true" aria-describedby="co-rental_delivery_address-err"' : '' ?>><?= htmlspecialchars($form['rental_delivery_address'] ?? '') ?></textarea>
                                    <?php if ($err('rental_delivery_address') !== ''): ?>
                                        <p class="shop-field__error" id="co-rental_delivery_address-err"><?= htmlspecialchars($err('rental_delivery_address')) ?></p>
                                    <?php endif; ?>
                                </div>
                                <?php // WHERE THAT IS, as far as the tax goes: asked only where it depends on it. ?>
                                <?php if (!empty($rentals['asks']['place'])): ?>
                                    <?php $countryField('rental_delivery_country', false, $form, $errors, $countries); ?>
                                    <?php $regionField('rental_delivery_region', false, $form, $errors); ?>
                                <?php endif; ?>
                                <div class="shop-field shop-field--wide">
                                    <label class="shop-field__label" for="co-rental_delivery_notes"><?= Words::say('rental_deliver_notes') ?></label>
                                    <textarea class="shop-field__input" id="co-rental_delivery_notes" name="rental_delivery_notes" rows="2"
                                              placeholder="<?= Words::say('rental_deliver_notes_hint') ?>"><?= htmlspecialchars($form['rental_delivery_notes'] ?? '') ?></textarea>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php // ── A PICKUP'S TIME AND WHERE IT WILL BE USED, as Settings → Rentals asks
                              // them (`Rentals\Checkout::problems()`): `rental.js` hides them while
                              // delivery is chosen, whose time staff arrange and whose address is where. ?>
                        <?php if ($rentals['asks']['time'] || $rentals['asks']['jobsite']): ?>
                            <div class="shop-fields" data-rental-pickup-fields>
                                <?php if ($rentals['asks']['time']): ?>
                                    <div class="shop-field<?= $err('rental_pickup_time') !== '' ? ' shop-field--error' : '' ?>" data-rental-pickup-time>
                                        <label class="shop-field__label" for="co-rental_pickup_time"><?= Words::say('rental_pickup_time') ?><span class="shop-field__req" aria-hidden="true">*</span></label>
                                        <input class="shop-field__input" type="time" id="co-rental_pickup_time" name="rental_pickup_time" value="<?= htmlspecialchars($form['rental_pickup_time'] ?? '') ?>"
                                               <?= $rentals['hours'] !== null ? 'min="' . htmlspecialchars($rentals['hours']['opens']) . '"' . ($rentals['hours']['closes'] !== '00:00' ? ' max="' . htmlspecialchars($rentals['hours']['closes']) . '"' : '') : '' ?>
                                               aria-describedby="co-rental_pickup_time-hours<?= $err('rental_pickup_time') !== '' ? ' co-rental_pickup_time-err' : '' ?>"<?= $err('rental_pickup_time') !== '' ? ' aria-invalid="true"' : '' ?>>
                                        <p class="book__help" id="co-rental_pickup_time-hours"><?= $rentals['hours_words'] !== '' ? htmlspecialchars((string) $rentals['hours_words']) : Words::say('rental_on_day', ['day' => \Cms\Helpers\Dates::asTyped((string) $rentals['pickup'], 'l, F j')]) ?></p>
                                        <?php if ($err('rental_pickup_time') !== ''): ?>
                                            <p class="shop-field__error" id="co-rental_pickup_time-err"><?= htmlspecialchars($err('rental_pickup_time')) ?></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($rentals['asks']['jobsite']): ?>
                                    <div class="shop-field shop-field--wide<?= $err('rental_jobsite') !== '' ? ' shop-field--error' : '' ?>" data-rental-jobsite>
                                        <label class="shop-field__label" for="co-rental_jobsite"><?= Words::say('rental_jobsite') ?><span class="shop-field__req" aria-hidden="true">*</span></label>
                                        <textarea class="shop-field__input" id="co-rental_jobsite" name="rental_jobsite" rows="2"
                                                  <?= $err('rental_jobsite') !== '' ? 'aria-invalid="true" aria-describedby="co-rental_jobsite-err"' : '' ?>><?= htmlspecialchars($form['rental_jobsite'] ?? '') ?></textarea>
                                        <?php if ($street): ?>
                                            <button type="button" class="shop-btn shop-btn--quiet" data-rental-jobsite-same hidden><?= Words::say('rental_jobsite_same') ?></button>
                                        <?php endif; ?>
                                        <?php if ($err('rental_jobsite') !== ''): ?>
                                            <p class="shop-field__error" id="co-rental_jobsite-err"><?= htmlspecialchars($err('rental_jobsite')) ?></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php // ── THE RENTAL'S OWN QUESTIONS (`Rentals\Questions`), drawn as a booking's
                              // are, one with a rule shown only while it holds (`logic.js`). ?>
                        <?php if ($rentals['questions'] !== []): ?>
                            <?php $rentAnswers = (array) json_decode((string) ($form['rental_answers'] ?? ''), true);
                                  $rentTyped   = \Cms\Bookings\BookForm::typed($rentals['questions'], $rentAnswers);
                                  $rentShown   = \Cms\Bookings\BookForm::shown($rentals['questions'], $rentTyped); ?>
                            <div class="shop-fields" data-rental-questions>
                                <?php foreach ($rentals['questions'] as $q): ?>
                                    <?= \Cms\Bookings\BookForm::question($q, $rentTyped[(string) $q['key']] ?? '', $err('answer_' . (string) $q['key']), $rentShown[(string) $q['key']] ?? true) ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                    <?php // ── EACH DOCUMENT THAT APPLIES, READ AND SIGNED (`Documents\*`) ──
                          // For the basket's rentals and bookings alike: a typed
                          // full name, a signature drawn with a finger or a mouse
                          // (the form builder's pad, `signature.js`) and I agree,
                          // at the version this page shows: one changed while the
                          // page was open is asked again. ?>
                    <?php $signing = count(array_filter($items, static fn (array $l): bool => isset($l['rental']) || ($l['time'] ?? null) !== null)); ?>
                    <?php foreach (($documents ?? []) as $doc):
                        // WHAT IT IS SIGNED FOR, where that is not everything in the basket.
                        $docFor = count($doc['covers']) < $signing ? implode(', ', $doc['covers']) : '';
                        require \Cms\Helpers\Template::locate('shop/document.php');
                    endforeach; ?>

                <section class="shop-panel">
                    <h2 class="shop-panel__title"><?= Words::say($ships ? 'total_delivery' : 'checkout_notes_heading') ?></h2>
                    <?php if ($ships): ?>
                    <?php // DELIVERED OR COLLECTED, when the shop offers both and
                          // the basket has something to collect. Collected, the
                          // address below is still the customer's, for the
                          // receipt, and nothing is charged for delivery. ?>
                    <?php if (\Cms\Commerce\Shipping::pickup() && \Cms\Commerce\Cart::hasDeliverable()): ?>
                        <fieldset class="shop-choice" data-delivery-method>
                            <legend class="shop-field__label"><?= Words::say('checkout_how') ?></legend>
                            <label class="shop-check">
                                <input type="radio" name="delivery_method" value="delivery"
                                       <?= ($form['delivery_method'] ?? '') !== 'pickup' ? 'checked' : '' ?>>
                                <span><?= Words::say('checkout_delivered') ?></span>
                            </label>
                            <label class="shop-check">
                                <input type="radio" name="delivery_method" value="pickup"
                                       <?= ($form['delivery_method'] ?? '') === 'pickup' ? 'checked' : '' ?>>
                                <span><?= Words::say('checkout_collect') ?></span>
                            </label>
                            <?php if (\Cms\Commerce\Shipping::pickupWhere() !== ''): ?>
                                <p class="shop-choice__where u-text-muted u-text-sm"><?= nl2br(htmlspecialchars(\Cms\Commerce\Shipping::pickupWhere())) ?></p>
                            <?php endif; ?>
                        </fieldset>
                    <?php endif; ?>
                    <?php if ($err('delivery_method') !== ''): ?>
                        <p class="shop-field__error" id="co-delivery_method-err"><?= htmlspecialchars($err('delivery_method')) ?></p>
                    <?php endif; ?>
                    <?php // UNCHECKED MEANS "SEND IT TO THE ADDRESS ABOVE", and
                          // the fields stay in the document rather than being
                          // rendered conditionally — so a customer who ticks the
                          // box, types an address, unticks it and re-ticks it
                          // still has what they typed. The JS only hides. ?>
                    <label class="shop-check">
                        <input type="checkbox" name="ship_elsewhere" value="1"
                               data-ship-toggle
                               <?= ($form['ship_elsewhere'] ?? '') === '1' ? 'checked' : '' ?>>
                        <span><?= Words::say('checkout_elsewhere') ?></span>
                    </label>

                    <div class="shop-fields" data-ship-fields
                         <?= ($form['ship_elsewhere'] ?? '') === '1' ? '' : 'hidden' ?>>
                        <?php foreach (array_keys(Checkout::SHIPPING_FIELDS) as $key): ?>
                            <?php if ($key === 'shipping_country'): ?>
                                <?php $countryField($key, false, $form, $errors, $countries); ?>
                            <?php elseif ($key === 'shipping_region'): ?>
                                <?php $regionField($key, false, $form, $errors); ?>
                            <?php else: ?>
                                <?php $field($key, Checkout::label($key), false, $form, $errors); ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <div class="shop-field">
                        <label class="shop-field__label" for="co-note"><?= Words::say('checkout_notes') ?></label>
                        <textarea class="shop-field__input" id="co-note" name="customer_note" rows="3"
                                  placeholder="<?= Words::say('checkout_notes_hint') ?>"><?= htmlspecialchars($form['customer_note'] ?? '') ?></textarea>
                    </div>
                </section>
            </div>

            <aside class="shop-checkout__side">
                <section class="shop-panel">
                    <h2 class="shop-panel__title"><?= Words::say('checkout_order') ?></h2>
                    <ul class="shop-summary">
                        <?php foreach ($items as $line): $p = $line['product']; ?>
                            <li class="shop-summary__row">
                                <span class="shop-summary__name">
                                    <?= htmlspecialchars($p['title']) ?><?= ($line['time'] ?? null) !== null ? ' — ' . htmlspecialchars(\Cms\Bookings\Book::when($line['time'])) : '' ?>
                                    <span class="u-text-muted">× <?= (int) $line['quantity'] ?></span>
                                    <?php if (isset($line['rental'])): ?>
                                        <span class="shop-summary__detail u-text-muted u-text-sm" data-checkout-rental-line><?= htmlspecialchars((string) $line['rental']['words']) ?> · <?= htmlspecialchars((string) $line['rental']['made_words']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="shop-summary__num"><?= htmlspecialchars(Money::format((int) $line['line_total'])) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php // THE FIGURES, in a box `checkout.js` redraws from
                          // `/checkout/totals` when the province changes. The
                          // button does the same without the script: it sends
                          // the form back to be drawn again, placing nothing. ?>
                    <?php if ($err('coupon') !== ''): ?>
                        <p class="shop-field__error" id="co-coupon-err"><?= htmlspecialchars($err('coupon')) ?></p>
                    <?php endif; ?>
                    <div data-checkout-totals="<?= htmlspecialchars(\Cms\Helpers\Url::page('checkout/totals')) ?>" aria-live="polite">
                        <?php require \Cms\Helpers\Template::locate('shop/totals.php'); ?>
                    </div>
                    <?php if (($rentals ?? null) !== null && $rentals['deposits'] > 0): ?>
                        <div class="shop-totals__row shop-totals__row--note" data-checkout-deposits="<?= htmlspecialchars((string) $rentals['deposit_how']) ?>">
                            <span><?= Words::say('deposit') ?></span>
                            <span><?= htmlspecialchars((string) $rentals['deposits_text']) ?></span>
                        </div>
                        <p class="shop-totals__note u-text-muted u-text-sm"><?= htmlspecialchars((string) $rentals['deposit_words']) ?> <?= Words::say('deposit_apart') ?></p>
                    <?php endif; ?>
                    <button type="submit" class="shop-btn shop-btn--quiet" name="refresh" value="1" formnovalidate data-totals-refresh><?= Words::say('checkout_update_total') ?></button>
                </section>

                <section class="shop-panel">
                    <h2 class="shop-panel__title"><?= Words::say((($rentals ?? null) !== null && $rentals['request']) || !empty($bookingRequest) ? 'checkout_request' : 'checkout_payment') ?></h2>

                    <?php if (($rentals ?? null) === null && empty($bookingRequest) && $methods === []): ?>
                        <?php // NOT AN EMPTY BOX. A shop with no payment method
                              // enabled cannot take an order, and saying so is
                              // the only useful thing this space can do. ?>
                        <p class="shop-field__error">
                            <?= Words::say('checkout_no_payment') ?>
                        </p>
                    <?php else: ?>
                        <?php if ($err('payment_method') !== ''): ?>
                            <p class="shop-field__error"><?= htmlspecialchars($err('payment_method')) ?></p>
                        <?php endif; ?>

                        <?php if (($rentals ?? null) !== null): ?>
                            <?php // A BASKET WITH RENTALS IS PAID AS ITS RENTALS ASK, with no
                                  // choice (`Rentals\Checkout::method()`): what happens next is said. ?>
                            <div class="rent-pay" data-checkout-rental-pay="<?= $rentals['request'] ? 'request' : 'online' ?>">
                                <?php if ($rentals['request']): ?>
                                    <p><?= Words::say('rental_request_how') ?></p>
                                <?php else: ?>
                                    <p><?= Words::say('rental_pay_how', ['n' => (int) $rentals['held_minutes']]) ?></p>
                                <?php endif; ?>
                            </div>
                            <?php if ($rentals['terms'] !== ''): ?>
                                <details class="book__terms" data-rental-terms>
                                    <summary><?= Words::say('terms_cancellation') ?></summary>
                                    <div class="book__terms-text"><?= nl2br(htmlspecialchars((string) $rentals['terms'])) ?></div>
                                </details>
                                <label class="shop-check shop-check--agree">
                                    <input type="checkbox" name="rental_terms" value="1" required<?= ($form['rental_terms'] ?? '') === '1' ? ' checked' : '' ?>
                                           <?= $err('rental_terms') !== '' ? 'aria-invalid="true" aria-describedby="co-rental_terms-err"' : '' ?>>
                                    <span><?= Words::say('rental_terms_agree') ?></span>
                                </label>
                                <?php if ($err('rental_terms') !== ''): ?>
                                    <p class="shop-field__error" id="co-rental_terms-err"><?= htmlspecialchars($err('rental_terms')) ?></p>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php elseif (!empty($bookingRequest)): ?>
                            <?php // A BOOKING ASKED FOR ON A DAY IS SENT AS A REQUEST, with no
                                  // choice (`Rentals\Checkout::method()`): what happens next is said. ?>
                            <div class="rent-pay" data-checkout-booking-request>
                                <p><?= Words::say('booking_request_how') ?></p>
                            </div>
                        <?php else: ?>
                        <?php $i = 0; foreach ($methods as $id => $method): $i++; ?>
                            <label class="shop-pay">
                                <input type="radio" name="payment_method" value="<?= htmlspecialchars($id) ?>"
                                    <?= ($form['payment_method'] ?? '') === $id
                                        || (($form['payment_method'] ?? '') === '' && $i === 1) ? 'checked' : '' ?>>
                                <span class="shop-pay__body">
                                    <span class="shop-pay__title"><?= htmlspecialchars($method['title']) ?></span>
                                    <span class="shop-pay__desc u-text-muted u-text-sm"><?= htmlspecialchars($method['description']) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                        <?php endif; ?>

                        <?php // WHAT THE CUSTOMER AGREES TO, AND ASKS FOR, just
                              // above the button that commits them — the terms
                              // linked by the page's own title, the offers box
                              // unticked until they tick it. ?>
                        <?php $terms = Checkout::termsPage(); ?>
                        <?php if ($terms !== null): ?>
                            <label class="shop-check shop-check--agree">
                                <input type="checkbox" name="accept_terms" value="1" required
                                       <?= ($form['accept_terms'] ?? '') === '1' ? 'checked' : '' ?>
                                       <?= $err('accept_terms') !== '' ? 'aria-invalid="true" aria-describedby="co-accept_terms-err"' : '' ?>>
                                <span><?= Words::html('checkout_terms', ['terms' => '<a href="' . htmlspecialchars($terms['url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($terms['title']) . '</a>']) ?></span>
                            </label>
                            <?php if ($err('accept_terms') !== ''): ?>
                                <p class="shop-field__error" id="co-accept_terms-err"><?= htmlspecialchars($err('accept_terms')) ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (Checkout::offersSignup()): ?>
                            <label class="shop-check">
                                <input type="checkbox" name="marketing_opt_in" value="1"
                                       <?= ($form['marketing_opt_in'] ?? '') === '1' ? 'checked' : '' ?>>
                                <span><?= Words::say('checkout_offers') ?></span>
                            </label>
                        <?php endif; ?>

                        <button type="submit" class="shop-btn shop-btn--wide"><?= Words::say(($rentals ?? null) === null ? (!empty($bookingRequest) ? 'checkout_send_request' : 'checkout_place') : ($rentals['request'] ? 'checkout_send_request' : 'checkout_to_payment')) ?></button>
                    <?php endif; ?>
                </section>
            </aside>
        </form>

        <?php // LINKED ONLY ON THE PAGE THAT USES IT, the same rule
              // `Shortcode::renderForm()` follows for its conditional scripts.
              // A site with no shop should not be downloading a checkout
              // script, and a script tag in `base.php` would put it on every
              // page of every install. ?>
        <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/checkout.js')) ?>" defer></script>
        <?php // THE SIGNATURE PADS, on a basket with something to sign; the delivery's fields, on one with rentals. ?>
        <?php if (($documents ?? []) !== []): ?>
            <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/signature.js')) ?>" defer></script>
        <?php endif; ?>
        <?php if (($rentals ?? null) !== null): ?>
            <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/rental.js')) ?>" defer></script>
            <?php if (array_filter($rentals['questions'], static fn (array $q): bool => \Cms\Forms\Logic::parse($q['logic'] ?? null) !== null) !== []): ?>
                <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/logic.js')) ?>" defer></script>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
