<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Rentals\Basket;
use Cms\Rentals\Move;
use Cms\Ui\RentalStatus;

/**
 * CHANGE DAYS OR UNIT (`Controllers\Admin\RentalController::move()`): a
 * rental not yet out moved without the calendar, on a phone and from the
 * keyboard too. Its new pickup day, which its other days go with, and a unit
 * in place of each it has; under them what the move would do and Move it
 * (`rentals/move-box.php`), drawn again as a field changes (rental-move.js)
 * and by See the change with no script.
 *
 * @var array<string, mixed>       $rental
 * @var list<array<string, mixed>> $lines `Rental::lines()`
 * @var array<int, array<int, string>> $units line id => its item's units in service, id => number
 * @var array{pickup: string, units: array<int, array<int, int>>, time: ?string} $asked
 * @var array<string, mixed>       $plan  `Move::plan()`
 * @var string                     $view  the calendar as it was open, or ''
 * @var array{url: string, label: string} $back
 */

$id     = (int) $rental['id'];
$long   = (int) (new DateTimeImmutable((string) $rental['pickup_on']))->diff(new DateTimeImmutable((string) $rental['return_on']))->days + 1;
$movable = in_array((string) $rental['status'], Move::FROM, true);

ob_start();
?>
<div class="page" data-rental-move-page="<?= $id ?>">

    <a class="page__back" href="<?= h($back['url']) ?>"><?= icon('angle-left', 'icon icon--sm') ?><?= h($back['label']) ?></a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Change days or unit</h1>
            <p class="page__subtitle"><?= RentalStatus::render((string) $rental['status']) ?> Rental #<?= $id ?>, <?= h((string) $rental['name']) ?>: <?= h(Basket::spanWords((string) $rental['pickup_on'], (string) $rental['return_on'])) ?></p>
        </div>
    </div>

    <div class="form-main">
        <div class="form-card">
            <div class="form-card__section">
                <?= panel_title('New days or unit', 'rental-move') ?>
                <?php if ($movable): ?>
                    <form method="get" action="<?= h(Url::admin('rentals/' . $id . '/move')) ?>" data-move-form>
                        <input type="hidden" name="view" value="<?= h($view) ?>">
                        <div class="form-grid form-grid--12">
                            <div class="field field--third">
                                <label class="label" for="move-pickup"><?= !empty($rental['delivery']) ? 'Delivery day' : 'Pickup day' ?></label>
                                <input class="input" type="date" id="move-pickup" name="pickup" min="<?= h(Dates::today()) ?>" value="<?= h($asked['pickup']) ?>" required>
                                <p class="form-help">It stays <?= $long ?> <?= $long === 1 ? 'day' : 'days' ?> long.</p>
                            </div>
                            <?php foreach ($lines as $line): ?>
                                <?php foreach (array_values($line['units']) as $n => $u): ?>
                                    <?php $lid = (int) $line['id']; $uid = (int) $u['unit_id']; $is = $asked['units'][$lid][$uid] ?? $uid; ?>
                                    <div class="field field--third">
                                        <label class="label" for="move-unit-<?= $lid ?>-<?= $uid ?>"><?= h((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ', unit ' . ($n + 1) : '' ?></label>
                                        <select class="select" id="move-unit-<?= $lid ?>-<?= $uid ?>" name="unit[<?= $lid ?>][<?= $uid ?>]">
                                            <?php foreach (($units[$lid] ?? []) + [$uid => (string) $u['number']] as $unitId => $number): ?>
                                                <option value="<?= (int) $unitId ?>"<?= (int) $unitId === $is ? ' selected' : '' ?>><?= h((string) $number) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </div>
                        <button type="submit" class="btn" data-move-see>See the change</button>
                    </form>
                <?php endif; ?>
                <div class="rental-move__under" data-move-in aria-live="polite"><?php require ROOT_PATH . '/admin/templates/rentals/move-box.php'; ?></div>
            </div>
        </div>
    </div>
</div>
<script src="<?= h(Asset::admin('js/rental-move.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
