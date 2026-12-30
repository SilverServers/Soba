<?php

declare(strict_types=1);

use Cms\Security\Csrf;
use Cms\Site\Words;

/**
 * /account/enter/{token} — THE LINK FROM THE EMAIL, AND ONE BUTTON.
 *
 * Opening the link spends nothing: a mail scanner that opens it first is shown
 * this page and goes no further. The button spends it (`CustomerAccount`). A
 * link used already, or run out, says so and offers a new one.
 *
 * @var string $token
 * @var bool   $good
 */
?>
<div class="shop shop-account">
    <h1 class="shop__title"><?= Words::say('sign_in') ?></h1>
    <?php if ($good): ?>
        <form class="shop-panel" method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('account/enter/' . $token)) ?>" data-account-enter>
            <?= Csrf::field() ?>
            <p><?= Words::say('enter_good') ?></p>
            <button type="submit" class="shop-btn"><?= Words::say('sign_in') ?></button>
        </form>
    <?php else: ?>
        <div class="shop-panel" data-account-spent>
            <p><?= Words::say('enter_spent') ?></p>
            <a class="shop-btn" href="<?= htmlspecialchars(\Cms\Helpers\Url::page('account')) ?>"><?= Words::say('enter_new') ?></a>
        </div>
    <?php endif; ?>
</div>
