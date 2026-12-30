<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Dates;
use Cms\Rentals\Availability;
use Cms\Rentals\Basket;
use Cms\Rentals\Item;
use Cms\Site\Words;

/**
 * AN ITEM RENTED BY THE DAY, ON ITS PAGE (`templates/post.php`): its rates,
 * its deposit for each unit, what an hour over and a day late cost where it
 * sets them, and how it is booked; and, but in a static copy,
 * which has no basket, the form that puts it in the basket for a span
 * (`POST /cart/rent`): a pickup day, a return day, and how many when it has
 * more than one unit, starting from the days the page's address names
 * (`?pickup=…&return=…`) or the basket's own. What the span comes to is asked
 * of `GET /cart/rent/quote` as the days are picked (`rental.js`), by the same
 * rule the basket uses, and shown in the form: the days, the fee and how it
 * was made, the deposit and how many are free. Booked for those days, it says
 * the first days as long that the item is free, on a button that puts them in.
 * Without JavaScript the form still sends, the basket says what it came to,
 * and those first days are a link to this page with them filled in.
 *
 * A theme draws its own by copying this file to its `partials/`.
 *
 * @var array<string, mixed> $rentalItem `Rentals\Item::fromPost()`
 */

$e      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$itemId = (int) $rentalItem['id'];
$kept   = Basket::kept($itemId);
$days   = $kept !== [] ? $kept : (Availability::asked() ?? Basket::span() ?? []);
$pickup = (string) ($days['pickup'] ?? '');
$return = (string) ($days['return'] ?? '');
$next   = $kept['next'] ?? null;
$units  = (int) $rentalItem['units'];
$today  = Dates::today();
// A MONTH IS FOUR WEEKS, as `Rentals\Pricing` prices it.
$words  = ['day' => Words::of('rent_rate_day'), 'week' => Words::of('rent_rate_week'), 'month' => Words::of('rent_rate_month')];
?>
<section class="rent" id="rent" data-rent data-item="<?= $itemId ?>"
         data-quote-url="<?= $e(\Cms\Helpers\Url::page('cart/rent/quote')) ?>">
    <dl class="rent__rates" data-rent-rates>
        <?php foreach ($words as $unit => $label): ?>
            <?php if ($rentalItem['rates'][$unit] !== null): ?>
                <div class="rent__rate" data-rent-rate="<?= $e($unit) ?>">
                    <dt><?= $e($label) ?></dt>
                    <dd><?= $e(Money::format((int) $rentalItem['rates'][$unit])) ?></dd>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ((int) $rentalItem['deposit'] > 0): ?>
            <div class="rent__rate" data-rent-rate="deposit">
                <dt><?= Words::say($units > 1 ? 'rent_deposit_each' : 'deposit') ?></dt>
                <dd><?= $e(Money::format((int) $rentalItem['deposit'])) ?></dd>
            </div>
        <?php endif; ?>
        <?php // WHAT IS CHARGED AT RETURN beyond the days, each where the item sets it (`Rentals\Charges`). ?>
        <?php $extra = $rentalItem['extra'] ?? ['included' => null, 'hour' => null, 'late' => null]; ?>
        <?php if ($extra['included'] !== null && $extra['hour'] !== null): ?>
            <div class="rent__rate" data-rent-rate="hour">
                <dt><?= Words::say('rent_hour_over', ['n' => \Cms\Rentals\Agreement::hoursCount($extra['included'])]) ?></dt>
                <dd><?= $e(Money::format((int) $extra['hour'])) ?></dd>
            </div>
        <?php endif; ?>
        <?php if ($extra['late'] !== null): ?>
            <div class="rent__rate" data-rent-rate="late">
                <dt><?= Words::say('rent_day_late') ?></dt>
                <dd><?= $e(Money::format((int) $extra['late'])) ?></dd>
            </div>
        <?php endif; ?>
    </dl>
    <p class="rent__how u-text-muted" data-rent-how="<?= $e((string) $rentalItem['booking']) ?>"><?= Words::say('rent_how_' . $rentalItem['booking']) ?></p>

    <?php if (defined('CMS_EXPORT')): ?>
        <?php // A STATIC COPY HAS NO BASKET: the rates alone, a catalogue. ?>
    <?php elseif ($rentalItem['rates']['day'] === null || $units === 0): ?>
        <p class="shop-add__unavailable u-text-muted" data-rent-none><?= Words::say('rent_none') ?></p>
    <?php else: ?>
        <form class="rent__form" method="post" action="<?= $e(\Cms\Helpers\Url::page('cart/rent')) ?>" data-rent-form>
            <?= \Cms\Security\Csrf::field() ?>
            <input type="hidden" name="item_id" value="<?= $itemId ?>">
            <?php if (($kept['error'] ?? '') !== ''): ?>
                <p class="shop-field__error" role="alert" data-rent-error><?= $e((string) $kept['error']) ?></p>
                <?php if ($next !== null): ?>
                    <p class="rent__next" data-rent-error><a class="shop-btn shop-btn--quiet" data-rent-next-link
                       href="?<?= $e(http_build_query(['pickup' => $next['pickup'], 'return' => $next['return']] + ((int) $kept['quantity'] > 1 ? ['quantity' => (int) $kept['quantity']] : []))) ?>#rent"><?= $e($next['words']) ?></a></p>
                <?php endif; ?>
            <?php endif; ?>
            <div class="rent__days">
                <div class="shop-field">
                    <label class="shop-field__label" for="rent-pickup"><?= Words::say('rental_pickup') ?></label>
                    <input class="shop-field__input" type="date" id="rent-pickup" name="pickup" min="<?= $e($today) ?>" value="<?= $e($pickup) ?>" required data-rent-pickup>
                </div>
                <div class="shop-field">
                    <label class="shop-field__label" for="rent-return"><?= Words::say('rental_return') ?></label>
                    <input class="shop-field__input" type="date" id="rent-return" name="return" min="<?= $e($pickup !== '' ? $pickup : $today) ?>" value="<?= $e($return) ?>" required data-rent-return>
                </div>
            </div>
            <?php if ($units > 1): ?>
                <div class="shop-field">
                    <label class="shop-field__label" for="rent-quantity"><?= Words::say('rent_how_many') ?></label>
                    <input class="shop-field__input rent__quantity" type="number" id="rent-quantity" name="quantity" min="1" max="<?= $units ?>" required
                           value="<?= $e((string) ($days['quantity'] ?? '1')) ?>" data-rent-quantity>
                </div>
            <?php else: ?>
                <input type="hidden" name="quantity" value="1">
            <?php endif; ?>
            <p class="rent__quote" data-rent-quote aria-live="polite" hidden></p>
            <p class="rent__next" data-rent-next aria-live="polite" hidden></p>
            <button type="submit" class="shop-btn" data-rent-add><?= $e(\Cms\Commerce\Words::of('add')) ?></button>
        </form>
        <script src="<?= $e(\Cms\Helpers\Asset::site('assets/js/rental.js')) ?>" defer></script>
    <?php endif; ?>
</section>
