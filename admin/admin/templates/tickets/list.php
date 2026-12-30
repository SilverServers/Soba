<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\TicketStatus;

/**
 * TICKETS: the support tickets' own pool, a page at a time (`TicketController::index()`).
 *
 * IT IS THE SUBMISSIONS LIST (`forms/submission-list.php`): the same
 * `.entry-list--select` grid, heading row, bulk form and `entry-bulk.js`, the
 * same pager. A row is the ticket's subject with who sent it under it, its
 * state where the entry list puts the status chip, with the initials of whoever
 * has it, and when it last moved where the entry list puts its date. Unread is
 * the inbox's unread: bold, and the word.
 *
 * @var array{items: list<array<string, mixed>>, total: int, page: int, pages: int, perPage: int} $list
 * @var array<string, int>  $counts tickets per status
 * @var array<int, array{id: int, name: string, email: string}> $people who can have one
 * @var string $status open (needs a reply and waiting) · needs · waiting · closed · all · spam
 * @var bool   $mine
 * @var string $q
 */

$pageTitle = 'Tickets';
$params    = array_filter(['status' => $status !== 'open' ? $status : null, 'mine' => $mine ? '1' : null, 'q' => $q !== '' ? $q : null]);
$listUrl   = static fn (int $page): string => Url::admin('tickets') . (($p = http_build_query($params + ($page > 1 ? ['page' => $page] : []))) !== '' ? '?' . $p : '');
$noun      = static fn (int $n): string => $n . ' ' . ($n === 1 ? 'ticket' : 'tickets');
// OPEN IS BOTH KINDS OF OPEN: needing a reply and waiting on the customer; each can be looked at alone.
$labels    = ['open' => 'Open', 'needs' => 'Open: needs a reply', 'waiting' => 'Open: waiting on customer', 'closed' => 'Closed', 'all' => 'Every status', 'spam' => 'Spam'];
$tally     = ['open' => $counts['open'] + $counts['waiting'], 'needs' => $counts['open'], 'all' => array_sum($counts) - $counts['spam']] + $counts;
$initials  = static function (array $person): string {
    $parts = preg_split('/\s+/', trim($person['name'])) ?: [];
    $first = mb_substr((string) ($parts[0] ?? ''), 0, 1);
    $last  = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last);
};

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Tickets</h1>
        </div>
        <div class="page__header-actions">
            <a class="btn btn--primary" href="<?= h(Url::admin('tickets/new')) ?>">
                <?= icon('plus', 'icon icon--sm') ?>New ticket
            </a>
        </div>
    </div>

    <?php if (isset($_GET['deleted'])): ?>
        <div class="flashes"><div class="flash flash--success">Ticket deleted.</div></div>
    <?php endif; ?>

    <?php // THE ENTRY LIST'S FILTER BAR: a GET form, so a filtered list has an
          // address. Open is where a day starts, so it is the default. ?>
    <form class="filterbar filterbar--apply" method="get" action="<?= h(Url::admin('tickets')) ?>">
        <div class="filterbar__group">
            <label class="filterbar__field">
                <span class="filterbar__label">Search</span>
                <input class="input input--search" type="search" name="q" value="<?= h($q) ?>"
                       placeholder="Number, name, address or words">
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">Status</span>
                <select class="select" name="status">
                    <?php foreach ($labels as $key => $label): ?>
                        <?php if ($key === 'spam' && $counts['spam'] === 0 && $status !== 'spam') { continue; } ?>
                        <option value="<?= h($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= h($label) ?> (<?= (int) ($tally[$key] ?? 0) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="filterbar__field">
                <span class="filterbar__label">Assigned</span>
                <select class="select" name="mine">
                    <option value="">Anyone</option>
                    <option value="1"<?= $mine ? ' selected' : '' ?>>To me</option>
                </select>
            </label>
        </div>
        <div class="filterbar__actions">
            <?php if ($q !== '' || $mine || $status !== 'open'): ?>
                <span class="filterbar__label"><?= h($noun((int) $list['total'])) ?></span>
                <a class="filterbar__reset" href="<?= h(Url::admin('tickets')) ?>">Clear</a>
            <?php endif; ?>
            <button type="submit" class="btn">Filter</button>
        </div>
    </form>

    <?php if ((int) $list['total'] === 0): ?>
        <div class="empty">
            <?= icon('bell-concierge', 'empty__glyph', '', 28) ?>
            <p class="empty__title"><?= h($q !== '' ? 'No ticket matches' : ['open' => 'Nothing open', 'needs' => 'Nothing needs a reply', 'waiting' => 'Nobody to wait on', 'closed' => 'Nothing closed yet', 'spam' => 'No spam', 'all' => 'No tickets yet'][$status]) ?></p>
        </div>
    <?php else: ?>

    <form id="ticket-bulk" method="post" action="<?= h(Url::admin('tickets/bulk')) ?>"
          data-entry-bulk data-label-one="ticket" data-label-many="tickets"
          data-ask-delete="Delete {n}?"
          data-ask-delete-detail="{Its conversation and files are|Their conversations and files are} removed permanently."
          data-ask-delete-verb="Delete">
        <?= Csrf::field() ?>
        <?php $return = 'tickets' . (($p = http_build_query($params + ((int) $list['page'] > 1 ? ['page' => (int) $list['page']] : []))) !== '' ? '?' . $p : ''); ?>
        <input type="hidden" name="return" value="<?= h($return) ?>">
        <div class="bulk-bar">
            <select class="select select--sm" name="bulk_action" aria-label="Bulk action" data-bulk-action>
                <option value="">Bulk actions</option>
                <option value="read">Mark as read</option>
                <option value="unread">Mark as unread</option>
                <option value="close">Close</option>
                <option value="delete">Delete</option>
            </select>
            <button type="submit" class="btn btn--sm" data-bulk-apply disabled>Apply</button>
        </div>
    </form>

    <div class="list entry-list entry-list--select ticket-list" id="ticket-list">
        <div class="list__row entry-list__head">
            <label class="entry-list__check">
                <input type="checkbox" data-bulk-all aria-label="Select every ticket on this page">
            </label>
            <div class="entry-list__main">Ticket</div>
            <div>Status</div>
            <div class="entry-list__when">Last activity</div>
            <div aria-hidden="true"></div>
        </div>

        <?php foreach ($list['items'] as $t): ?>
            <?php
            $number = (int) $t['number'];
            $isNew  = !(bool) $t['is_read'] && !in_array($t['status'], ['spam', 'closed'], true);
            $who    = isset($t['assigned_to']) ? ($people[(int) $t['assigned_to']] ?? null) : null;
            ?>
            <div class="list__row" data-ticket="<?= $number ?>">
                <label class="entry-list__check">
                    <input type="checkbox" name="ids[]" value="<?= $number ?>" form="ticket-bulk"
                           data-bulk-row data-title="#<?= $number ?> <?= h((string) $t['subject']) ?>"
                           aria-label="Select ticket #<?= $number ?>">
                </label>

                <div class="entry-list__main">
                    <a class="list__row-link list__row-title<?= $isNew ? ' is-unread' : '' ?>"
                       href="<?= h(Url::admin('tickets/' . $number)) ?>"><?= h((string) $t['subject']) ?></a>
                    <div class="list__row-sub">
                        #<?= $number ?> · <?= h((string) $t['name']) ?><?php if ((string) $t['topic'] !== ''): ?> · <?= h((string) $t['topic']) ?><?php endif; ?>
                    </div>
                </div>

                <div class="ticket-list__state">
                    <?= TicketStatus::render((string) $t['status']) ?>
                    <?php if ($who !== null): ?>
                        <span class="ticket-list__who" data-tip="<?= h($who['name']) ?>" aria-label="Assigned to <?= h($who['name']) ?>"><?= h($initials($who)) ?></span>
                    <?php endif; ?>
                </div>

                <div class="list__row-meta">
                    <?php if ($isNew): ?><span>Unread</span><?php endif; ?>
                    <time datetime="<?= h(gmdate('c', (int) strtotime((string) $t['updated_at'] . ' UTC'))) ?>">
                        <?= h(Dates::stamp((string) $t['updated_at'])) ?>
                    </time>
                </div>

                <div class="list__row-actions">
                    <span class="entry-list__view"></span>
                    <a class="btn btn--sm" href="<?= h(Url::admin('tickets/' . $number)) ?>">Open</a>
                    <form class="form-inline" method="post" action="<?= h(Url::admin('tickets/' . $number . '/delete')) ?>"
                          data-confirm="Delete ticket #<?= $number ?>?"
                          data-confirm-detail="Its conversation and files are removed permanently."
                          data-confirm-verb="Delete ticket">
                        <?= Csrf::field() ?>
                        <button type="submit" class="icon-btn" data-tip="Delete ticket" aria-label="Delete ticket">
                            <?= icon('trash-can', 'icon') ?>
                        </button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($list['pages'] > 1): ?>
        <nav class="pager" aria-label="Ticket pages">
            <?php if ($list['page'] > 1): ?>
                <a class="btn btn--sm" href="<?= h($listUrl(1)) ?>">First</a>
                <a class="btn btn--sm" href="<?= h($listUrl((int) $list['page'] - 1)) ?>" rel="prev">Previous</a>
            <?php endif; ?>
            <span class="pager__status">Page <?= (int) $list['page'] ?> of <?= (int) $list['pages'] ?></span>
            <?php if ($list['page'] < $list['pages']): ?>
                <a class="btn btn--sm" href="<?= h($listUrl((int) $list['page'] + 1)) ?>" rel="next">Next</a>
                <a class="btn btn--sm" href="<?= h($listUrl((int) $list['pages'])) ?>">Last</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>

    <?php endif; ?>
</div>

<?php if ((int) $list['total'] > 0): ?>
    <script src="<?= h(Asset::admin('js/entry-bulk.js')) ?>"></script>
<?php endif; ?>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
