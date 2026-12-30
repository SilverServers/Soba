<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Template;
use Cms\Site\Words;

/**
 * /account/sign-in — A MEMBER SIGNS IN (`MemberController::signIn()`), or
 * with a passkey (`passkey()`), whose button passkeys.js shows in a browser
 * that has them, wherever this site's address allows one; and on a shop, a past buyer with no account asks for the link to their orders,
 * as they always could.
 *
 * @var string                $next     a page of this site to go to after, or ''
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var bool                  $canJoin
 * @var bool                  $hasShop
 * @var bool                  $passkeysHere
 * @var string                $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-sign-in" data-member-sign-in>
    <h1 class="shop__title"><?= Words::say('sign_in') ?></h1>

    <?php $accountError($errors); ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['sign_in']) ?>" data-member-sign-in-form>
        <?= $csrf ?>
        <?php if ($next !== ''): ?>
            <input type="hidden" name="next" value="<?= htmlspecialchars($next) ?>">
        <?php endif; ?>
        <?php $accountField('email', Words::of('field_email'), 'email', $old, $errors, 'email'); ?>
        <?php $accountField('password', Words::of('password'), 'password', $old, $errors, 'current-password'); ?>
        <div class="account-form__ways">
            <button type="submit" class="shop-btn"><?= Words::say('sign_in') ?></button>
            <?php if ($passkeysHere): ?>
                <button type="button" class="shop-btn shop-btn--quiet" hidden data-passkey-sign-in="<?= htmlspecialchars($links['passkey_options']) ?>"><?= Words::say('sign_in_passkey') ?></button>
                <p class="shop-field__error" role="status" hidden data-passkey-said></p>
            <?php endif; ?>
        </div>
        <p class="shop-account__note">
            <a class="shop__link" href="<?= htmlspecialchars($links['forgot']) ?>" data-member-forgot-link><?= Words::say('account_forgotten') ?></a>
        </p>
    </form>

    <?php if ($passkeysHere): ?>
        <?php // WHAT THE DEVICE ANSWERS, posted here by passkeys.js. ?>
        <form id="passkey-sign-in" method="post" hidden action="<?= htmlspecialchars($links['passkey']) ?>" <?= $passkeyWords() ?>>
            <?= $csrf ?>
            <input type="hidden" name="next" value="<?= htmlspecialchars($next) ?>">
            <input type="hidden" name="id">
            <input type="hidden" name="client_data">
            <input type="hidden" name="authenticator_data">
            <input type="hidden" name="signature">
            <input type="hidden" name="user_handle">
        </form>
        <script src="<?= htmlspecialchars(Asset::site('assets/js/passkeys.js')) ?>" defer></script>
    <?php endif; ?>

    <?php if ($canJoin): ?>
        <p class="shop-account__note" data-member-join-link>
            <?= Words::say('account_new_here') ?>
            <a class="shop__link" href="<?= htmlspecialchars($links['join'] . ($next !== '' ? '?next=' . rawurlencode($next) : '')) ?>"><?= Words::say('make_account') ?></a>
        </p>
    <?php endif; ?>

    <?php if ($hasShop): ?>
        <section class="shop-panel" data-account-ask-panel>
            <h2 class="shop-panel__title"><?= Words::say('account_bought_title') ?></h2>
            <p class="shop-account__note"><?= Words::say('account_bought_how') ?></p>
            <form class="shop-account__ask" method="post" action="<?= htmlspecialchars($links['link']) ?>" data-account-ask>
                <?= $csrf ?>
                <div class="shop-field">
                    <label class="shop-field__label" for="account-link-email"><?= Words::say('field_email') ?></label>
                    <input class="shop-field__input" type="email" id="account-link-email" name="email" required autocomplete="email">
                </div>
                <button type="submit" class="shop-btn shop-btn--quiet"><?= Words::say('orders_send_link') ?></button>
            </form>
        </section>
    <?php endif; ?>
</div>
