<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * ONE START TIME ON ONE DAY (Bookings → Calendar, from a time's heading):
 * how many groups can start then that day alone (`Schedule::groupsOn()`), a
 * message to everyone booked then, and closing it that day, or reopening it.
 *
 * @var string                     $day
 * @var array<string, mixed>       $slot  the time, as `Bookings\Board::day()` has it
 * @var array<string, mixed>       $plan  the day's plan
 * @var array<string, string>|null $refused the groups typed, and why they were refused
 */

$label  = (string) $slot['label'];
$usual  = (int) ($plan['times'][$slot['starts_at']] ?? $slot['at_once']);
$booked = count(array_filter($slot['bookings'], static fn (array $b): bool => (string) $b['status'] !== 'no_show'));
$back   = Url::admin('bookings/calendar') . '?day=' . $day;

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h($back) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Back to the day
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($label) ?> on <?= h(Schedule::dayName($day)) ?></h1>
            <?php if ($slot['closed']): ?>
                <p class="page__subtitle" data-calendar-time-closed>Closed<?= (string) $slot['reason'] !== '' && (string) $slot['reason'] !== Schedule::CLOSED ? ': ' . h((string) $slot['reason']) : '' ?></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($refused !== null): ?>
        <div class="alert alert--danger" data-calendar-time-refused>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body"><p class="alert__title">Not saved</p><p class="alert__text"><?= h($refused['error']) ?></p></div>
        </div>
    <?php endif; ?>

    <div class="form-main">
        <div class="form-card">
            <form class="form-card__section" method="post" action="<?= h(Url::admin('bookings/calendar/time')) ?>" data-calendar-groups-form>
                <?= panel_title('Groups at once', 'booking-groups') ?>
                <?= Csrf::field() ?>
                <input type="hidden" name="day" value="<?= h($day) ?>">
                <input type="hidden" name="time" value="<?= h((string) $slot['starts_at']) ?>">
                <input type="hidden" name="do" value="groups">
                <div class="field">
                    <label class="label" for="time-groups">Groups that can start at <?= h($label) ?> this day</label>
                    <input class="input input--count" type="number" id="time-groups" name="groups" min="1" max="<?= Schedule::MOST_AT_ONCE ?>" value="<?= h((string) ($refused['groups'] ?? $usual)) ?>">
                    <p class="form-help">Only this day changes<?= $booked === 1 ? '; the booking already on it keeps its place' : ($booked > 1 ? '; the ' . $booked . ' already booked keep their places' : '') ?>.</p>
                </div>
                <div class="form-actions form-actions--bare">
                    <button type="submit" class="btn btn--primary" data-calendar-groups-save>Save</button>
                </div>
            </form>

            <?php if ($booked > 0): ?>
                <div class="form-card__section">
                    <?= panel_title('Email everyone booked then', 'customer-mail') ?>
                    <p class="form-help">The weather, a late start or a change of plan: one message to every booking at <?= h($label) ?>, with the choice to cancel them.</p>
                    <div class="form-actions form-actions--bare">
                        <a class="btn" href="<?= h(Url::admin('bookings/calendar/email') . '?' . http_build_query(['day' => $day, 'time' => $slot['starts_at']])) ?>" data-calendar-time-email>
                            <?= icon('paper-plane', 'icon icon--sm') ?>Email them
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($slot['closed_here']): ?>
                <form class="form-card__section" method="post" action="<?= h(Url::admin('bookings/calendar/reopen')) ?>">
                    <?= panel_title('Reopen it', 'day-closed') ?>
                    <?= Csrf::field() ?>
                    <input type="hidden" name="day" value="<?= h($day) ?>">
                    <input type="hidden" name="time" value="<?= h((string) $slot['starts_at']) ?>">
                    <div class="form-actions form-actions--bare">
                        <button type="submit" class="btn" data-calendar-time-reopen>Reopen <?= h($label) ?> this day</button>
                    </div>
                </form>
            <?php elseif (!$slot['closed']): ?>
                <form class="form-card__section" method="post" action="<?= h(Url::admin('bookings/calendar/time')) ?>" data-calendar-time-close-form>
                    <?= panel_title('Close it', 'day-closed') ?>
                    <?= Csrf::field() ?>
                    <input type="hidden" name="day" value="<?= h($day) ?>">
                    <input type="hidden" name="time" value="<?= h((string) $slot['starts_at']) ?>">
                    <input type="hidden" name="do" value="close">
                    <div class="field">
                        <label class="label" for="time-reason">Reason</label>
                        <input class="input" type="text" id="time-reason" name="reason" maxlength="255" autocomplete="off" placeholder="Guide away">
                        <p class="form-help"><?= $booked > 0 ? 'The ' . ($booked === 1 ? 'booking' : $booked . ' bookings') . ' already on it keep their places.' : 'Nobody is booked at this time.' ?></p>
                    </div>
                    <div class="form-actions form-actions--bare">
                        <button type="submit" class="btn" data-calendar-time-close><?= icon('lock', 'icon icon--sm') ?>Close <?= h($label) ?> this day</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
