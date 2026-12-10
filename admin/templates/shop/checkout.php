<?php

declare(strict_types=1);

use Cms\Commerce\Checkout;
use Cms\Commerce\Money;
use Cms\Commerce\Regions;
use Cms\Security\Csrf;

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
            <option value="">Choose…</option><?php /* audit-ok: the prompt a select opens on */ ?>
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
            Country<?php if ($required): ?><span class="shop-field__req" aria-hidden="true">*</span><?php endif; ?><?php /* audit-ok: the field's own label */ ?>
        </label>
        <select class="shop-field__input" id="<?= htmlspecialchars($id) ?>" name="<?= htmlspecialchars($key) ?>"
                <?= $required ? 'required' : '' ?>>
            <option value="">Choose a country…</option><?php /* audit-ok: the prompt a select opens on */ ?>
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
    <h1 class="shop__title">Checkout</h1><?php /* audit-ok: the page's own name, which is also its address */ ?>

    <?php if (($signInFor ?? null) !== null): ?>
        <?php // A COURSE IS BOUGHT BY A MEMBER (`Members\Access`): asked
              // before the form, so nobody types an address to be refused. ?>
        <section class="shop-panel" data-checkout-sign-in>
            <h2 class="shop-panel__title">Sign in to buy <?= htmlspecialchars((string) $signInFor) ?></h2><?php /* audit-ok: the system naming the step it asks for */ ?>
            <p><?= htmlspecialchars((string) ($signInNoun ?? 'A course')) ?> is opened with an account, so it is bought signed in.<?= $joinAt !== null ? ' New here? Making an account takes a moment.' : '' ?></p><?php /* audit-ok: the system explaining its own rule */ ?>
            <p class="shop-add">
                <a class="shop-btn" href="<?= htmlspecialchars((string) $signInAt) ?>" data-checkout-sign-in-link>Sign in</a><?php /* audit-ok: a link naming the page it opens */ ?>
                <?php if ($joinAt !== null): ?>
                    <a class="shop__link" href="<?= htmlspecialchars((string) $joinAt) ?>" data-checkout-join-link>Make an account</a><?php /* audit-ok: a link naming the page it opens */ ?>
                <?php endif; ?>
            </p>
        </section>
    <?php elseif (isset($errors['cart'])): ?>
        <div class="<?= htmlspecialchars('cms-alert cms-alert--error') ?>"><?= htmlspecialchars($errors['cart']) ?></div>
        <p><a class="shop__link" href="<?= htmlspecialchars(BASE_URL . '/cart') ?>">Back to the basket</a></p>
    <?php elseif ($items === []): ?>
        <div class="shop-empty">
            <p class="shop-empty__title">There is nothing to check out.</p><?php /* audit-ok: the system saying the basket is empty, which it decided */ ?>
            <p><a class="shop__link" href="<?= htmlspecialchars(BASE_URL . '/') ?>">Continue shopping</a></p>
        </div>
    <?php else: ?>

        <?php if ($errors !== []): ?>
            <?php // A SUMMARY AT THE TOP AND A MESSAGE ON EACH FIELD. The
                  // summary is what a person reading from the top sees; the
                  // per-field message is what they need when they get there.
                  // One without the other means either scrolling to find the
                  // problem or being told there is one and not where. ?>
            <div class="<?= htmlspecialchars('cms-alert cms-alert--error') ?>">
                Please check the fields marked below.<?php /* audit-ok: the form saying validation failed, which it decided */ ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('checkout')) ?>" class="shop-checkout" data-logic-prefix="answers[">
            <?= Csrf::field() ?>

            <div class="shop-checkout__main">
                <section class="shop-panel">
                    <h2 class="shop-panel__title">Your details</h2><?php /* audit-ok: a section heading over the fields it names */ ?>
                    <div class="shop-fields">
                        <?php foreach (Checkout::FIELDS as $key => [$label, $required]): ?>
                            <?php // NO STREET ADDRESS FOR A BASKET WITH NOTHING TO DELIVER (`Checkout::asksStreet()`). ?>
                            <?php if (!$street && in_array($key, Checkout::STREET_FIELDS, true)) { continue; } ?>
                            <?php if ($key === 'billing_country'): ?>
                                <?php $countryField($key, $required, $form, $errors, $countries); ?>
                            <?php elseif ($key === 'billing_region'): ?>
                                <?php $regionField($key, true, $form, $errors); ?>
                            <?php else: ?>
                                <?php // A TELEPHONE FOR A BOOKING (`Checkout::requires()`). ?>
                                <?php $field($key, $label, Checkout::requires($key), $form, $errors); ?>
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
                        <h2 class="shop-panel__title">Your rental</h2><?php /* audit-ok: a section heading */ ?>
                        <?php if ($rentals['span'] !== null): ?>
                            <p class="rent-dates__title">Your dates: <strong><?= htmlspecialchars((string) $rentals['span']['words']) ?></strong> · <a class="shop__link" href="<?= htmlspecialchars(BASE_URL . '/cart') ?>">Change</a></p><?php /* audit-ok: the label before the basket's own dates, and a link back to change them */ ?>
                        <?php endif; ?>
                        <?php if ($rentals['delivery']): ?>
                            <fieldset class="shop-choice" data-rental-delivery>
                                <legend class="shop-field__label">Pickup or delivery</legend><?php /* audit-ok: the choice's own name */ ?>
                                <label class="shop-check">
                                    <input type="radio" name="rental_delivery" value="" <?= ($form['rental_delivery'] ?? '') !== '1' ? 'checked' : '' ?>>
                                    <span>I'll pick it up</span><?php /* audit-ok: one of the choice's two answers */ ?>
                                </label>
                                <label class="shop-check">
                                    <input type="radio" name="rental_delivery" value="1" <?= ($form['rental_delivery'] ?? '') === '1' ? 'checked' : '' ?>>
                                    <span>Deliver it to me</span><?php /* audit-ok: the other answer */ ?>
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
                                    <label class="shop-field__label" for="co-rental_delivery_address">Deliver to</label><?php /* audit-ok: the field's own label */ ?>
                                    <textarea class="shop-field__input" id="co-rental_delivery_address" name="rental_delivery_address" rows="2"
                                              <?= $err('rental_delivery_address') !== '' ? 'aria-invalid="true" aria-describedby="co-rental_delivery_address-err"' : '' ?>><?= htmlspecialchars($form['rental_delivery_address'] ?? '') ?></textarea>
                                    <?php if ($err('rental_delivery_address') !== ''): ?>
                                        <p class="shop-field__error" id="co-rental_delivery_address-err"><?= htmlspecialchars($err('rental_delivery_address')) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div class="shop-field shop-field--wide">
                                    <label class="shop-field__label" for="co-rental_delivery_notes">Notes for the delivery</label><?php /* audit-ok: the field's own label */ ?>
                                    <textarea class="shop-field__input" id="co-rental_delivery_notes" name="rental_delivery_notes" rows="2"
                                              placeholder="Where to leave it, a gate code, who will be there."><?= htmlspecialchars($form['rental_delivery_notes'] ?? '') ?></textarea>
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
                                        <label class="shop-field__label" for="co-rental_pickup_time">Pickup time<span class="shop-field__req" aria-hidden="true">*</span></label><?php /* audit-ok: the field's own label */ ?>
                                        <input class="shop-field__input" type="time" id="co-rental_pickup_time" name="rental_pickup_time" value="<?= htmlspecialchars($form['rental_pickup_time'] ?? '') ?>"
                                               <?= $rentals['hours'] !== null ? 'min="' . htmlspecialchars($rentals['hours']['opens']) . '"' . ($rentals['hours']['closes'] !== '00:00' ? ' max="' . htmlspecialchars($rentals['hours']['closes']) . '"' : '') : '' ?>
                                               aria-describedby="co-rental_pickup_time-hours<?= $err('rental_pickup_time') !== '' ? ' co-rental_pickup_time-err' : '' ?>"<?= $err('rental_pickup_time') !== '' ? ' aria-invalid="true"' : '' ?>>
                                        <p class="book__help" id="co-rental_pickup_time-hours"><?= htmlspecialchars($rentals['hours_words'] !== '' ? $rentals['hours_words'] : 'On ' . (new DateTimeImmutable((string) $rentals['pickup']))->format('l, F j') . '.') ?></p><?php /* audit-ok: the hours Business details gives, or the day */ ?>
                                        <?php if ($err('rental_pickup_time') !== ''): ?>
                                            <p class="shop-field__error" id="co-rental_pickup_time-err"><?= htmlspecialchars($err('rental_pickup_time')) ?></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($rentals['asks']['jobsite']): ?>
                                    <div class="shop-field shop-field--wide<?= $err('rental_jobsite') !== '' ? ' shop-field--error' : '' ?>" data-rental-jobsite>
                                        <label class="shop-field__label" for="co-rental_jobsite">Where it will be used<span class="shop-field__req" aria-hidden="true">*</span></label><?php /* audit-ok: the field's own label */ ?>
                                        <textarea class="shop-field__input" id="co-rental_jobsite" name="rental_jobsite" rows="2"
                                                  <?= $err('rental_jobsite') !== '' ? 'aria-invalid="true" aria-describedby="co-rental_jobsite-err"' : '' ?>><?= htmlspecialchars($form['rental_jobsite'] ?? '') ?></textarea>
                                        <?php if ($street): ?>
                                            <button type="button" class="shop-btn shop-btn--quiet" data-rental-jobsite-same hidden>Same as my address</button><?php /* audit-ok: the verb, which copies the address typed above */ ?>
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

                    <?php // ── EACH DOCUMENT THAT APPLIES, READ AND SIGNED (`Documents\*`) ──
                          // A typed full name, a signature drawn with a finger or
                          // a mouse (the form builder's pad, `signature.js`) and
                          // I agree, at the version this page shows: one changed
                          // while the page was open is asked again. ?>
                    <?php foreach ($rentals['documents'] as $doc):
                        $docIn  = is_array($_POST['doc'][$doc['id']] ?? null) ? $_POST['doc'][$doc['id']] : [];
                        $docErr = $err('doc_' . $doc['id']);
                        $docId  = 'co-doc-' . (int) $doc['id']; ?>
                        <section class="shop-panel rent-doc<?= $docErr !== '' ? ' shop-field--error' : '' ?>" data-rent-doc="<?= (int) $doc['id'] ?>">
                            <h2 class="shop-panel__title"><?= htmlspecialchars((string) $doc['title']) ?></h2>
                            <?php if (count($rentals['documents']) > 0 && $doc['covers'] !== [] && count($doc['covers']) < count(array_filter($items, static fn (array $l): bool => isset($l['rental'])))): ?>
                                <p class="u-text-muted u-text-sm">For <?= htmlspecialchars(implode(', ', $doc['covers'])) ?></p><?php /* audit-ok: the items the document is signed for */ ?>
                            <?php endif; ?>
                            <?php // THE WORDING, each mark for initials a field where it
                                  // stands (`Documents\Marks`), its fault under it. ?>
                            <div class="rent-doc__wording" tabindex="0" role="region" aria-label="<?= htmlspecialchars((string) $doc['title']) ?>"><?php
                                foreach ($doc['parts'] as $part):
                                    if (!isset($part['mark'])): ?><div class="rent-doc__text"><?= nl2br(htmlspecialchars((string) $part['text'])) ?></div><?php continue; endif;
                                    $markN   = (int) $part['mark'];
                                    $markId  = $docId . '-mark-' . $markN;
                                    $markErr = $err('doc_' . (int) $doc['id'] . '_mark_' . $markN);
                                    $markIn  = is_array($docIn['initials'] ?? null) && is_scalar($docIn['initials'][$markN] ?? null) ? (string) $docIn['initials'][$markN] : ''; ?>
                                <div class="shop-field rent-doc__mark<?= $markErr !== '' ? ' shop-field--error' : '' ?>" data-rent-doc-mark="<?= $markN ?>">
                                    <label class="shop-field__label" for="<?= $markId ?>"><?= htmlspecialchars((string) $part['label']) ?><span class="shop-field__req" aria-hidden="true">*</span></label><?php /* audit-ok: the owner's own words for the mark */ ?>
                                    <input class="shop-field__input rent-doc__initials" type="text" id="<?= $markId ?>" name="doc[<?= (int) $doc['id'] ?>][initials][<?= $markN ?>]"
                                           value="<?= htmlspecialchars($markIn) ?>" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" required
                                           <?= $markErr !== '' ? 'aria-invalid="true" aria-describedby="' . $markId . '-err"' : '' ?>>
                                    <?php if ($markErr !== ''): ?>
                                        <p class="shop-field__error" id="<?= $markId ?>-err"><?= htmlspecialchars($markErr) ?></p>
                                    <?php endif; ?>
                                </div><?php
                                endforeach; ?></div>
                            <input type="hidden" name="doc[<?= (int) $doc['id'] ?>][version]" value="<?= htmlspecialchars((string) $doc['version']) ?>">
                            <div class="shop-field">
                                <label class="shop-field__label" for="<?= $docId ?>-name">Your full name</label><?php /* audit-ok: the field's own label */ ?>
                                <input class="shop-field__input" type="text" id="<?= $docId ?>-name" name="doc[<?= (int) $doc['id'] ?>][name]" autocomplete="name"
                                       value="<?= htmlspecialchars((string) ($docIn['name'] ?? '')) ?>" required>
                            </div>
                            <div class="shop-field">
                                <span class="shop-field__label" id="<?= $docId ?>-sig">Your signature</span><?php /* audit-ok: the pad's own label */ ?>
                                <div class="cms-form__signature" data-signature role="group" aria-labelledby="<?= $docId ?>-sig">
                                    <canvas class="cms-form__signature-pad" data-signature-pad width="600" height="200" aria-label="Your signature for <?= htmlspecialchars((string) $doc['title']) ?>"></canvas><?php /* audit-ok: the pad's own label */ ?>
                                    <input type="hidden" name="doc[<?= (int) $doc['id'] ?>][signature]" data-signature-value>
                                    <button type="button" class="shop-btn shop-btn--quiet cms-form__signature-clear" data-signature-clear>Clear</button><?php /* audit-ok: the pad's own verb */ ?>
                                    <noscript><p class="cms-form__hint">A signature needs JavaScript to draw.</p></noscript><?php /* audit-ok: the system saying what the pad needs */ ?>
                                </div>
                            </div>
                            <label class="shop-check shop-check--agree">
                                <input type="checkbox" name="doc[<?= (int) $doc['id'] ?>][agree]" value="1" required<?= !empty($docIn['agree']) ? ' checked' : '' ?>>
                                <span>I have read <?= htmlspecialchars((string) $doc['title']) ?> and agree to it.</span><?php /* audit-ok: the agreement asked, naming the owner's own document */ ?>
                            </label>
                            <?php if ($docErr !== ''): ?>
                                <p class="shop-field__error" role="alert"><?= htmlspecialchars($docErr) ?></p>
                            <?php endif; ?>
                        </section>
                    <?php endforeach; ?>
                <?php endif; ?>

                <section class="shop-panel">
                    <h2 class="shop-panel__title"><?= $ships ? 'Delivery' : 'Notes' ?></h2><?php /* audit-ok: a section heading */ ?>
                    <?php if ($ships): ?>
                    <?php // DELIVERED OR COLLECTED, when the shop offers both and
                          // the basket has something to collect. Collected, the
                          // address below is still the customer's, for the
                          // receipt, and nothing is charged for delivery. ?>
                    <?php if (\Cms\Commerce\Shipping::pickup() && \Cms\Commerce\Cart::hasDeliverable()): ?>
                        <fieldset class="shop-choice" data-delivery-method>
                            <legend class="shop-field__label">How you get it</legend><?php /* audit-ok: the choice's own name */ ?>
                            <label class="shop-check">
                                <input type="radio" name="delivery_method" value="delivery"
                                       <?= ($form['delivery_method'] ?? '') !== 'pickup' ? 'checked' : '' ?>>
                                <span>Delivered to me</span><?php /* audit-ok: one of the choice's two answers */ ?>
                            </label>
                            <label class="shop-check">
                                <input type="radio" name="delivery_method" value="pickup"
                                       <?= ($form['delivery_method'] ?? '') === 'pickup' ? 'checked' : '' ?>>
                                <span>I'll collect it, at no charge</span><?php /* audit-ok: the other answer */ ?>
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
                        <span>Deliver to a different address</span><?php /* audit-ok: the checkbox's own label */ ?>
                    </label>

                    <div class="shop-fields" data-ship-fields
                         <?= ($form['ship_elsewhere'] ?? '') === '1' ? '' : 'hidden' ?>>
                        <?php foreach (Checkout::SHIPPING_FIELDS as $key => $label): ?>
                            <?php if ($key === 'shipping_country'): ?>
                                <?php $countryField($key, false, $form, $errors, $countries); ?>
                            <?php elseif ($key === 'shipping_region'): ?>
                                <?php $regionField($key, false, $form, $errors); ?>
                            <?php else: ?>
                                <?php $field($key, $label, false, $form, $errors); ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <div class="shop-field">
                        <label class="shop-field__label" for="co-note">Order notes</label><?php /* audit-ok: a section heading */ ?>
                        <textarea class="shop-field__input" id="co-note" name="customer_note" rows="3"
                                  placeholder="Anything we should know about your order or delivery."><?= htmlspecialchars($form['customer_note'] ?? '') ?></textarea>
                    </div>
                </section>
            </div>

            <aside class="shop-checkout__side">
                <section class="shop-panel">
                    <h2 class="shop-panel__title">Your order</h2><?php /* audit-ok: a section heading */ ?>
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
                    <div data-checkout-totals="<?= htmlspecialchars(\Cms\Helpers\Url::page('checkout/totals')) ?>" aria-live="polite"><?php /* audit-ok: a route on this site, not words a shop owner would rewrite */ ?>
                        <?php require \Cms\Helpers\Template::locate('shop/totals.php'); ?>
                    </div>
                    <?php if (($rentals ?? null) !== null && $rentals['deposits'] > 0): ?>
                        <div class="shop-totals__row shop-totals__row--note" data-checkout-deposits="<?= htmlspecialchars((string) $rentals['deposit_how']) ?>">
                            <span>Deposit</span><?php /* audit-ok: the totals table's row label */ ?>
                            <span><?= htmlspecialchars((string) $rentals['deposits_text']) ?></span>
                        </div>
                        <p class="shop-totals__note u-text-muted u-text-sm"><?= htmlspecialchars((string) $rentals['deposit_words']) ?> It is not part of the total.</p><?php /* audit-ok: the system saying how its deposit is taken */ ?>
                    <?php endif; ?>
                    <button type="submit" class="shop-btn shop-btn--quiet" name="refresh" value="1" formnovalidate data-totals-refresh>Update the total</button><?php /* audit-ok: the form's own verb */ ?>
                </section>

                <section class="shop-panel">
                    <h2 class="shop-panel__title"><?= ($rentals ?? null) !== null && $rentals['request'] ? 'Your request' : 'Payment' ?></h2><?php /* audit-ok: a section heading */ ?>

                    <?php if (($rentals ?? null) === null && $methods === []): ?>
                        <?php // NOT AN EMPTY BOX. A shop with no payment method
                              // enabled cannot take an order, and saying so is
                              // the only useful thing this space can do. ?>
                        <p class="shop-field__error">
                            This shop is not currently taking payment. Please get in touch instead.<?php /* audit-ok: the system saying no payment method is enabled — a state, not copy */ ?>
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
                                    <p>A reservation request: nothing is paid online. We confirm it, or say why we cannot, by email, and the fee and the deposit are taken in person when you pick up. The total is an estimate.</p><?php /* audit-ok: the system saying how a reservation request goes */ ?>
                                <?php else: ?>
                                    <p>You pay by card on Stripe's secure page next. Your dates are held for <?= (int) $rentals['held_minutes'] ?> minutes while you pay.</p><?php /* audit-ok: the system saying how a rental is paid, and how long it holds the dates */ ?>
                                <?php endif; ?>
                            </div>
                            <?php if ($rentals['terms'] !== ''): ?>
                                <details class="book__terms" data-rental-terms>
                                    <summary>Cancellation and refunds</summary><?php /* audit-ok: the terms' own heading */ ?>
                                    <div class="book__terms-text"><?= nl2br(htmlspecialchars((string) $rentals['terms'])) ?></div>
                                </details>
                                <label class="shop-check shop-check--agree">
                                    <input type="checkbox" name="rental_terms" value="1" required<?= ($form['rental_terms'] ?? '') === '1' ? ' checked' : '' ?>
                                           <?= $err('rental_terms') !== '' ? 'aria-invalid="true" aria-describedby="co-rental_terms-err"' : '' ?>>
                                    <span>I agree to the cancellation and refund terms</span><?php /* audit-ok: the agreement asked */ ?>
                                </label>
                                <?php if ($err('rental_terms') !== ''): ?>
                                    <p class="shop-field__error" id="co-rental_terms-err"><?= htmlspecialchars($err('rental_terms')) ?></p>
                                <?php endif; ?>
                            <?php endif; ?>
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
                                <span>I have read and agree to the <a href="<?= htmlspecialchars($terms['url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($terms['title']) ?></a></span><?php /* audit-ok: the system asking for the agreement the owner set up; the page's title is the owner's own words */ ?>
                            </label>
                            <?php if ($err('accept_terms') !== ''): ?>
                                <p class="shop-field__error" id="co-accept_terms-err"><?= htmlspecialchars($err('accept_terms')) ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (Checkout::offersSignup()): ?>
                            <label class="shop-check">
                                <input type="checkbox" name="marketing_opt_in" value="1"
                                       <?= ($form['marketing_opt_in'] ?? '') === '1' ? 'checked' : '' ?>>
                                <span>Send me news and offers by email</span><?php /* audit-ok: the box's own label, in the words consent needs */ ?>
                            </label>
                        <?php endif; ?>

                        <button type="submit" class="shop-btn shop-btn--wide"><?= ($rentals ?? null) === null ? 'Place order' : ($rentals['request'] ? 'Send the request' : 'Continue to payment') ?></button><?php /* audit-ok: the verb that submits the order */ ?>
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
        <?php if (($rentals ?? null) !== null): ?>
            <?php // THE SIGNATURE PADS AND THE DELIVERY'S FIELDS, on a basket with rentals only. ?>
            <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/signature.js')) ?>" defer></script>
            <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/rental.js')) ?>" defer></script>
            <?php if (array_filter($rentals['questions'], static fn (array $q): bool => \Cms\Forms\Logic::parse($q['logic'] ?? null) !== null) !== []): ?>
                <script src="<?= htmlspecialchars(\Cms\Helpers\Asset::site('assets/js/logic.js')) ?>" defer></script>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
