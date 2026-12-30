<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Rentals\Fees;
use Cms\Rentals\Pricing;
use Cms\Rentals\Settings;
use Cms\Security\Csrf;

/**
 * SETTINGS → RENTALS (`Controllers\Admin\RentalSettingsController`): the
 * business's own answers, each with its default named in `Rentals\Settings`:
 * the days a span is priced and taken by, how a paid-online basket's units
 * are held and how deposits are taken, delivery, what a Shop manager may do at
 * the counter, where reservation requests go, the cancellation and refund
 * terms for the fee, what the checkout asks the renter, the fees charged
 * beside a rental's days, and what may be charged when it comes back.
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
                        <p class="form-help">From each item's own day, week and month rates; a part never costs more than the next rate up. A rental's days are every day from its pickup day through its return day: back the same day is one day, Monday to Thursday four, Monday to Sunday a week.</p>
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
                            <label class="label" for="f-rental-due-by">Due back by</label>
                            <input class="input" type="time" id="f-rental-due-by" name="due_by" value="<?= h(substr((string) ($form['due_by'] ?? ''), 0, 5)) ?>">
                            <p class="form-help">On the return day. Blank for the day's closing time in Business details. A day open by appointment has no time.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-gap">Turnaround</label>
                            <input class="input" type="number" id="f-rental-gap" name="gap_days" min="0" max="30" value="<?= $v('gap_days') ?>">
                            <p class="form-help">Days a unit is kept after it comes back, before it goes out again.</p>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-rental-most">Longest rental online</label>
                            <input class="input" type="number" id="f-rental-most" name="most_days" min="1" max="365" value="<?= $v('most_days') ?>">
                            <p class="form-help">Days, the pickup and return days both counted. A rental added in the admin can be longer.</p>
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
                            <p class="form-help">Days from the pickup day to the return day: Monday to Sunday is six. A rental whose return day is further from its pickup has its deposit charged at pickup and refunded at check-in.</p>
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

                <?php
                // ONE FEE'S ROW, for the rows and for the template the
                // repeater clones, as Settings → Shop draws its tax rates.
                $feeOn  = Fees::choices();
                $feeRow = static function (int|string $i, ?array $row) use ($feeOn): string {
                    $row  = $row ?? ['name' => '', 'amount' => '', 'kind' => 'pct', 'on' => 'all', 'taxed' => '1'];
                    $name = 'fees[' . $i . ']';
                    $out  = '<div class="repeater__row" data-repeater-row data-rental-fee>'
                          . '<div class="repeater__fields form-grid form-grid--12">'
                          . '<div class="field field--quarter"><label class="label">Name</label>'
                          . '<input class="input" type="text" name="' . $name . '[name]" value="' . h($row['name']) . '"'
                          . ' maxlength="190" placeholder="Environmental fee" autocomplete="off"></div>'
                          . '<div class="field field--quarter"><label class="label">Amount</label>'
                          . '<input class="input" type="text" name="' . $name . '[amount]" value="' . h($row['amount']) . '"'
                          . ' inputmode="decimal" placeholder="2" autocomplete="off" spellcheck="false"></div>'
                          . '<div class="field field--quarter"><label class="label">Of</label><select class="select" name="' . $name . '[kind]">';
                    foreach (Fees::KINDS as $value => $label) {
                        $out .= '<option value="' . h($value) . '"' . ($row['kind'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
                    }
                    $out .= '</select></div>'
                          . '<div class="field field--quarter"><label class="label">Tax</label><select class="select" name="' . $name . '[taxed]">'
                          . '<option value="1"' . ($row['taxed'] === '1' ? ' selected' : '') . '>Taxed</option>'
                          . '<option value="0"' . ($row['taxed'] !== '1' ? ' selected' : '') . '>Not taxed</option>'
                          . '</select></div>'
                          . '<div class="field field--half"><label class="label">On</label><select class="select" name="' . $name . '[on]">';
                    foreach ($feeOn as $group => $choices) {
                        $out .= $group !== '' ? '<optgroup label="' . h($group) . '">' : '';
                        foreach ($choices as $value => $label) {
                            $out .= '<option value="' . h($value) . '"' . ($row['on'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
                        }
                        $out .= $group !== '' ? '</optgroup>' : '';
                    }
                    $out .= '</select></div>'
                          . '</div>'
                          . '<button type="button" class="icon-btn" data-repeater-remove data-tip="Remove this fee" aria-label="Remove this fee">'
                          . \Cms\Ui\Icons::render('trash-can', 'icon icon--sm') . '</button>'
                          . '</div>';

                    return $out;
                };
                $returnRow = static function (int|string $i, ?array $row): string {
                    $row  = $row ?? ['name' => '', 'amount' => ''];
                    $name = 'return_fees[' . $i . ']';

                    return '<div class="repeater__row" data-repeater-row data-rental-return-fee>'
                         . '<div class="repeater__fields form-grid form-grid--12">'
                         . '<div class="field field--half"><label class="label">Name</label>'
                         . '<input class="input" type="text" name="' . $name . '[name]" value="' . h($row['name']) . '"'
                         . ' maxlength="190" placeholder="Cleaning" autocomplete="off"></div>'
                         . '<div class="field field--quarter"><label class="label">Amount</label>'
                         . '<input class="input" type="text" name="' . $name . '[amount]" value="' . h($row['amount']) . '"'
                         . ' inputmode="decimal" placeholder="75.00" autocomplete="off" spellcheck="false"></div>'
                         . '</div>'
                         . '<button type="button" class="icon-btn" data-repeater-remove data-tip="Remove this charge" aria-label="Remove this charge">'
                         . \Cms\Ui\Icons::render('trash-can', 'icon icon--sm') . '</button>'
                         . '</div>';
                };
                // NONE SET, one blank row to fill in.
                $feeRows    = ($form['fees'] ?? []) !== [] ? $form['fees'] : [null];
                $returnRows = ($form['return_fees'] ?? []) !== [] ? $form['return_fees'] : [null];
                ?>
                <div class="form-card__section" data-rental-fees>
                    <?= panel_title('Fees', 'rental-fees') ?>
                    <div class="repeater" data-repeater>
                        <div class="repeater__rows" data-repeater-rows>
                            <?php foreach ($feeRows as $i => $row): ?>
                                <?= $feeRow($i, $row) ?>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-actions form-actions--bare">
                            <button type="button" class="btn" data-repeater-add>Add a fee</button>
                        </div>
                        <template data-repeater-template><?= $feeRow('__ROW__', null) ?></template>
                    </div>
                    <p class="form-help">Charged beside the days' rates, each its own line of the total wherever a rental's total is shown: a percentage of the rental fee, or an amount once a rental. Blank rows are left out.</p>
                </div>

                <div class="form-card__section" data-rental-return-fees>
                    <?= panel_title('Charges at return', 'rental-return-fees') ?>
                    <div class="repeater" data-repeater>
                        <div class="repeater__rows" data-repeater-rows>
                            <?php foreach ($returnRows as $i => $row): ?>
                                <?= $returnRow($i, $row) ?>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-actions form-actions--bare">
                            <button type="button" class="btn" data-repeater-add>Add a charge</button>
                        </div>
                        <template data-repeater-template><?= $returnRow('__ROW__', null) ?></template>
                    </div>
                    <p class="form-help">Offered at check-in, to be ticked when it applies, such as a cleaning fee. The hours over what an item's day includes and the days late are worked out from the item's own rates, and fuel not brought back as it went out is charged as typed at check-in.</p>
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
                        <p class="form-help">Its fee is quoted on the rental's screen and taken in person.</p>
                    </div>
                    <div class="field">
                        <label class="label" for="f-rental-delivery-terms">Delivery terms</label>
                        <textarea class="textarea" id="f-rental-delivery-terms" name="delivery_terms" rows="4"><?= $v('delivery_terms') ?></textarea>
                        <p class="form-help">Shown beside the delivery choice at the checkout.</p>
                    </div>
                </div>

                <?php // WHAT THE CHECKOUT ASKS beyond the renter's name, email and telephone,
                      // each its own box (`Rentals\Settings`); a site's own questions are
                      // a field group placed on the Rentals of a type. ?>
                <div class="form-card__section" data-rental-asks>
                    <?= panel_title('The checkout asks', 'rental-asks') ?>
                    <div class="check-list">
                    <label class="check-list__row check-list__row--stacked" for="f-rental-ask-street">
                        <input type="checkbox" id="f-rental-ask-street" name="ask_street" value="1"<?= ($form['ask_street'] ?? '0') === '1' ? ' checked' : '' ?>>
                        <span class="check-list__body">
                            <span class="check-list__name">The renter's street address</span>
                            <span class="check-list__note">Asked with their billing details, as a delivery's is, and printed on the agreement.</span>
                        </span>
                    </label>
                    <label class="check-list__row check-list__row--stacked" for="f-rental-ask-place">
                        <input type="checkbox" id="f-rental-ask-place" name="ask_place" value="1"<?= ($form['ask_place'] ?? '0') === '1' ? ' checked' : '' ?>>
                        <span class="check-list__body">
                            <span class="check-list__name">The renter's country and province</span>
                            <span class="check-list__note">Not needed for tax: a rental is taxed where it is picked up or delivered. Always asked with a street address, or when the basket holds something else.</span>
                        </span>
                    </label>
                    <label class="check-list__row check-list__row--stacked" for="f-rental-ask-time">
                        <input type="checkbox" id="f-rental-ask-time" name="ask_time" value="1"<?= ($form['ask_time'] ?? '0') === '1' ? ' checked' : '' ?>>
                        <span class="check-list__body">
                            <span class="check-list__name">The time they pick up</span>
                            <span class="check-list__note">Within the hours Business details gives for that day, or at any time on a day open by appointment. A delivery's time is arranged with the renter.</span>
                        </span>
                    </label>
                    <label class="check-list__row check-list__row--stacked" for="f-rental-ask-jobsite">
                        <input type="checkbox" id="f-rental-ask-jobsite" name="ask_jobsite" value="1"<?= ($form['ask_jobsite'] ?? '0') === '1' ? ' checked' : '' ?>>
                        <span class="check-list__body">
                            <span class="check-list__name">Where it will be used</span>
                            <span class="check-list__note">The jobsite, for a pickup: a delivery's address is where it is used.</span>
                        </span>
                    </label>
                    </div>
                    <p class="form-help">Anything else, such as an emergency contact, is asked by a field group placed on the Rentals of a type, under Structure → Field groups.</p>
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
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
