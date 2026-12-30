<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;

/**
 * THE DAY SHEET ON PAPER (`Controllers\Admin\RentalController::sheet()`): a
 * day's pickups and deliveries and its returns, a row each with a box to tick,
 * the renter and a pickup's time, the phone, the items and units, and the
 * address of a delivery.
 *
 * @var string               $day
 * @var array<string, mixed> $sheet `Rentals\Board::sheet()`
 */

// PAPER IS LIGHT: the site's own default theme, whatever the person printing has chosen.
$user    = null;
$hasRail = false;
require ROOT_PATH . '/admin/templates/partials/head.php';
$site = trim((string) (\Cms\SEO\Head::globalTokens()['site_name'] ?? ''));
$table = static function (array $rows, string $what): void {
    if ($rows === []) {
        echo '<p>None this day.</p>';
        return;
    }
    echo '<table class="print-doc__items" data-sheet-paper-' . $what . '><thead><tr><th>Done</th><th>Renter</th><th>Phone</th><th>Items and units</th><th>Delivery</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $items = implode('<br>', array_map(static fn (array $l): string => h($l['title'] . ' ' . implode(', ', array_map(static fn (array $u): string => (string) $u['number'], $l['units']))), $r['lines']));
        $at = $what === 'pickups'
            ? ((string) ($r['pickup_time'] ?? '') !== '' ? '<br>' . h(\Cms\Rentals\Availability::timeName((string) $r['pickup_time'])) : '')
            : (($by = \Cms\Rentals\Times::dueTime((string) $r['return_on'])) !== '' ? '<br>' . h(ucfirst($by)) : '');
        echo '<tr><td></td><td><strong>' . h((string) $r['name']) . '</strong> #' . (int) $r['id'] . $at . '</td><td>' . h((string) $r['phone']) . '</td><td>' . $items
            . '</td><td>' . (!empty($r['delivery']) ? nl2br(h((string) $r['delivery_address'])) : '') . '</td></tr>';
    }
    echo '</tbody></table>';
};
?>
<body class="print-page">
    <div class="print-page__bar">
        <a class="btn" href="<?= h(Url::admin('rentals/sheet') . '?day=' . $day) ?>"><?= icon('angle-left', 'icon icon--sm') ?>Back</a>
        <button type="button" class="btn btn--primary" data-print><?= icon('print', 'icon icon--sm') ?>Print</button>
    </div>
    <article class="print-doc" data-sheet-paper>
        <header class="print-doc__head">
            <div>
                <h1 class="print-doc__title"><?= h((new DateTimeImmutable($day))->format('l, F j')) ?></h1>
                <p><?= h(($site !== '' ? $site . ' · ' : '') . count($sheet['pickups']) . ' out · ' . count($sheet['returns']) . ' back') ?></p>
            </div>
        </header>
        <h2 class="print-doc__label">Pickups and deliveries</h2>
        <?php $table($sheet['pickups'], 'pickups'); ?>
        <h2 class="print-doc__label">Returns</h2>
        <?php $table($sheet['returns'], 'returns'); ?>
    </article>
    <script src="<?= h(Asset::admin('js/print-page.js')) ?>"></script>
</body>
</html>
