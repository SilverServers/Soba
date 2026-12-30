<?php

declare(strict_types=1);

use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\SEO\Head;
use Cms\Ui\Sidebar;
use Cms\Ui\Status;

/**
 * THE DASHBOARD — where every admin session starts.
 *
 * ── WHAT IT IS FOR ──────────────────────────────────────────────────────────
 * Three questions, in the order a site owner actually asks them:
 *
 *   1. Is anything waiting for me?   unread form submissions
 *   2. What is on this site?         one card per Content Type, from the Registry
 *   3. What was I last doing?        the eight most recently edited entries
 *
 * ── AND WHAT IT IS DELIBERATELY NOT ─────────────────────────────────────────
 * There is no "Welcome back, admin!", no "Here's what's happening with your
 * site", and no tips panel. Greeting the user is the purest form of telling: it
 * occupies the most valuable space on the screen to say something they already
 * know. The h1 is the SITE'S NAME, which answers a question they may genuinely
 * have — *which* site am I editing — and which "Dashboard" does not.
 *
 * A NEW SITE'S NEXT STEPS are not a greeting (`Ui\Welcome`): on a site just
 * set up, each is a link to where that step is done, as the cards below are,
 * until an administrator hides them for good.
 *
 * The counts are not bars. A bar is for a number you compare, and "5 News
 * against 3 Events" is not a comparison anyone makes; the number is the fact.
 * Recent activity reuses the entry list's exact row vocabulary, so the two
 * screens read as one system rather than two takes on a list.
 *
 * EACH OF THE CMS'S OWN is drawn where the controller read it, which is
 * where the site lets this account see it (`Site\DashboardPanels::own()`):
 * a panel's rows are null, or false, or 0, where it is not.
 *
 * @var list<array{label:string,label_single:string,admin_slug:string,menu_icon:string,count:int}>|null $stats
 * @var int|null                   $pageCount
 * @var array<string, int>|null    $monthSales  this month's sales (`Commerce\Reports::summary()`), or null when not shown
 * @var bool                       $nextSteps   whether a new site's next steps are shown
 * @var int                        $unreadSubmissions
 * @var int                        $unreadTickets     support tickets nobody has opened, their own pool
 * A SITE'S OWN PANELS come first (`Site\DashboardPanels`): what its code
 * declares in admin/config/dashboard.php, each its title over a card, in a
 * row of twelve columns shared by width; and, where the site asks, in place
 * of everything below them.
 *
 * @var list<array<string, mixed>>|null $recentPosts
 * @var list<array<string, mixed>> $coursePanel the courses most recently changed, with members and lessons; [] for none or no right to them
 * @var list<array<string, mixed>>|null $memberPanel the newest members, or null when not shown
 * @var list<array<string, mixed>>|null $salesPanel  the latest paid orders, or null when not shown
 * @var list<array<string, mixed>> $sitePanels  the site's panels this account sees
 * @var bool                       $ownPanels   whether the CMS's own are drawn
 * @var array<string, mixed>       $user
 */

$siteName  = \Cms\SEO\Head::globalTokens()['site_name'];
$pageTitle = 'Dashboard';

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($siteName) ?></h1>
        </div>
    </div>

    <?php if ($sitePanels !== []): ?>
        <div class="dashboard-panels" data-site-panels>
            <?php foreach ($sitePanels as $panel): ?>
                <section class="panel__section dashboard-panel dashboard-panel--<?= h((string) $panel['width']) ?>" data-site-panel="<?= h((string) $panel['key']) ?>">
                    <div class="panel__heading">
                        <h3><?= h((string) $panel['title']) ?></h3>
                    </div>
                    <?php // THE SITE'S OWN HTML, printed as its code gives it. ?>
                    <div class="card dashboard-panel__body"><?= \Cms\Site\DashboardPanels::draw($panel, $user) ?></div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($ownPanels): ?>
    <?php if ($unreadSubmissions > 0): ?>
        <?php // THIS IS THE DASHBOARD'S ONE NOTIFICATION AND IT WEARS AN ALERT
              // COLOUR. Unread post is not a fault, but `--warning` and
              // `--danger` are the only two alert colours there are, so a
              // notice in neither (`--info`, the alert SHAPE with no alert hue)
              // renders as a grey box on a grey page and reads as nothing at
              // all. A message somebody sent you and nobody has opened is the
              // single thing on this screen that needs acting on today.
              //
              // core.css §10's closed list allows this: item 1 is `.alert`, the
              // block-level notice, which is exactly what this is. Amber, not
              // red — nothing is broken, something is waiting. ?>
        <div class="alert">
            <?= icon('envelope', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <?php // TITLE THEN BODY, the same structure as every other alert
                      // in the admin. One line of `alert__text` — muted
                      // `--ink-2`, no title — does not read as a warning even in
                      // the warning skin. The count is the fact; the sentence is
                      // what it means. ?>
                <p class="alert__title">
                    <?= (int) $unreadSubmissions ?>
                    unread form <?= $unreadSubmissions === 1 ? 'submission' : 'submissions' ?>
                </p>
                <p class="alert__text">
                    Somebody filled in a form on your site and nobody has opened it yet.
                </p>
                <div class="alert__actions">
                    <a class="btn btn--sm" href="<?= h(Url::admin('forms/submissions')) ?>">Open the inbox</a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php // THE TICKETS' OWN POOL, the same notice (`Tickets\Tickets`): a
          // customer opened a ticket, or wrote again on one, and nobody has
          // opened it since. ?>
    <?php if ($unreadTickets > 0): ?>
        <div class="alert" data-dashboard-tickets>
            <?= icon('headphones', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">
                    <?= (int) $unreadTickets ?>
                    unread <?= $unreadTickets === 1 ? 'ticket' : 'tickets' ?>
                </p>
                <p class="alert__text">
                    A customer opened a ticket or wrote again, and nobody has opened it yet.
                </p>
                <div class="alert__actions">
                    <a class="btn btn--sm" href="<?= h(Url::admin('tickets')) ?>">Open the tickets</a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php // ── A NEW SITE'S NEXT STEPS (`Ui\Welcome`) ─────────────────────────
          // Each a whole-card link, as the cards below are; an administrator
          // hides them for good. ?>
    <?php if ($nextSteps): ?>
        <div class="panel__section" data-welcome>
            <div class="panel__heading">
                <h3>Next steps</h3>
                <form method="post" action="<?= h(Url::admin('welcome/hide')) ?>">
                    <?= \Cms\Security\Csrf::field() ?>
                    <button class="btn btn--sm" type="submit">Hide these</button>
                </form>
            </div>
            <div class="card-grid card-grid--stats">
                <?php foreach (\Cms\Ui\Welcome::steps() as $step): ?>
                    <a class="card stat" href="<?= h($step['href']) ?>">
                        <div class="card__head">
                            <?= icon($step['icon'], 'card__glyph icon icon--lg') ?>
                            <strong><?= h($step['label']) ?></strong>
                        </div>
                        <p class="card__text"><?= h($step['text']) ?></p>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php // ── WHAT IS ON THIS SITE ────────────────────────────────────────
          // One card per registered Content Type, plus Pages. The whole card is
          // an <a>: it has no other interactive children, and a card with so
          // few controls navigates as a unit — and it is a real anchor rather
          // than a click handler, which is what gives it keyboard, middle-click
          // and open-in-new-tab for free. `data-row-href` would need a delegated
          // handler, and no such handler ships in this package. ?>
    <?php $pageTile = $pageCount !== null && \Cms\Helpers\Modules::enabled('pages'); ?>
    <?php if (($stats ?? []) !== [] || $pageTile || $monthSales !== null): ?>
    <div class="card-grid card-grid--stats">
        <?php // THIS MONTH'S SALES, first, on a site that sells: the figure a
              // shop opens its admin for, linking to the report it is read from,
              // for whoever that opens for and no one else. ?>
        <?php if ($monthSales !== null): ?>
            <?php $month = $monthSales; ?>
            <a class="card stat" href="<?= h(Url::admin('reports')) ?>" data-dashboard-sales>
                <div class="card__head">
                    <?= icon(Sidebar::iconFor('reports'), 'card__glyph icon icon--lg') ?>
                    <strong>Sales this month</strong>
                </div>
                <p class="stat__n"><?= h(\Cms\Commerce\Money::format($month['net'])) ?></p>
                <p class="stat__sub"><?= (int) $month['orders'] ?> <?= (int) $month['orders'] === 1 ? 'order' : 'orders' ?></p>
            </a>
        <?php endif; ?>
        <?php foreach ($stats ?? [] as $stat): ?>
            <a class="card stat" href="<?= h(Url::admin((string) $stat['admin_slug'])) ?>">
                <div class="card__head">
                    <?php // The type's OWN registered glyph. Identical shells
                          // stacked across a dashboard are told apart only by
                          // their heading text unless you give them a mark —
                          // that mark is what makes this scannable rather than
                          // readable. ?>
                    <?= icon(Sidebar::iconFor((string) $stat['menu_icon']), 'card__glyph icon icon--lg') ?>
                    <strong><?= h((string) $stat['label']) ?></strong>
                </div>
                <p class="stat__n"><?= (int) $stat['count'] ?></p>
            </a>
        <?php endforeach; ?>

        <?php // Pages are hierarchical and standalone — NOT a Content Type — so
              // they are not in the Registry and are named here explicitly.
              // No card when the pages module is switched off (Helpers\Modules). ?>
        <?php if ($pageTile): ?>
        <a class="card stat" href="<?= h(Url::admin('pages')) ?>">
            <div class="card__head">
                <?= icon(Sidebar::iconFor('pages'), 'card__glyph icon icon--lg') ?>
                <strong>Pages</strong>
            </div>
            <p class="stat__n"><?= (int) $pageCount ?></p>
        </a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php // ── COURSES, MEMBERS AND RECENT SALES ──────────────────────────────
          // The CMS's own panels, as a site's are laid out: a third each, a
          // half for two, the whole row for one; each row the thing itself. ?>
    <?php $shownPanels = count(array_filter([$coursePanel !== [], $memberPanel !== null, $salesPanel !== null])); ?>
    <?php if ($shownPanels > 0 || ($rentalPanel ?? null) !== null): ?>
        <?php $panelWidth = [0 => '', 1 => '', 2 => ' dashboard-panel--half', 3 => ' dashboard-panel--third'][$shownPanels]; ?>
        <div class="dashboard-panels" data-dashboard-panels>
            <?php // RENTALS TODAY (R6), the whole row: what waits on the counter, each rental once. ?>
            <?php if (($rentalPanel ?? null) !== null): ?>
                <section class="panel__section dashboard-panel" data-dashboard-rentals>
                    <div class="panel__heading">
                        <h3>Rentals today</h3>
                        <a class="link" href="<?= h(Url::admin('rentals/sheet')) ?>">Day sheet</a>
                    </div>
                    <?php if ($rentalPanel === []): ?>
                        <p class="form-help">Nothing waits on the counter today: no request to answer, pickup, return or rental overdue.</p>
                    <?php else: ?>
                        <div class="list entry-list entry-list--read">
                            <?php foreach (array_slice($rentalPanel, 0, 12) as $r): ?>
                                <div class="list__row" data-dashboard-rental="<?= h((string) $r['why']) ?>">
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h(Url::admin('rentals/' . (int) $r['id'])) ?>">#<?= (int) $r['id'] ?> · <?= h(trim((string) $r['name']) !== '' ? (string) $r['name'] : (string) $r['email']) ?></a>
                                        <div class="list__row-sub"><?= h(['requested' => 'A request to confirm or decline', 'overdue' => 'Overdue: due back ' . \Cms\Rentals\Basket::dayWords((string) $r['return_on']),
                                            'pickup' => !empty($r['delivery']) ? 'To deliver today' : 'Picked up today', 'return' => 'Due back today'][(string) $r['why']] ?? '') ?></div>
                                    </div>
                                    <?= \Cms\Ui\RentalStatus::render((string) $r['status']) ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($coursePanel !== []): ?>
                <section class="panel__section dashboard-panel<?= $panelWidth ?>" data-dashboard-courses>
                    <div class="panel__heading"><h3>Courses</h3></div>
                    <div class="list entry-list entry-list--read">
                        <?php foreach ($coursePanel as $course): ?>
                            <?php $courseType = \Cms\ContentType\Registry::get((string) $course['post_type']); ?>
                            <div class="list__row" data-dashboard-course="<?= (int) $course['id'] ?>">
                                <div class="entry-list__main">
                                    <a class="list__row-link list__row-title" href="<?= h(Url::admin(trim((string) ($courseType['admin_slug'] ?? ''), '/') . '/' . (int) $course['id'] . '/edit')) ?>"><?= h((string) $course['title']) ?></a>
                                    <div class="list__row-sub"><?= (int) $course['members'] ?> <?= (int) $course['members'] === 1 ? 'member' : 'members' ?> · <?= (int) $course['lessons'] ?> <?= (int) $course['lessons'] === 1 ? 'lesson' : 'lessons' ?></div>
                                </div>
                                <?= Status::render(Status::forEntry($course)) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
            <?php if ($memberPanel !== null): ?>
                <section class="panel__section dashboard-panel<?= $panelWidth ?>" data-dashboard-members>
                    <div class="panel__heading"><h3>Newest members</h3></div>
                    <?php if ($memberPanel === []): ?>
                        <p class="form-help">No one has an account yet.</p>
                    <?php else: ?>
                        <div class="list entry-list entry-list--read">
                            <?php foreach ($memberPanel as $member): ?>
                                <div class="list__row" data-dashboard-member="<?= (int) $member['id'] ?>">
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h(Url::admin('members/' . (int) $member['id'])) ?>"><?= h((string) $member['name'] !== '' ? (string) $member['name'] : (string) $member['email']) ?></a>
                                        <div class="list__row-sub">Joined <?= h(Dates::short((string) $member['created_at'])) ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($salesPanel !== null): ?>
                <section class="panel__section dashboard-panel<?= $panelWidth ?>" data-dashboard-recent-sales>
                    <div class="panel__heading"><h3>Recent sales</h3></div>
                    <?php if ($salesPanel === []): ?>
                        <div class="empty">
                            <?= icon('arrow-trend-up', 'empty__glyph', '', 28) ?>
                            <p class="empty__title">No order has been paid yet</p>
                        </div>
                    <?php else: ?>
                        <div class="list entry-list entry-list--read">
                            <?php foreach ($salesPanel as $order): ?>
                                <div class="list__row" data-dashboard-sale="<?= (int) $order['id'] ?>">
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h(Url::admin('orders/' . (int) $order['id'])) ?>">#<?= (int) $order['id'] ?> · <?= h(trim((string) $order['billing_name']) !== '' ? (string) $order['billing_name'] : (string) $order['email']) ?></a>
                                        <div class="list__row-sub"><?= h(Dates::short((string) $order['created_at'])) ?></div>
                                    </div>
                                    <div class="list__row-meta"><span><?= h(\Cms\Commerce\Money::format((int) $order['total'], (string) $order['currency'])) ?></span></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php // ── WHAT WAS I LAST DOING ───────────────────────────────────────── ?>
    <?php if ($recentPosts !== null): ?>
    <div class="panel__section" data-dashboard-recent>
        <div class="panel__heading">
            <h3>Recently edited</h3>
        </div>

        <?php if ($recentPosts === []): ?>
            <?php // The kind of place you are standing in, as a glyph. Not a
                  // magnifying glass — nothing has been filtered; there simply
                  // is not any content yet, and those are different facts. ?>
            <div class="empty">
                <?= icon('pen-to-square', 'empty__glyph', '', 28) ?>
                <p class="empty__title">Nothing edited yet</p>
            </div>
        <?php else: ?>
            <div class="list entry-list entry-list--read">
                <?php foreach ($recentPosts as $post): ?>
                    <?php
                    $type = \Cms\ContentType\Registry::get((string) $post['post_type']);

                    // A type can be UNREGISTERED and still have rows: deactivate
                    // a Content Type and its entries stay in the table. Those
                    // rows have no admin route to link to, so the row renders
                    // without one rather than pointing at a 404 — and it says
                    // which type it was, because that is the fact you need to
                    // work out what happened.
                    $editUrl = $type !== null
                        ? Url::admin($type['admin_slug'] . '/' . (int) $post['id'] . '/edit')
                        : null;
                    $typeLabel = $type !== null
                        ? (string) $type['label_single']
                        : (string) $post['post_type'];
                    ?>
                    <div class="list__row">
                        <div class="entry-list__main">
                            <?php if ($editUrl !== null): ?>
                                <a class="list__row-link list__row-title" href="<?= h($editUrl) ?>"><?= h((string) $post['title']) ?></a>
                            <?php else: ?>
                                <span class="list__row-title"><?= h((string) $post['title']) ?></span>
                            <?php endif; ?>
                            <div class="list__row-sub"><?= h($typeLabel) ?></div>
                        </div>

                        <?= Status::render(Status::forEntry($post)) ?>

                        <div class="list__row-meta">
                            <span class="entry-list__author"><?= h((string) $post['author_name']) ?></span>
                            <time datetime="<?= h(date('c', strtotime((string) $post['updated_at']))) ?>"><?= h(Dates::short((string) $post['updated_at'])) ?></time>
                        </div>

                        <?php // NO ACTION RAIL: this list's job is to get you back
                              // into an entry, and the whole row already does that
                              // (`.entry-list--read`). ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
