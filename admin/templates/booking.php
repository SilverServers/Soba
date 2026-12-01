<?php

declare(strict_types=1);

use Cms\Bookings\Booking;
use Cms\Bookings\Schedule;
use Cms\Bookings\Terms;
use Cms\Models\Order;

/**
 * A BOOKING'S OWN PAGE (`Controllers\Public\BookingController`): what was
 * booked and when, for how many, worded by where it stands; the answers the
 * party gave; the terms as they read when they were agreed to (`Bookings\
 * Terms::wordingOf()`), not as they read now; and once it is confirmed, a
 * file for their calendar. A theme draws its own by copying this file.
 *
 * @var array<string, mixed>      $booking from `Booking::find()`
 * @var array<string, mixed>|null $order   its order, when it has one
 */

$e       = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$status  = (string) $booking['status'];
$party   = (int) $booking['party'];
$start   = new DateTimeImmutable((string) $booking['day'] . ' ' . (string) $booking['starts_at']);
$end     = $start->modify('+' . max(1, (int) $booking['minutes']) . ' minutes');
$answers = json_decode((string) ($booking['answers'] ?? ''), true);
$answers = is_array($answers) ? $answers : [];
$terms   = (string) $booking['terms_version'] !== '' ? Terms::wordingOf('terms', (string) $booking['terms_version']) : null;
// THE SYSTEM DESCRIBING THE BOOKING'S OWN STATE, as an order's page does its own.
$said    = [
    'pending'   => 'Your place is held while you pay.', // audit-ok: the booking's own state
    'requested' => 'We have your booking and will confirm it.', // audit-ok: the booking's own state
    'confirmed' => 'Your booking is confirmed.', // audit-ok: the booking's own state
    'cancelled' => 'This booking was cancelled.', // audit-ok: the booking's own state
    'refunded'  => 'This booking was cancelled and refunded.', // audit-ok: the booking's own state
    'no_show'   => 'This booking was marked as missed.', // audit-ok: the booking's own state
][$status] ?? '';
?>
<article class="post booking" data-booking="<?= $e($status) ?>">
    <h1 class="post-title"><?= $e((string) $booking['title']) ?></h1>

    <section class="shop-panel shop-panel--instructions" data-booking-state="<?= $e($status) ?>">
        <h2 class="shop-panel__title"><?= $e(Booking::STATUSES[$status] ?? $status) ?></h2>
        <p class="shop-instructions"><?= $e($said) ?></p><?php /* audit-ok: the system describing the booking's own state */ ?>
        <?php if ($status === 'confirmed'): ?>
            <p class="booking__calendar"><a class="shop-btn shop-btn--quiet" href="<?= $e(Booking::pageUrl($booking) . '/calendar.ics') ?>" data-booking-calendar>Add to calendar</a></p><?php /* audit-ok: a link naming the file it gives */ ?>
        <?php elseif ($status === 'pending' && $order !== null): ?>
            <p><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('order/' . (string) $order['order_key'])) ?>" data-booking-pay>Pay for it on its order's page</a></p><?php /* audit-ok: a link to the order it is paid with */ ?>
        <?php endif; ?>
    </section>

    <section class="shop-panel" data-booking-details>
        <dl class="booking__facts">
            <dt>When</dt><?php /* audit-ok: a label over the booking's own value */ ?>
            <dd data-booking-when><?= $e(Schedule::dayName((string) $booking['day'])) ?>, <?= $e(Schedule::timeName($start->format('H:i:s'))) ?> to <?= $e(Schedule::timeName($end->format('H:i:s'))) ?></dd>
            <dt>People</dt><?php /* audit-ok: a label over the booking's own value */ ?>
            <dd data-booking-party><?= $party ?></dd>
            <dt>Booked by</dt><?php /* audit-ok: a label over the booking's own value */ ?>
            <dd><?= $e((string) $booking['name']) ?></dd>
            <?php foreach ($answers as $answer): ?>
                <?php if (is_array($answer)): ?>
                    <dt><?= $e((string) ($answer['label'] ?? '')) ?></dt>
                    <dd><?= $e((string) ($answer['value'] ?? '')) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($order !== null): ?>
                <dt>Order</dt><?php /* audit-ok: a label over the booking's own value */ ?>
                <dd><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('order/' . (string) $order['order_key'])) ?>"><?= $e(Order::number($order)) ?></a></dd>
            <?php endif; ?>
        </dl>
        <?php if ($terms !== null): ?>
            <details class="book__terms" data-booking-terms>
                <summary>The cancellation terms you agreed to</summary><?php /* audit-ok: the name of the terms this booking keeps by version */ ?>
                <div class="book__terms-text"><?= nl2br($e($terms)) ?></div>
            </details>
        <?php endif; ?>
    </section>
</article>
