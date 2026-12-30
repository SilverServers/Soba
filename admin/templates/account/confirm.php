<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Site\Words;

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
    <h1 class="shop__title"><?= Words::say('account_confirm_title') ?></h1>

    <?php if ($good): ?>
        <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars(Url::page('account/confirm/' . $token)) ?>" data-member-confirm-form>
            <?= $csrf ?>
            <button type="submit" class="shop-btn"><?= Words::say('account_confirm_button') ?></button>
        </form>
    <?php else: ?>
        <p class="shop__lede" data-member-link-spent><?= Words::say('account_link_spent') ?></p>
        <p><a class="shop__link" href="<?= htmlspecialchars($links['account']) ?>"><?= Words::say('account') ?></a></p>
    <?php endif; ?>
</div>
