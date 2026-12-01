<?php

declare(strict_types=1);

use Cms\Helpers\Template;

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
    <h1 class="shop__title">Choose a new password</h1><?php /* audit-ok: the name of the page, which the system draws */ ?>
    <p class="shop__lede">Type your account's email address, and a link to choose a new password is sent to it.</p><?php /* audit-ok: the system saying how its own reset works */ ?>

    <form class="shop-panel account-form" method="post" action="<?= htmlspecialchars($links['forgot']) ?>" data-member-forgot-form>
        <?= $csrf ?>
        <?php $accountField('email', 'Email address', 'email', $old, $errors, 'email'); /* audit-ok: a field's label */ ?>
        <button type="submit" class="shop-btn">Email me a link</button><?php /* audit-ok: the button names what it does */ ?>
    </form>

    <p class="shop-account__note"><a class="shop__link" href="<?= htmlspecialchars($links['sign_in']) ?>">Back to signing in</a></p><?php /* audit-ok: a link naming the page it opens */ ?>
</div>
