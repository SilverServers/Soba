<?php

declare(strict_types=1);

/**
 * A FORM OF THE ACCOUNT'S THAT CAME WITHOUT ITS TOKEN, or with an old one: a
 * page left open past its session, or a post from somewhere else. Nothing was
 * changed.
 *
 * @var array<string, string> $links
 */
?>
<div class="shop shop-account account-expired" data-member-expired>
    <h1 class="shop__title">Please try again</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>
    <p class="shop__lede">That form was open too long, so nothing was changed. Please go back, reload the page and send it again.</p><?php /* audit-ok: the system describing its own state */ ?>
    <p><a class="shop__link" href="<?= htmlspecialchars($links['account']) ?>">Your account</a></p><?php /* audit-ok: a link naming the page it opens */ ?>
</div>
