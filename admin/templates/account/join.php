<?php

declare(strict_types=1);

use Cms\Helpers\Template;
use Cms\Security\PasswordPolicy;

/**
 * /account/join — MAKE AN ACCOUNT (`MemberController::join()`), when anyone
 * can (Settings → General → Membership). The form carries the decoys and the
 * time-trap every form does (`$guard`, `Forms\Guard::fields()`).
 *
 * @var string                $next
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var string                $csrf
 * @var string                $guard
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-join" data-member-join>
    <h1 class="shop__title">Make an account</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>

    <?php $accountError($errors); ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['join']) ?>" data-member-join-form>
        <?= $csrf ?>
        <?= $guard ?>
        <?php if ($next !== ''): ?>
            <input type="hidden" name="next" value="<?= htmlspecialchars($next) ?>">
        <?php endif; ?>
        <?php $accountField('name', 'Your name', 'text', $old, $errors, 'name'); /* audit-ok: a field's label */ ?>
        <?php $accountField('email', 'Email address', 'email', $old, $errors, 'email'); /* audit-ok: a field's label */ ?>
        <?php $accountField('password', 'Password', 'password', $old, $errors, 'new-password', PasswordPolicy::summary()); /* audit-ok: a field's label, and the site's password rule in its own words */ ?>
        <button type="submit" class="shop-btn">Make my account</button><?php /* audit-ok: the button names what it does */ ?>
    </form>

    <p class="shop-account__note">
        Already have an account?<?php /* audit-ok: the system pointing to its own sign-in */ ?>
        <a class="shop__link" href="<?= htmlspecialchars($links['sign_in'] . ($next !== '' ? '?next=' . rawurlencode($next) : '')) ?>">Sign in</a><?php /* audit-ok: a link naming the page it opens */ ?>
    </p>
</div>
