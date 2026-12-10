<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A RENTAL STAFF ADD (`Controllers\Admin\RentalController::create()`), for a
 * walk-in or a phone call: the days, the items and how many of each, the
 * renter, and a delivery when asked for; and what the checkout asks besides,
 * as Settings → Rentals asks it: the renter's street address, a pickup's time
 * and where it will be used, and the questions of the items' types. Held to
 * the rules a rental made online is; each rule it breaks named, and Rent
 * anyway goes past exactly those, as a staff booking's Book anyway does.
 *
 * @var array<string, mixed>                                      $form
 * @var list<string>                                              $errors
 * @var array{broken: array<string, string>, token: string}|null $anyway
 * @var array<int, string>                                        $items  the items on the site
 * @var list<array<string, mixed>>                                $questions every rentable type's (`Rentals\Questions`)
 * @var array<string, string>                                     $answers   as typed
 * @var array<string, bool>                                       $shown     each question shown for them
 */

$asks = ['street' => \Cms\Rentals\Settings::asksStreet(), 'time' => \Cms\Rentals\Settings::asksTime(), 'jobsite' => \Cms\Rentals\Settings::asksJobsite()];
$day  = $asks['time'] ? 'field--third' : 'field--half';

$lines = $form['lines'] !== [] ? array_values($form['lines']) : [['post_id' => '', 'quantity' => '1']];
$row = static function (string $i, array $line) use ($items): string {
    $html  = '<div class="repeater__row" data-repeater-row><div class="repeater__fields form-grid form-grid--12">';
    $html .= '<div class="field field--two-thirds"><label class="label" for="f-line-' . h($i) . '">Item</label><select class="select" id="f-line-' . h($i) . '" name="lines[' . h($i) . '][post_id]">';
    $html .= '<option value="">Choose…</option>';
    foreach ($items as $id => $title) {
        $html .= '<option value="' . (int) $id . '"' . ((string) ($line['post_id'] ?? '') === (string) $id ? ' selected' : '') . '>' . h($title) . '</option>';
    }
    $html .= '</select></div>';
    $html .= '<div class="field field--third"><label class="label" for="f-qty-' . h($i) . '">How many</label><input class="input" type="number" min="1" id="f-qty-' . h($i) . '" name="lines[' . h($i) . '][quantity]" value="' . h((string) ($line['quantity'] ?? '1')) . '"></div>';
    $html .= '</div><button type="button" class="icon-btn" data-repeater-remove data-tip="Remove" aria-label="Remove">' . icon('x', 'icon') . '</button></div>';

    return $html;
};

ob_start();
?>
<div class="page" data-rental-new>

    <a class="page__back" href="<?= h(Url::admin('rentals')) ?>"><?= icon('angle-left', 'icon icon--sm') ?>Rentals</a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">New rental</h1>
            <p class="page__subtitle">For a walk-in or a phone call. Confirmed at once, and paid in person.</p>
        </div>
    </div>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-rental-new-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($anyway !== null): ?>
        <div class="alert alert--danger" data-rental-broken>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not added yet</p>
                <ul class="alert__text">
                    <?php foreach ($anyway['broken'] as $code => $text): ?><li data-broken-rule="<?= h($code) ?>"><?= h($text) ?></li><?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('rentals')) ?>" data-rental-new-form data-logic-prefix="answers[">
        <?= Csrf::field() ?>
        <?php if ($anyway !== null): ?><input type="hidden" name="anyway" value="<?= h($anyway['token']) ?>"><?php endif; ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Days', 'rental-days-new') ?>
                    <div class="form-grid form-grid--12">
                        <div class="field <?= $day ?>"><label class="label" for="f-new-pickup">Pickup</label><input class="input" type="date" id="f-new-pickup" name="pickup" value="<?= h((string) $form['pickup']) ?>" required></div>
                        <div class="field <?= $day ?>"><label class="label" for="f-new-return">Return</label><input class="input" type="date" id="f-new-return" name="return" value="<?= h((string) $form['return']) ?>" required></div>
                        <?php if ($asks['time']): ?>
                            <div class="field field--third" data-rental-new-time><label class="label" for="f-new-time">Pickup time</label><input class="input" type="time" id="f-new-time" name="pickup_time" value="<?= h(substr((string) $form['pickup_time'], 0, 5)) ?>"><p class="form-help">For a pickup, within the day's hours in Business details.</p></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="form-card__section">
                    <?= panel_title('Items', 'rental-items-new') ?>
                    <div class="repeater" data-repeater data-repeater-name="lines">
                        <div class="repeater__rows" data-repeater-rows>
                            <?php foreach ($lines as $i => $line) { echo $row((string) $i, is_array($line) ? $line : []); } ?>
                        </div>
                        <div class="form-actions--bare"><button type="button" class="btn" data-repeater-add><?= icon('plus', 'icon icon--sm') ?>Add an item</button></div>
                        <template data-repeater-template><?= $row('__ROW__', []) ?></template>
                    </div>
                </div>
                <div class="form-card__section">
                    <?= panel_title('Renter', 'rental-renter-new') ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half"><label class="label" for="f-new-name">Name</label><input class="input" type="text" id="f-new-name" name="name" value="<?= h((string) $form['name']) ?>" required></div>
                        <div class="field field--half"><label class="label" for="f-new-phone">Phone</label><input class="input" type="tel" id="f-new-phone" name="phone" value="<?= h((string) $form['phone']) ?>"></div>
                        <div class="field"><label class="label" for="f-new-email">Email</label><input class="input" type="email" id="f-new-email" name="email" value="<?= h((string) $form['email']) ?>"></div>
                        <?php if ($asks['street']): ?>
                            <div class="field" data-rental-new-address><label class="label" for="f-new-street">Street address</label><textarea class="textarea" id="f-new-street" name="address" rows="2"><?= h((string) $form['address']) ?></textarea></div>
                        <?php endif; ?>
                    </div>
                    <div class="field">
                        <div class="check-list"><label class="check-list__row"><input type="checkbox" name="delivery" value="1"<?= $form['delivery'] === '1' ? ' checked' : '' ?>><span>Delivered</span></label></div>
                    </div>
                    <div class="field"><label class="label" for="f-new-address">Delivery address</label><textarea class="textarea" id="f-new-address" name="delivery_address" rows="2"><?= h((string) $form['delivery_address']) ?></textarea></div>
                    <div class="field"><label class="label" for="f-new-notes">Delivery notes</label><textarea class="textarea" id="f-new-notes" name="delivery_notes" rows="2"><?= h((string) $form['delivery_notes']) ?></textarea></div>
                    <?php if ($asks['jobsite']): ?>
                        <div class="field" data-rental-new-jobsite><label class="label" for="f-new-jobsite">Where it will be used</label><textarea class="textarea" id="f-new-jobsite" name="jobsite" rows="2"><?= h((string) $form['jobsite']) ?></textarea><p class="form-help">For a pickup: a delivery's address is where it is used.</p></div>
                    <?php endif; ?>
                </div>
                <?php if ($questions !== []): ?>
                    <div class="form-card__section" data-rental-new-questions>
                        <?= panel_title('Questions', 'rental-questions-new') ?>
                        <?php foreach ($questions as $q): ?>
                            <?= \Cms\Bookings\BookForm::adminQuestion($q, $answers[(string) $q['key']] ?? '', $shown[(string) $q['key']] ?? true) ?>
                        <?php endforeach; ?>
                        <p class="form-help">Those of the items' types are asked, as the checkout asks them.</p>
                    </div>
                <?php endif; ?>
                <div class="form-card__section form-actions">
                    <span class="form-actions__spacer"></span>
                    <button type="submit" class="btn btn--primary" data-rental-new-go><?= $anyway !== null ? 'Rent anyway' : 'Add the rental' ?></button>
                </div>
            </div>
        </div>
    </form>
</div>
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<?php if (array_filter($questions, static fn (array $q): bool => \Cms\Forms\Logic::parse($q['logic'] ?? null) !== null) !== []): ?>
    <script src="<?= h(Asset::admin('js/logic.js')) ?>"></script>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
