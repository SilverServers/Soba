<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Controllers\Admin\ReportController;
use Cms\Helpers\Url;

/**
 * SALES BY PERSON, or YOUR SALES (`Controllers\Admin\SalesController`).
 *
 * The stretch first, as Shop → Reports asks it (`.filterbar--apply`): a
 * period by name or two days. Then one table, as its spreadsheet has it: each
 * person's credited courses, with each course's orders, sales, refunds and
 * net for the stretch, their share and what it comes to, rounded down to the
 * cent; and under each person, their total. An administrator sees everyone;
 * anyone else, their own. The spreadsheet is the same rows for the same days.
 *
 * @var string                     $period
 * @var string                     $from
 * @var string                     $to
 * @var bool                       $everyone
 * @var list<array<string, mixed>> $rows   `CreditSales::rows()`
 * @var array<int, array<string, mixed>> $totals `CreditSales::totals()`
 */

$money  = static fn (int $n): string => Money::format($n);
$day    = static fn (string $ymd): string => (new \DateTimeImmutable($ymd, new \DateTimeZone('UTC')))->format('j F Y');
$export = Url::admin('sales/export') . '?' . http_build_query(['period' => $period, 'from' => $from, 'to' => $to]);

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= $everyone ? 'Sales by person' : 'Your sales' ?></h1>
            <p class="page__subtitle" data-sales-span><?= h($day($from)) ?> to <?= h($day($to)) ?>. The site reports these figures; it pays no one.</p>
        </div>
    </div>

    <form class="filterbar filterbar--apply" method="get" action="<?= h(Url::admin('sales')) ?>">
        <div class="filterbar__group">
            <label class="filterbar__field">
                <span class="filterbar__label">Period</span>
                <select class="select" name="period">
                    <?php foreach (ReportController::PERIODS as $key => $words): ?>
                        <option value="<?= h($key) ?>"<?= $period === $key ? ' selected' : '' ?>><?= h($words) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">From</span>
                <input class="input" type="date" name="from" value="<?= h($from) ?>">
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">To</span>
                <input class="input" type="date" name="to" value="<?= h($to) ?>">
            </label>
        </div>
        <div class="filterbar__actions">
            <button type="submit" class="btn">Show</button>
        </div>
    </form>

    <div class="form-main">
        <div class="form-card">
            <div class="form-card__section" data-sales>
                <?= panel_title($everyone ? 'Each person\'s share' : 'Your share', 'sales-share') ?>
                <?php if ($rows === []): ?>
                    <p class="form-help" data-sales-none><?= $everyone
                        ? 'Nobody is credited on a course yet. An administrator credits people on a course\'s screen, under Credited.'
                        : 'You are not credited on a course. An administrator credits people on a course\'s screen.' ?></p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table" data-sales-table>
                            <thead>
                                <tr><th>Person</th><th>Course</th><th class="num">Orders</th><th class="num">Sold</th><th class="num">Refunded</th>
                                    <th class="num">Net</th><th class="num">Share</th><th class="num">Their share</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $i => $r): ?>
                                    <tr data-sales-row="<?= (int) $r['user_id'] ?>-<?= (int) $r['course_id'] ?>">
                                        <td><?= h((string) $r['name']) ?><br><span class="form-help"><?= h((string) $r['email']) ?></span></td>
                                        <td><?= h((string) $r['course']) ?></td>
                                        <td class="num"><?= (int) $r['orders'] ?></td>
                                        <td class="num"><?= h($money((int) $r['sales'])) ?></td>
                                        <td class="num"><?= h($money((int) $r['refunded'])) ?></td>
                                        <td class="num"><?= h($money((int) $r['net'])) ?></td>
                                        <td class="num"><?= h((string) $r['percent']) ?></td>
                                        <td class="num"><?= h($money((int) $r['share'])) ?></td>
                                    </tr>
                                    <?php if (!isset($rows[$i + 1]) || $rows[$i + 1]['user_id'] !== $r['user_id']): ?>
                                        <?php $t = $totals[$r['user_id']]; ?>
                                        <tr data-sales-total="<?= (int) $r['user_id'] ?>">
                                            <td><strong><?= h((string) $t['name']) ?></strong></td>
                                            <td><strong>Total</strong></td>
                                            <td class="num"><strong><?= (int) $t['orders'] ?></strong></td>
                                            <td class="num"><strong><?= h($money((int) $t['sales'])) ?></strong></td>
                                            <td class="num"><strong><?= h($money((int) $t['refunded'])) ?></strong></td>
                                            <td class="num"><strong><?= h($money((int) $t['net'])) ?></strong></td>
                                            <td class="num"></td>
                                            <td class="num"><strong><?= h($money((int) $t['share'])) ?></strong></td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="form-help">Each course's sales for these days, as Reports counts them: what was paid for it, after any discount, less what was refunded. A share is of the net, rounded down to the cent.</p>
                    <p class="form-help"><a class="link" href="<?= h($export) ?>" download data-sales-download><?= icon('cloud-arrow-down', 'icon icon--sm') ?>These figures as a spreadsheet</a></p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
