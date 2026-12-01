<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A CHANGE OVER A SPAN OF DAYS (`Bookings\Schedule`). Closed: every time on
 * those days, or the times listed, of every offering or one, on every day of
 * the span or the weekdays ticked, with the reason the closed times give.
 * Other times: those days start at these times instead, on the weekdays
 * ticked or the season's. Fewer people out: at most so many people out at
 * once across the site those days. Smaller groups: at most so many in a group
 * of one offering, or of every one. A new change's kind is a tab, so each
 * form asks only what its kind uses. Preview says what saving would do first.
 *
 * @var int|null                   $id
 * @var array<string, mixed>       $change  as stored, or as typed
 * @var array<string, string>      $errors  field => message
 * @var array<string, mixed>|null  $preview what saving would do
 * @var list<array<string, mixed>> $offerings
 */

$timeRow      = require __DIR__ . '/time-row.php';
$affectedList = require __DIR__ . '/affected.php';
$kind         = (string) $change['kind'];
$isTimes      = $kind === 'times';
$isCounted    = in_array($kind, Schedule::COUNTED, true);
$action       = Url::admin('bookings/schedule/changes' . ($id !== null ? '/' . $id : ''));
$rows         = $change['typed'] !== [] ? $change['typed'] : [['at' => '', 'groups' => '1']];

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings/schedule')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Schedule
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= $id === null ? 'Add a change' : h(Schedule::KINDS[$kind] ?? 'Change') ?></h1>
        </div>
    </div>

    <?php if ($id === null): ?>
        <div class="tabs" data-schedule-kinds>
            <?php foreach (Schedule::KINDS as $key => $words): ?>
                <a class="tabs__tab<?= $kind === $key ? ' is-active' : '' ?>"<?= $kind === $key ? ' aria-current="page"' : '' ?>
                   href="<?= h(Url::admin('bookings/schedule/changes/new') . '?kind=' . $key) ?>" data-schedule-kind="<?= h($key) ?>"><?= h($words) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-schedule-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $field => $error): ?>
                        <li data-schedule-error="<?= h($field) ?>"><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($preview !== null): ?>
        <div class="flash flash--info" data-schedule-preview><?= h(Schedule::said($preview, true)) ?></div>
        <?= $affectedList($preview['affected'], true) ?>
    <?php endif; ?>

    <form method="post" action="<?= h($action) ?>" data-schedule-change-form>
        <?= Csrf::field() ?>
        <input type="hidden" name="kind" value="<?= h($kind) ?>">
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Dates', 'season-dates') ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-change-starts">From<span class="label__req">required</span></label>
                            <input class="input" type="date" id="f-change-starts" name="starts_on" required value="<?= h((string) $change['starts_on']) ?>">
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-change-ends">To<span class="label__req">required</span></label>
                            <input class="input" type="date" id="f-change-ends" name="ends_on" required value="<?= h((string) $change['ends_on']) ?>">
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Days', 'season-days') ?>
                    <div class="check-list" data-schedule-weekdays>
                        <?php foreach (Schedule::DAYS as $n => $day): ?>
                            <label class="check-list__row">
                                <input type="checkbox" name="weekdays[]" value="<?= $n ?>"<?= in_array($n, $change['weekdays'], true) ? ' checked' : '' ?>>
                                <span><?= h($day) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="form-help"><?= $isTimes ? 'None ticked: the days the season runs.' : 'None ticked: every day from the first to the last.' ?></p>
                </div>

                <?php if ($isCounted): ?>
                    <div class="form-card__section">
                        <div class="field">
                            <label class="label" for="f-change-amount"><?= $kind === 'pool' ? 'People out at once' : 'Most people in a group' ?><span class="label__req">required</span></label>
                            <input class="input" type="number" id="f-change-amount" name="amount" min="1" required value="<?= h((string) ($change['amount'] ?? '')) ?>" data-schedule-change-amount>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($kind === 'closed' || $kind === 'most'): ?>
                    <div class="form-card__section">
                        <div class="field">
                            <label class="label" for="f-change-offering">Offering</label>
                            <select class="select" id="f-change-offering" name="offering_id" data-schedule-change-offering>
                                <option value="">Every offering</option>
                                <?php foreach ($offerings as $o): ?>
                                    <option value="<?= (int) $o['id'] ?>"<?= $change['offering_id'] === (int) $o['id'] ? ' selected' : '' ?>><?= h($o['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!$isCounted): ?>
                <div class="form-card__section">
                    <?= panel_title('Times', 'season-times') ?>
                    <div class="repeater" data-repeater data-schedule-times>
                        <div class="repeater__rows" data-repeater-rows>
                            <?php foreach (array_values($rows) as $i => $row): ?>
                                <?= $timeRow($i, $row, $isTimes) ?>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-actions form-actions--bare">
                            <button type="button" class="btn" data-repeater-add>Add a time</button>
                        </div>
                        <template data-repeater-template><?= $timeRow('__ROW__', null, $isTimes) ?></template>
                    </div>
                    <?php if (!$isTimes): ?>
                        <p class="form-help">None given: every time those days.</p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="form-card__section">
                    <div class="field">
                        <label class="label" for="f-change-reason"><?= $isTimes ? 'Note' : 'Reason' ?></label>
                        <input class="input" type="text" id="f-change-reason" name="reason" maxlength="255" value="<?= h((string) $change['reason']) ?>"
                               placeholder="<?= $isTimes ? 'Summer hours' : 'Closed for the holiday' ?>">
                        <?php if (!$isTimes): ?>
                            <p class="form-help">What a closed time says.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn--primary" data-schedule-save><?= $id === null ? 'Add the change' : 'Save the change' ?></button>
            <button type="submit" class="btn" name="preview" value="1" data-schedule-preview-button>Preview</button>
        </div>
    </form>
</div>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/entry-form.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
