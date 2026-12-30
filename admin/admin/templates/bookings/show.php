<?php

declare(strict_types=1);

use Cms\Bookings\Booking;
use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Models\Order;
use Cms\Security\Csrf;
use Cms\Ui\BookingStatus;
use Cms\Ui\OrderStatus;

/**
 * ONE BOOKING (`Controllers\Admin\BookingController::show()`), as the order
 * screen is drawn: what was booked, who by and what they answered, with its
 * history and staff's notes, in the main column; and in the aside what can be
 * done to it now, by where it stands (`Bookings\Staff`), and moving it or
 * changing its party. A change that breaks a rule is refused naming each one,
 * and the same button, now "… anyway", goes past exactly those.
 *
 * @var array<string, mixed>       $booking  from `Booking::find()`
 * @var list<array<string, mixed>> $history  newest first
 * @var array<string, mixed>|null  $order
 * @var array{text: string, refused: bool}|null $said
 * @var array<string, mixed>|null  $refused  a restore or a change refused: what, broken, token, typed
 * @var string                     $moveDay  the day the move form shows
 * @var list<array<string, mixed>> $moveTimes that day's times of its offering (`Staff::dayTimes()`)
 * @var string|null                $editUrl  its offering's edit screen
 */

$bid     = (int) $booking['id'];
$status  = (string) $booking['status'];
$party   = (int) $booking['party'];
$answers = json_decode((string) ($booking['answers'] ?? ''), true);
$answers = array_values(array_filter(is_array($answers) ? $answers : [], 'is_array'));
$base    = Url::admin('bookings/' . $bid);
$fromDay = (string) $booking['day'] <= Dates::today();
$arrived = $booking['arrived_at'] !== null;
$movable = in_array($status, ['requested', 'confirmed'], true);
$change  = $refused !== null && $refused['what'] === 'change' ? $refused : null;
$typedTime  = $change !== null ? (int) $change['typed']['time'] : (int) $booking['time_id'];
$typedParty = $change !== null ? (string) $change['typed']['party'] : (string) $party;
$anyway  = static fn (?array $r): string => $r !== null && $r['token'] !== ''
    ? '<input type="hidden" name="anyway" value="' . h((string) $r['token']) . '">' : '';

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Bookings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Booking #<?= $bid ?></h1>
            <p class="page__subtitle"><?= h((string) $booking['title']) ?> · <?= h(Staff::when($booking)) ?> · <?= h(Staff::people($party)) ?></p>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <?php if ($said['refused']): ?>
            <div class="alert alert--danger" data-booking-refused>
                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                <div class="alert__body"><p class="alert__title"><?= h($said['text']) ?></p></div>
            </div>
        <?php else: ?>
            <div class="flash flash--success" data-booking-said><?= h($said['text']) ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($refused !== null): ?>
        <?php // WHAT IT WOULD BREAK, each rule in words with its numbers, and
              // the same form's button below now goes past exactly these. ?>
        <div class="alert alert--danger" data-booking-broken>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= $refused['what'] === 'restore' ? 'Not restored' : 'Not saved' ?></p>
                <ul class="alert__text">
                    <?php foreach ($refused['broken'] as $rule): ?>
                        <li data-broken-rule="<?= h((string) $rule['code']) ?>"><?= h((string) $rule['text']) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <div class="panel__grid">
        <div class="form-main">
        <div class="form-card">

            <div class="form-card__section" data-booking-facts>
                <?= panel_title('Booking', 'booking') ?>
                <div class="kv-list">
                    <div class="kv-list__row">
                        <span class="kv-list__key">Offering</span>
                        <span class="kv-list__val">
                            <?php if ($editUrl !== null): ?>
                                <a class="link" href="<?= h($editUrl) ?>"><?= h((string) $booking['title']) ?></a>
                            <?php else: ?>
                                <?= h((string) $booking['title']) ?>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="kv-list__row">
                        <span class="kv-list__key">When</span>
                        <span class="kv-list__val" data-booking-when><?= h(Schedule::dayName((string) $booking['day'])) ?>, <?= h(Schedule::hoursName((string) $booking['starts_at'], (int) $booking['minutes'])) ?></span>
                    </div>
                    <div class="kv-list__row">
                        <span class="kv-list__key">People</span>
                        <span class="kv-list__val kv-list__val--num" data-booking-party><?= $party ?></span>
                    </div>
                    <?php if ($order !== null): ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Order</span>
                            <span class="kv-list__val" data-booking-order>
                                <a class="link" href="<?= h(Url::admin('orders/' . (int) $order['id'])) ?>"><?= h(Order::number($order)) ?></a>
                                <?= OrderStatus::render((string) $order['status']) ?>
                            </span>
                        </div>
                    <?php endif; ?>
                    <div class="kv-list__row">
                        <span class="kv-list__key">Booked</span>
                        <span class="kv-list__val"><?= h(Dates::stamp((string) $booking['created_at'])) ?><?= (string) $booking['created_by'] !== '' ? ' by ' . h((string) $booking['created_by']) : ', online' ?></span>
                    </div>
                    <?php $reminder = \Cms\Bookings\Reminders::statusFor($booking); ?>
                    <?php if ($reminder !== null): ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Reminder</span>
                            <span class="kv-list__val" data-booking-reminder><?= h($reminder) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ((string) $booking['terms_version'] !== ''): ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Cancellation terms</span>
                            <span class="kv-list__val">Agreed <?= h(Dates::stamp((string) $booking['terms_agreed_at'])) ?>, as they read on <?= h(substr((string) $booking['terms_version'], 0, 10)) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ((string) $booking['waiver_version'] !== ''): ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Waiver</span>
                            <span class="kv-list__val">Agreed <?= h(Dates::stamp((string) $booking['waiver_agreed_at'])) ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="kv-list__row">
                        <span class="kv-list__key">Its page</span>
                        <span class="kv-list__val"><a class="link" href="<?= h(Booking::pageUrl($booking)) ?>" target="_blank" rel="noopener" data-booking-page>The customer's page for this booking</a></span>
                    </div>
                </div>
            </div>

            <div class="form-card__section" data-booking-customer>
                <?= panel_title('Customer', 'customer') ?>
                <div class="kv-list">
                    <div class="kv-list__row">
                        <span class="kv-list__key">Name</span>
                        <span class="kv-list__val<?= trim((string) $booking['name']) === '' ? ' kv-list__val--muted' : '' ?>"><?= trim((string) $booking['name']) !== '' ? h((string) $booking['name']) : 'Not given' ?></span>
                    </div>
                    <?php if ((string) $booking['email'] !== ''): ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Email</span>
                            <span class="kv-list__val"><a class="link" href="mailto:<?= h((string) $booking['email']) ?>"><?= h((string) $booking['email']) ?></a></span>
                        </div>
                        <?php // EVERYTHING OF THEIRS, as a rental's and an order's
                              // screen open it: where what is kept about them is
                              // downloaded or erased. ?>
                        <div class="kv-list__row" data-booking-customer-page>
                            <span class="kv-list__key">All of theirs</span>
                            <span class="kv-list__val"><a class="link" href="<?= h(Url::admin('customers/' . \Cms\Commerce\Customers::key((string) $booking['email']))) ?>">Orders, rentals and bookings</a></span>
                        </div>
                    <?php endif; ?>
                    <?php if ((string) $booking['phone'] !== ''): ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Phone</span>
                            <span class="kv-list__val"><a class="link" href="tel:<?= h((string) $booking['phone']) ?>"><?= h((string) $booking['phone']) ?></a></span>
                        </div>
                    <?php endif; ?>
                </div>
                <?php $whoKey = (string) $booking['email'] !== '' ? (string) $booking['email'] : (string) $booking['phone']; ?>
                <?php if ($whoKey !== ''): ?>
                    <p><a class="link" href="<?= h(Url::admin('bookings') . '?' . http_build_query(['from' => '', 'q' => $whoKey])) ?>" data-booking-theirs>All their bookings</a></p>
                <?php endif; ?>
            </div>

            <?php if ($answers !== []): ?>
                <div class="form-card__section" data-booking-answers>
                    <?= panel_title('Answers', 'answers') ?>
                    <div class="kv-list">
                        <?php foreach ($answers as $answer): ?>
                            <div class="kv-list__row">
                                <span class="kv-list__key"><?= h((string) ($answer['label'] ?? '')) ?></span>
                                <span class="kv-list__val"><?= nl2br(h((string) ($answer['value'] ?? ''))) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php // ITS SIGNED COPIES (`Documents\Signing`), each opening its PDF. ?>
            <?php $signedCopies = \Cms\Documents\Signing::forBooking($bid); ?>
            <?php if ($signedCopies !== []): ?>
                <div class="form-card__section" data-booking-documents>
                    <?= panel_title('Documents', 'booking-documents') ?>
                    <div class="list list--bleed entry-list entry-list--read">
                        <?php foreach ($signedCopies as $copy): ?>
                            <div class="list__row" data-booking-signed="<?= (int) $copy['id'] ?>">
                                <div class="entry-list__main">
                                    <a class="list__row-link list__row-title" href="<?= h($base . '/documents/' . (int) $copy['id']) ?>"><?= h((string) $copy['title']) ?> (PDF)</a>
                                    <div class="list__row-sub">Signed by <?= h((string) $copy['name']) ?> at the checkout, version <?= h((string) $copy['version']) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="form-card__section" data-booking-history>
                <?= panel_title('History', 'history') ?>
                <form method="post" action="<?= h($base . '/note') ?>" class="order-note-form" data-booking-note-form>
                    <?= Csrf::field() ?>
                    <label class="label" for="booking-note">Add a note</label>
                    <textarea class="input" id="booking-note" name="note" rows="2" maxlength="2000"></textarea>
                    <div class="form-actions form-actions--bare">
                        <button type="submit" class="btn">Add note</button>
                    </div>
                </form>
                <ol class="order-notes">
                    <?php foreach ($history as $line): ?>
                        <li class="order-notes__item" data-booking-log="<?= h((string) $line['kind']) ?>">
                            <p class="order-notes__body"><?= nl2br(h((string) $line['body'])) ?></p>
                            <p class="order-notes__meta form-help">
                                <?= h(Dates::stamp((string) $line['created_at'])) ?>
                                <?php if ((string) $line['author'] !== ''): ?>
                                    · <?= h((string) $line['author']) ?>
                                <?php endif; ?>
                                <?php if ((string) $line['kind'] === 'note'): ?>
                                    · note
                                <?php endif; ?>
                            </p>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </div>
        </div>

        <div class="form-aside">
            <div class="form-card">
                <div class="form-card__section" data-booking-actions>
                    <?= panel_title('Status', 'booking-status') ?>
                    <p class="order-status-now" data-booking-status="<?= h($status) ?>"><?= BookingStatus::render($status) ?></p>
                    <?php if ($arrived): ?>
                        <p class="form-help" data-booking-arrived>Arrived <?= h(Dates::stamp((string) $booking['arrived_at'])) ?></p>
                    <?php endif; ?>

                    <?php if ($status === 'requested'): ?>
                        <form method="post" action="<?= h($base . '/confirm') ?>">
                            <?= Csrf::field() ?>
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn btn--primary" data-booking-confirm>Confirm</button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($status === 'confirmed' && $fromDay && !$arrived): ?>
                        <?php // FROM ITS DAY ON: the party came, or did not. ?>
                        <div class="form-actions form-actions--bare">
                            <form method="post" action="<?= h($base . '/mark') ?>" class="form-inline">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="what" value="arrived">
                                <button type="submit" class="btn btn--primary" data-booking-arrive>Arrived</button>
                            </form>
                            <form method="post" action="<?= h($base . '/mark') ?>" class="form-inline">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="what" value="no_show">
                                <button type="submit" class="btn" data-booking-no-show>No-show</button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($status === 'no_show' || ($status === 'confirmed' && $arrived)): ?>
                        <form method="post" action="<?= h($base . '/mark') ?>">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="what" value="undo">
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" data-booking-undo>Undo</button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($status === 'cancelled'): ?>
                        <?php $restoring = $refused !== null && $refused['what'] === 'restore' ? $refused : null; ?>
                        <form method="post" action="<?= h($base . '/restore') ?>">
                            <?= Csrf::field() ?>
                            <?= $anyway($restoring) ?>
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" data-booking-restore><?= $restoring !== null && $restoring['token'] !== '' ? 'Restore anyway' : 'Restore' ?></button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($status === 'requested' || $status === 'pending' || $status === 'confirmed'): ?>
                        <?php // DECLINE A REQUEST, CANCEL THE REST: either frees the
                              // place, asked first; the customer is told only when
                              // Email them is ticked. ?>
                        <?php $verb = $status === 'requested' ? 'Decline' : 'Cancel'; ?>
                        <form method="post" action="<?= h($base . '/' . strtolower($verb)) ?>"
                              data-confirm="<?= h($verb) ?> this booking?"
                              data-confirm-detail="Its place is freed.<?= $order !== null ? ' Its order is noted; money paid stays with the order until it is refunded there.' : '' ?>"
                              data-confirm-verb="<?= h($verb) ?>">
                            <?= Csrf::field() ?>
                            <?php if ((string) $booking['email'] !== ''): ?>
                                <label class="check-list__row" for="booking-tell">
                                    <input type="checkbox" id="booking-tell" name="tell" value="1" checked>
                                    <span>Email them</span>
                                </label>
                            <?php endif; ?>
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" data-booking-<?= strtolower($verb) ?>><?= h($verb) ?></button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($status === 'confirmed' && (string) $booking['email'] !== ''): ?>
                        <form method="post" action="<?= h($base . '/email') ?>">
                            <?= Csrf::field() ?>
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" data-booking-resend>Email the confirmation again</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if ($movable): ?>
                    <div class="form-card__section" data-booking-move>
                        <?= panel_title('Move or change', 'booking-move') ?>
                        <?php // THE DAY FIRST, by a GET of this screen, then that
                              // day's times of its offering, each with its places
                              // for this party, this booking left out. ?>
                        <form method="get" action="<?= h($base) ?>">
                            <label class="label" for="booking-move-day">Day</label>
                            <div class="form-actions form-actions--bare">
                                <input class="input" type="date" id="booking-move-day" name="day" value="<?= h($moveDay) ?>">
                                <button type="submit" class="btn">Show its times</button>
                            </div>
                        </form>
                        <form method="post" action="<?= h($base . '/change') ?>" data-booking-change>
                            <?= Csrf::field() ?>
                            <?= $anyway($change) ?>
                            <input type="hidden" name="day" value="<?= h($moveDay) ?>">
                            <?php if ($moveTimes === []): ?>
                                <p class="form-help" data-booking-move-none><?= h((string) $booking['title']) ?> has no time on <?= h(Schedule::dayName($moveDay)) ?>.</p>
                            <?php else: ?>
                                <div class="field">
                                <div class="check-list" role="radiogroup" aria-label="Time">
                                    <?php foreach ($moveTimes as $t): ?>
                                        <label class="check-list__row check-list__row--stacked">
                                            <input type="radio" name="time" value="<?= (int) $t['id'] ?>"<?= $typedTime === (int) $t['id'] ? ' checked' : '' ?>>
                                            <span class="check-list__body">
                                                <span class="check-list__name"><?= h(Schedule::timeName((string) $t['starts_at'])) ?><?= (int) $t['id'] === (int) $booking['time_id'] ? ', its time now' : '' ?></span>
                                                <span class="check-list__note"><?= h($t['status'] === \Cms\Bookings\Request::STATUS ? 'As asked for' : ($t['status'] !== 'open' ? 'Closed' . (trim((string) $t['note']) !== '' ? ': ' . trim((string) $t['note']) : '') : ($t['started'] ? 'Started' : ($t['left'] > 0 ? $t['left'] . ' left' : 'Full')))) ?></span>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                </div>
                            <?php endif; ?>
                            <?php if (\Cms\Bookings\Request::partOf((string) $booking['starts_at']) !== null): ?>
                                <?php // A REQUEST IS GIVEN A TIME by adding one for it, on the schedule. ?>
                                <p class="form-help"><a class="link" href="<?= h(Url::admin('bookings/schedule') . '?' . http_build_query(['offering' => (int) $booking['offering_id'], 'day' => $moveDay]) . '#one-off') ?>" data-booking-add-time>Add a one-off time</a> for <?= h((string) $booking['title']) ?> on <?= h(Schedule::dayName($moveDay)) ?> to give it one.</p>
                            <?php endif; ?>
                            <div class="field">
                                <label class="label" for="booking-party">People</label>
                                <input class="input input--count" type="number" id="booking-party" name="party" min="1" max="<?= Staff::MOST_PARTY ?>" value="<?= h($typedParty) ?>">
                            </div>
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" data-booking-save-change><?= $change !== null && $change['token'] !== '' ? 'Save anyway' : 'Save' ?></button>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
