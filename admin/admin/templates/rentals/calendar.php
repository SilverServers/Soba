<?php

declare(strict_types=1);

use Cms\ContentType\Registry;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Rentals\Availability;
use Cms\Rentals\Board;
use Cms\Rentals\Deposit;
use Cms\Rentals\Move;
use Cms\Rentals\Rental;
use Cms\Rentals\Settings;
use Cms\Rentals\Units;
use Cms\Ui\RentalStatus;

/**
 * RENTALS → CALENDAR (`Controllers\Admin\RentalController::calendar()`), as a
 * counter plans its days on it (`Rentals\Board::timeline()`).
 *
 * Each item is a row with its units under it, and on the item's row each day
 * shows its units free as pips, filled for each one free. On a unit's row a
 * rental is one bar across its days, a span out of service another; a bar's
 * state is its shape, never a colour of its own: asked for is a dashed edge,
 * booked a tint, out a tint with a line along its foot as far through its
 * days as it is, due back today the same line run to its end with the return
 * glyph, and the days a rental is late a hatched run with the overdue glyph.
 * Out of service is a neutral hatching with its reason. Overdue rentals are
 * also listed in the one alert above, and nowhere else is alert colour used.
 *
 * A bar opens a panel with the rental's facts and Open the rental (the
 * `popover` attribute: no script, Esc and a press elsewhere close it). One not
 * yet out is dragged with a mouse to another day or another unit of its item
 * (rental-move.js), and what that would do is shown in a dialog before it is
 * made (`rentals/move-box.php`). A day's head opens its day sheet. An empty day from today on, on a unit's row,
 * starts a staff rental of that item from that day. The bar above the table
 * is a GET form, so a view can be sent on.
 *
 * @var string                $from
 * @var int                   $span   days shown: 7, 14 or 28
 * @var int                   $item   one item's id, or 0 for all
 * @var string                $find   a renter, a rental's number or a unit
 * @var array<string, mixed>  $board  `Rentals\Board::timeline()`
 * @var list<array<string, mixed>> $rentables every item with a unit
 * @var array{text: string, refused: bool}|null $said a rental moved from here, or refused
 */

$service = Settings::lets('service');
$rents   = Settings::lets('rent');
$moves   = Settings::lets('confirm');
$day     = static fn (string $d, string $f = 'D, M j'): string => (new DateTimeImmutable($d))->format($f);
$last    = $board['days'][count($board['days']) - 1]['day'];
$keep    = array_filter(['days' => $span !== 14 ? $span : null, 'item' => $item ?: null, 'q' => $find !== '' ? $find : null]);
$move    = static fn (int $by): string => Url::admin('rentals/calendar') . '?' . http_build_query(['from' => Availability::plusDays($from, $by)] + $keep);
$view    = http_build_query(['from' => $from] + $keep);
$glyphs  = array_map(static fn (array $shape): string => $shape[0], Board::SHAPES);
$names   = array_map(static fn (array $shape): string => $shape[1], Board::SHAPES);
$panels  = [];
ob_start();
?>
<div class="page" data-rental-calendar>
    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Calendar</h1>
            <p class="page__subtitle"><?= h($day($from)) ?> to <?= h($day($last)) ?></p>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h($move(-7)) ?>" data-calendar-earlier><?= icon('angle-left', 'icon icon--sm') ?>Earlier</a>
            <a class="btn" href="<?= h($move(7)) ?>" data-calendar-later>Later<?= icon('angle-right', 'icon icon--sm') ?></a>
            <a class="btn btn--primary" href="<?= h(Url::admin('rentals/sheet') . '?day=' . \Cms\Helpers\Dates::today()) ?>" data-calendar-sheet><?= icon('print', 'icon icon--sm') ?>Day sheet</a>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <?php if ($said['refused']): ?>
            <div class="alert alert--danger" data-rental-refused>
                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                <div class="alert__body"><p class="alert__title"><?= h($said['text']) ?></p></div>
            </div>
        <?php else: ?>
            <div class="flashes"><div class="flash flash--success" data-rental-said><?= h($said['text']) ?></div></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($board['overdue'] !== []): ?>
        <?php $n = count($board['overdue']); ?>
        <div class="alert" role="status" data-calendar-overdue>
            <?= icon('triangle-exclamation', 'alert__icon') ?>
            <div class="alert__body">
                <p class="alert__title"><?= $n === 1 ? 'A rental is overdue' : $n . ' rentals are overdue' ?></p>
                <ul class="alert__text rental-calendar__late">
                    <?php foreach ($board['overdue'] as $r): ?>
                        <?php $late = (int) (new DateTimeImmutable((string) $r['return_on']))->diff(new DateTimeImmutable(\Cms\Helpers\Dates::today()))->days; ?>
                        <li><a href="<?= h(Url::admin('rentals/' . (int) $r['id'])) ?>"><?= h((string) $r['name']) ?>, rental #<?= (int) $r['id'] ?></a>:
                            due back <?= h($day((string) $r['return_on'])) ?>, <?= $late ?> <?= $late === 1 ? 'day' : 'days' ?> late<?php
                            if ((string) $r['phone'] !== ''): ?> · <a href="tel:<?= h((string) $r['phone']) ?>"><?= h((string) $r['phone']) ?></a><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form class="filterbar filterbar--apply rental-calendar__filter" method="get" action="<?= h(Url::admin('rentals/calendar')) ?>" data-calendar-filter>
        <div class="filterbar__group">
            <label class="filterbar__field">
                <span class="filterbar__label">From</span>
                <input class="input" type="date" name="from" value="<?= h($from) ?>">
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">Show</span>
                <select class="select" name="days">
                    <?php foreach ([7 => 'One week', 14 => 'Two weeks', 28 => 'Four weeks'] as $n => $words): ?>
                        <option value="<?= $n ?>"<?= $span === $n ? ' selected' : '' ?>><?= h($words) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">Item</span>
                <select class="select" name="item">
                    <option value="">Every item</option>
                    <?php foreach ($rentables as $r): ?>
                        <option value="<?= (int) $r['id'] ?>"<?= $item === (int) $r['id'] ? ' selected' : '' ?>><?= h((string) $r['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">Find</span>
                <input class="input input--search" type="search" name="q" value="<?= h($find) ?>" placeholder="Renter, rental # or unit">
            </label>
        </div>
        <div class="filterbar__actions">
            <a class="filterbar__reset" href="<?= h(Url::admin('rentals/calendar')) ?>">Today</a>
            <button type="submit" class="btn">Show</button>
        </div>
    </form>

    <?php if ($board['items'] === []): ?>
        <div class="empty" data-calendar-empty>
            <?= icon($find !== '' ? 'magnifying-glass' : 'calendar', 'empty__glyph', '', 28) ?>
            <p class="empty__title"><?= $find !== '' ? 'No rental in these days matches that' : 'No unit in service yet' ?></p>
            <?php if ($find === ''): ?><p class="empty__text">An item's units are added on its own screen, in its Units card.</p><?php endif; ?>
        </div>
    <?php else: ?>
        <?php // THE KEY: each shape as a bar draws it, with its name. ?>
        <ul class="rental-calendar__key" data-calendar-key>
            <?php foreach ($names as $kind => $words): ?>
                <li><span class="rental-bar rental-bar--<?= h($kind) ?> rental-bar--swatch" aria-hidden="true"<?= $kind === 'out' ? ' style="--done: 50%"' : '' ?>><?= icon($glyphs[$kind], 'icon icon--sm') ?></span><?= h($words) ?></li>
            <?php endforeach; ?>
            <li><span class="rental-calendar__pips" aria-hidden="true"><span class="rental-calendar__pip rental-calendar__pip--free"></span><span class="rental-calendar__pip"></span></span>A unit free, a unit taken</li>
        </ul>

        <div class="table-wrap rental-calendar__wrap">
            <table class="table rental-calendar" style="--days: <?= count($board['days']) ?>">
                <colgroup>
                    <col class="rental-calendar__col-unit">
                    <?php foreach ($board['days'] as $d): ?><col><?php endforeach; ?>
                </colgroup>
                <thead>
                    <tr class="rental-calendar__months">
                        <th scope="col" rowspan="2" class="rental-calendar__corner">Unit</th>
                        <?php foreach ($board['months'] as $m): ?>
                            <?php if ($m['days'] < 3): ?>
                                <th scope="colgroup" colspan="<?= (int) $m['days'] ?>" aria-label="<?= h($m['name']) ?>" title="<?= h($m['name']) ?>"><?= h($m['short']) ?></th>
                            <?php else: ?>
                                <th scope="colgroup" colspan="<?= (int) $m['days'] ?>"><?= h($m['name']) ?></th>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="rental-calendar__days">
                        <?php foreach ($board['days'] as $d): ?>
                            <th scope="col"<?= $d['today'] ? ' aria-current="date"' : '' ?> class="<?= h(trim(($d['closed'] ? 'is-closed ' : '') . ($d['past'] ? 'is-past' : ''))) ?>" data-calendar-day="<?= h($d['day']) ?>">
                                <a href="<?= h(Url::admin('rentals/sheet') . '?day=' . $d['day']) ?>" aria-label="<?= h($day($d['day'], 'l, F j') . ($d['closed'] ? ', closed' : '') . ': its day sheet') ?>">
                                    <span class="rental-calendar__dow"><?= h($day($d['day'], 'D')) ?></span>
                                    <span class="rental-calendar__date"><?= h($day($d['day'], 'j')) ?></span>
                                    <span class="rental-calendar__note"><?= $d['today'] ? 'Today' : ($d['closed'] ? 'Closed' : '') ?></span>
                                </a>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <?php foreach ($board['items'] as $it): ?>
                    <tbody data-calendar-item="<?= (int) $it['id'] ?>">
                        <tr class="rental-calendar__item">
                            <th scope="row">
                                <?php $ct = Registry::get((string) $it['type']); ?>
                                <?php if ($ct !== null): ?>
                                    <a class="link" href="<?= h(Url::admin(trim((string) $ct['admin_slug'], '/') . '/' . (int) $it['id'] . '/edit')) ?>"><?= h($it['title']) ?></a>
                                <?php else: ?>
                                    <?= h($it['title']) ?>
                                <?php endif; ?>
                                <span class="rental-calendar__count"><?= (int) $it['all'] ?> <?= $it['all'] === 1 ? 'unit' : 'units' ?></span>
                            </th>
                            <?php foreach ($board['days'] as $d): ?>
                                <?php $free = (int) $it['free'][$d['day']]; $all = (int) $it['all']; ?>
                                <td class="<?= h(trim(($d['closed'] ? 'is-closed ' : '') . ($d['today'] ? 'is-today' : ''))) ?>" data-calendar-day="<?= h($d['day']) ?>" data-calendar-free="<?= $free ?>">
                                    <?php if ($all <= 6): ?>
                                        <span class="rental-calendar__pips" role="img" aria-label="<?= h($free . ' of ' . $all . ' free') ?>" title="<?= h($free . ' of ' . $all . ' free') ?>">
                                            <?php for ($i = 0; $i < $all; $i++): ?><span class="rental-calendar__pip<?= $i < $free ? ' rental-calendar__pip--free' : '' ?>"></span><?php endfor; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="rental-calendar__count"><?= $free ?>/<?= $all ?></span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php foreach ($it['units'] as $u): ?>
                            <?php
                            $starts  = [];
                            $covered = [];
                            foreach ($u['bars'] as $b) {
                                $starts[$b['at']][] = $b;
                                for ($i = $b['at']; $i < $b['at'] + $b['days']; $i++) {
                                    $covered[$i] ??= $b['kind'];
                                }
                                if ($b['rental'] !== null) {
                                    $panels[(int) $b['rental']['id']] = $b['rental'];
                                }
                            }
                            ?>
                            <tr data-calendar-unit="<?= (int) $u['id'] ?>">
                                <th scope="row" class="rental-calendar__unit">
                                    <?php if ($service): ?>
                                        <a class="link" href="<?= h(Units::serviceUrl((int) $u['id'], 'calendar:' . $from)) ?>" data-calendar-service><?= h($u['number']) ?></a>
                                    <?php else: ?>
                                        <?= h($u['number']) ?>
                                    <?php endif; ?>
                                </th>
                                <?php foreach ($board['days'] as $i => $d): ?>
                                    <td class="<?= h(trim(($d['closed'] ? 'is-closed ' : '') . ($d['today'] ? 'is-today' : ''))) ?>" data-calendar-day="<?= h($d['day']) ?>" data-calendar-mark="<?= h($covered[$i] ?? '') ?>">
                                        <?php foreach ($starts[$i] ?? [] as $b):
                                            $r     = $b['rental'];
                                            $style = '--span: ' . (int) $b['days'] . ($b['kind'] === 'out' || $b['kind'] === 'due' ? '; --done: ' . (int) $b['done'] . '%' : '');
                                            $shape = 'rental-bar rental-bar--' . $b['kind'] . ($b['before'] ? ' rental-bar--before' : '') . ($b['after'] ? ' rental-bar--after' : ''); ?>
                                            <?php if ($r === null): ?>
                                                <?php $words = 'Out of service ' . $day($b['from']) . ' to ' . $day($b['to']) . ($b['reason'] !== '' ? ': ' . $b['reason'] : ''); ?>
                                                <?php if ($service): ?>
                                                    <a class="<?= h($shape) ?>" style="<?= h($style) ?>" data-calendar-bar="service"
                                                       href="<?= h(Units::serviceUrl((int) $u['id'], 'calendar:' . $from)) ?>" aria-label="<?= h($words) ?>">
                                                        <?= icon('power-off', 'icon icon--sm') ?><span class="rental-bar__name"><?= h($b['reason'] !== '' ? $b['reason'] : 'Out of service') ?></span>
                                                    </a>
                                                <?php else: ?>
                                                    <?php // Where the account may not put a unit out of service, the span is said, not offered. ?>
                                                    <span class="<?= h($shape) ?>" style="<?= h($style) ?>" data-calendar-bar="service" title="<?= h($words) ?>">
                                                        <?= icon('power-off', 'icon icon--sm') ?><span class="rental-bar__name"><?= h($b['reason'] !== '' ? $b['reason'] : 'Out of service') ?></span>
                                                    </span>
                                                <?php endif; ?>
                                            <?php elseif ($b['kind'] === 'late'): ?>
                                                <?php $late = (int) (new DateTimeImmutable((string) $r['line_return']))->diff(new DateTimeImmutable(\Cms\Helpers\Dates::today()))->days; ?>
                                                <button type="button" class="<?= h($shape) ?>" style="<?= h($style) ?>" popovertarget="rental-panel-<?= (int) $r['id'] ?>" data-calendar-bar="late"
                                                        aria-label="<?= h($r['name'] . ', rental #' . (int) $r['id'] . ': ' . $late . ($late === 1 ? ' day' : ' days') . ' late') ?>">
                                                    <?= icon('triangle-exclamation', 'icon icon--sm') ?><span class="rental-bar__name"><?= h((string) $r['name']) ?></span>
                                                    <span class="rental-bar__no">#<?= (int) $r['id'] ?></span>
                                                </button>
                                            <?php else: ?>
                                                <?php // WHAT DRAGGING IT ASKS WITH: its own screen's address, its line and unit, and its days. ?>
                                                <button type="button" class="<?= h($shape) ?>" style="<?= h($style) ?>" popovertarget="rental-panel-<?= (int) $r['id'] ?>" data-calendar-bar="<?= h($b['kind']) ?>"
                                                        <?php if ($moves && in_array((string) $r['status'], Move::FROM, true)): ?>data-move-url="<?= h(Url::admin('rentals/' . (int) $r['id'] . '/move')) ?>" data-move-line="<?= (int) $r['line_id'] ?>" data-move-unit="<?= (int) $u['id'] ?>" data-move-pickup="<?= h((string) $r['pickup_on']) ?>" data-move-from="<?= h($b['from']) ?>" data-move-to="<?= h($b['to']) ?>"<?php endif; ?>
                                                        aria-label="<?= h($r['name'] . ', rental #' . (int) $r['id'] . ', ' . strtolower($names[$b['kind']]) . ': ' . $day($b['from']) . ' to ' . $day($b['to'])) ?>">
                                                    <?= icon($glyphs[$b['kind']], 'icon icon--sm') ?>
                                                    <?php if (!$b['before'] && (string) ($r['pickup_time'] ?? '') !== '' && $b['from'] === (string) $r['pickup_on']): ?><span class="rental-bar__time"><?= h(substr((string) $r['pickup_time'], 0, 5)) ?></span><?php endif; ?>
                                                    <span class="rental-bar__name"><?= h((string) $r['name']) ?></span>
                                                    <span class="rental-bar__no">#<?= (int) $r['id'] ?></span>
                                                    <?php if (!empty($r['delivery'])): ?><?= icon('location-dot', 'icon icon--sm rental-bar__glyph') ?><?php endif; ?>
                                                </button>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                        <?php if (!isset($covered[$i]) && !$d['past'] && !$d['closed'] && $rents): ?>
                                            <a class="rental-calendar__add" href="<?= h(Url::admin('rentals/new') . '?' . http_build_query(['item' => (int) $it['id'], 'pickup' => $d['day']])) ?>"
                                               aria-label="<?= h('New rental: ' . $it['title'] . ' ' . $u['number'] . ' from ' . $day($d['day'])) ?>" data-calendar-add><?= icon('plus', 'icon icon--sm') ?></a>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>

        <?php // EACH RENTAL'S PANEL, opened by its bars. ?>
        <?php foreach ($panels as $id => $r): ?>
            <div popover id="rental-panel-<?= (int) $id ?>" class="rental-panel" data-calendar-panel="<?= (int) $id ?>">
                <div class="rental-panel__head">
                    <p class="rental-panel__title">Rental #<?= (int) $id ?></p>
                    <?= RentalStatus::render((string) $r['status']) ?>
                    <button type="button" class="icon-btn rental-panel__close" popovertarget="rental-panel-<?= (int) $id ?>" popovertargetaction="hide" aria-label="Close"><?= icon('x', 'icon icon--sm') ?></button>
                </div>
                <div class="kv-list">
                    <div class="kv-list__row"><span class="kv-list__key">Renter</span><span class="kv-list__val"><?= h((string) $r['name']) ?></span></div>
                    <?php if ((string) $r['phone'] !== ''): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Phone</span><span class="kv-list__val"><a class="link" href="tel:<?= h((string) $r['phone']) ?>"><?= h((string) $r['phone']) ?></a></span></div>
                    <?php endif; ?>
                    <div class="kv-list__row"><span class="kv-list__key"><?= !empty($r['delivery']) ? 'Delivered' : 'Pickup' ?></span><span class="kv-list__val"><?= h($day((string) $r['pickup_on'])) ?><?= (string) ($r['pickup_time'] ?? '') !== '' ? ' at ' . h(substr((string) $r['pickup_time'], 0, 5)) : '' ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">Return</span><span class="kv-list__val"><?= h($day((string) $r['return_on'])) ?><?= ($due = \Cms\Rentals\Times::dueBy((string) $r['return_on'])) !== null ? ' by ' . h($due) : '' ?><?php
                        if ($r['status'] === 'out' && $r['day_of'][0] > 0): ?><span class="rental-panel__line kv-list__val--muted">Day <?= min($r['day_of'][0], $r['day_of'][1]) ?> of <?= (int) $r['day_of'][1] ?></span><?php endif; ?></span></div>
                    <?php if (!empty($r['delivery'])): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Delivery to</span><span class="kv-list__val"><?= nl2br(h((string) $r['delivery_address'])) ?></span></div>
                    <?php endif; ?>
                    <div class="kv-list__row"><span class="kv-list__key"><?= count($r['units'], COUNT_RECURSIVE) - count($r['units']) === 1 ? 'Unit' : 'Units' ?></span><span class="kv-list__val"><?php
                        foreach ($r['units'] as $line => $numbers): ?><span class="rental-panel__line"><?= h($line) ?>: <?= h(implode(', ', $numbers)) ?></span><?php endforeach; ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">Deposit</span><span class="kv-list__val"><?= h(Deposit::STATUSES[(string) $r['deposit_status']] ?? '') ?></span></div>
                </div>
                <div class="form-actions form-actions--bare">
                    <a class="btn btn--primary" href="<?= h(Url::admin('rentals/' . (int) $id)) ?>">Open the rental</a>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if ($moves): ?>
            <dialog class="modal" data-move-dialog data-move-view="<?= h($view) ?>" aria-labelledby="move-dialog-title">
                <div class="modal__inner">
                    <h2 class="modal__title" id="move-dialog-title"></h2>
                    <div data-move-in></div>
                </div>
            </dialog>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php if ($moves): ?><script src="<?= h(Asset::admin('js/rental-move.js')) ?>"></script><?php endif; ?>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
