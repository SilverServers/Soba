<?php

declare(strict_types=1);

use Cms\Controllers\Admin\SecurityController;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Security\ClientIp;
use Cms\Security\SecurityLog;
use Cms\Ui\SecurityScreens;

/**
 * SECURITY → OVERVIEW — how much has been thrown at the door, and whether the
 * locks are on. A FRAGMENT: `SecurityController` owns the layout.
 *
 * ── THREE THINGS, EACH ONCE ─────────────────────────────────────────────────
 *   the COUNTS for a period       the dashboard's own stat cards, each one a
 *                                 way into the log tab it counts
 *   what is ON                    every section of the other screens, with its
 *                                 settings in a word and a way to change them
 *   the LATEST few events         the log's own row, newest first
 *
 * @var string                     $period  today | 7 | 14 | last-month
 * @var array<string, int>         $counts  failed, lockouts, sign-ins, active
 * @var list<array<string, mixed>> $recent
 */

$periodUrl = static fn (string $p): string => Url::admin('security') . ($p === '7' ? '' : '?period=' . $p);
$logUrl    = static fn (string $tab): string => Url::admin('security/activity') . '?tab=' . $tab;

// THREE COUNTS: successful, failed, locked out — addresses and usernames
// alike, as the Lockouts tab the card opens lists both.
// "Locked out NOW" is not a fourth card — the Lockouts tab is where the ones in
// force are listed, each with the Lift that acts on it (one fact, one place).
$cards = [
    ['sign-ins', 'arrow-right-to-bracket', 'Sign-ins',        $counts['sign-ins']],
    ['failed',   'x',                      'Failed sign-ins', $counts['failed']],
    ['lockouts', 'lock',                   'Lockouts',        $counts['lockouts']],
];

$chip = static function (string $glyph, string $label, string $mod = ''): string {
    return '<span class="status status--phrase' . ($mod !== '' ? ' ' . $mod : '') . '">'
        . icon($glyph, 'status__icon') . h($label) . '</span>';
};
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Security</h1>
        </div>
    </div>

    <?php // THE PERIOD SELECTOR, as the tabs every screen here uses. ?>
    <div class="tabs">
        <?php foreach (SecurityController::PERIODS as $key => $label): ?>
            <a class="tabs__tab<?= $period === (string) $key ? ' is-active' : '' ?>"
               <?= $period === (string) $key ? 'aria-current="page"' : '' ?>
               href="<?= h($periodUrl((string) $key)) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="card-grid">
        <?php foreach ($cards as [$tab, $glyph, $label, $n]): ?>
            <a class="card stat" href="<?= h($logUrl($tab)) ?>">
                <div class="card__head">
                    <?= icon($glyph, 'card__glyph icon icon--lg') ?>
                    <strong><?= h($label) ?></strong>
                </div>
                <p class="stat__n"><?= (int) $n ?></p>
            </a>
        <?php endforeach; ?>
    </div>

    <?php // EVERY SETTING SECURITY HAS, under the screen it is on, each with
          // how it stands and the way to it: `SecurityScreens` lists them, so
          // a protection cannot be built and left off here. ?>
    <div class="panel__section">
        <div class="panel__heading">
            <h3>What is on</h3>
        </div>

        <div class="list entry-list">
            <?php foreach (SecurityScreens::SECTIONS as $screen => $sections): ?>
                <div class="list__group-header"><?= h(SecurityScreens::SCREENS[$screen]) ?></div>
                <?php foreach ($sections as $section => [$title]): ?>
                    <?php $state = SecurityScreens::state($section); ?>
                    <div class="list__row">
                        <div class="entry-list__main">
                            <a class="list__row-link list__row-title" href="<?= h(SecurityScreens::href($section)) ?>"><?= h($title) ?></a>
                            <div class="list__row-sub"><?= h($state['says']) ?></div>
                        </div>
                        <div><?= $chip(...$state['chip']) ?></div>
                        <div class="list__row-meta"></div>
                        <div class="list__row-actions">
                            <a class="btn btn--sm" href="<?= h(SecurityScreens::href($section)) ?>"><?= $section === 'files' || $section === 'temporary' ? 'Open' : 'Change' ?></a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="panel__section">
        <div class="panel__heading">
            <h3>Recent activity</h3>
        </div>

        <?php if ($recent === []): ?>
            <div class="empty">
                <?= icon('signal', 'empty__glyph', '', 28) ?>
                <p class="empty__title">Nothing yet</p>
            </div>
        <?php else: ?>
            <div class="list entry-list">
                <?php foreach ($recent as $row): ?>
                    <?php
                    $name = trim((string) ($row['username'] ?? ''));
                    [$glyph, $label, $mod] = SecurityLog::describe($row);
                    ?>
                    <div class="list__row">
                        <div class="entry-list__main">
                            <?php if ((string) $row['event'] === SecurityLog::FILES_CHANGED): ?>
                                <?php // The site's own finding: what changed, not who asked. ?>
                                <a class="list__row-link list__row-title" href="<?= h(SecurityScreens::href('files')) ?>">Core files</a>
                                <div class="list__row-sub"><?= h((string) ($row['detail'] ?? '')) ?></div>
                            <?php else: ?>
                                <span class="list__row-title"><?= $name !== '' ? h($name) : h(ClientIp::display((string) $row['ip'])) ?></span>
                                <div class="list__row-sub">
                                    <?= h(SecurityLog::browser($row['user_agent'] ?? null)) ?>
                                    · <?= h(ClientIp::display((string) $row['ip'])) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div><?= $chip($glyph, $label, $mod) ?></div>
                        <div class="list__row-meta">
                            <span><?= h(Dates::stamp((string) $row['created_at'])) ?></span>
                        </div>
                        <div class="list__row-actions"></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p>
                <a class="link link--xs" href="<?= h($logUrl('failed')) ?>">All activity</a>
            </p>
        <?php endif; ?>
    </div>

</div>
