<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Template;
use Cms\Models\Order;

/**
 * /account — A MEMBER'S ACCOUNT, ITS FRONT PAGE: who they are, whether their
 * address is confirmed, the courses open to them and their newest purchases. A
 * theme draws its own from `$member`, `$courses` and `$orders`, or adds to this
 * by overriding it.
 *
 * @var array<string, mixed>       $member
 * @var list<array{title: string, url: string, type: string, given_at: string, done: int, total: int, next: array<string, mixed>|null}> $courses
 *      the courses open to them, on the site, with how far they are and the lesson to resume at
 * @var list<array<string, mixed>> $orders  the newest five
 * @var array<string, string>      $links
 * @var string                     $csrf
 */

require Template::locate('account/parts.php');

// THEIR COURSES CALLED WHAT THEIR TYPE CALLS THEM ("Your online workshops"),
// when every one is of one type; else as the site's one course type does
// (`Content\Courses::label()`).
$courseTypes = array_values(array_unique(array_column($courses ?? [], 'type')));
$courseType  = count($courseTypes) === 1 ? (string) $courseTypes[0] : null;
?>
<div class="shop shop-account account-home" data-member-home>
    <h1 class="shop__title">Your account</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>
    <?php $accountNav('home', $links, $csrf); ?>

    <p class="shop__lede" data-member-greeting>
        Signed in as <strong><?= htmlspecialchars((string) ($member['name'] !== '' ? $member['name'] : $member['email'])) ?></strong>.<?php /* audit-ok: half a sentence around the member's own name */ ?>
    </p>

    <?php if ($member['email_confirmed_at'] === null): ?>
        <p class="shop-account__note" data-member-unconfirmed>
            Your email address, <?= htmlspecialchars((string) $member['email']) ?>, is not confirmed yet: follow the link we emailed to it.<?php /* audit-ok: the system describing its own state */ ?>
        </p>
    <?php endif; ?>

    <?php if (($courses ?? []) !== []): ?>
        <section class="shop-panel" data-member-courses>
            <h2 class="shop-panel__title">Your <?= htmlspecialchars(\Cms\Content\Courses::noun($courseType, true)) ?></h2><?php /* audit-ok: a section heading */ ?>
            <table class="shop-table">
                <thead>
                    <tr>
                        <th scope="col"><?= htmlspecialchars(\Cms\Content\Courses::label($courseType)) ?></th><?php /* audit-ok: a column header */ ?>
                        <th scope="col">Done</th><?php /* audit-ok: a column header */ ?>
                        <th scope="col">Resume</th><?php /* audit-ok: a column header */ ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($courses as $c): ?>
                        <tr>
                            <th scope="row" class="shop-table__name"><a href="<?= htmlspecialchars((string) $c['url']) ?>"><?= htmlspecialchars((string) $c['title']) ?></a></th>
                            <td data-member-course-done><?= (int) $c['done'] ?> of <?= (int) $c['total'] ?></td><?php /* audit-ok: a count of a count */ ?>
                            <td>
                                <?php if ($c['next'] !== null): ?>
                                    <a href="<?= htmlspecialchars((string) $c['next']['url']) ?>" data-member-course-resume><?= htmlspecialchars((string) $c['next']['title']) ?></a>
                                <?php else: ?>
                                    <span class="u-text-muted">Every lesson done</span><?php /* audit-ok: the system describing the member's own progress */ ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($orders !== []): ?>
        <section class="shop-panel" data-member-recent>
            <h2 class="shop-panel__title">Your newest purchases</h2><?php /* audit-ok: a section heading */ ?>
            <table class="shop-table">
                <thead>
                    <tr>
                        <th scope="col">Order</th><?php /* audit-ok: a column header */ ?>
                        <th scope="col">Date</th><?php /* audit-ok: a column header */ ?>
                        <th scope="col">Status</th><?php /* audit-ok: a column header */ ?>
                        <th scope="col" class="shop-table__num">Total</th><?php /* audit-ok: a column header */ ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <th scope="row" class="shop-table__name">
                                <a href="<?= htmlspecialchars(\Cms\Helpers\Url::page('order/' . (string) $o['order_key'])) ?>"><?= htmlspecialchars(Order::number($o)) ?></a><?php /* audit-ok: a route on this site, named by its number */ ?>
                            </th>
                            <td><?= htmlspecialchars(\Cms\Helpers\Dates::short((string) $o['created_at'])) ?></td>
                            <td><?= htmlspecialchars(Order::statusLabel((string) $o['status'])) ?></td>
                            <td class="shop-table__num"><?= htmlspecialchars(Money::format((int) $o['total'], (string) $o['currency'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p><a class="shop__link" href="<?= htmlspecialchars($links['purchases']) ?>">All your purchases</a></p><?php /* audit-ok: a link naming the page it opens */ ?>
        </section>
    <?php endif; ?>
</div>
