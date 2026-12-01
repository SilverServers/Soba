<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\BookingStatus;

/**
 * THE DAY SHEET (Bookings → Calendar → Day sheet): the day run from one
 * screen. Each start time with its bookings: who, how many, their telephone,
 * whether their order is paid, what they answered and staff's latest notes;
 * and from the day on, Arrived and No-show, each saved as it is pressed, and
 * Undo. Print gives the same on paper, a table to each time.
 *
 * @var string $day
 * @var array<string, mixed> $sheet `Bookings\Board::sheet()`
 * @var array{text: string, refused: bool}|null $said
 */

$onTheDay = $day <= Dates::today();
$n        = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
$summary  = $sheet['groups'] === 0 ? 'Nobody booked' : $n((int) $sheet['groups'], 'booking', 'bookings') . ' · ' . $n((int) $sheet['people'], 'person', 'people')
          . ((int) $sheet['here'] > 0 ? ' · ' . (int) $sheet['here'] . ' arrived so far' : '') . ((int) $sheet['to_confirm'] > 0 ? ' · ' . (int) $sheet['to_confirm'] . ' to confirm' : '');
$mark     = static function (int $id, string $what, string $label, string $class) use ($day): string {
    return '<form method="post" action="' . h(Url::admin('bookings/calendar/sheet/mark')) . '" class="form-inline">' . Csrf::field()
        . '<input type="hidden" name="booking_id" value="' . $id . '"><input type="hidden" name="day" value="' . h($day) . '">'
        . '<input type="hidden" name="what" value="' . h($what) . '"><button type="submit" class="btn btn--sm' . $class . '" data-sheet-' . h(str_replace('_', '-', $what)) . '>' . h($label) . '</button></form>';
};

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $day) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Calendar
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h(Schedule::DAYS[Schedule::weekday($day)] . ', ' . Schedule::dayName($day)) ?></h1>
            <p class="page__subtitle" data-sheet-summary><?= h($summary) ?></p>
        </div>
        <?php if ($sheet['times'] !== []): ?>
            <div class="page__header-actions">
                <a class="btn" href="<?= h(Url::admin('bookings/calendar/sheet/print') . '?day=' . $day) ?>" data-sheet-print><?= icon('print', 'icon icon--sm') ?>Print</a>
                <a class="btn" href="<?= h(Url::admin('bookings/calendar/email') . '?day=' . $day) ?>"><?= icon('paper-plane', 'icon icon--sm') ?>Email everyone</a>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($said !== null): ?>
        <div class="alert alert--danger" data-sheet-refused>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body"><p class="alert__title"><?= h($said['text']) ?></p></div>
        </div>
    <?php endif; ?>

    <div class="form-main">
        <div class="form-card">
            <?php if ($sheet['times'] === []): ?>
                <div class="form-card__section" data-sheet-empty>
                    <p class="form-help">Nobody is booked on <?= h(Schedule::dayName($day)) ?>.</p>
                </div>
            <?php endif; ?>
            <?php foreach ($sheet['times'] as $t): ?>
                <div class="form-card__section" data-sheet-time="<?= h($t['starts_at']) ?>">
                    <?= panel_title($t['label'], 'booking-time') ?>
                    <p class="form-help"><?= h($n((int) $t['people'], 'person', 'people')) ?></p>
                    <div class="list list--bleed entry-list">
                        <?php foreach ($t['bookings'] as $b): ?>
                            <?php
                            $id      = (int) $b['id'];
                            $status  = (string) $b['status'];
                            $arrived = $b['arrived_at'] !== null;
                            ?>
                            <div class="list__row" id="b-<?= $id ?>" data-sheet-booking="<?= $id ?>">
                                <div class="entry-list__main">
                                    <a class="list__row-link list__row-title" href="<?= h(Url::admin('bookings/' . $id)) ?>"><?= h(trim((string) $b['name']) !== '' ? (string) $b['name'] : 'Booking #' . $id) ?></a>
                                    <div class="list__row-sub"><?= h((string) $b['title']) ?> · <?= h(Staff::people((int) $b['party'])) ?><?= $b['order_id'] !== null ? ' · ' . ($b['paid'] ? 'paid' : 'not paid yet') : '' ?></div>
                                    <?php foreach ($b['answer_list'] as $answer): ?>
                                        <div class="list__row-sub"><?= h((string) ($answer['label'] ?? '')) ?>: <?= h((string) ($answer['value'] ?? '')) ?></div>
                                    <?php endforeach; ?>
                                    <?php foreach ($b['notes'] as $note): ?>
                                        <div class="list__row-sub">Note: <?= h((string) $note) ?></div>
                                    <?php endforeach; ?>
                                </div>
                                <div><?= BookingStatus::render($status) ?></div>
                                <div class="list__row-meta">
                                    <?php if ((string) $b['phone'] !== ''): ?><a href="tel:<?= h((string) $b['phone']) ?>"><?= h((string) $b['phone']) ?></a><?php endif; ?>
                                    <?php if ($arrived): ?><span data-sheet-here>Arrived <?= h(Dates::format((string) $b['arrived_at'], Dates::timeFormat())) ?></span><?php endif; ?>
                                </div>
                                <div class="list__row-actions">
                                    <?php if ($status === 'no_show' || ($status === 'confirmed' && $arrived)): ?>
                                        <?= $mark($id, 'undo', 'Undo', '') ?>
                                    <?php elseif ($status === 'confirmed' && $onTheDay): ?>
                                        <?= $mark($id, 'arrived', 'Arrived', ' btn--primary') ?>
                                        <?= $mark($id, 'no_show', 'No-show', '') ?>
                                    <?php elseif ($status === 'confirmed'): ?>
                                        <span class="form-help">Marked on its day</span>
                                    <?php else: ?>
                                        <a class="btn btn--sm" href="<?= h(Url::admin('bookings/' . $id)) ?>"><?= $status === 'requested' ? 'Confirm it first' : 'Open' ?></a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
