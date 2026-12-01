<?php

declare(strict_types=1);

use Cms\Helpers\Template;
use Cms\Helpers\Url;
use Cms\Security\PasswordPolicy;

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
    <h1 class="shop__title">Choose a new password</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>

    <?php if ($good): ?>
        <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars(Url::page('account/reset/' . $token)) ?>" data-member-reset-form><?php /* audit-ok: a route on this site */ ?>
            <?= $csrf ?>
            <?php $accountField('password', 'New password', 'password', [], $errors, 'new-password', PasswordPolicy::summary()); /* audit-ok: a field's label, and the site's password rule in its own words */ ?>
            <button type="submit" class="shop-btn">Set my password</button><?php /* audit-ok: the button names what it does */ ?>
        </form>
    <?php else: ?>
        <p class="shop__lede" data-member-link-spent>This link has been used or is out of date.</p><?php /* audit-ok: the system describing its own state */ ?>
        <p><a class="shop__link" href="<?= htmlspecialchars($links['forgot']) ?>">Ask for a new link</a></p><?php /* audit-ok: a link naming what it does */ ?>
    <?php endif; ?>
</div>
