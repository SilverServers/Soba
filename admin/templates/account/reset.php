<?php

declare(strict_types=1);

use Cms\Helpers\Template;
use Cms\Helpers\Url;
use Cms\Security\PasswordPolicy;
use Cms\Site\Words;

/**
 * /account/reset/{token} — THE LINK TO CHOOSE A NEW PASSWORD: a page with the
 * form, which spends the link only when it is sent, so a mail scanner opening
 * it first spends nothing.
 *
 * @var string                $token
 * @var bool                  $good    the link is unspent and in date
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var string                $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-reset" data-member-reset>
    <h1 class="shop__title"><?= Words::say('account_choose_password') ?></h1>

    <?php if ($good): ?>
        <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars(Url::page('account/reset/' . $token)) ?>" data-member-reset-form>
            <?= $csrf ?>
            <?php $accountField('password', Words::of('account_new_password'), 'password', [], $errors, 'new-password', PasswordPolicy::summary()); ?>
            <button type="submit" class="shop-btn"><?= Words::say('account_set_password') ?></button>
        </form>
    <?php else: ?>
        <p class="shop__lede" data-member-link-spent><?= Words::say('account_link_spent') ?></p>
        <p><a class="shop__link" href="<?= htmlspecialchars($links['forgot']) ?>"><?= Words::say('account_new_link') ?></a></p>
    <?php endif; ?>
</div>
