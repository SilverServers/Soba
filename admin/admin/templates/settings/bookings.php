<?php

declare(strict_types=1);

use Cms\Bookings\Availability;
use Cms\Bookings\Reminders;
use Cms\Bookings\Schedule;
use Cms\ContentType\FieldRenderer;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * SETTINGS → BOOKINGS (`Controllers\Admin\BookingSettingsController`): how
 * bookings fill a time and how many people can be out at once, when booking
 * online closes and how long a place is held while it is paid for, what a
 * customer agrees to as they book (the cancellation terms and the waiver), and
 * the emails bookings send on their own: where requests go, the reminder
 * before and the thank-you after, each switched off by its own choice.
 *
 * @var array<string, mixed>                       $form   as stored, or as typed
 * @var array<string, string>                      $errors field => message
 * @var bool                                       $saved
 * @var array{wording: string, version: string}    $terms  as stored
 * @var array<string, mixed>|null                  $waiver as stored
 */

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('settings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Settings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Bookings</h1>
        </div>
    </div>

    <?php if ($saved): ?>
        <div class="flashes"><div class="flash flash--success" data-booking-settings-saved>Booking settings saved.</div></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-booking-settings-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $field => $error): ?>
                        <li data-booking-settings-error="<?= h($field) ?>"><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('settings/bookings')) ?>" data-booking-settings>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Groups', 'booking-groups') ?>
                    <div class="field">
                        <div class="check-list" data-booking-mode>
                            <?php foreach (Availability::MODES as $key => $words): ?>
                                <label class="check-list__row">
                                    <input type="radio" name="mode" value="<?= h($key) ?>"<?= $form['mode'] === $key ? ' checked' : '' ?>>
                                    <span><?= h($words) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-booking-gap">Gap after a group</label>
                            <input class="input" type="number" id="f-booking-gap" name="gap" min="0" max="<?= Availability::MOST_GAP ?>" value="<?= h((string) $form['gap']) ?>">
                            <p class="form-help">Minutes the people and kit with a group are still out after it ends.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-booking-pool">People out at once</label>
                            <input class="input" type="number" id="f-booking-pool" name="pool" min="0" value="<?= h((string) $form['pool']) ?>">
                            <p class="form-help">Across every offering. 0 is no limit.</p>
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Booking online', 'booking-online') ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-booking-closes">Closes</label>
                            <select class="select" id="f-booking-closes" name="closes">
                                <?php foreach (Availability::CLOSES as $minutes => $words): ?>
                                    <option value="<?= $minutes ?>"<?= (string) $form['closes'] === (string) $minutes ? ' selected' : '' ?>><?= h($words) ?> it starts</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-booking-hold">A place is held while it is paid for</label>
                            <input class="input" type="number" id="f-booking-hold" name="hold" min="<?= Availability::LEAST_HOLD ?>" max="1440" value="<?= h((string) $form['hold']) ?>">
                            <p class="form-help">Minutes, <?= Availability::LEAST_HOLD ?> at least: then the place is let go.</p>
                        </div>
                    </div>
                </div>

                <?php // THE TERMS ARE A WRITING SURFACE, so their section is the well;
                      // the waiver's picker has its own, on the card, as Branding's are. ?>
                <div class="form-card__section">
                    <?= panel_title('Cancellation terms', 'booking-terms') ?>
                    <div class="field">
                        <textarea class="textarea" id="f-booking-terms" name="terms" rows="6" aria-label="Cancellation terms" data-booking-terms><?= h((string) $form['terms']) ?></textarea>
                        <p class="form-help">Shown on the Book form, which asks for them to be agreed to; each booking keeps the wording it agreed to.<?= $terms['version'] !== '' ? ' Version ' . h($terms['version']) . '.' : '' ?></p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Waiver', 'booking-waiver') ?>
                    <div class="field" data-booking-waiver>
                        <?= FieldRenderer::renderFile('waiver', $form['waiver'], ['accept' => 'pdf']) ?>
                        <p class="form-help">A PDF the party reads and agrees to as they book.<?= $waiver !== null && $waiver['version'] !== '' ? ' Version ' . h($waiver['version']) . '.' : '' ?></p>
                    </div>
                    <?php // WHO CHANGES THE DOCUMENTS A BOOKING IS SIGNED WITH: one of the
                          // steps on Settings → Rentals, and here on a site that rents nothing. ?>
                    <?php if (\Cms\Rentals\Item::types() === []): ?>
                    <div class="field">
                        <span class="label">A Shop manager may</span>
                        <div class="check-list" data-booking-manager>
                            <label class="check-list__row">
                                <input type="checkbox" name="documents" value="1"<?= !empty($form['documents']) ? ' checked' : '' ?>>
                                <span>Change the documents customers sign</span>
                            </label>
                        </div>
                        <p class="form-help">Those on Bookings → Documents. A Shop manager reads them either way.</p>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="form-card__section" data-booking-emails>
                    <?= panel_title('Emails', 'booking-emails') ?>
                    <div class="field">
                        <label class="label" for="f-booking-alert">Requests go to</label>
                        <input class="input" type="email" id="f-booking-alert" name="alert" value="<?= h((string) $form['alert']) ?>" placeholder="<?= h(\Cms\Mail\Mailer::adminAddress()) ?>">
                        <p class="form-help">A booking requested online is emailed here, with a link to confirm it and one to decline it. Blank sends it to the site's own address.</p>
                    </div>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-booking-remind">Reminder</label>
                            <select class="select" id="f-booking-remind" name="remind_days">
                                <?php foreach (Reminders::DAYS as $days => $words): ?>
                                    <option value="<?= (int) $days ?>"<?= (string) $form['remind_days'] === (string) $days ? ' selected' : '' ?>><?= h($words) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-booking-remind-at">At</label>
                            <select class="select" id="f-booking-remind-at" name="remind_at">
                                <?php foreach (Reminders::TIMES as $at): ?>
                                    <option value="<?= h($at) ?>"<?= (string) $form['remind_at'] === $at ? ' selected' : '' ?>><?= h(Schedule::timeName($at . ':00')) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-booking-thanks">Thank-you</label>
                            <select class="select" id="f-booking-thanks" name="thanks_days">
                                <?php foreach (Reminders::THANKS_DAYS as $days => $words): ?>
                                    <option value="<?= (int) $days ?>"<?= (string) $form['thanks_days'] === (string) $days ? ' selected' : '' ?>><?= h($words) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-booking-thanks-at">At</label>
                            <select class="select" id="f-booking-thanks-at" name="thanks_at">
                                <?php foreach (Reminders::TIMES as $at): ?>
                                    <option value="<?= h($at) ?>"<?= (string) $form['thanks_at'] === $at ? ' selected' : '' ?>><?= h(Schedule::timeName($at . ':00')) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label class="label" for="f-booking-review">Review link</label>
                        <input class="input" type="url" id="f-booking-review" name="review" value="<?= h((string) $form['review']) ?>" placeholder="https://">
                        <p class="form-help">The thank-you asks for a review here, when there is one.</p>
                    </div>
                </div>

                <div class="form-card__section form-actions">
                    <div class="form-actions__spacer"></div>
                    <button type="submit" class="btn btn--primary" data-booking-settings-save>Save changes</button>
                </div>
            </div>
        </div>
    </form>
</div>
<?php // The library's picker for the waiver, as on any entry form. ?>
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
