<?php

declare(strict_types=1);

use Cms\Bookings\Offering;
use Cms\Bookings\Schedule;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * BOOKINGS → SCHEDULE (`Bookings\Schedule`): the seasons, the changes over
 * spans of days, and the one-off times staff added. A season or a change is a
 * row that opens its own form; a one-off time is added here and taken away
 * here while nobody has booked it.
 *
 * @var list<array<string, mixed>> $seasons
 * @var list<array<string, mixed>> $changes
 * @var list<array<string, mixed>> $oneOffs
 * @var list<array<string, mixed>> $offerings
 * @var array{text: string, affected: list<array<string, mixed>>}|null $said
 * @var array<string, string>      $oneOff      the one-off form as typed
 * @var string|null                $oneOffError why it was refused
 */

$affectedList = require __DIR__ . '/affected.php';
$scheduled    = array_values(array_filter($offerings, [Offering::class, 'isScheduled']));
$titles       = array_column($offerings, 'title', 'id');

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Schedule</h1>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h(Url::admin('bookings/schedule/changes/new')) ?>" data-schedule-add-change>
                <?= icon('plus', 'icon icon--sm') ?>Add a change
            </a>
            <a class="btn btn--primary" href="<?= h(Url::admin('bookings/schedule/seasons/new')) ?>" data-schedule-add-season>
                <?= icon('plus', 'icon icon--sm') ?>Add a season
            </a>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <div class="flash flash--success" data-schedule-said><?= h($said['text']) ?></div>
        <?= $affectedList($said['affected'], false) ?>
    <?php endif; ?>

    <div class="form-main">

        <div class="form-card" data-schedule-seasons>
            <div class="form-card__section">
                <?= panel_title('Seasons', 'seasons') ?>
                <?php if ($seasons === []): ?>
                    <p class="form-help" data-schedule-no-seasons>No season yet: nothing has times to book until one says when things run.</p>
                <?php else: ?>
                    <div class="list list--bleed entry-list schedule-list">
                        <?php foreach ($seasons as $s): ?>
                            <?php $href = Url::admin('bookings/schedule/seasons/' . (int) $s['id']); ?>
                            <div class="list__row" data-schedule-season="<?= (int) $s['id'] ?>">
                                <div class="entry-list__main">
                                    <a class="list__row-link list__row-title" href="<?= h($href) ?>"><?= h(Schedule::spanName($s['opens_on'], $s['closes_on'])) ?></a>
                                    <div class="list__row-sub"><?= h(Schedule::daysName($s['weekdays'])) ?> · <?= h(Schedule::timesName($s['times'])) ?></div>
                                </div>
                                <div class="list__row-actions">
                                    <form method="post" action="<?= h($href . '/delete') ?>"
                                          data-confirm="Delete the season from <?= h(Schedule::spanName($s['opens_on'], $s['closes_on'])) ?>?"
                                          data-confirm-detail="Its times nobody has booked go. A booked time stays, closed, and says it is no longer on the schedule."
                                          data-confirm-verb="Delete the season">
                                        <?= Csrf::field() ?>
                                        <button type="submit" class="btn btn--sm" data-schedule-delete-season>Delete</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-card" data-schedule-changes>
            <div class="form-card__section">
                <?= panel_title('Changes', 'schedule-changes') ?>
                <?php if ($changes === []): ?>
                    <p class="form-help" data-schedule-no-changes>No change: every day runs as its season says.</p>
                <?php else: ?>
                    <div class="list list--bleed entry-list schedule-list">
                        <?php foreach ($changes as $c): ?>
                            <?php
                            $href = Url::admin('bookings/schedule/changes/' . (int) $c['id']);
                            $of   = $c['offering_id'] !== null ? ' of ' . ($titles[$c['offering_id']] ?? 'an offering') : '';
                            $on   = $c['weekdays'] !== [] ? ', ' . Schedule::daysName($c['weekdays']) : '';
                            $what = match ($c['kind']) {
                                'times' => Schedule::timesName($c['times']) . $on,
                                'pool'  => 'At most ' . (int) $c['amount'] . ' people out at once' . $on,
                                'most'  => 'At most ' . (int) $c['amount'] . ' in a group' . ($of !== '' ? $of : ' of every offering') . $on,
                                default => ($c['times'] === [] ? 'Every time' : Schedule::timesName($c['times'], false)) . $of . $on,
                            };
                            ?>
                            <div class="list__row" data-schedule-change="<?= (int) $c['id'] ?>" data-schedule-change-kind="<?= h($c['kind']) ?>">
                                <div class="entry-list__main">
                                    <a class="list__row-link list__row-title" href="<?= h($href) ?>"><?= h(Schedule::KINDS[$c['kind']] ?? $c['kind']) ?>: <?= h(Schedule::spanName($c['starts_on'], $c['ends_on'])) ?></a>
                                    <div class="list__row-sub"><?= h($what) ?><?= $c['reason'] !== '' ? ' · ' . h($c['reason']) : '' ?></div>
                                </div>
                                <div class="list__row-actions">
                                    <form method="post" action="<?= h($href . '/delete') ?>"
                                          data-confirm="Delete this change?"
                                          data-confirm-detail="Those days go back to their season's times. A booked time it closed opens again only if the season has it."
                                          data-confirm-verb="Delete the change">
                                        <?= Csrf::field() ?>
                                        <button type="submit" class="btn btn--sm" data-schedule-delete-change>Delete</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-card" data-schedule-one-offs>
            <?php // THE HEADING GOES WITH THE FIRST THING UNDER IT: the list of
                  // one-off times, or with none, the form that adds one. ?>
            <?php if ($oneOffs !== []): ?>
            <div class="form-card__section">
                <?= panel_title('One-off times', 'one-off-times') ?>
                    <div class="list list--bleed entry-list schedule-list">
                        <?php foreach ($oneOffs as $t): ?>
                            <div class="list__row" data-schedule-one-off="<?= (int) $t['id'] ?>">
                                <div class="entry-list__main">
                                    <span class="list__row-title"><?= h((string) $t['title']) ?></span>
                                    <div class="list__row-sub">
                                        <?= h(Schedule::dayName((string) $t['day'])) ?> · <?= h(Schedule::timeName((string) $t['starts_at'])) ?><?= (int) $t['at_once'] > 1 ? ' (' . (int) $t['at_once'] . ' at once)' : '' ?><?= (string) $t['status'] === 'closed' ? ' · closed: ' . h((string) $t['note']) : '' ?>
                                    </div>
                                </div>
                                <div class="list__row-actions">
                                    <?php if ((int) $t['booked'] === 0): ?>
                                        <form method="post" action="<?= h(Url::admin('bookings/schedule/one-offs/' . (int) $t['id'] . '/delete')) ?>">
                                            <?= Csrf::field() ?>
                                            <button type="submit" class="btn btn--sm" data-schedule-remove-one-off>Remove</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
            </div>
            <?php endif; ?>
            <?php if ($scheduled === []): ?>
                <div class="form-card__section">
                    <?= $oneOffs === [] ? panel_title('One-off times', 'one-off-times') : '' ?>
                    <p class="form-help" data-schedule-no-offerings>A one-off time is for an offering on the site with its minutes, and there is none yet.</p>
                </div>
            <?php else: ?>
                <form class="form-card__section" method="post" action="<?= h(Url::admin('bookings/schedule/one-offs')) ?>" id="one-off" data-schedule-one-off-form>
                    <?= $oneOffs === [] ? panel_title('One-off times', 'one-off-times') : '' ?>
                    <?= Csrf::field() ?>
                    <?php if ($oneOffError !== null): ?>
                        <div class="alert alert--danger" data-schedule-one-off-error>
                            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                            <div class="alert__body"><p class="alert__title"><?= h($oneOffError) ?></p></div>
                        </div>
                    <?php endif; ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-one-off-offering">Offering</label>
                            <select class="select" id="f-one-off-offering" name="offering_id" required>
                                <option value="">Choose…</option>
                                <?php foreach ($scheduled as $o): ?>
                                    <option value="<?= (int) $o['id'] ?>"<?= (string) $oneOff['offering_id'] === (string) $o['id'] ? ' selected' : '' ?>><?= h($o['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-one-off-day">Day</label>
                            <input class="input" type="date" id="f-one-off-day" name="day" required value="<?= h($oneOff['day']) ?>">
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-one-off-at">Starts</label>
                            <input class="input" type="time" id="f-one-off-at" name="at" required value="<?= h($oneOff['at']) ?>">
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-one-off-groups">Groups at once</label>
                            <input class="input" type="number" id="f-one-off-groups" name="groups" min="1" max="<?= Schedule::MOST_AT_ONCE ?>" value="<?= h($oneOff['groups']) ?>">
                        </div>
                    </div>
                    <div class="form-actions form-actions--bare">
                        <button type="submit" class="btn" data-schedule-add-one-off>Add the time</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

    </div>
</div>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
