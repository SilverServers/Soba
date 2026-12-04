<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Rentals\Availability;
use Cms\Rentals\Board;

/**
 * RENTALS → CALENDAR (`Controllers\Admin\RentalController::calendar()`): each
 * unit in service across two weeks, a row each under its item: booked, out,
 * due back, overdue or out of service, each day that has one linking to its
 * rental. Earlier and Later move a week; the day sheet is beside.
 *
 * @var string                $from
 * @var array<string, mixed>  $board `Rentals\Board::calendar()`
 */

$today = \Cms\Helpers\Dates::today();
ob_start();
?>
<div class="page" data-rental-calendar>
    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Calendar</h1>
            <p class="page__subtitle">Each unit, from <?= h((new DateTimeImmutable($from))->format('D, M j')) ?></p>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h(Url::admin('rentals/calendar') . '?from=' . Availability::plusDays($from, -7)) ?>" data-calendar-earlier><?= icon('angle-left', 'icon icon--sm') ?>Earlier</a>
            <a class="btn" href="<?= h(Url::admin('rentals/calendar') . '?from=' . Availability::plusDays($from, 7)) ?>" data-calendar-later>Later<?= icon('angle-right', 'icon icon--sm') ?></a>
            <a class="btn btn--primary" href="<?= h(Url::admin('rentals/sheet') . '?day=' . $today) ?>" data-calendar-sheet><?= icon('print', 'icon icon--sm') ?>Day sheet</a>
        </div>
    </div>

    <?php if ($board['units'] === []): ?>
        <div class="empty" data-calendar-empty>
            <?= icon('calendar', 'empty__glyph', '', 28) ?>
            <p class="empty__title">No unit in service yet</p>
            <p class="empty__text">An item's units are added on its own screen, in its Units card.</p>
        </div>
    <?php else: ?>
        <?php // THE KEY, once: each day's chip is its glyph, named for a screen reader. ?>
        <p class="rental-calendar__key" data-calendar-key>
            <?php foreach (Board::MARKS as $mark => $words): ?>
                <span class="status <?= h(Board::LOOKS[$mark][1]) ?>"><?= icon(Board::LOOKS[$mark][0], 'icon icon--sm') ?><?= h($words) ?></span>
            <?php endforeach; ?>
        </p>
        <div class="table-wrap">
            <table class="table rental-calendar">
                <thead>
                    <tr>
                        <th scope="col">Unit</th>
                        <?php foreach ($board['days'] as $day): ?>
                            <th scope="col"<?= $day === $today ? ' aria-current="date"' : '' ?>><?= h((new DateTimeImmutable($day))->format('D j')) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($board['units'] as $u): ?>
                        <tr data-calendar-unit="<?= (int) $u['unit_id'] ?>">
                            <th scope="row"><?= h($u['item']) ?> <?= h($u['number']) ?></th>
                            <?php foreach ($board['days'] as $day): ?>
                                <?php $cell = $u['cells'][$day]; ?>
                                <td data-calendar-day="<?= h($day) ?>" data-calendar-mark="<?= h($cell['mark']) ?>">
                                    <?php if ($cell['mark'] !== ''):
                                        [$glyph, $tone] = Board::LOOKS[$cell['mark']] ?? ['circle-info', ''];
                                        $named = Board::MARKS[$cell['mark']] ?? ''; ?>
                                        <?php if ($cell['rental'] !== null): ?>
                                            <a class="status <?= h($tone) ?>" href="<?= h(Url::admin('rentals/' . (int) $cell['rental'])) ?>" title="<?= h($named) ?>" aria-label="<?= h($named . ', rental #' . (int) $cell['rental']) ?>"><?= icon($glyph, 'icon icon--sm') ?></a>
                                        <?php else: ?>
                                            <span class="status <?= h($tone) ?>" title="<?= h($named) ?>" aria-label="<?= h($named) ?>"><?= icon($glyph, 'icon icon--sm') ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
