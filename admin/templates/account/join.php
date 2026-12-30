<?php

declare(strict_types=1);

use Cms\Helpers\Template;
use Cms\Security\PasswordPolicy;
use Cms\Site\Words;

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
    <h1 class="shop__title"><?= Words::say('make_account') ?></h1>

    <?php $accountError($errors); ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['join']) ?>" data-member-join-form>
        <?= $csrf ?>
        <?= $guard ?>
        <?php if ($next !== ''): ?>
            <input type="hidden" name="next" value="<?= htmlspecialchars($next) ?>">
        <?php endif; ?>
        <?php $accountField('name', Words::of('your_name'), 'text', $old, $errors, 'name'); ?>
        <?php $accountField('email', Words::of('field_email'), 'email', $old, $errors, 'email'); ?>
        <?php $accountField('password', Words::of('password'), 'password', $old, $errors, 'new-password', PasswordPolicy::summary()); ?>
        <button type="submit" class="shop-btn"><?= Words::say('account_join_button') ?></button>
    </form>

    <p class="shop-account__note">
        <?= Words::say('account_have_one') ?>
        <a class="shop__link" href="<?= htmlspecialchars($links['sign_in'] . ($next !== '' ? '?next=' . rawurlencode($next) : '')) ?>"><?= Words::say('sign_in') ?></a>
    </p>
</div>
