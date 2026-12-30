<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Template;
use Cms\Security\Passkeys;
use Cms\Security\PasswordPolicy;
use Cms\Site\Words;

/**
 * /account/settings — THE MEMBER'S NAME, ADDRESS, PASSWORD AND PASSKEYS, and
 * deleting the account (`MemberController::saveDetails()`, `savePassword()`,
 * `addPasskey()`, `removePasskey()`, `delete()`). A new address, a new
 * password and a passkey each ask for the current password; deleting asks for
 * it too, behind a disclosure, and says what is kept.
 *
 * The passkeys are here wherever this site's address allows one, or the member
 * has one already. What adds one is hidden until passkeys.js finds a browser
 * that has them.
 *
 * @var array<string, mixed>  $member
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var int                   $browsers  how many browsers they are signed in on
 * @var list<array<string, mixed>> $passkeys  Passkeys::of()
 * @var bool                  $passkeysHere  can this site's address have them
 * @var string                $passkeyName   the name a new one is offered
 * @var string                $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-settings" data-member-settings>
    <h1 class="shop__title"><?= Words::say('account_settings_title') ?></h1>
    <?php $accountNav('settings', $links, $csrf); ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['details']) ?>" data-member-details-form>
        <h2 class="shop-panel__title"><?= Words::say('checkout_details') ?></h2>
        <?= $csrf ?>
        <?php $accountField('name', Words::of('your_name'), 'text', $old, $errors, 'name'); ?>
        <?php $accountField('email', Words::of('field_email'), 'email', $old, $errors, 'email'); ?>
        <?php $accountField('email_password', Words::of('account_email_password'), 'password', [], $errors, 'current-password'); ?>
        <button type="submit" class="shop-btn"><?= Words::say('account_save') ?></button>
    </form>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['password']) ?>" data-member-password-form>
        <h2 class="shop-panel__title"><?= Words::say('password') ?></h2>
        <?= $csrf ?>
        <?php $accountField('current_password', Words::of('account_current_password'), 'password', [], $errors, 'current-password'); ?>
        <?php $accountField('password', Words::of('account_new_password'), 'password', [], $errors, 'new-password', PasswordPolicy::summary()); ?>
        <p class="shop-account__note" data-member-browsers>
            <?= htmlspecialchars(Words::many('account_browsers', max(1, (int) $browsers))) ?>
        </p>
        <button type="submit" class="shop-btn"><?= Words::say('account_change_password') ?></button>
    </form>

    <?php if ($passkeysHere || $passkeys !== []): ?>
        <section class="shop-panel account-form" id="passkeys" data-member-passkeys>
            <h2 class="shop-panel__title"><?= Words::say('account_passkeys') ?></h2>
            <p class="shop-account__note"><?= Words::say('account_passkeys_how') ?></p>
            <?php if (isset($errors['passkey'])): ?>
                <div class="cms-alert cms-alert--error" role="alert" data-member-error><?= htmlspecialchars($errors['passkey']) ?></div>
            <?php endif; ?>
            <?php if ($passkeys !== []): ?>
                <ul class="account-passkeys">
                    <?php foreach ($passkeys as $passkey): ?>
                        <li class="account-passkeys__one" data-member-passkey="<?= (int) $passkey['id'] ?>">
                            <strong><?= htmlspecialchars($passkey['name']) ?></strong>
                            <span class="shop-account__note"><?= Words::say($passkey['last_used_at'] === null ? 'account_passkey_added' : 'account_passkey_used', [
                                'date' => Dates::short($passkey['created_at']), 'used' => Dates::short($passkey['last_used_at']),
                            ]) ?></span>
                            <details class="account-passkeys__off">
                                <summary class="shop__link"><?= Words::say('account_passkey_remove') ?></summary>
                                <form class="account-form" method="post" action="<?= htmlspecialchars($links['passkeys'] . '/' . (int) $passkey['id'] . '/remove') ?>">
                                    <?= $csrf ?>
                                    <p class="shop-account__note"><?= Words::say('account_passkey_off_how') ?></p>
                                    <button type="submit" class="shop-btn shop-btn--quiet"><?= Words::say('account_passkey_off') ?></button>
                                </form>
                            </details>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($passkeysHere): ?>
                <form class="account-form" id="passkey-add" method="post" action="<?= htmlspecialchars($links['passkeys']) ?>" hidden data-passkey-add
                      data-passkey-options="<?= htmlspecialchars($links['passkeys_options']) ?>" <?= $passkeyWords() ?>>
                    <?= $csrf ?>
                    <input type="hidden" name="id">
                    <input type="hidden" name="client_data">
                    <input type="hidden" name="attestation">
                    <div class="shop-field">
                        <label class="shop-field__label" for="account-passkey-name"><?= Words::say('account_passkey_name') ?></label>
                        <input class="shop-field__input" type="text" id="account-passkey-name" name="passkey_name" required autocomplete="off"
                               maxlength="<?= Passkeys::NAME_MAX ?>" value="<?= htmlspecialchars($passkeyName) ?>">
                    </div>
                    <div class="shop-field">
                        <label class="shop-field__label" for="account-passkey-password"><?= Words::say('account_your_password') ?></label>
                        <input class="shop-field__input" type="password" id="account-passkey-password" name="current_password" required autocomplete="current-password">
                    </div>
                    <p class="shop-field__error" role="status" hidden data-passkey-said></p>
                    <button type="submit" class="shop-btn"><?= Words::say('account_passkey_add') ?></button>
                </form>
                <script src="<?= htmlspecialchars(Asset::site('assets/js/passkeys.js')) ?>" defer></script>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <details class="shop-panel" data-member-delete<?= isset($errors['delete']) ? ' open' : '' ?>>
        <summary class="shop-panel__title"><?= Words::say('account_delete') ?></summary>
        <p class="shop-account__note"><?= Words::say('account_delete_how') ?></p>
        <?php if (isset($errors['delete'])): ?>
            <div class="cms-alert cms-alert--error" role="alert" data-member-error><?= htmlspecialchars($errors['delete']) ?></div>
        <?php endif; ?>
        <form class="account-form" method="post" action="<?= htmlspecialchars($links['delete']) ?>" data-member-delete-form>
            <?= $csrf ?>
            <div class="shop-field">
                <label class="shop-field__label" for="account-delete-password"><?= Words::say('account_your_password') ?></label>
                <input class="shop-field__input" type="password" id="account-delete-password" name="current_password" required autocomplete="current-password">
            </div>
            <button type="submit" class="shop-btn shop-btn--quiet"><?= Words::say('account_delete_button') ?></button>
        </form>
    </details>
</div>
