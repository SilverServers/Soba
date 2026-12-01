<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * ADD A MEMBER — their name and address. They are emailed a link to choose
 * their own password, good for a week (`Members\Links::sendFirstPassword()`):
 * staff never set or see a member's password.
 *
 * @var array<string, string> $old
 * @var array<string, string> $errors  field => message
 */

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('members')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Members
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Add a member</h1>
        </div>
    </div>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-members-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('members')) ?>" data-members-new>
        <?= Csrf::field() ?>
        <div class="form-main">
        <div class="form-card">
            <div class="form-card__section">
                <div class="field">
                    <label class="label" for="f-member-name">Name<span class="label__req">required</span></label>
                    <input class="input" type="text" id="f-member-name" name="name" required maxlength="190"
                           value="<?= h($old['name'] ?? '') ?>" autocomplete="off">
                </div>
                <div class="field">
                    <label class="label" for="f-member-email">Email<span class="label__req">required</span></label>
                    <input class="input" type="email" id="f-member-email" name="email" required maxlength="190"
                           value="<?= h($old['email'] ?? '') ?>" autocomplete="off" spellcheck="false">
                    <p class="form-help">They are emailed a link to choose their own password, good for a week.</p>
                </div>
            </div>
            <div class="form-card__section form-actions">
                <a class="link link--xs" href="<?= h(Url::admin('members')) ?>">Cancel</a>
                <div class="form-actions__spacer"></div>
                <button type="submit" class="btn btn--primary">Add member</button>
            </div>
        </div>
        </div>
    </form>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
