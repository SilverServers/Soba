<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Rentals\Basket;
use Cms\Rentals\Rental;
use Cms\Rentals\Units;
use Cms\Security\Csrf;

/**
 * A UNIT'S DAYS OUT OF SERVICE (`Controllers\Admin\RentalUnitController`):
 * each span that has not ended with Back in service, then a first day, a
 * last day and a reason for one more. A span over a rental already confirmed
 * or out names that rental, and Put out of service anyway keeps it.
 *
 * @var array{id: int, number: string, post_id: int, post_type: string, title: string, retired: bool} $unit
 * @var array{first: string, last: string, reason: string}                                             $form
 * @var list<string>                                                                                    $errors
 * @var array{rentals: list<array<string, mixed>>, token: string}|null                                 $anyway
 * @var list<array{id: int, starts_on: string, ends_on: string, reason: string}>                       $spans
 * @var array{key: string, url: string, label: string}                                                 $back
 * @var string|null                                                                                     $said
 */

ob_start();
?>
<div class="page" data-rental-unit="<?= (int) $unit['id'] ?>">

    <a class="page__back" href="<?= h($back['url']) ?>"><?= icon('angle-left', 'icon icon--sm') ?><?= h($back['label']) ?></a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($unit['title'] . ' ' . $unit['number']) ?></h1>
            <p class="page__subtitle">Out of service for some days: free on none of them, and back after the last.</p>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <div class="flashes"><div class="flash flash--success" data-unit-said><?= h($said) ?></div></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-unit-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not out of service yet</p>
                <ul class="alert__text"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($anyway !== null): ?>
        <div class="alert alert--danger" data-unit-promised>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not out of service yet: <?= count($anyway['rentals']) === 1 ? 'a rental names this unit on those days' : count($anyway['rentals']) . ' rentals name this unit on those days' ?></p>
                <ul class="alert__text">
                    <?php foreach ($anyway['rentals'] as $r): ?>
                        <li data-promised-rental="<?= (int) $r['id'] ?>"><a class="link" href="<?= h(Url::admin('rentals/' . (int) $r['id'])) ?>">Rental #<?= (int) $r['id'] ?></a>, <?= h(trim((string) $r['name']) !== '' ? (string) $r['name'] : 'no name') ?>, <?= h(Basket::spanWords((string) $r['pickup_on'], (string) $r['return_on'])) ?>, <?= h(mb_strtolower(Rental::STATUSES[(string) $r['status']] ?? (string) $r['status'])) ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="alert__text">Kept anyway, the rental is not changed: it still names this unit.</p>
            </div>
        </div>
    <?php endif; ?>

    <?php
    // THE HEADING GOES WITH THE FIRST THING UNDER IT: the spans that have not
    // ended, or with none, the fields that add one.
    $title = '<h2 class="form-card__title">' . icon('power-off', 'icon icon--sm') . 'Out of service</h2>';
    $list  = '';
    if ($spans !== []) {
        $list = '<div class="form-card__section" data-unit-spans>' . $title . '<div class="list list--bleed entry-list schedule-list" data-unit-outages>';
        foreach ($spans as $span) {
            $list .= Units::spanRow($unit['number'], $span);
        }
        $list .= '</div></div>';
    }
    ?>
    <?php if ($unit['retired']): ?>
        <div class="alert alert--info" data-unit-retired>
            <?= icon('circle-info', 'alert__icon icon', '', 18) ?>
            <div class="alert__body"><p class="alert__text">This unit is not in service, so it is out of every day already. Tick In service on its item to bring it back.</p></div>
        </div>
        <?php if ($list !== ''): ?>
            <div class="form-main"><div class="form-card"><?= $list ?></div></div>
        <?php endif; ?>
    <?php else: ?>
        <form method="post" action="<?= h(Url::admin('rentals/units/service')) ?>" data-unit-out-form>
            <?= Csrf::field() ?>
            <input type="hidden" name="unit" value="<?= (int) $unit['id'] ?>">
            <input type="hidden" name="back" value="<?= h($back['key']) ?>">
            <?php if ($anyway !== null): ?><input type="hidden" name="anyway" value="<?= h($anyway['token']) ?>"><?php endif; ?>
            <div class="form-main">
                <div class="form-card">
                    <?= $list ?>
                    <div class="form-card__section">
                        <?= $list === '' ? $title : '' ?>
                        <div class="form-grid form-grid--12">
                            <div class="field field--half"><label class="label" for="f-out-first">First day</label><input class="input" type="date" id="f-out-first" name="first" value="<?= h($form['first']) ?>" required></div>
                            <div class="field field--half"><label class="label" for="f-out-last">Last day</label><input class="input" type="date" id="f-out-last" name="last" value="<?= h($form['last']) ?>" required></div>
                            <div class="field"><label class="label" for="f-out-reason">Reason</label><input class="input" type="text" id="f-out-reason" name="reason" maxlength="255" value="<?= h($form['reason']) ?>" required></div>
                        </div>
                    </div>
                    <div class="form-card__section form-actions">
                        <span class="form-actions__spacer"></span>
                        <button type="submit" class="btn btn--primary" data-unit-out-go><?= $anyway !== null ? 'Put out of service anyway' : 'Put out of service' ?></button>
                    </div>
                </div>
            </div>
        </form>
    <?php endif; ?>
    <?php // Back in service is each span's own form, outside the one above: a row's button names it. ?>
    <?php foreach ($spans as $span) { echo Units::backForm((int) $span['id'], $back['key']); } ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
