<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Dates;
use Cms\Rentals\Basket;
use Cms\Rentals\Item;

/**
 * AN ITEM RENTED BY THE DAY, ON ITS PAGE (`templates/post.php`): its rates,
 * its deposit for each unit, what an hour over and a day late cost where it
 * sets them, and how it is booked; and, but in a static copy,
 * which has no basket, the form that puts it in the basket for a span
 * (`POST /cart/rent`): a pickup day, a return day, and how many when it has
 * more than one unit, starting from the basket's own days. What the span comes
 * to is asked of `GET /cart/rent/quote` as the days are picked (`rental.js`), by
 * the same rule the basket uses, and shown in the form: the days, the fee and
 * how it was made, the deposit and how many are free. Without JavaScript the
 * form still sends, and the basket says what it came to.
 *
 * A theme draws its own by copying this file to its `partials/`.
 *
 * @var array<string, mixed> $rentalItem `Rentals\Item::fromPost()`
 */

$e      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$itemId = (int) $rentalItem['id'];
$kept   = Basket::kept($itemId);
$span   = Basket::span() ?? ['pickup' => '', 'return' => ''];
$pickup = (string) ($kept['pickup'] ?? $span['pickup']);
$return = (string) ($kept['return'] ?? $span['return']);
$units  = (int) $rentalItem['units'];
$today  = Dates::today();
$words  = ['day' => 'A day', 'week' => 'A week', 'month' => 'Four weeks']; /* audit-ok: the names of the item's three rate fields, priced by Rentals\Pricing: a month is four weeks */
?>
<section class="rent" id="rent" data-rent data-item="<?= $itemId ?>"
         data-quote-url="<?= $e(\Cms\Helpers\Url::page('cart/rent/quote')) ?>"><?php /* audit-ok: a route on this site */ ?>
    <dl class="rent__rates" data-rent-rates>
        <?php foreach ($words as $unit => $label): ?>
            <?php if ($rentalItem['rates'][$unit] !== null): ?>
                <div class="rent__rate" data-rent-rate="<?= $e($unit) ?>">
                    <dt><?= $e($label) ?></dt><?php /* audit-ok: the name of a rate the item's own fields set */ ?>
                    <dd><?= $e(Money::format((int) $rentalItem['rates'][$unit])) ?></dd>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ((int) $rentalItem['deposit'] > 0): ?>
            <div class="rent__rate" data-rent-rate="deposit">
                <dt>Deposit<?= $units > 1 ? ', each' : '' ?></dt><?php /* audit-ok: the name of the item's own deposit field */ ?>
                <dd><?= $e(Money::format((int) $rentalItem['deposit'])) ?></dd>
            </div>
        <?php endif; ?>
        <?php // WHAT IS CHARGED AT RETURN beyond the days, each where the item sets it (`Rentals\Charges`). ?>
        <?php $extra = $rentalItem['extra'] ?? ['included' => null, 'hour' => null, 'late' => null]; ?>
        <?php if ($extra['included'] !== null && $extra['hour'] !== null): ?>
            <div class="rent__rate" data-rent-rate="hour">
                <dt>Each hour over <?= $e(\Cms\Rentals\Agreement::hoursCount($extra['included'])) ?> a day</dt><?php /* audit-ok: the item's own included hours and extra-hour rate fields */ ?>
                <dd><?= $e(Money::format((int) $extra['hour'])) ?></dd>
            </div>
        <?php endif; ?>
        <?php if ($extra['late'] !== null): ?>
            <div class="rent__rate" data-rent-rate="late">
                <dt>A day late</dt><?php /* audit-ok: the name of the item's own late rate field */ ?>
                <dd><?= $e(Money::format((int) $extra['late'])) ?></dd>
            </div>
        <?php endif; ?>
    </dl>
    <p class="rent__how u-text-muted" data-rent-how="<?= $e((string) $rentalItem['booking']) ?>"><?= $e(Item::BOOKING[$rentalItem['booking']]) ?>.</p><?php /* audit-ok: how the item is booked, as its own field says */ ?>

    <?php if (defined('CMS_EXPORT')): ?>
        <?php // A STATIC COPY HAS NO BASKET: the rates alone, a catalogue. ?>
    <?php elseif ($rentalItem['rates']['day'] === null || $units === 0): ?>
        <p class="shop-add__unavailable u-text-muted" data-rent-none>This can't be rented online at the moment.</p><?php /* audit-ok: the SYSTEM describing its own state: no day rate or no unit in service */ ?>
    <?php else: ?>
        <form class="rent__form" method="post" action="<?= $e(\Cms\Helpers\Url::page('cart/rent')) ?>" data-rent-form><?php /* audit-ok: a route on this site */ ?>
            <?= \Cms\Security\Csrf::field() ?>
            <input type="hidden" name="item_id" value="<?= $itemId ?>">
            <?php if (($kept['error'] ?? '') !== ''): ?>
                <p class="shop-field__error" role="alert" data-rent-error><?= $e((string) $kept['error']) ?></p>
            <?php endif; ?>
            <div class="rent__days">
                <div class="shop-field">
                    <label class="shop-field__label" for="rent-pickup">Pickup</label><?php /* audit-ok: the date field's label */ ?>
                    <input class="shop-field__input" type="date" id="rent-pickup" name="pickup" min="<?= $e($today) ?>" value="<?= $e($pickup) ?>" required data-rent-pickup>
                </div>
                <div class="shop-field">
                    <label class="shop-field__label" for="rent-return">Return</label><?php /* audit-ok: the date field's label */ ?>
                    <input class="shop-field__input" type="date" id="rent-return" name="return" min="<?= $e($pickup !== '' ? $pickup : $today) ?>" value="<?= $e($return) ?>" required data-rent-return>
                </div>
            </div>
            <?php if ($units > 1): ?>
                <div class="shop-field">
                    <label class="shop-field__label" for="rent-quantity">How many</label><?php /* audit-ok: the number field's label */ ?>
                    <input class="shop-field__input rent__quantity" type="number" id="rent-quantity" name="quantity" min="1" max="<?= $units ?>" required
                           value="<?= $e((string) ($kept['quantity'] ?? '1')) ?>" data-rent-quantity>
                </div>
            <?php else: ?>
                <input type="hidden" name="quantity" value="1">
            <?php endif; ?>
            <p class="rent__quote" data-rent-quote aria-live="polite" hidden></p>
            <button type="submit" class="shop-btn" data-rent-add><?= $e(\Cms\Commerce\Words::of('add')) ?></button>
        </form>
        <script src="<?= $e(\Cms\Helpers\Asset::site('assets/js/rental.js')) ?>" defer></script><?php /* audit-ok: an asset path */ ?>
    <?php endif; ?>
</section>
