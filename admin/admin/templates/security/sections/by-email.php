<?php

declare(strict_types=1);

use Cms\Auth\Auth;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Security\Passwordless;
use Cms\Ui\SecurityScreens;

/**
 * SIGNING IN → A CODE OR LINK BY EMAIL: signing in without a password
 * (`Security\Passwordless`), each way with its own switch, minutes and roles.
 *
 * @var array<string, mixed> $form       code, code_minutes, code_roles, link, link_minutes, link_roles: stored, or as typed
 * @var bool                 $emailSends false on a development install
 * @var bool                 $typed
 */
?>
<form method="post" action="<?= h(SecurityScreens::href('by-email')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <?php foreach (['code', 'link'] as $way): ?>
        <?php $isCode = $way === 'code'; ?>
        <div class="form-card__section">
            <?= panel_title($isCode ? 'A code by email' : 'A sign-in link', $isCode ? 'signin-code' : 'signin-link') ?>

            <div class="field">
                <label class="check-list__row" for="f-<?= $way ?>-on">
                    <input type="checkbox" id="f-<?= $way ?>-on" name="<?= $way ?>_on" value="1" <?= $form[$way] ? 'checked' : '' ?>>
                    <span><?= $isCode
                        ? 'Let people sign in with a code sent by email'
                        : 'Let people sign in with a link sent by email' ?></span>
                </label>
                <?php // Alerts::emailSends(), and the way Mailer itself sends:
                      // this says what happens. ?>
                <p class="form-help"><?php if (!$emailSends): ?>This is a development install: it sends no email,
                    so its sign-in page does not offer this.<?php else: ?><?php require ROOT_PATH . '/admin/templates/partials/mail-way.php'; ?><?php endif; ?></p>
            </div>

            <div class="field">
                <label class="label" for="f-<?= $way ?>-minutes"><?= $isCode ? 'A code works for' : 'A link works for' ?></label>
                <input class="input input--count" type="number" id="f-<?= $way ?>-minutes" name="<?= $way ?>_minutes"
                       min="<?= Passwordless::LIMITS[$way][0] ?>" max="<?= Passwordless::LIMITS[$way][1] ?>"
                       value="<?= h((string) $form[$way . '_minutes']) ?>" inputmode="numeric">
                <p class="form-help">Minutes, once.<?= $isCode ? ' Five wrong codes and it stops working.' : ' It opens a page with one button, so a mail scanner that opens it first spends nothing.' ?></p>
            </div>

            <div class="field">
                <span class="label">Who may</span>
                <div class="check-list">
                    <?php foreach (Passwordless::ROLES as $role => $label): ?>
                        <label class="check-list__row">
                            <input type="checkbox" name="<?= $way ?>_roles[]" value="<?= h($role) ?>"
                                   <?= in_array($role, (array) $form[$way . '_roles'], true) ? 'checked' : '' ?>>
                            <span class="check-list__name"><?= icon(Auth::ROLE_GLYPHS[$role], 'check-list__glyph icon') ?><?= h($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <p class="form-help">The second step is still asked afterwards for an authenticator app — never a
                    second code by email: the inbox is already proven. A suspended account is sent nothing.</p>
            </div>
        </div>
    <?php endforeach; ?>
    <div class="form-card__section form-actions">
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn btn--primary">Save changes</button>
    </div>
</form>
