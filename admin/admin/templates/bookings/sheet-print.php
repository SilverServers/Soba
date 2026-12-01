<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;

/**
 * THE DAY SHEET ON PAPER: a page of its own without the admin around it, as
 * an order's packing slip is (`orders/print.php`), a table to each start time
 * with a column to tick who arrived. A no-show is left off; a booking not yet
 * confirmed says so.
 *
 * @var string $day
 * @var array<string, mixed> $sheet `Bookings\Board::sheet()`
 */

// PAPER IS LIGHT: the site's own default theme, whatever the person printing has chosen.
$user    = null;
$hasRail = false;
require ROOT_PATH . '/admin/templates/partials/head.php';
$n    = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
$site = trim((string) (\Cms\SEO\Head::globalTokens()['site_name'] ?? ''));
?>
<body class="print-page">
    <div class="print-page__bar">
        <a class="btn" href="<?= h(Url::admin('bookings/calendar/sheet') . '?day=' . $day) ?>"><?= icon('angle-left', 'icon icon--sm') ?>Back</a>
        <button type="button" class="btn btn--primary" data-print><?= icon('print', 'icon icon--sm') ?>Print</button>
    </div>

    <article class="print-doc" data-sheet-paper>
        <header class="print-doc__head">
            <div>
                <h1 class="print-doc__title"><?= h(Schedule::DAYS[Schedule::weekday($day)] . ', ' . Schedule::dayName($day)) ?></h1>
                <p><?= h(($site !== '' ? $site . ' · ' : '') . $n((int) $sheet['groups'], 'booking', 'bookings') . ' · ' . $n((int) $sheet['people'], 'person', 'people')) ?></p>
            </div>
        </header>

        <?php if ($sheet['times'] === []): ?>
            <p>Nobody is booked this day.</p>
        <?php endif; ?>
        <?php foreach ($sheet['times'] as $t): ?>
            <h2 class="print-doc__label"><?= h($t['label']) ?> · <?= h($n((int) $t['people'], 'person', 'people')) ?></h2>
            <table class="print-doc__items" data-sheet-paper-time="<?= h($t['starts_at']) ?>">
                <thead>
                    <tr><th>Arrived</th><th>Name</th><th>Offering</th><th class="print-doc__num">People</th><th>Answers</th><th>Phone</th><th>Notes</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($t['bookings'] as $b): ?>
                        <?php if ((string) $b['status'] === 'no_show') { continue; } ?>
                        <tr>
                            <td></td>
                            <td><strong><?= h(trim((string) $b['name']) !== '' ? (string) $b['name'] : 'Booking #' . (int) $b['id']) ?></strong><?= in_array((string) $b['status'], ['requested', 'pending'], true) ? '<br>Not confirmed' : '' ?><?= $b['order_id'] !== null ? '<br>' . ($b['paid'] ? 'Paid' : 'Not paid yet') : '' ?></td>
                            <td><?= h((string) $b['title']) ?></td>
                            <td class="print-doc__num"><?= (int) $b['party'] ?></td>
                            <td><?= implode('<br>', array_map(static fn (array $a): string => h((string) ($a['label'] ?? '') . ': ' . (string) ($a['value'] ?? '')), $b['answer_list'])) ?></td>
                            <td><?= h((string) $b['phone']) ?></td>
                            <td><?= implode('<br>', array_map('h', array_map('strval', $b['notes']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endforeach; ?>
    </article>

    <script src="<?= h(Asset::admin('js/print-page.js')) ?>"></script>
</body>
</html>
