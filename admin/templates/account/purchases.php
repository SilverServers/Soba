<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Template;
use Cms\Models\Order;

/**
 * /account/purchases — EVERY ORDER THE MEMBER HAS PLACED, or that was placed
 * with their proved address before they joined (`Members\Member::orders()`),
 * each opening the page its confirmation email links to.
 *
 * @var list<array<string, mixed>> $orders
 * @var array<string, string>      $links
 * @var string                     $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-purchases" data-member-purchases>
    <h1 class="shop__title">Your purchases</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>
    <?php $accountNav('purchases', $links, $csrf); ?>

    <?php if ($orders === []): ?>
        <p class="shop__lede" data-member-no-purchases>You have not bought anything yet.</p><?php /* audit-ok: the system describing its own state */ ?>
    <?php else: ?>
        <table class="shop-table" data-member-orders>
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
                        <td class="shop-table__num">
                            <?= htmlspecialchars(Money::format((int) $o['total'], (string) $o['currency'])) ?>
                            <?php if ((int) $o['refunded'] > 0): ?>
                                <br><span class="shop-account__note"><?= htmlspecialchars(Money::format((int) $o['refunded'], (string) $o['currency'])) ?> refunded</span><?php /* audit-ok: the word after an amount */ ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
