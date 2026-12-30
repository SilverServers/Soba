<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Rentals\Availability;
use Cms\Rentals\Times;
use Cms\Ui\RentalStatus;

/**
 * THE DAY SHEET (`Controllers\Admin\RentalController::sheet()`): a day's
 * pickups and deliveries, in the order of their pickup times, and its
 * returns, each with the renter, a phone to tap, its items and units, a
 * pickup's time and the time a return is due back by (`Rentals\Times`); on
 * paper too.
 *
 * @var string               $day
 * @var array<string, mixed> $sheet `Rentals\Board::sheet()`
 */

$row = static function (array $r, bool $out = false): string {
    $items = implode(', ', array_map(static fn (array $l): string => $l['title'] . ' ' . implode(', ', array_map(static fn (array $u): string => (string) $u['number'], $l['units'])), $r['lines']));
    // A PICKUP'S TIME, as the renter gave it; a return's, the time it is due back by.
    $at    = $out ? ((string) ($r['pickup_time'] ?? '') !== '' ? Availability::timeName((string) $r['pickup_time']) : '') : ucfirst(Times::dueTime((string) $r['return_on']));
    $items = ($at !== '' ? $at . ' · ' : '') . $items;
    return '<div class="list__row" data-sheet-rental="' . (int) $r['id'] . '"><div class="entry-list__main">'
        . '<a class="list__row-link list__row-title" href="' . h(Url::admin('rentals/' . (int) $r['id'])) . '">' . h((string) $r['name']) . '</a>'
        . '<div class="list__row-sub">' . h($items) . (!empty($r['delivery']) ? ' · delivery: ' . h((string) $r['delivery_address']) : '') . '</div></div>'
        . '<div>' . RentalStatus::render((string) $r['status']) . '</div>'
        . '<div class="list__row-meta">' . ((string) $r['phone'] !== '' ? '<a class="link" href="tel:' . h((string) $r['phone']) . '">' . h((string) $r['phone']) . '</a>' : '') . '</div></div>';
};
ob_start();
?>
<div class="page" data-rental-sheet>
    <a class="page__back" href="<?= h(Url::admin('rentals/calendar')) ?>"><?= icon('angle-left', 'icon icon--sm') ?>Calendar</a>
    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h((new DateTimeImmutable($day))->format('l, F j')) ?></h1>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h(Url::admin('rentals/sheet') . '?day=' . Availability::plusDays($day, -1)) ?>"><?= icon('angle-left', 'icon icon--sm') ?>Day before</a>
            <a class="btn" href="<?= h(Url::admin('rentals/sheet') . '?day=' . Availability::plusDays($day, 1)) ?>">Day after<?= icon('angle-right', 'icon icon--sm') ?></a>
            <a class="btn btn--primary" href="<?= h(Url::admin('rentals/sheet/print') . '?day=' . $day) ?>" data-sheet-print><?= icon('print', 'icon icon--sm') ?>Print</a>
        </div>
    </div>
    <div class="form-main">
        <div class="form-card">
            <div class="form-card__section" data-sheet-pickups>
                <?= panel_title('Pickups and deliveries', 'rental-pickups') ?>
                <?php if ($sheet['pickups'] === []): ?><p class="form-help">None this day.</p>
                <?php else: ?><div class="list list--bleed entry-list"><?php foreach ($sheet['pickups'] as $r) { echo $row($r, true); } ?></div><?php endif; ?>
            </div>
            <div class="form-card__section" data-sheet-returns>
                <?= panel_title('Returns', 'rental-returns') ?>
                <?php if ($sheet['returns'] === []): ?><p class="form-help">None this day.</p>
                <?php else: ?><div class="list list--bleed entry-list"><?php foreach ($sheet['returns'] as $r) { echo $row($r); } ?></div><?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
