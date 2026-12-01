<?php

declare(strict_types=1);

use Cms\Bookings\Message;
use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * EMAIL EVERYONE (Bookings → Calendar): one message to everyone booked on a
 * day, or at one time of it (`Bookings\Message`), for the weather, a late
 * start or a change of plan. Everyone is ticked to begin with; someone with
 * no email address is named, to telephone. Also cancel their bookings, and a
 * time nobody is left on closes that day.
 *
 * @var string                     $day
 * @var string|null                $time
 * @var list<array<string, mixed>> $people `Bookings\Board::people()`
 * @var array<string, mixed>|null  $typed  the form as sent, refused: ids, subject, message, cancel, errors
 */

$dayName = Schedule::dayName($day);
$label   = $time !== null ? Schedule::timeName($time) : null;
$ids     = $typed !== null ? array_map('intval', (array) $typed['ids']) : array_map(static fn (array $b): int => (int) $b['id'], $people);
$subject = (string) ($typed['subject'] ?? ('About your booking on ' . $dayName . ($label !== null ? ' at ' . $label : '')));
$message = (string) ($typed['message'] ?? "Hi {first name},\n\n");
$n       = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $day) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?><?= h($dayName) ?>
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= $label !== null ? 'Email everyone booked at ' . h($label) : 'Email everyone booked' ?></h1>
            <p class="page__subtitle"><?= h($dayName) ?>. For the weather, a late start or a change of plan.</p>
        </div>
    </div>

    <?php if (!empty($typed['errors'])): ?>
        <div class="alert alert--danger" data-email-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not sent</p>
                <ul class="alert__text">
                    <?php foreach ((array) $typed['errors'] as $error): ?>
                        <li><?= h((string) $error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <div class="form-main">
        <?php if ($people === []): ?>
            <div class="form-card">
                <div class="form-card__section" data-email-nobody>
                    <p class="form-help">Nobody is booked <?= $label !== null ? 'at ' . h($label) . ' ' : '' ?>on <?= h($dayName) ?>.</p>
                </div>
            </div>
        <?php else: ?>
            <form class="form-card" method="post" action="<?= h(Url::admin('bookings/calendar/email')) ?>" data-calendar-email-form
                  data-confirm="Send this email to the people ticked?"
                  data-confirm-detail="Each gets their own copy now. Bookings are cancelled only when Also cancel is ticked."
                  data-confirm-verb="Send">
                <?= Csrf::field() ?>
                <input type="hidden" name="day" value="<?= h($day) ?>">
                <?php if ($time !== null): ?><input type="hidden" name="time" value="<?= h($time) ?>"><?php endif; ?>

                <div class="form-card__section">
                    <?= panel_title('To', 'customer') ?>
                    <div class="check-list" data-email-people>
                        <?php foreach ($people as $b): ?>
                            <?php $email = trim((string) $b['email']); ?>
                            <label class="check-list__row check-list__row--stacked">
                                <input type="checkbox" name="ids[]" value="<?= (int) $b['id'] ?>"<?= $email !== '' && in_array((int) $b['id'], $ids, true) ? ' checked' : '' ?><?= $email === '' ? ' disabled' : '' ?>>
                                <span class="check-list__body">
                                    <span class="check-list__name"><?= h(trim((string) $b['name']) !== '' ? (string) $b['name'] : 'Booking #' . (int) $b['id']) ?> · <?= h(Staff::people((int) $b['party'])) ?></span>
                                    <span class="check-list__note"><?= h(implode(' · ', array_filter([
                                        $email !== '' ? $email : 'No email address: telephone ' . ((string) $b['phone'] !== '' ? (string) $b['phone'] : 'them'),
                                        Schedule::timeName((string) $b['starts_at']) . ' ' . (string) $b['title'],
                                        (string) $b['status'] !== 'confirmed' ? 'not confirmed yet' : '',
                                    ]))) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($label !== null): ?>
                        <p class="form-help"><a class="link" href="<?= h(Url::admin('bookings/calendar/email') . '?day=' . $day) ?>">Everyone booked that day</a> instead.</p>
                    <?php endif; ?>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Message', 'customer-mail') ?>
                    <div class="field">
                        <label class="label" for="email-subject">Subject</label>
                        <input class="input" type="text" id="email-subject" name="subject" maxlength="<?= Message::MOST_SUBJECT ?>" required value="<?= h($subject) ?>">
                    </div>
                    <div class="field">
                        <label class="label" for="email-message">Message</label>
                        <textarea class="input" id="email-message" name="message" rows="8" maxlength="<?= Message::MOST_TEXT ?>" required><?= h($message) ?></textarea>
                        <p class="form-help"><?= h(implode(', ', array_slice(Message::WORDS, 0, -1)) . ' and ' . Message::WORDS[count(Message::WORDS) - 1]) ?> are filled in for each person. Each gets their own copy, signed with the site's name, and replies come to the site's address.</p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Cancel them too', 'day-closed') ?>
                    <label class="check-list__row" for="email-cancel">
                        <input type="checkbox" id="email-cancel" name="cancel" value="1"<?= !empty($typed['cancel']) ? ' checked' : '' ?>>
                        <span>Also cancel their bookings</span>
                    </label>
                    <p class="form-help">For the weather or a closure. They get this email instead of the usual one; a booking whose email did not go stays as it is. A time nobody is left on closes that day, so nobody else books it, and anyone whose order is paid is named, to refund on their order.</p>
                    <div class="form-actions form-actions--bare">
                        <button type="submit" class="btn btn--primary" data-email-send><?= icon('paper-plane', 'icon icon--sm') ?>Send</button>
                        <a class="btn" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $day) ?>">Cancel</a>
                    </div>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
