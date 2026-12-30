<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Template;
use Cms\Models\Order;
use Cms\Site\Words;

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
    <h1 class="shop__title"><?= Words::say('account') ?></h1>
    <?php $accountNav('home', $links, $csrf); ?>

    <p class="shop__lede" data-member-greeting>
        <?= Words::html('orders_signed_in', ['email' => '<strong>' . htmlspecialchars((string) ($member['name'] !== '' ? $member['name'] : $member['email'])) . '</strong>']) ?>
    </p>

    <?php if ($member['email_confirmed_at'] === null): ?>
        <p class="shop-account__note" data-member-unconfirmed>
            <?= Words::say('account_unconfirmed', ['email' => (string) $member['email']]) ?>
        </p>
    <?php endif; ?>

    <?php if (($courses ?? []) !== []): ?>
        <section class="shop-panel" data-member-courses>
            <h2 class="shop-panel__title"><?= Words::say('account_courses', ['courses' => \Cms\Content\Courses::noun($courseType, true)]) ?></h2>
            <table class="shop-table">
                <thead>
                    <tr>
                        <th scope="col"><?= htmlspecialchars(\Cms\Content\Courses::label($courseType)) ?></th>
                        <th scope="col"><?= Words::say('account_done') ?></th>
                        <th scope="col"><?= Words::say('account_resume') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($courses as $c): ?>
                        <tr>
                            <th scope="row" class="shop-table__name"><a href="<?= htmlspecialchars((string) $c['url']) ?>"><?= htmlspecialchars((string) $c['title']) ?></a></th>
                            <td data-member-course-done><?= Words::say('account_done_of', ['n' => (int) $c['done'], 'total' => (int) $c['total']]) ?></td>
                            <td>
                                <?php if ($c['next'] !== null): ?>
                                    <a href="<?= htmlspecialchars((string) $c['next']['url']) ?>" data-member-course-resume><?= htmlspecialchars((string) $c['next']['title']) ?></a>
                                <?php else: ?>
                                    <span class="u-text-muted"><?= Words::say('account_all_done') ?></span>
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
            <h2 class="shop-panel__title"><?= Words::say('account_newest') ?></h2>
            <table class="shop-table">
                <thead>
                    <tr>
                        <th scope="col"><?= Words::say('col_order') ?></th>
                        <th scope="col"><?= Words::say('col_date') ?></th>
                        <th scope="col"><?= Words::say('col_status') ?></th>
                        <th scope="col" class="shop-table__num"><?= Words::say('col_total') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <th scope="row" class="shop-table__name">
                                <a href="<?= htmlspecialchars(\Cms\Helpers\Url::page('order/' . (string) $o['order_key'])) ?>"><?= htmlspecialchars(Order::number($o)) ?></a>
                            </th>
                            <td><?= htmlspecialchars(\Cms\Helpers\Dates::short((string) $o['created_at'])) ?></td>
                            <td><?= htmlspecialchars(Order::statusLabel((string) $o['status'])) ?></td>
                            <td class="shop-table__num"><?= htmlspecialchars(Money::format((int) $o['total'], (string) $o['currency'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p><a class="shop__link" href="<?= htmlspecialchars($links['purchases']) ?>"><?= Words::say('account_all') ?></a></p>
        </section>
    <?php endif; ?>
</div>
