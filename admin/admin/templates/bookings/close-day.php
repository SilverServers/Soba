<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * CLOSE THIS DAY? (Bookings → Calendar): every time of every offering, that
 * day alone, with a reason only staff see; and who is booked then, who keep
 * their places until staff move or cancel them (`Schedule::closeOn()`).
 *
 * @var string                     $day
 * @var list<array<string, mixed>> $affected the bookings on times it would close
 */

$affectedList = require __DIR__ . '/affected.php';

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $day) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Back to the day
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Close <?= h(Schedule::dayName($day)) ?>?</h1>
            <p class="page__subtitle">Customers will not be able to book this day.</p>
        </div>
    </div>

    <div class="form-main">
        <form class="form-card" method="post" action="<?= h(Url::admin('bookings/calendar/close')) ?>" data-calendar-close-form>
            <?= Csrf::field() ?>
            <input type="hidden" name="day" value="<?= h($day) ?>">
            <div class="form-card__section">
                <?= panel_title('Close the day', 'day-closed') ?>
                <div class="field">
                    <label class="label" for="close-reason">Reason</label>
                    <input class="input" type="text" id="close-reason" name="reason" maxlength="255" autocomplete="off" placeholder="Smoke">
                    <p class="form-help">Only the admin shows it, beside the times it closes.</p>
                </div>
                <?php if ($affected !== []): ?>
                    <?= $affectedList($affected, true) ?>
                <?php else: ?>
                    <p class="form-help" data-calendar-close-nobody>Nobody is booked this day.</p>
                <?php endif; ?>
                <div class="form-actions form-actions--bare">
                    <button type="submit" class="btn btn--primary" data-calendar-close-confirm><?= icon('lock', 'icon icon--sm') ?>Close this day</button>
                    <a class="btn" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $day) ?>">Keep it open</a>
                </div>
            </div>
        </form>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
