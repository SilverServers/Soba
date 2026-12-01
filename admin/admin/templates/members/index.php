<?php

declare(strict_types=1);

use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Members\Member;
use Cms\Security\Csrf;

/**
 * MEMBERS — everyone with an account on the public site, newest first
 * (`Members\Member::all()`): their name and address, when they joined and
 * last signed in, and their orders. A row opens the member.
 *
 * ── THE FILTER IS A ROUND-TRIP ──────────────────────────────────────────────
 * `.filterbar--apply`, as the customers' list: a GET form with a search and a
 * status, so a view is an address that can be sent on.
 *
 * ── ONE COURSE TO MANY ──────────────────────────────────────────────────────
 * With a course to give, each row has a tick box and the bulk bar gives one
 * course to every member ticked, each emailed when Email each of them is
 * ticked (`Members\Access`): the orders list's bar and `entry-bulk.js`. It
 * posts at once, as a status move there does: nothing is taken away, and
 * each member's screen revokes what was given in error.
 *
 * @var list<array<string, mixed>> $members
 * @var list<array<string, mixed>> $courses every course staff can give
 * @var string                     $search
 * @var string                     $status
 * @var int                        $total
 * @var string|null                $said
 */

$count  = count($members);
$select = $courses !== [] && $members !== [];

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Members</h1>
            <?php if ($total > 0): ?>
                <p class="page__subtitle"><?= $total ?> <?= $total === 1 ? 'member' : 'members' ?></p>
            <?php endif; ?>
        </div>
        <div class="page__header-actions">
            <a class="btn btn--primary" href="<?= h(Url::admin('members/new')) ?>" data-members-add>
                <?= icon('plus', 'icon icon--sm') ?>Add a member
            </a>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <div class="flash flash--success" data-members-said><?= h($said) ?></div>
    <?php endif; ?>

    <?php if ($total === 0): ?>
        <div class="empty">
            <?= icon('user-solid', 'empty__glyph', '', 28) ?>
            <p class="empty__title">No members yet</p>
            <p class="empty__text">
                A member appears here when they make an account on the site,
                which Settings → General → Membership allows, or when you add one.
            </p>
        </div>
    <?php else: ?>
        <form class="filterbar filterbar--apply" method="get" action="<?= h(Url::admin('members')) ?>">
            <div class="filterbar__group">
                <label class="filterbar__field">
                    <span class="filterbar__label">Search</span>
                    <input class="input input--search" type="search" name="s" value="<?= h($search) ?>" placeholder="Name or email">
                </label>
                <label class="filterbar__field">
                    <span class="filterbar__label">Status</span>
                    <select class="select" name="status">
                        <option value="">Any</option>
                        <?php foreach (Member::STATUSES as $key => $words): ?>
                            <option value="<?= h($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= h($words) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="filterbar__actions">
                <?php if ($search !== '' || $status !== ''): ?>
                    <span class="filterbar__label"><?= $count ?> found</span>
                    <a class="filterbar__reset" href="<?= h(Url::admin('members')) ?>">Clear</a>
                <?php endif; ?>
                <button type="submit" class="btn">Filter</button>
            </div>
        </form>

        <?php if ($members === []): ?>
            <div class="empty" data-filter-empty>
                <?= icon('magnifying-glass', 'empty__glyph', '', 28) ?>
                <p class="empty__title">No member matches that search</p>
            </div>
        <?php else: ?>
            <?php if ($select): ?>
                <?php // EACH COURSE GIVEN ASKS FIRST, naming it and how many (`entry-bulk.js`'s data-ask-{action}). ?>
                <form id="member-bulk" method="post" action="<?= h(Url::admin('members/bulk')) ?>"
                      data-entry-bulk data-label-one="member" data-label-many="members"
                      <?php foreach ($courses as $c): ?>
                          data-ask-give-<?= (int) $c['id'] ?>="Give {n} access to <?= h($c['title']) ?>?"
                          data-ask-give-<?= (int) $c['id'] ?>-detail="{They|Each of them} can open it at once, and {keep|keeps} it until it is revoked on {their|their own} screen. With Email each of them ticked, they are told."
                          data-ask-give-<?= (int) $c['id'] ?>-verb="Give access"
                      <?php endforeach; ?>>
                    <?= Csrf::field() ?>
                    <div class="bulk-bar">
                        <label class="entry-list__check member-list__all">
                            <input type="checkbox" data-bulk-all aria-label="Select every member shown">
                        </label>
                        <select class="select select--sm" name="bulk_action" aria-label="Bulk action" data-bulk-action>
                            <option value="">Bulk actions</option>
                            <?php foreach ($courses as $c): ?>
                                <option value="give-<?= (int) $c['id'] ?>">Give access to <?= h($c['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="check-list__row check-list__row--inline">
                            <input type="checkbox" name="tell" value="1" data-members-tell>
                            Email each of them
                        </label>
                        <button type="submit" class="btn btn--sm" data-bulk-apply disabled>Apply</button>
                    </div>
                </form>
            <?php endif; ?>
            <div class="list entry-list member-list<?= $select ? ' member-list--select' : '' ?>" id="member-list">
                <?php foreach ($members as $m): ?>
                    <?php $href = Url::admin('members/' . (int) $m['id']); ?>
                    <?php $named = (string) ($m['name'] !== '' ? $m['name'] : $m['email']); ?>
                    <div class="list__row" data-member="<?= h((string) $m['email']) ?>" data-row-href="<?= h($href) ?>">
                        <?php if ($select): ?>
                            <label class="entry-list__check">
                                <input type="checkbox" name="ids[]" value="<?= (int) $m['id'] ?>" form="member-bulk" data-bulk-row
                                       data-title="<?= h($named) ?>" aria-label="Select <?= h($named) ?>">
                            </label>
                        <?php endif; ?>
                        <div class="entry-list__main">
                            <a class="list__row-link list__row-title" href="<?= h($href) ?>">
                                <?= h((string) ($m['name'] !== '' ? $m['name'] : $m['email'])) ?>
                            </a>
                            <div class="list__row-sub">
                                <?= h(implode(' · ', array_filter([
                                    (string) $m['email'],
                                    'joined ' . Dates::short((string) $m['created_at']),
                                    $m['last_sign_in_at'] !== null ? 'last signed in ' . Dates::short((string) $m['last_sign_in_at']) : 'never signed in',
                                ]))) ?>
                            </div>
                        </div>
                        <div class="list__row-meta">
                            <?php if ((string) $m['status'] === 'suspended'): ?>
                                <strong>Suspended</strong>
                            <?php endif; ?>
                            <span><?= (int) $m['order_count'] ?> <?= (int) $m['order_count'] === 1 ? 'order' : 'orders' ?></span>
                        </div>
                        <div class="list__row-actions">
                            <a class="btn btn--sm" href="<?= h($href) ?>">Open</a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php if ($select): ?>
    <script src="<?= h(\Cms\Helpers\Asset::admin('js/entry-bulk.js')) ?>"></script>
<?php endif; ?>
<?php // confirm.js OWNS THE DIALOG each course given asks in (`data-ask-give-{id}`). ?>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
