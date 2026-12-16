<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\BookingStatus;

/**
 * BOOKINGS → CALENDAR, A DAY (`Controllers\Admin\BookingCalendarController`):
 * the day at a glance with the day sheet and Email everyone; each start time
 * with who is booked and, for each offering then, what is still open, Book or
 * Book anyway; a time's own screen from its heading; the day closed and
 * reopened; and beside it, what needs staff.
 *
 * @var string $day
 * @var array<string, mixed> $board `Bookings\Board::day()`
 * @var array{requests: list<array<string, mixed>>, closed: list<array<string, mixed>>} $needs
 * @var array<string, mixed>|null $nextSeason
 * @var array{text: string, refused: bool}|null $said
 */

$today  = Dates::today();
$plan   = $board['plan'];
$n      = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
$prev   = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
$next   = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
$view   = 'day';
$title  = Schedule::DAYS[Schedule::weekday($day)] . ', ' . Schedule::dayName($day);
$sub    = $day === $today ? 'Today' : ($day === (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d') ? 'Tomorrow'
        : ($plan['season'] !== null ? Schedule::spanName((string) $plan['season']['opens_on'], (string) $plan['season']['closes_on']) : 'Outside every season'));
$newUrl = static fn (?int $timeId = null): string => Url::admin('bookings/new') . '?' . http_build_query(['day' => $day] + ($timeId !== null ? ['time' => $timeId] : []));
$names  = static function (array $rows) use ($n): string {
    $bits = [];
    foreach (array_slice($rows, 0, 2) as $r) {
        $bits[] = (trim((string) $r['name']) !== '' ? trim((string) $r['name']) : 'Booking #' . (int) $r['id']) . ' · ' . Staff::when($r);
    }

    return implode(' · ', $bits) . (count($rows) > 2 ? ' and ' . (count($rows) - 2) . ' more' : '');
};
$byTime = [];
foreach ($board['times'] as $t) {
    $live = count(array_filter($t['bookings'], static fn (array $b): bool => (string) $b['status'] !== 'no_show'));
    if ($live > 0) {
        $byTime[] = $t['label'] . ' (' . $live . ')';
    }
}

ob_start();
?>
<div class="page">
    <?php require __DIR__ . '/calendar-head.php'; ?>

    <?php if ($said !== null): ?>
        <?php if ($said['refused']): ?>
            <div class="alert alert--danger" data-calendar-refused>
                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                <div class="alert__body"><p class="alert__title"><?= h($said['text']) ?></p></div>
            </div>
        <?php else: ?>
            <div class="flash flash--success" data-calendar-said><?= h($said['text']) ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="panel__grid">
        <div class="form-main">
        <div class="form-card" data-calendar-day="<?= h($day) ?>">

            <?php if ($board['groups'] > 0): ?>
                <div class="form-card__section" data-calendar-summary>
                    <?= panel_title($n($board['groups'], 'booking', 'bookings') . ' · ' . $n($board['people'], 'person', 'people'), 'booking') ?>
                    <p class="form-help"><?= h(implode(', ', $byTime)) ?><?= $board['to_confirm'] > 0 ? ' · ' . (int) $board['to_confirm'] . ' to confirm' : '' ?></p>
                    <div class="form-actions form-actions--bare">
                        <a class="btn btn--primary" href="<?= h(Url::admin('bookings/calendar/sheet') . '?day=' . $day) ?>" data-calendar-sheet>
                            <?= icon('list-check', 'icon icon--sm') ?>Day sheet
                        </a>
                        <a class="btn" href="<?= h(Url::admin('bookings/calendar/email') . '?day=' . $day) ?>" data-calendar-email>
                            <?= icon('paper-plane', 'icon icon--sm') ?>Email everyone
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($board['closed_day']): ?>
                <div class="form-card__section" data-calendar-closed-day>
                    <?= panel_title('Closed' . ($board['reasons'] !== [] ? ': ' . implode(', ', $board['reasons']) : ''), 'day-closed') ?>
                    <p class="form-help">Customers cannot book this day.</p>
                    <form method="post" action="<?= h(Url::admin('bookings/calendar/reopen')) ?>">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="day" value="<?= h($day) ?>">
                        <div class="form-actions form-actions--bare">
                            <button type="submit" class="btn" data-calendar-reopen-day>Reopen this day</button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <?php if ($board['times'] === []): ?>
                <div class="form-card__section" data-calendar-empty>
                    <?= panel_title('Nothing runs this day', 'booking-time') ?>
                    <?php if ($plan['season'] === null): ?>
                        <p class="form-help">It is outside every season.<?php if ($nextSeason !== null): ?>
                            The season from <?= h(Schedule::dayName((string) $nextSeason['opens_on'])) ?> opens then:
                            <a class="link" href="<?= h(Url::admin('bookings/calendar') . '?day=' . $nextSeason['opens_on']) ?>" data-calendar-next-season>go to its first day</a>.
                        <?php else: ?>
                            <a class="link" href="<?= h(Url::admin('bookings/schedule')) ?>">The schedule</a> says when things run.
                        <?php endif; ?></p>
                    <?php elseif (!$plan['runs']): ?>
                        <p class="form-help">Nothing runs on <?= h(Schedule::DAYS[Schedule::weekday($day)]) ?>s.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach ($board['times'] as $t): ?>
                <?php
                $live = array_values(array_filter($t['bookings'], static fn (array $b): bool => (string) $b['status'] !== 'no_show'));
                $meta = $t['closed'] ? 'Closed' . ($t['reason'] !== '' && $t['reason'] !== Schedule::CLOSED ? ': ' . $t['reason'] : '')
                      : $n((int) $t['at_once'], 'group', 'groups') . ' at once · ' . ($live === [] ? 'nobody booked' : $n(count($live), 'booking', 'bookings'));
                $timeUrl = Url::admin('bookings/calendar/time') . '?' . http_build_query(['day' => $day, 'time' => $t['starts_at']]);
                ?>
                <div class="form-card__section" data-calendar-time="<?= h($t['starts_at']) ?>">
                    <?= panel_title($t['label'], 'booking-time') ?>
                    <p class="form-help" data-calendar-time-meta><?= h($meta) ?><?php if ($t['scheduled']): ?>
                        · <a class="link" href="<?= h($timeUrl) ?>" data-calendar-time-open>Change this time</a><?php endif; ?></p>

                    <?php if ($t['closed_here']): ?>
                        <form method="post" action="<?= h(Url::admin('bookings/calendar/reopen')) ?>">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="day" value="<?= h($day) ?>">
                            <input type="hidden" name="time" value="<?= h($t['starts_at']) ?>">
                            <div class="form-actions form-actions--bare">
                                <button type="submit" class="btn" data-calendar-reopen-time>Reopen <?= h($t['label']) ?></button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php // ONE LIST, WHO IS BOOKED THEN AND WHAT IS STILL OPEN: a bleeding
                          // list is a section's last thing, so the two cannot be two. ?>
                    <div class="list list--bleed entry-list" data-calendar-open>
                            <?php foreach ($t['bookings'] as $b): ?>
                                <?php
                                $start = new DateTimeImmutable((string) $b['day'] . ' ' . (string) $b['starts_at']);
                                $end   = $start->modify('+' . max(1, (int) $b['minutes']) . ' minutes');
                                ?>
                                <div class="list__row" data-calendar-booking="<?= (int) $b['id'] ?>">
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h(Url::admin('bookings/' . (int) $b['id'])) ?>"><?= h(trim((string) $b['name']) !== '' ? (string) $b['name'] : 'Booking #' . (int) $b['id']) ?></a>
                                        <div class="list__row-sub"><?= h((string) $b['title']) ?> · <?= h(Schedule::timeName($start->format('H:i:s'))) ?> to <?= h(Schedule::timeName($end->format('H:i:s'))) ?> · <?= h(Staff::people((int) $b['party'])) ?></div>
                                    </div>
                                    <div><?= BookingStatus::render((string) $b['status']) ?></div>
                                    <div class="list__row-meta"><?php if ((string) $b['phone'] !== ''): ?><span><?= h((string) $b['phone']) ?></span><?php endif; ?></div>
                                    <div class="list__row-actions"></div>
                                </div>
                            <?php endforeach; ?>
                        <?php foreach ($t['offerings'] as $o): ?>
                            <?php
                            $state = $o['status'] !== 'open' ? 'Closed' . (trim((string) $o['note']) !== '' && trim((string) $o['note']) !== Schedule::CLOSED ? ': ' . trim((string) $o['note']) : '')
                                   : ($o['started'] ? 'Started' : ((int) $o['left'] > 0 ? ((int) $o['booked'] > 0 ? (int) $o['left'] . ' left' : 'Open, up to ' . $n((int) $o['left'], 'person', 'people')) : 'Full'));
                            $book  = $o['status'] === 'open' && !$o['started'] && (int) $o['left'] > 0;
                            ?>
                            <div class="list__row" data-calendar-offering="<?= (int) $o['id'] ?>">
                                <div class="entry-list__main">
                                    <span class="list__row-title"><?= h((string) $o['title']) ?></span>
                                    <div class="list__row-sub" data-calendar-state><?= h($state) ?></div>
                                </div>
                                <div></div>
                                <div class="list__row-meta"></div>
                                <div class="list__row-actions">
                                    <?php if ($book): ?>
                                        <a class="btn btn--sm" href="<?= h($newUrl((int) $o['id'])) ?>" data-calendar-book><?= icon('plus', 'icon icon--sm') ?>Book</a>
                                    <?php elseif (!$o['started']): ?>
                                        <a class="btn btn--sm" href="<?= h($newUrl((int) $o['id'])) ?>" data-calendar-book-anyway>Book anyway</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="form-card__section" data-calendar-actions>
                <?php if ($board['times'] !== []): ?>
                    <p class="form-help" data-calendar-pool><?= (int) $board['pool'] > 0 ? 'At most ' . $n((int) $board['pool'], 'person', 'people') . ' out at once' : 'No limit on people out at once' ?><?= $board['people'] > 0 ? ' · ' . $n((int) $board['people'], 'person', 'people') . ' booked' : '' ?></p>
                    <?php if ($board['online_closed'] && !$board['closed_day']): ?>
                        <p class="form-help" data-calendar-online-closed>Booking online has closed for this day; it can still be booked here.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="form-actions form-actions--bare">
                    <?php if ($plan['runs'] && !$board['closed_day']): ?>
                        <a class="btn" href="<?= h(Url::admin('bookings/calendar/close') . '?day=' . $day) ?>" data-calendar-close-day><?= icon('lock', 'icon icon--sm') ?>Close this day</a>
                    <?php endif; ?>
                    <a class="btn" href="<?= h($newUrl()) ?>" data-calendar-new><?= icon('plus', 'icon icon--sm') ?>New booking</a>
                    <?php if ($day !== $today): ?>
                        <a class="btn" href="<?= h(Url::admin('bookings/calendar')) ?>" data-calendar-today>Today</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        </div>

        <div class="form-aside">
            <div class="form-card" data-calendar-needs>
                <div class="form-card__section">
                    <?= panel_title('Needs you', 'needs-you') ?>
                    <?php if ($needs['requests'] === [] && $needs['closed'] === []): ?>
                        <p class="form-help" data-calendar-needs-none>Nothing waits on you.</p>
                    <?php else: ?>
                        <div class="list list--bleed">
                            <?php if ($needs['requests'] !== []): ?>
                                <div class="list__row" data-calendar-needs-requests>
                                    <div>
                                        <a class="list__row-link list__row-title" href="<?= h(Url::admin('bookings') . '?' . http_build_query(['from' => '', 'status' => 'requested'])) ?>"><?= h($n(count($needs['requests']), 'request', 'requests')) ?> to confirm</a>
                                        <div class="list__row-sub"><?= h($names($needs['requests'])) ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <?php if ($needs['closed'] !== []): ?>
                                <?php $first = $needs['closed'][0]; ?>
                                <div class="list__row" data-calendar-needs-closed>
                                    <div>
                                        <a class="list__row-link list__row-title" href="<?= h(count($needs['closed']) === 1 ? Url::admin('bookings/' . (int) $first['id']) : Url::admin('bookings/calendar') . '?day=' . $first['day']) ?>"><?= h($n(count($needs['closed']), 'booking', 'bookings')) ?> on a closed time</a>
                                        <div class="list__row-sub"><?= h($names($needs['closed'])) ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
