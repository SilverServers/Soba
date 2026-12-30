<?php

declare(strict_types=1);

use Cms\Site\Words;

/**
 * A FORM OF THE ACCOUNT'S THAT CAME WITHOUT ITS TOKEN, or with an old one: a
 * page left open past its session, or a post from somewhere else. Nothing was
 * changed.
 *
 * @var array<string, string> $links
 */
?>
<div class="shop shop-account account-expired" data-member-expired>
    <h1 class="shop__title"><?= Words::say('account_expired_title') ?></h1>
    <p class="shop__lede"><?= Words::say('account_expired') ?></p>
    <p><a class="shop__link" href="<?= htmlspecialchars($links['account']) ?>"><?= Words::say('account') ?></a></p>
</div>
