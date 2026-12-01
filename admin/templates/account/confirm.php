<?php

declare(strict_types=1);

use Cms\Helpers\Url;

/**
 * /account/confirm/{token} — THE LINK THAT PROVES AN ADDRESS: a page with one
 * button, which spends it.
 *
 * @var string                $token
 * @var bool                  $good
 * @var array<string, string> $links
 * @var string                $csrf
 */
?>
<div class="shop shop-account account-confirm" data-member-confirm>
    <h1 class="shop__title">Confirm your email address</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>

    <?php if ($good): ?>
        <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars(Url::page('account/confirm/' . $token)) ?>" data-member-confirm-form><?php /* audit-ok: a route on this site */ ?>
            <?= $csrf ?>
            <button type="submit" class="shop-btn">Confirm my email address</button><?php /* audit-ok: the button names what it does */ ?>
        </form>
    <?php else: ?>
        <p class="shop__lede" data-member-link-spent>This link has been used or is out of date.</p><?php /* audit-ok: the system describing its own state */ ?>
        <p><a class="shop__link" href="<?= htmlspecialchars($links['account']) ?>">Your account</a></p><?php /* audit-ok: a link naming the page it opens */ ?>
    <?php endif; ?>
</div>
