<?php

declare(strict_types=1);

use Cms\Helpers\Template;
use Cms\Security\PasswordPolicy;

/**
 * /account/settings — THE MEMBER'S NAME, ADDRESS AND PASSWORD, and deleting
 * the account (`MemberController::saveDetails()`, `savePassword()`,
 * `delete()`). A new address and a new password each ask for the current
 * password; deleting asks for it too, behind a disclosure, and says what is
 * kept.
 *
 * @var array<string, mixed>  $member
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var int                   $browsers  how many browsers they are signed in on
 * @var string                $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-settings" data-member-settings>
    <h1 class="shop__title">Account settings</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>
    <?php $accountNav('settings', $links, $csrf); ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['details']) ?>" data-member-details-form>
        <h2 class="shop-panel__title">Your details</h2><?php /* audit-ok: a section heading */ ?>
        <?= $csrf ?>
        <?php $accountField('name', 'Your name', 'text', $old, $errors, 'name'); /* audit-ok: a field's label */ ?>
        <?php $accountField('email', 'Email address', 'email', $old, $errors, 'email'); /* audit-ok: a field's label */ ?>
        <?php $accountField('email_password', 'Your password, to change your email address', 'password', [], $errors, 'current-password'); /* audit-ok: a field's label saying when it is needed */ ?>
        <button type="submit" class="shop-btn">Save my details</button><?php /* audit-ok: the button names what it does */ ?>
    </form>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['password']) ?>" data-member-password-form>
        <h2 class="shop-panel__title">Password</h2><?php /* audit-ok: a section heading */ ?>
        <?= $csrf ?>
        <?php $accountField('current_password', 'Current password', 'password', [], $errors, 'current-password'); /* audit-ok: a field's label */ ?>
        <?php $accountField('password', 'New password', 'password', [], $errors, 'new-password', PasswordPolicy::summary()); /* audit-ok: a field's label, and the site's password rule in its own words */ ?>
        <p class="shop-account__note" data-member-browsers>
            <?= $browsers === 1 ? 'You are signed in on this browser.' : 'You are signed in on ' . (int) $browsers . ' browsers; a new password signs the others out.' ?><?php /* audit-ok: the system describing its own state */ ?>
        </p>
        <button type="submit" class="shop-btn">Change my password</button><?php /* audit-ok: the button names what it does */ ?>
    </form>

    <details class="shop-panel" data-member-delete<?= isset($errors['delete']) ? ' open' : '' ?>>
        <summary class="shop-panel__title">Delete your account</summary><?php /* audit-ok: a section heading */ ?>
        <p class="shop-account__note">Your account goes, and you are signed out. What you bought stays in our books, without your name, address or telephone.</p><?php /* audit-ok: the system saying what deleting does */ ?>
        <?php if (isset($errors['delete'])): ?>
            <div class="cms-alert cms-alert--error" role="alert" data-member-error><?= htmlspecialchars($errors['delete']) ?></div>
        <?php endif; ?>
        <form class="account-form" method="post" action="<?= htmlspecialchars($links['delete']) ?>" data-member-delete-form>
            <?= $csrf ?>
            <div class="shop-field">
                <label class="shop-field__label" for="account-delete-password">Your password</label><?php /* audit-ok: a field's label */ ?>
                <input class="shop-field__input" type="password" id="account-delete-password" name="current_password" required autocomplete="current-password">
            </div>
            <button type="submit" class="shop-btn shop-btn--quiet">Delete my account</button><?php /* audit-ok: the button names what it does */ ?>
        </form>
    </details>
</div>
