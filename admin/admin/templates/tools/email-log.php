<?php

declare(strict_types=1);

use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Mail\Mailer;
use Cms\Mail\Sent;
use Cms\Ui\MailOutcome;

/**
 * TOOLS → EMAIL LOG (`Controllers\Admin\EmailLogController`): every email the
 * site sent in the last ninety days, newest first, each with who it went to,
 * its subject, when, the way it went, and what came of it, the reason when it
 * was not sent. Found as the entry list finds its entries: a `.filterbar--apply`
 * GET form and the entry list's pager. Never a message's body: a sign-in link
 * or a receipt is its recipient's.
 *
 * @var array{q: string, outcome: string} $filters
 * @var array{items: list<array<string, mixed>>, total: int} $found
 * @var int $page
 * @var int $pages
 */

$filtering = $filters['q'] !== '' || $filters['outcome'] !== '';
$keep      = array_filter(['q' => $filters['q'], 'outcome' => $filters['outcome']], static fn (string $v): bool => $v !== '');
$listUrl   = static fn (int $to): string => Url::admin('tools/email-log') . ($keep + ($to > 1 ? ['page' => $to] : []) !== [] ? '?' . http_build_query($keep + ($to > 1 ? ['page' => $to] : [])) : '');
$via       = ['smtp' => 'by SMTP', 'server' => "by the server's mail", 'brevo' => 'by Brevo', 'microsoft' => 'by Microsoft 365', 'log' => 'to the mail file'];

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Email log</h1>
            <p class="page__subtitle"><?= Mailer::paused() ? 'Sending is paused (Settings → Email): each email is held and listed here.' : 'Every email the site sent in the last ' . Sent::KEEP_DAYS . ' days, and what came of it.' ?></p>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h(Url::admin('settings/email')) ?>"><?= icon('mail', 'icon icon--sm') ?>Email settings</a>
        </div>
    </div>

    <form class="filterbar filterbar--apply" method="get" action="<?= h(Url::admin('tools/email-log')) ?>" data-mail-log-filter>
        <div class="filterbar__group">
            <label class="filterbar__field">
                <span class="filterbar__label">Search</span>
                <input class="input input--search" type="search" name="q" value="<?= h($filters['q']) ?>" placeholder="An address or a subject">
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">What came of it</span>
                <select class="select" name="outcome">
                    <option value="">Anything</option>
                    <?php foreach (Sent::OUTCOMES as $key => $label): ?>
                        <option value="<?= h($key) ?>"<?= $filters['outcome'] === $key ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <div class="filterbar__actions">
            <?php if ($filtering): ?>
                <span class="filterbar__label" data-filter-count><?= (int) $found['total'] ?> found</span>
                <a class="filterbar__reset" href="<?= h(Url::admin('tools/email-log')) ?>">Clear</a>
            <?php endif; ?>
            <button type="submit" class="btn">Filter</button>
        </div>
    </form>

    <?php if ($found['items'] === []): ?>
        <div class="empty" data-mail-log-empty>
            <?= icon('list-ol', 'empty__glyph', '', 28) ?>
            <p class="empty__title"><?= $filtering ? 'No email matches' : 'No email yet' ?></p>
            <p class="empty__text"><?= $filtering ? '<a class="link" href="' . h(Url::admin('tools/email-log')) . '">Show every email</a>' : 'Each email the site sends is listed here, with what came of it.' ?></p>
        </div>
    <?php else: ?>
        <div class="list entry-list" id="mail-log">
            <?php foreach ($found['items'] as $m): ?>
                <div class="list__row" data-mail-log-row="<?= h((string) $m['outcome']) ?>">
                    <div class="entry-list__main">
                        <span class="list__row-title"><?= h((string) $m['subject'] !== '' ? (string) $m['subject'] : '(no subject)') ?></span>
                        <div class="list__row-sub"><?= h((string) $m['recipients']) ?><?= isset($via[(string) $m['via']]) ? ' · ' . h($via[(string) $m['via']]) : '' ?></div>
                        <?php if ((string) $m['error'] !== ''): ?>
                            <div class="list__row-sub" data-mail-log-why><?= h(ucfirst((string) $m['error'])) ?></div>
                        <?php endif; ?>
                    </div>
                    <div><?= MailOutcome::render((string) $m['outcome']) ?></div>
                    <div class="list__row-meta"><span><?= h(Dates::stamp((string) $m['sent_at'])) ?></span></div>
                    <div class="list__row-actions"></div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($pages > 1): ?>
            <nav class="pager" aria-label="Email log pages">
                <?php if ($page > 1): ?>
                    <a class="btn btn--sm" href="<?= h($listUrl(1)) ?>">First</a>
                    <a class="btn btn--sm" href="<?= h($listUrl($page - 1)) ?>" rel="prev">Previous</a>
                <?php endif; ?>
                <form class="pager__jump" method="get" action="<?= h(Url::admin('tools/email-log')) ?>">
                    <?php foreach ($keep as $keepName => $keepValue): ?>
                        <input type="hidden" name="<?= h((string) $keepName) ?>" value="<?= h((string) $keepValue) ?>">
                    <?php endforeach; ?>
                    <label class="pager__status">
                        Page
                        <input class="input input--sm input--count" type="number" name="page" min="1" max="<?= (int) $pages ?>" value="<?= (int) $page ?>" aria-label="Page number">
                        of <?= (int) $pages ?>
                    </label>
                </form>
                <?php if ($page < $pages): ?>
                    <a class="btn btn--sm" href="<?= h($listUrl($page + 1)) ?>" rel="next">Next</a>
                    <a class="btn btn--sm" href="<?= h($listUrl($pages)) ?>">Last</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
