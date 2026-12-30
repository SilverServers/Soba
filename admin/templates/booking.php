<?php

declare(strict_types=1);

use Cms\Bookings\Booking;
use Cms\Bookings\Schedule;
use Cms\Bookings\Terms;
use Cms\Models\Order;
use Cms\Site\Words;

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
$answers = json_decode((string) ($booking['answers'] ?? ''), true);
$answers = is_array($answers) ? $answers : [];
$terms   = (string) $booking['terms_version'] !== '' ? Terms::wordingOf('terms', (string) $booking['terms_version']) : null;
// THE SYSTEM DESCRIBING THE BOOKING'S OWN STATE, as an order's page does its own.
$said    = isset(Booking::STATUSES[$status]) ? Words::of('booking_said_' . $status) : '';
?>
<article class="post booking" data-booking="<?= $e($status) ?>">
    <h1 class="post-title"><?= $e((string) $booking['title']) ?></h1>

    <section class="shop-panel shop-panel--instructions" data-booking-state="<?= $e($status) ?>">
        <h2 class="shop-panel__title"><?= $e(Booking::statusLabel($status)) ?></h2>
        <p class="shop-instructions"><?= $e($said) ?></p>
        <?php if ($status === 'confirmed'): ?>
            <p class="booking__calendar"><a class="shop-btn shop-btn--quiet" href="<?= $e(Booking::pageUrl($booking) . '/calendar.ics') ?>" data-booking-calendar><?= Words::say('calendar_add') ?></a></p>
        <?php elseif ($status === 'pending' && $order !== null): ?>
            <p><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('order/' . (string) $order['order_key'])) ?>" data-booking-pay><?= Words::say('booking_pay') ?></a></p>
        <?php endif; ?>
    </section>

    <section class="shop-panel" data-booking-details>
        <dl class="booking__facts">
            <dt><?= Words::say('booking_when') ?></dt>
            <dd data-booking-when><?= $e(Schedule::dayName((string) $booking['day'])) ?>, <?= $e(Schedule::hoursName((string) $booking['starts_at'], (int) $booking['minutes'])) ?></dd>
            <dt><?= Words::say('book_people') ?></dt>
            <dd data-booking-party><?= $party ?></dd>
            <dt><?= Words::say('booking_by') ?></dt>
            <dd><?= $e((string) $booking['name']) ?></dd>
            <?php foreach ($answers as $answer): ?>
                <?php if (is_array($answer)): ?>
                    <dt><?= $e((string) ($answer['label'] ?? '')) ?></dt>
                    <dd><?= $e((string) ($answer['value'] ?? '')) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($order !== null): ?>
                <dt><?= Words::say('booking_order') ?></dt>
                <dd><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('order/' . (string) $order['order_key'])) ?>"><?= $e(Order::number($order)) ?></a></dd>
            <?php endif; ?>
        </dl>
        <?php if ($terms !== null): ?>
            <details class="book__terms" data-booking-terms>
                <summary><?= Words::say('booking_terms_agreed') ?></summary>
                <div class="book__terms-text"><?= nl2br($e($terms)) ?></div>
            </details>
        <?php endif; ?>
        <?php // THE DOCUMENTS SIGNED FOR IT, each its PDF (`Documents\Signing`). ?>
        <?php $signedCopies = \Cms\Documents\Signing::forBooking((int) $booking['id']); ?>
        <?php if ($signedCopies !== []): ?>
            <p class="shop-field__label"><?= Words::say('signed_copies') ?></p>
            <ul class="rent-docs" data-booking-documents>
                <?php foreach ($signedCopies as $copy): ?>
                    <li><a class="shop__link" href="<?= $e(Booking::pageUrl($booking) . '/documents/' . (int) $copy['id']) ?>"><?= $e((string) $copy['title']) ?> (PDF)</a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</article>
