<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Url;
use Cms\Rentals\Basket;
use Cms\Security\Csrf;

/**
 * WHAT A MOVE WOULD DO, before it is made (`Rentals\Move::plan()`): the days
 * and units it had and would have, the price that stays, what is signed and
 * approved again, and whether the renter is emailed. On Change days or unit
 * under its fields, and in the calendar's dialog where a rental was dropped.
 * One that cannot be made says why and offers nothing.
 *
 * @var array<string, mixed> $rental
 * @var array<string, mixed> $plan  `Move::plan()`
 * @var array{pickup: string, units: array<int, array<int, int>>, time: ?string} $asked
 * @var list<string>         $why   why it cannot be made, or was not
 * @var string               $seen  `Move::state()`
 * @var string               $view  the calendar as it was open, or ''
 * @var bool                 $tell  whether Email the renter is ticked
 * @var array{url: string, label: string} $back
 */

$id       = (int) $rental['id'];
$changed  = [];
$titled   = count($plan['lines']) > 1;
foreach ($plan['lines'] as $line) {
    foreach ($line['units'] as $u) {
        if ($u['is'] !== $u['was']) {
            $changed[] = ($titled ? $line['title'] . ': ' : '') . $u['is_number'] . ' in place of ' . $u['was_number'];
        }
    }
}
$askTime  = $plan['time'] !== null || $asked['time'] !== null;
$possible = $plan['why'] === [] && $plan['change'];
?>
<div class="rental-move" data-move-box data-move-title="<?= h('Move rental #' . $id . ', ' . (string) $rental['name']) ?>">
    <?php if ($why !== []): ?>
        <div class="alert alert--danger" data-move-refused>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not moved</p>
                <ul class="alert__text"><?php foreach ($why as $reason): ?><li><?= h($reason) ?></li><?php endforeach; ?></ul>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($possible): ?>
        <form method="post" action="<?= h(Url::admin('rentals/' . $id . '/move')) ?>" data-move-go-form>
            <?= Csrf::field() ?>
            <input type="hidden" name="pickup" value="<?= h($asked['pickup']) ?>">
            <?php foreach ($asked['units'] as $lineId => $units): foreach ($units as $was => $is): ?>
                <input type="hidden" name="unit[<?= $lineId ?>][<?= $was ?>]" value="<?= $is ?>">
            <?php endforeach; endforeach; ?>
            <input type="hidden" name="seen" value="<?= h($seen) ?>">
            <input type="hidden" name="view" value="<?= h($view) ?>">
            <div class="kv-list">
                <?php if ($plan['days']): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Was</span><span class="kv-list__val" data-move-was><?= h(Basket::spanWords((string) $rental['pickup_on'], (string) $rental['return_on'])) ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">Now</span><span class="kv-list__val" data-move-now><strong><?= h(Basket::spanWords((string) $plan['to']['pickup_on'], (string) $plan['to']['return_on'])) ?></strong></span></div>
                <?php endif; ?>
                <?php if ($changed !== []): ?>
                    <div class="kv-list__row"><span class="kv-list__key"><?= count($changed) === 1 ? 'Unit' : 'Units' ?></span><span class="kv-list__val" data-move-units><?php foreach ($changed as $words): ?><span class="rental-panel__line"><?= h($words) ?></span><?php endforeach; ?></span></div>
                <?php endif; ?>
                <?php if ($plan['days']): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Price</span><span class="kv-list__val" data-move-price><?= h(Money::format($plan['price'])) ?>, as agreed<?php if ($plan['now'] !== null): ?><span class="rental-panel__line kv-list__val--muted" data-move-worth>The new days would come to <?= h(Money::format($plan['now'])) ?> at today's rates. Refund or charge the difference yourself if you want to.</span><?php endif; ?></span></div>
                <?php endif; ?>
                <?php if ($plan['deposit']): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Deposit</span><span class="kv-list__val" data-move-deposit>The hold on the card ends before the new return day. It is let go, and approved again <?= !empty($rental['delivery']) ? 'on delivery' : 'at pickup' ?>.</span></div>
                <?php endif; ?>
                <?php if ($plan['sign'] !== []): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Sign again</span><span class="kv-list__val" data-move-sign><?= h(implode(', ', $plan['sign'])) ?><span class="rental-panel__line kv-list__val--muted">Signed for the days it has now, so it is signed again for the new ones, online or <?= !empty($rental['delivery']) ? 'on delivery' : 'at pickup' ?>.</span></span></div>
                <?php endif; ?>
            </div>
            <?php if ($askTime): ?>
                <div class="field">
                    <label class="label" for="move-time">Pickup time</label>
                    <input class="input" type="time" id="move-time" name="time" required value="<?= h($plan['time'] !== null ? $plan['time']['opens'] : (string) $asked['time']) ?>" data-move-time>
                    <?php if ($plan['time'] !== null): ?><p class="form-help" data-move-time-why><?= h($plan['time']['why']) ?></p><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($plan['days'] && (string) $rental['email'] !== ''): ?>
                <label class="check-list__row" for="move-tell">
                    <input type="checkbox" id="move-tell" name="tell" value="1"<?= $tell ? ' checked' : '' ?>>
                    <span>Email the renter the new days, at <?= h((string) $rental['email']) ?></span>
                </label>
            <?php elseif ($plan['days']): ?>
                <p class="form-help" data-move-untold>There is no email address for this renter, so tell them the new days yourself.</p>
            <?php endif; ?>
            <div class="modal__actions">
                <a class="btn" href="<?= h($back['url']) ?>" data-move-cancel>Cancel</a>
                <button type="submit" class="btn btn--primary" data-move-go>Move it</button>
            </div>
        </form>
    <?php elseif ($why !== []): ?>
        <div class="modal__actions">
            <a class="btn" href="<?= h($back['url']) ?>" data-move-cancel>Close</a>
        </div>
    <?php endif; ?>
</div>
