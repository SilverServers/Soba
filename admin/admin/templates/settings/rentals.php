<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Rentals\Pricing;
use Cms\Rentals\Settings;
use Cms\Security\Csrf;

/**
 * SETTINGS → RENTALS (`Controllers\Admin\RentalSettingsController`): the
 * business's own answers, each with its default named in `Rentals\Settings`:
 * the days a span is priced and taken by, how a paid-online basket's units
 * are held and how deposits are taken, delivery, what a Shop manager may do at
 * the counter, where reservation requests go, and the cancellation and refund
 * terms for the fee.
 *
 * @var array<string, mixed>  $form   as stored, or as typed
 * @var array<string, string> $errors field => message
 * @var bool                  $saved
 */

$v = static fn (string $key): string => h((string) ($form[$key] ?? ''));

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('settings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Settings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Rentals</h1>
        </div>
    </div>

    <?php if ($saved): ?>
        <div class="flashes"><div class="flash flash--success" data-rental-settings-saved>Rental settings saved.</div></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-rental-settings-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $field => $error): ?>
                        <li data-rental-settings-error="<?= h($field) ?>"><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('settings/rentals')) ?>" data-rental-settings>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Days and prices', 'rental-days') ?>
                    <div class="field">
                        <span class="label">A span is priced by</span>
                        <div class="check-list" data-rental-rule>
                            <?php foreach (Pricing::RULES as $key => $words): ?>
                                <label class="check-list__row">
                                    <input type="radio" name="rule" value="<?= h($key) ?>"<?= ($form['rule'] ?? '') === $key ? ' checked' : '' ?>>
                                    <span><?= h($words) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-help">From each item's own day, week and month rates; a part never costs more than the next rate up.</p>
                    </div>
                    <div class="field">
                        <div class="check-list">
                            <label class="check-list__row">
                                <input type="checkbox" name="closed_free" value="1"<?= ($form['closed_free'] ?? '0') === '1' ? ' checked' : '' ?>>
                                <span>Days we are closed are not charged</span>
                            </label>
                        </div>
                        <p class="form-help">By the days Business details says the business is closed: a weekend the yard is shut is free.</p>
                    </div>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-rental-hours">Pickup and return</label>
                            <select class="select" id="f-rental-hours" name="hours">
                                <option value="open"<?= ($form['hours'] ?? 'open') === 'open' ? ' selected' : '' ?>>On the days we open, or open by appointment</option>
                                <option value="any"<?= ($form['hours'] ?? '') === 'any' ? ' selected' : '' ?>>On any day</option>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-gap">Turnaround</label>
                            <input class="input" type="number" id="f-rental-gap" name="gap_days" min="0" max="30" value="<?= $v('gap_days') ?>">
                            <p class="form-help">Days a unit is kept after it comes back, before it goes out again.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-most">Longest rental online</label>
                            <input class="input" type="number" id="f-rental-most" name="most_days" min="1" max="365" value="<?= $v('most_days') ?>">
                            <p class="form-help">Days. Staff can rent for longer.</p>
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Paying and deposits', 'rental-deposits') ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-rental-hold">Units are held while they are paid for</label>
                            <input class="input" type="number" id="f-rental-hold" name="hold_minutes" min="<?= Settings::LEAST_HOLD ?>" max="1440" value="<?= $v('hold_minutes') ?>">
                            <p class="form-help">Minutes, <?= Settings::LEAST_HOLD ?> at least: then they are let go.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-hold-days">A deposit is held on the card for up to</label>
                            <input class="input" type="number" id="f-rental-hold-days" name="hold_days" min="1" max="6" value="<?= $v('hold_days') ?>">
                            <p class="form-help">Days. A longer rental's deposit is charged at pickup and refunded at check-in.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-cap">The most a rental's deposits come to</label>
                            <input class="input" type="text" inputmode="decimal" id="f-rental-cap" name="deposit_cap" value="<?= $v('deposit_cap') ?>">
                            <p class="form-help">Blank: each item's deposit is added up.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-reserve">A reservation's deposit</label>
                            <select class="select" id="f-rental-reserve" name="reserve_deposit">
                                <option value="in_person"<?= ($form['reserve_deposit'] ?? 'in_person') === 'in_person' ? ' selected' : '' ?>>Taken in person</option>
                                <option value="card"<?= ($form['reserve_deposit'] ?? '') === 'card' ? ' selected' : '' ?>>Approved on the renter's card at pickup</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Delivery', 'rental-delivery') ?>
                    <div class="field">
                        <div class="check-list">
                            <label class="check-list__row">
                                <input type="checkbox" name="delivery" value="1"<?= ($form['delivery'] ?? '1') === '1' ? ' checked' : '' ?>>
                                <span>Renters can ask for delivery</span>
                            </label>
                        </div>
                        <p class="form-help">Staff quote its fee, which is taken in person.</p>
                    </div>
                    <div class="field">
                        <label class="label" for="f-rental-delivery-terms">Delivery terms</label>
                        <textarea class="textarea" id="f-rental-delivery-terms" name="delivery_terms" rows="4"><?= $v('delivery_terms') ?></textarea>
                        <p class="form-help">Shown beside the delivery choice at the checkout.</p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('At the counter', 'rental-counter') ?>
                    <div class="field">
                        <span class="label">A Shop manager may</span>
                        <div class="check-list" data-rental-manager>
                            <?php foreach (Settings::MANAGER as $key => $words): ?>
                                <label class="check-list__row">
                                    <input type="checkbox" name="manager[]" value="<?= h($key) ?>"<?= in_array($key, (array) ($form['manager'] ?? []), true) ? ' checked' : '' ?>>
                                    <span><?= h($words) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-help">An administrator may do each.</p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Reservation requests', 'rental-requests') ?>
                    <div class="field">
                        <label class="label" for="f-rental-alert">Requests go to</label>
                        <input class="input" type="email" id="f-rental-alert" name="alert_email" value="<?= $v('alert_email') ?>">
                        <p class="form-help">Blank: the site's own address. Each request comes with links to confirm or decline it.</p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Cancellation and refund terms', 'rental-terms') ?>
                    <div class="field">
                        <textarea class="textarea" id="f-rental-terms" name="terms" rows="6" aria-label="Cancellation and refund terms" data-rental-terms><?= $v('terms') ?></textarea>
                        <p class="form-help">For the fee. Shown at the checkout, which asks for them to be agreed to.</p>
                    </div>
                </div>

                <div class="form-card__section form-actions">
                    <span class="form-actions__spacer"></span>
                    <button type="submit" class="btn btn--primary">Save</button>
                </div>
            </div>
        </div>
    </form>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
