<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A SEASON (`Bookings\Schedule`): its first and last days, the weekdays it
 * runs on, and the times each of those days starts something, each with how
 * many groups can start at once. Preview says what saving would do to the
 * times, and which bookings are on a time it would close, before it does.
 *
 * @var int|null                  $id
 * @var array<string, mixed>      $season  as stored, or as typed
 * @var array<string, string>     $errors  field => message
 * @var array<string, mixed>|null $preview what saving would do
 */

$timeRow      = require __DIR__ . '/time-row.php';
$affectedList = require __DIR__ . '/affected.php';
$action       = Url::admin('bookings/schedule/seasons' . ($id !== null ? '/' . $id : ''));
$rows         = $season['typed'] !== [] ? $season['typed'] : [['at' => '', 'groups' => '1']];

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('bookings/schedule')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Schedule
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= $id === null ? 'Add a season' : 'Season' ?></h1>
        </div>
    </div>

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

    <form method="post" action="<?= h($action) ?>" data-schedule-season-form>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Dates', 'season-dates') ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-season-opens">Opens<span class="label__req">required</span></label>
                            <input class="input" type="date" id="f-season-opens" name="opens_on" required value="<?= h((string) $season['opens_on']) ?>">
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-season-closes">Closes<span class="label__req">required</span></label>
                            <input class="input" type="date" id="f-season-closes" name="closes_on" required value="<?= h((string) $season['closes_on']) ?>">
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Days', 'season-days') ?>
                    <div class="check-list" data-schedule-weekdays>
                        <?php foreach (Schedule::DAYS as $n => $day): ?>
                            <label class="check-list__row">
                                <input type="checkbox" name="weekdays[]" value="<?= $n ?>"<?= in_array($n, $season['weekdays'], true) ? ' checked' : '' ?>>
                                <span><?= h($day) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Times', 'season-times') ?>
                    <div class="repeater" data-repeater data-schedule-times>
                        <div class="repeater__rows" data-repeater-rows>
                            <?php foreach (array_values($rows) as $i => $row): ?>
                                <?= $timeRow($i, $row, true) ?>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-actions form-actions--bare">
                            <button type="button" class="btn" data-repeater-add>Add a time</button>
                        </div>
                        <template data-repeater-template><?= $timeRow('__ROW__', null, true) ?></template>
                    </div>
                </div>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn--primary" data-schedule-save><?= $id === null ? 'Add the season' : 'Save the season' ?></button>
            <button type="submit" class="btn" name="preview" value="1" data-schedule-preview-button>Preview</button>
        </div>
    </form>
</div>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/entry-form.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
