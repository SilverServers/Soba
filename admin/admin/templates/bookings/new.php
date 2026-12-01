<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A BOOKING STAFF MAKE (`Controllers\Admin\BookingController::create()`): a
 * day, then its times of every offering, each with the people booked on it
 * and the places left, or Another time, a one-off added on the spot; then the
 * party and who it is for, confirmed or requested. Booked through the same
 * engine as the site's Book form (`Bookings\Staff::book()`): one that breaks a
 * rule is refused naming each one, and Book anyway goes past exactly those.
 *
 * ONE CARD, THREE FORMS: the day is asked by a GET, and Another time adds a
 * one-off; their controls sit where they are read and join their own forms by
 * `form=`, since HTML has no nested forms.
 *
 * @var string                     $day
 * @var array<string, string>      $typed
 * @var array<string, string>      $errors  field => why
 * @var array<string, mixed>|null  $refused `Staff::book()`'s, when it broke a rule
 * @var array<string, mixed>|null  $other   Another time refused: typed, error
 * @var list<array<string, mixed>> $times   `Staff::dayTimes()`
 * @var list<array<string, mixed>> $offerings the offerings with times
 */

$anyway    = $refused !== null && (string) $refused['token'] !== '';
$otherOpen = $other !== null;
$otherT    = $other['typed'] ?? ['offering_id' => '', 'at' => ''];

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Bookings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">New booking</h1>
        </div>
    </div>

    <?php if ($other !== null): ?>
        <div class="alert alert--danger" data-booking-other-error>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">The time was not added</p>
                <p class="alert__text"><?= h((string) $other['error']) ?></p>
            </div>
        </div>
    <?php elseif ($refused !== null): ?>
        <div class="alert alert--danger" data-booking-broken>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not booked</p>
                <ul class="alert__text">
                    <?php foreach ($refused['broken'] as $rule): ?>
                        <li data-broken-rule="<?= h((string) $rule['code']) ?>"><?= h((string) $rule['text']) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php elseif ($errors !== []): ?>
        <div class="alert alert--danger" data-booking-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not booked</p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <div class="form-main">
        <form class="form-card" method="post" action="<?= h(Url::admin('bookings/new')) ?>" id="booking-new" data-booking-new>
            <?= Csrf::field() ?>
            <input type="hidden" name="day" value="<?= h($day) ?>">
            <?= $anyway ? '<input type="hidden" name="anyway" value="' . h((string) $refused['token']) . '">' : '' ?>

            <div class="form-card__section">
                <?= panel_title('Day', 'booking-day') ?>
                <div class="form-actions form-actions--bare">
                    <input class="input" type="date" id="booking-new-day" name="day" value="<?= h($day) ?>" form="booking-day" aria-label="Day">
                    <button type="submit" class="btn" form="booking-day" data-booking-new-day>Show its times</button>
                </div>
            </div>

            <div class="form-card__section" data-booking-new-times>
                <?= panel_title('Time', 'booking-time') ?>
                <?php if ($times === []): ?>
                    <p class="form-help" data-booking-new-none>Nothing has a time on <?= h(Schedule::dayName($day)) ?>.</p>
                <?php else: ?>
                    <div class="field">
                    <div class="check-list" role="radiogroup" aria-label="Time">
                        <?php foreach ($times as $t): ?>
                            <label class="check-list__row check-list__row--stacked" data-booking-new-time="<?= (int) $t['id'] ?>">
                                <input type="radio" name="time" value="<?= (int) $t['id'] ?>"<?= (int) $typed['time'] === (int) $t['id'] ? ' checked' : '' ?>>
                                <span class="check-list__body">
                                    <span class="check-list__name"><?= h(Schedule::timeName((string) $t['starts_at'])) ?> · <?= h((string) $t['title']) ?></span>
                                    <span class="check-list__note"><?= h(implode(' · ', array_filter([
                                        (int) $t['booked'] > 0 ? (int) $t['booked'] . ' booked' : '',
                                        $t['status'] !== 'open' ? 'Closed' . (trim((string) $t['note']) !== '' ? ': ' . trim((string) $t['note']) : '')
                                            : ($t['started'] ? 'Started' : ((int) $t['left'] > 0 ? (int) $t['left'] . ' left' : 'Full')),
                                    ]))) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    </div>
                <?php endif; ?>

                <?php if ($offerings !== []): ?>
                    <?php // ANOTHER TIME: a one-off of an offering on this day,
                          // which counts as every time does. Its controls join
                          // their own form by `form=`. ?>
                    <details class="fold" data-booking-other<?= $otherOpen ? ' open' : '' ?>>
                        <summary class="fold__head">
                            Another time
                            <?= icon('angle-down', 'fold__caret icon icon--sm') ?>
                        </summary>
                        <div class="fold__body">
                            <div class="form-grid form-grid--12">
                                <div class="field field--half">
                                    <label class="label" for="booking-other-offering">Offering</label>
                                    <select class="select" id="booking-other-offering" name="offering_id" form="booking-another-time" required>
                                        <option value="">Choose…</option>
                                        <?php foreach ($offerings as $o): ?>
                                            <option value="<?= (int) $o['id'] ?>"<?= (string) $otherT['offering_id'] === (string) $o['id'] ? ' selected' : '' ?>><?= h((string) $o['title']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="field field--half">
                                    <label class="label" for="booking-other-at">Starts</label>
                                    <input class="input" type="time" id="booking-other-at" name="at" form="booking-another-time" required value="<?= h((string) $otherT['at']) ?>">
                                </div>
                            </div>
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" form="booking-another-time" data-booking-other-add>Add the time</button>
                            </div>
                        </div>
                    </details>
                <?php endif; ?>
            </div>

            <div class="form-card__section">
                <?= panel_title('Who', 'customer') ?>
                <div class="form-grid form-grid--12">
                    <div class="field field--half">
                        <label class="label" for="booking-new-party">People</label>
                        <input class="input input--count" type="number" id="booking-new-party" name="party" min="1" max="<?= Staff::MOST_PARTY ?>" required value="<?= h($typed['party']) ?>">
                    </div>
                    <div class="field field--half">
                        <label class="label" for="booking-new-name">Name</label>
                        <input class="input" type="text" id="booking-new-name" name="name" maxlength="120" required autocomplete="off" value="<?= h($typed['name']) ?>">
                    </div>
                    <div class="field field--half">
                        <label class="label" for="booking-new-email">Email</label>
                        <input class="input" type="email" id="booking-new-email" name="email" maxlength="190" autocomplete="off" value="<?= h($typed['email']) ?>">
                    </div>
                    <div class="field field--half">
                        <label class="label" for="booking-new-phone">Phone</label>
                        <input class="input" type="tel" id="booking-new-phone" name="phone" maxlength="40" autocomplete="off" value="<?= h($typed['phone']) ?>">
                    </div>
                </div>
            </div>

            <div class="form-card__section">
                <?= panel_title('Booked as', 'booking-status') ?>
                <div class="check-list">
                    <label class="check-list__row">
                        <input type="radio" name="status" value="confirmed"<?= $typed['status'] === 'confirmed' ? ' checked' : '' ?>>
                        <span>Confirmed</span>
                    </label>
                    <label class="check-list__row">
                        <input type="radio" name="status" value="requested"<?= $typed['status'] === 'requested' ? ' checked' : '' ?>>
                        <span>Requested, to confirm later</span>
                    </label>
                </div>
                <label class="check-list__row" for="booking-new-tell">
                    <input type="checkbox" id="booking-new-tell" name="tell" value="1"<?= $typed['tell'] === '1' ? ' checked' : '' ?>>
                    <span>Email them that it is confirmed</span>
                </label>
                <div class="form-actions form-actions--bare">
                    <button type="submit" class="btn btn--primary" data-booking-book><?= $anyway ? 'Book anyway' : 'Book' ?></button>
                </div>
            </div>
        </form>

        <form id="booking-day" method="get" action="<?= h(Url::admin('bookings/new')) ?>"></form>
        <form id="booking-another-time" method="post" action="<?= h(Url::admin('bookings/new/time')) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="day" value="<?= h($day) ?>">
        </form>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
