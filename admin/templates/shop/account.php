<?php

declare(strict_types=1);

use Cms\Commerce\Countries;
use Cms\Commerce\Money;
use Cms\Models\Order;
use Cms\Security\Csrf;
use Cms\Site\Words;

/**
 * /account — A CUSTOMER'S ORDERS, OR THE WAY IN (`Commerce\CustomerAccount`).
 *
 * Signed out: one field, their email address, and a button that sends a link
 * to it. Signed in: every order they have placed, each opening the page its
 * confirmation email links to, and the addresses their newest order went to,
 * which the next checkout starts from.
 *
 * @var string|null                $email
 * @var list<array<string, mixed>> $orders
 * @var array<string, string>      $last
 */

$address = static function (array $a, string $prefix): array {
    return array_values(array_filter([
        $a[$prefix . '_name'] ?? '',
        $a[$prefix . '_line1'] ?? '',
        $a[$prefix . '_line2'] ?? '',
        trim(($a[$prefix . '_city'] ?? '') . ' ' . ($a[$prefix . '_region'] ?? '')),
        $a[$prefix . '_post'] ?? '',
        ($a[$prefix . '_country'] ?? '') !== '' ? Countries::name((string) $a[$prefix . '_country']) : '',
    ], static fn (string $s): bool => trim($s) !== ''));
};
?>
<div class="shop shop-account">
    <h1 class="shop__title"><?= Words::say('orders_title') ?></h1>

    <?php if ($email === null): ?>
        <p class="shop__lede">
            <?= Words::say('orders_ask') ?>
        </p>
        <form class="shop-panel shop-account__ask" method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('account')) ?>" data-account-ask>
            <?= Csrf::field() ?>
            <div class="shop-field">
                <label class="shop-field__label" for="account-email"><?= Words::say('field_email') ?></label>
                <input class="shop-field__input" type="email" id="account-email" name="email" required autocomplete="email">
            </div>
            <button type="submit" class="shop-btn"><?= Words::say('orders_send_link') ?></button>
        </form>
    <?php else: ?>
        <p class="shop__lede">
            <?= Words::html('orders_signed_in', ['email' => '<strong>' . htmlspecialchars($email) . '</strong>']) ?>
        </p>

        <section class="shop-panel" data-account-orders>
            <h2 class="shop-panel__title"><?= Words::say('orders') ?></h2>
            <?php if ($orders === []): ?>
                <p><?= Words::say('orders_none') ?></p>
            <?php else: ?>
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
            <?php endif; ?>
        </section>

        <?php $billing = $address($last, 'billing'); $shipping = $address($last, 'shipping'); ?>
        <?php if ($billing !== [] || $shipping !== []): ?>
            <section class="shop-panel" data-account-addresses>
                <h2 class="shop-panel__title"><?= Words::say('orders_addresses') ?></h2>
                <p class="shop-account__note"><?= Words::say('orders_addresses_from') ?></p>
                <div class="shop-account__places">
                    <?php foreach (['order_billing' => $billing, 'total_delivery' => $shipping] as $title => $lines): ?>
                        <?php if ($lines !== []): ?>
                            <div>
                                <h3 class="shop-account__place-title"><?= Words::say($title) ?></h3>
                                <address class="shop-address"><?= implode('<br>', array_map('htmlspecialchars', $lines)) ?></address>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php // A PAST BUYER MAY KEEP AN ACCOUNT, when anyone can make one and
              // this address has none: the link they followed proved it, so
              // a name and a password are all it asks (`MemberController::keep()`). ?>
        <?php if (!empty($canKeep)): ?>
            <?php $keepErrors = is_array($keepErrors ?? null) ? $keepErrors : []; ?>
            <section class="shop-panel" data-account-keep>
                <h2 class="shop-panel__title"><?= Words::say('orders_keep') ?></h2>
                <p class="shop-account__note"><?= Words::say('orders_keep_why') ?></p>
                <form method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('account/keep')) ?>">
                    <?= Csrf::field() ?>
                    <?php foreach (['name' => ['your_name', 'text', 'name'], 'password' => ['password', 'password', 'new-password']] as $key => [$label, $type, $auto]): ?>
                        <?php $message = (string) ($keepErrors[$key] ?? ''); ?>
                        <div class="shop-field<?= $message !== '' ? ' shop-field--error' : '' ?>">
                            <label class="shop-field__label" for="account-keep-<?= htmlspecialchars($key) ?>"><?= Words::say($label) ?></label>
                            <input class="shop-field__input" type="<?= htmlspecialchars($type) ?>" id="account-keep-<?= htmlspecialchars($key) ?>" name="<?= htmlspecialchars($key) ?>"
                                   autocomplete="<?= htmlspecialchars($auto) ?>" value="<?= $key === 'name' ? htmlspecialchars((string) ($keepErrors['name_value'] ?? '')) : '' ?>">
                            <?php if ($message !== ''): ?>
                                <p class="shop-field__error"><?= htmlspecialchars($message) ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <p class="shop-account__note"><?= htmlspecialchars(\Cms\Security\PasswordPolicy::summary()) ?></p>
                    <button type="submit" class="shop-btn"><?= Words::say('orders_keep_button') ?></button>
                </form>
            </section>
        <?php endif; ?>

        <form method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('account/leave')) ?>" data-account-leave>
            <?= Csrf::field() ?>
            <button type="submit" class="shop-btn shop-btn--quiet"><?= Words::say('sign_out') ?></button>
        </form>
    <?php endif; ?>
</div>
