<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Rentals\Basket;
use Cms\Rentals\Rental;
use Cms\Ui\RentalStatus;

/**
 * RENTALS (`Controllers\Admin\RentalController::index()`): the rentals not
 * yet over, by pickup day, or those of one status; found by name, email,
 * phone or number; the requests waiting on staff counted at the top.
 *
 * @var list<array<string, mixed>>              $rentals
 * @var int                                     $requested
 * @var string                                  $status
 * @var string                                  $q
 * @var array{text: string, refused: bool}|null $said
 */

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Rentals</h1>
            <?php if ($requested > 0): ?>
                <p class="page__subtitle" data-rentals-requested><?= $requested ?> to confirm or decline</p>
            <?php endif; ?>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h(Url::admin('rentals/calendar')) ?>" data-rentals-calendar><?= icon('calendar', 'icon icon--sm') ?>Calendar</a>
            <a class="btn btn--primary" href="<?= h(Url::admin('rentals/new')) ?>" data-rentals-new><?= icon('plus', 'icon icon--sm') ?>New rental</a>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <?php if ($said['refused']): ?>
            <div class="alert alert--danger" data-rentals-refused>
                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                <div class="alert__body"><p class="alert__title"><?= h($said['text']) ?></p></div>
            </div>
        <?php else: ?>
            <div class="flashes"><div class="flash flash--success" data-rentals-said><?= h($said['text']) ?></div></div>
        <?php endif; ?>
    <?php endif; ?>

    <form class="filterbar filterbar--apply" method="get" action="<?= h(Url::admin('rentals')) ?>" data-rentals-filter>
        <input class="input" type="search" name="q" value="<?= h($q) ?>" placeholder="Name, email, phone or #" aria-label="Find a rental">
        <select class="select" name="status" aria-label="Status">
            <option value="">Not yet over</option>
            <?php foreach (Rental::STATUSES as $key => $label): ?>
                <option value="<?= h($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn" type="submit">Show</button>
    </form>

    <?php if ($rentals === []): ?>
        <div class="empty" data-rentals-empty>
            <?= icon($q !== '' || $status !== '' ? 'magnifying-glass' : 'arrow-right-arrow-left', 'empty__glyph', '', 28) ?>
            <?php if ($q !== '' || $status !== ''): ?>
                <p class="empty__title">No rental matches</p>
                <p class="empty__text"><a class="link" href="<?= h(Url::admin('rentals')) ?>">Show the rentals not yet over</a></p>
            <?php else: ?>
                <p class="empty__title">No rental not yet over</p>
                <p class="empty__text">A rental appears here once someone rents an item from its page, or staff add one with New rental.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="list entry-list" id="rental-list">
            <?php foreach ($rentals as $r): ?>
                <?php $href = Url::admin('rentals/' . (int) $r['id']); ?>
                <div class="list__row" data-rental-row="<?= (int) $r['id'] ?>">
                    <div class="entry-list__main">
                        <a class="list__row-link list__row-title" href="<?= h($href) ?>"><?= h(trim((string) $r['name']) !== '' ? (string) $r['name'] : 'Rental #' . (int) $r['id']) ?></a>
                        <div class="list__row-sub"><?= h((string) ($r['items'] ?? '')) ?> · <?= h(Basket::spanWords((string) $r['pickup_on'], (string) $r['return_on'])) ?><?= !empty($r['delivery']) ? ' · delivery' : '' ?></div>
                    </div>
                    <div><?= RentalStatus::render((string) $r['status']) ?></div>
                    <div class="list__row-meta">
                        <span>#<?= (int) $r['id'] ?></span>
                        <?php if ((string) $r['phone'] !== ''): ?><span><?= h((string) $r['phone']) ?></span><?php endif; ?>
                    </div>
                    <div class="list__row-actions">
                        <a class="btn btn--sm" href="<?= h($href) ?>">Open</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
