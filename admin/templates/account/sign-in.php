<?php

declare(strict_types=1);

use Cms\Helpers\Template;

/**
 * /account/sign-in — A MEMBER SIGNS IN (`MemberController::signIn()`), and
 * on a shop, a past buyer with no account asks for the link to their orders,
 * as they always could.
 *
 * @var string                $next     a page of this site to go to after, or ''
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var bool                  $canJoin
 * @var bool                  $hasShop
 * @var string                $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-sign-in" data-member-sign-in>
    <h1 class="shop__title">Sign in</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>

    <?php $accountError($errors); ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['sign_in']) ?>" data-member-sign-in-form>
        <?= $csrf ?>
        <?php if ($next !== ''): ?>
            <input type="hidden" name="next" value="<?= htmlspecialchars($next) ?>">
        <?php endif; ?>
        <?php $accountField('email', 'Email address', 'email', $old, $errors, 'email'); /* audit-ok: a field's label */ ?>
        <?php $accountField('password', 'Password', 'password', $old, $errors, 'current-password'); /* audit-ok: a field's label */ ?>
        <button type="submit" class="shop-btn">Sign in</button><?php /* audit-ok: the button names what it does */ ?>
        <p class="shop-account__note">
            <a class="shop__link" href="<?= htmlspecialchars($links['forgot']) ?>" data-member-forgot-link>Forgotten your password?</a><?php /* audit-ok: a link naming the page it opens */ ?>
        </p>
    </form>

    <?php if ($canJoin): ?>
        <p class="shop-account__note" data-member-join-link>
            New here?<?php /* audit-ok: the system offering its own sign-up */ ?>
            <a class="shop__link" href="<?= htmlspecialchars($links['join'] . ($next !== '' ? '?next=' . rawurlencode($next) : '')) ?>">Make an account</a><?php /* audit-ok: a link naming the page it opens */ ?>
        </p>
    <?php endif; ?>

    <?php if ($hasShop): ?>
        <section class="shop-panel" data-account-ask-panel>
            <h2 class="shop-panel__title">Bought here without an account?</h2><?php /* audit-ok: a section heading */ ?>
            <p class="shop-account__note">Type the email address you ordered with, and a link to your orders is sent to it.</p><?php /* audit-ok: the system saying how its own sign-in works */ ?>
            <form class="shop-account__ask" method="post" action="<?= htmlspecialchars($links['link']) ?>" data-account-ask>
                <?= $csrf ?>
                <div class="shop-field">
                    <label class="shop-field__label" for="account-link-email">Email address</label><?php /* audit-ok: a field's label */ ?>
                    <input class="shop-field__input" type="email" id="account-link-email" name="email" required autocomplete="email">
                </div>
                <button type="submit" class="shop-btn shop-btn--quiet">Email me a link</button><?php /* audit-ok: the button names what it does */ ?>
            </form>
        </section>
    <?php endif; ?>
</div>
