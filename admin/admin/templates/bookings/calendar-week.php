<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;

/**
 * BOOKINGS → CALENDAR, A WEEK: Monday to Sunday, each day with its start
 * times and who is booked at each (a first name and an initial, and the
 * party), or what is still open, or why nothing runs. A day opens it.
 *
 * @var string $day
 * @var array<string, array<string, mixed>> $days `Bookings\Board::week()`
 */

$today  = Dates::today();
$first  = array_key_first($days);
$last   = array_key_last($days);
$n      = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
$view   = 'week';
$title  = Schedule::spanName((string) $first, (string) $last);
$sub    = $today >= $first && $today <= $last ? 'This week' : (new DateTimeImmutable((string) $first))->format('Y');
$prev   = (new DateTimeImmutable((string) $first))->modify('-7 days')->format('Y-m-d');
$next   = (new DateTimeImmutable((string) $first))->modify('+7 days')->format('Y-m-d');
$short  = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [$name];

    return $parts[0] . (isset($parts[1]) ? ' ' . mb_substr($parts[1], 0, 1) . '.' : '');
};

ob_start();
?>
<div class="page">
    <?php require __DIR__ . '/calendar-head.php'; ?>

    <div class="form-main">
        <div class="form-card">
            <div class="form-card__section">
            <?= panel_title('Monday to Sunday', 'booking-day') ?>
            <div class="list list--bleed entry-list" data-calendar-week>
                <?php foreach ($days as $d => $board): ?>
                    <?php $plan = $board['plan']; ?>
                    <div class="list__row" data-calendar-week-day="<?= h($d) ?>">
                        <div class="entry-list__main">
                            <a class="list__row-link list__row-title" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $d) ?>"><?= h(Schedule::DAYS[Schedule::weekday($d)] . ', ' . Schedule::dayName($d)) ?><?= $d === $today ? ', today' : '' ?></a>
                            <?php if ($board['times'] === []): ?>
                                <div class="list__row-sub"><?= h($plan['season'] === null ? 'Outside every season' : 'Nothing runs on ' . Schedule::DAYS[Schedule::weekday($d)] . 's') ?></div>
                            <?php elseif ($board['closed_day']): ?>
                                <div class="list__row-sub">Closed<?= $board['reasons'] !== [] ? ': ' . h(implode(', ', $board['reasons'])) : '' ?><?= $board['groups'] > 0 ? ' · ' . h($n((int) $board['groups'], 'booking', 'bookings')) . ' still on it' : '' ?></div>
                            <?php else: ?>
                                <?php foreach ($board['times'] as $t): ?>
                                    <?php
                                    $who = [];
                                    foreach ($t['bookings'] as $b) {
                                        if ((string) $b['status'] !== 'no_show') {
                                            $who[] = $short(trim((string) $b['name']) !== '' ? (string) $b['name'] : '#' . (int) $b['id']) . ' (' . (int) $b['party'] . ')'
                                                . ((string) $b['status'] === 'requested' ? ', to confirm' : '');
                                        }
                                    }
                                    $open = array_filter($t['offerings'], static fn (array $o): bool => $o['status'] === 'open' && !$o['started'] && (int) $o['left'] > 0);
                                    // A PART OF THE DAY ASKED FOR (`Bookings\Request`) has its requests and no places to tell.
                                    $what = $t['request'] ? [] : [$t['closed'] ? 'closed' : ($open !== [] ? ($who !== [] ? 'room for more' : 'open') : ($who !== [] ? 'full' : 'no room'))];
                                    ?>
                                    <div class="list__row-sub" data-calendar-week-time="<?= h($t['starts_at']) ?>"><?= h($t['label']) ?>: <?= h(implode(', ', array_merge($who, $what))) ?></div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            </div>
        </div>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
