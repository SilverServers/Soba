<?php

declare(strict_types=1);

use Cms\Helpers\Url;

/**
 * THE CALENDAR'S HEAD, the day's and the week's: what is shown and when it
 * is, the one before and after it, a day to go to under it, and the views
 * (Day, Week, and List, which is Bookings → Bookings from that day on).
 *
 * @var string $view  'day' or 'week'
 * @var string $day   the day shown, or in the week shown
 * @var string $title
 * @var string $sub
 * @var string $prev  the day before, or a day of the week before
 * @var string $next
 */

$base = Url::admin($view === 'week' ? 'bookings/calendar/week' : 'bookings/calendar');
?>
<div class="page__header">
    <div class="page__header-main">
        <h1 class="page__title" data-calendar-title><?= h($title) ?></h1>
        <p class="page__subtitle"><?= h($sub) ?></p>
        <form method="get" action="<?= h($base) ?>" data-calendar-go>
            <div class="form-actions form-actions--bare">
                <input class="input" type="date" name="day" value="<?= h($day) ?>" aria-label="Go to a day">
                <button type="submit" class="btn">Go</button>
            </div>
        </form>
    </div>
    <div class="page__header-actions">
        <a class="btn" href="<?= h($base . '?day=' . $prev) ?>" data-calendar-prev>
            <?= icon('angle-left', 'icon icon--sm') ?><?= $view === 'week' ? 'Week before' : 'Day before' ?>
        </a>
        <a class="btn" href="<?= h($base . '?day=' . $next) ?>" data-calendar-next>
            <?= $view === 'week' ? 'Week after' : 'Day after' ?><?= icon('angle-right', 'icon icon--sm') ?>
        </a>
    </div>
</div>

<div class="tabs" data-calendar-views>
    <?php foreach (['day' => ['Day', Url::admin('bookings/calendar') . '?day=' . $day], 'week' => ['Week', Url::admin('bookings/calendar/week') . '?day=' . $day],
                    'list' => ['List', Url::admin('bookings') . '?from=' . $day]] as $key => [$label, $href]): ?>
        <a class="tabs__tab<?= $view === $key ? ' is-active' : '' ?>"<?= $view === $key ? ' aria-current="page"' : '' ?> href="<?= h($href) ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
</div>
