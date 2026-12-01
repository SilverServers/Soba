<?php

declare(strict_types=1);

use Cms\Bookings\Booking;
use Cms\Bookings\Staff;
use Cms\Helpers\Url;
use Cms\Ui\BookingStatus;

/**
 * BOOKINGS → BOOKINGS (`Controllers\Admin\BookingController::index()`): every
 * booking, a page of 50 at a time, found on the server as the entry list
 * finds its entries: a `.filterbar--apply` GET form with labelled controls
 * and a Filter button, and the entry list's pager. It opens on the bookings
 * from today on, soonest first; an emptied From box shows every one, latest
 * first. The requests waiting on staff are counted above it, in words, as
 * the orders list counts what is waiting on the shop.
 *
 * @var list<array<string, mixed>> $offerings
 * @var array{q: string, status: string, offering: int, from: string, to: string} $filters
 * @var array{items: list<array<string, mixed>>, total: int} $found
 * @var int $page
 * @var int $pages
 * @var int $requested
 */

$today     = \Cms\Helpers\Dates::today();
$filtering = $filters['q'] !== '' || $filters['status'] !== '' || $filters['offering'] > 0 || $filters['from'] !== $today || $filters['to'] !== '';
// THE VIEW A PAGE LINK KEEPS. From is kept even empty: an empty From is every
// booking, and a missing one is today on.
$keep = ['from' => $filters['from']] + array_filter(['q' => $filters['q'], 'status' => $filters['status'],
    'offering' => $filters['offering'] > 0 ? (string) $filters['offering'] : '', 'to' => $filters['to']], static fn (string $v): bool => $v !== '');
$listUrl = static fn (int $to): string => Url::admin('bookings') . '?' . http_build_query($keep + ($to > 1 ? ['page' => $to] : []));

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Bookings</h1>
            <?php if ($requested > 0): ?>
                <p class="page__subtitle" data-bookings-requested><?= $requested ?> to confirm or decline</p>
            <?php endif; ?>
        </div>
        <div class="page__header-actions">
            <a class="btn btn--primary" href="<?= h(Url::admin('bookings/new')) ?>" data-bookings-new>
                <?= icon('plus', 'icon icon--sm') ?>New booking
            </a>
        </div>
    </div>

    <form class="filterbar filterbar--apply" method="get" action="<?= h(Url::admin('bookings')) ?>" data-bookings-filter>
        <div class="filterbar__group">
            <label class="filterbar__field">
                <span class="filterbar__label">Search</span>
                <input class="input input--search" type="search" name="q" value="<?= h($filters['q']) ?>"
                       placeholder="Name, email, phone or #number">
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">Status</span>
                <select class="select" name="status">
                    <option value="">Any status</option>
                    <?php foreach (Booking::STATUSES as $key => $label): ?>
                        <option value="<?= h($key) ?>"<?= $filters['status'] === $key ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (count($offerings) > 1): ?>
                <label class="filterbar__field">
                    <span class="filterbar__label">Offering</span>
                    <select class="select" name="offering">
                        <option value="">Every offering</option>
                        <?php foreach ($offerings as $o): ?>
                            <option value="<?= (int) $o['id'] ?>"<?= $filters['offering'] === (int) $o['id'] ? ' selected' : '' ?>><?= h((string) $o['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label class="filterbar__field">
                <span class="filterbar__label">From</span>
                <input class="input" type="date" name="from" value="<?= h($filters['from']) ?>">
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">To</span>
                <input class="input" type="date" name="to" value="<?= h($filters['to']) ?>">
            </label>
        </div>
        <div class="filterbar__actions">
            <?php if ($filtering): ?>
                <span class="filterbar__label" data-filter-count><?= (int) $found['total'] ?> found</span>
                <a class="filterbar__reset" href="<?= h(Url::admin('bookings')) ?>">Clear</a>
            <?php endif; ?>
            <button type="submit" class="btn">Filter</button>
        </div>
    </form>

    <?php if ($found['items'] === []): ?>
        <div class="empty" data-bookings-empty>
            <?= icon('calendar-plus', 'empty__glyph', '', 28) ?>
            <?php if ($filtering): ?>
                <p class="empty__title">No booking matches</p>
                <p class="empty__text"><a class="link" href="<?= h(Url::admin('bookings')) ?>">Show the bookings from today on</a></p>
            <?php else: ?>
                <p class="empty__title">No booking from today on</p>
                <p class="empty__text">A booking appears here once someone books a time on an offering's page, or staff book one with New booking.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="list entry-list" id="booking-list">
            <?php foreach ($found['items'] as $b): ?>
                <?php $href = Url::admin('bookings/' . (int) $b['id']); ?>
                <div class="list__row" data-booking-row="<?= (int) $b['id'] ?>">
                    <div class="entry-list__main">
                        <a class="list__row-link list__row-title" href="<?= h($href) ?>"><?= h(trim((string) $b['name']) !== '' ? (string) $b['name'] : 'Booking #' . (int) $b['id']) ?></a>
                        <div class="list__row-sub"><?= h((string) $b['title']) ?> · <?= h(Staff::when($b)) ?> · <?= h(Staff::people((int) $b['party'])) ?></div>
                    </div>
                    <div><?= BookingStatus::render((string) $b['status']) ?></div>
                    <div class="list__row-meta">
                        <span>#<?= (int) $b['id'] ?></span>
                        <?php if ((string) $b['phone'] !== ''): ?><span><?= h((string) $b['phone']) ?></span><?php endif; ?>
                    </div>
                    <div class="list__row-actions">
                        <a class="btn btn--sm" href="<?= h($href) ?>">Open</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($pages > 1): ?>
            <nav class="pager" aria-label="Booking pages">
                <?php if ($page > 1): ?>
                    <a class="btn btn--sm" href="<?= h($listUrl(1)) ?>">First</a>
                    <a class="btn btn--sm" href="<?= h($listUrl($page - 1)) ?>" rel="prev">Previous</a>
                <?php endif; ?>
                <form class="pager__jump" method="get" action="<?= h(Url::admin('bookings')) ?>">
                    <?php foreach ($keep as $keepName => $keepValue): ?>
                        <input type="hidden" name="<?= h((string) $keepName) ?>" value="<?= h((string) $keepValue) ?>">
                    <?php endforeach; ?>
                    <label class="pager__status">
                        Page
                        <input class="input input--sm input--count" type="number" name="page" min="1"
                               max="<?= (int) $pages ?>" value="<?= (int) $page ?>" aria-label="Page number">
                        of <?= (int) $pages ?>
                    </label>
                </form>
                <?php if ($page < $pages): ?>
                    <a class="btn btn--sm" href="<?= h($listUrl($page + 1)) ?>" rel="next">Next</a>
                    <a class="btn btn--sm" href="<?= h($listUrl($pages)) ?>">Last</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
