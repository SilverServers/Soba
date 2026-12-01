<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A REQUEST, FROM THE EMAIL STAFF WERE SENT (`Controllers\Public\
 * BookingActController`): a page of its own, as the admin's signed-out pages
 * are, asking Confirm or Decline it, with Email them for a decline; then what
 * was done. The booking is shown only to a link that works: one that no
 * longer does says so, with its screen in the admin, which asks for a sign-in.
 *
 * @var string                              $token
 * @var array{id: int, action: string}|null $may    what the link may do
 * @var array<string, mixed>|null           $result what pressing it did, or a stale press
 * @var array<string, mixed>|null           $booking
 * @var int                                 $id
 */

$site      = \Cms\SEO\Head::globalTokens()['site_name'];
$confirm   = ($may['action'] ?? '') === 'confirm';
$state     = $may !== null ? (string) $may['action'] : ($result !== null ? (!empty($result['done']) ? 'done' : 'refused') : 'dead');
$pageTitle = ($may !== null ? ($confirm ? 'Confirm' : 'Decline') . ' a booking request' : 'A booking request') . ' · ' . $site;
$hasRail   = false;
$user      = null;
$shown     = $booking !== null && ($may !== null || !empty($result['done']));

require ROOT_PATH . '/admin/templates/partials/head.php';
?>
<body>
<main class="auth">
    <div class="auth__inner">
        <div class="auth__brand"><?= h($site) ?></div>

        <div class="form-card" data-booking-act="<?= h($state) ?>">
          <div class="form-card__section">
            <?php if ($may !== null): ?>
                <?= panel_title($confirm ? 'Confirm this request?' : 'Decline this request?', 'booking-status') ?>
                <?php if ($result !== null): ?>
                    <p class="form-help"><?= h((string) $result['text']) ?></p>
                <?php endif; ?>
            <?php elseif ($result !== null): ?>
                <?= panel_title((string) $result['text'], 'booking-status') ?>
            <?php else: ?>
                <?= panel_title('This link no longer works', 'booking-status') ?>
                <p class="form-help">The booking has changed since the email was sent, or 72 hours have passed. Its screen in the admin says where it stands.</p>
            <?php endif; ?>

            <?php if ($shown): ?>
                <?php $start = new DateTimeImmutable((string) $booking['day'] . ' ' . (string) $booking['starts_at']); ?>
                <div class="kv-list" data-booking-act-details>
                    <div class="kv-list__row"><span class="kv-list__key">Booking</span><span class="kv-list__val"><?= h((string) $booking['title']) ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">When</span><span class="kv-list__val"><?= h(Schedule::dayName((string) $booking['day']) . ', ' . Schedule::timeName($start->format('H:i:s'))) ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">People</span><span class="kv-list__val"><?= h(Staff::people((int) $booking['party'])) ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">Name</span><span class="kv-list__val"><?= h((string) $booking['name']) ?></span></div>
                    <?php if ((string) $booking['phone'] !== ''): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Phone</span><span class="kv-list__val"><a class="link" href="tel:<?= h((string) $booking['phone']) ?>"><?= h((string) $booking['phone']) ?></a></span></div>
                    <?php endif; ?>
                    <?php if ((string) $booking['email'] !== ''): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Email</span><span class="kv-list__val"><?= h((string) $booking['email']) ?></span></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($may !== null): ?>
                <form method="post" action="<?= h(Url::page('booking/act/' . $token)) ?>" data-booking-act-form>
                    <?= Csrf::field() ?>
                    <?php if (!$confirm && $booking !== null && (string) $booking['email'] !== ''): ?>
                        <label class="check-list__row" for="act-tell">
                            <input type="checkbox" id="act-tell" name="tell" value="1" checked>
                            <span>Email them that it is declined</span>
                        </label>
                    <?php endif; ?>
                    <div class="form-actions form-actions--bare">
                        <button class="btn btn--primary" type="submit" data-booking-act-go><?= $confirm ? 'Confirm it' : 'Decline it' ?></button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($id > 0): ?>
                <p><a class="link" href="<?= h(Url::admin('bookings/' . $id)) ?>" data-booking-act-admin>Open it in the admin</a></p>
            <?php endif; ?>
          </div>
        </div>
    </div>
</main>
</body>
</html>
