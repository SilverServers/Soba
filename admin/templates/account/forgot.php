<?php

declare(strict_types=1);

use Cms\Helpers\Template;
use Cms\Site\Words;

/**
 * /account/forgot — ASK FOR A LINK TO CHOOSE A NEW PASSWORD (`Members\Links`).
 * The answer is the same whatever is typed.
 *
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $links
 * @var string                $csrf
 */

require Template::locate('account/parts.php');
?>
<div class="shop shop-account account-forgot" data-member-forgot>
    <h1 class="shop__title"><?= Words::say('account_choose_password') ?></h1>
    <p class="shop__lede"><?= Words::say('account_choose_how') ?></p>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['forgot']) ?>" data-member-forgot-form>
        <?= $csrf ?>
        <?php $accountField('email', Words::of('field_email'), 'email', $old, $errors, 'email'); ?>
        <button type="submit" class="shop-btn"><?= Words::say('orders_send_link') ?></button>
    </form>

    <p class="shop-account__note"><a class="shop__link" href="<?= htmlspecialchars($links['sign_in']) ?>"><?= Words::say('account_back_sign_in') ?></a></p>
</div>
