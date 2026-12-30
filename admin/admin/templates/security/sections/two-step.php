<?php

declare(strict_types=1);

use Cms\Security\Csrf;
use Cms\Security\TwoStep;
use Cms\Ui\SecurityScreens;

/**
 * SIGNING IN → TWO-STEP SIGN-IN: the methods a person may choose from, who must
 * use one, and how long a remembered browser and an emailed code last. One form.
 *
 * @var array<string, mixed> $settings TwoStep::settings(), or as typed after a refused save
 * @var array<string, int>   $adoption on, total, required, requiredOn
 * @var bool                 $ready    has config.php an app_secret of its own
 * @var bool                 $enforced false on a development install, which asks and never stops anyone
 * @var bool                 $typed
 */
?>
<form method="post" action="<?= h(SecurityScreens::href('two-step')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <div class="form-card__section">
        <?= panel_title('Authentication methods', 'two-step-methods') ?>
        <?php if (!$ready): ?>
            <p class="form-help">Nothing can be set up until config.php has an app_secret of its own:
                an app's secret is sealed with it, and a backup code checked against it.</p>
        <?php endif; ?>
        <div class="field">
            <?php // Each method wears the glyph it wears everywhere
                  // else: the phone on the second step and its
                  // setup, the envelope on the email code, the
                  // clock on remembered browsers (Sections). ?>
            <div class="check-list">
                <label class="check-list__row"><input type="checkbox" name="app" value="1" <?= $settings['app'] ? 'checked' : '' ?>>
                    <span class="check-list__name"><?= icon('mobile', 'check-list__glyph icon') ?>Authenticator app</span>
                    <span class="check-list__note">Google Authenticator, Microsoft Authenticator, 1Password, Authy</span></label>
                <label class="check-list__row"><input type="checkbox" name="email" value="1" <?= $settings['email'] ? 'checked' : '' ?>>
                    <span class="check-list__name"><?= icon('envelope', 'check-list__glyph icon') ?>A code by email</span>
                    <span class="check-list__note">sent at each sign-in</span></label>
                <label class="check-list__row"><input type="checkbox" name="remember" value="1" <?= $settings['remember'] ? 'checked' : '' ?>>
                    <span class="check-list__name"><?= icon('clock', 'check-list__glyph icon') ?>Remembered browsers</span>
                    <span class="check-list__note">skip the second step for <?= (int) $settings['remember_days'] ?> days, when their owner asks</span></label>
            </div>
            <p class="form-help">Each account chooses its own from the methods switched on here. A method
                switched off stops working at sign-in for everyone who used it.</p>
        </div>
    </div>
    <div class="form-card__section">
        <?= panel_title('Who must use it', 'two-step-policy') ?>
        <div class="field">
            <span class="label">Required for</span>
            <div class="check-list">
                <?php foreach (TwoStep::ROLE_NAMES as $role => $name): ?>
                    <label class="check-list__row">
                        <input type="checkbox" name="roles[]" value="<?= h($role) ?>" <?= in_array($role, $settings['roles'], true) ? 'checked' : '' ?>>
                        <span><?= h($name) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="form-help">
                <?= (int) $adoption['on'] ?> of <?= (int) $adoption['total'] ?> accounts use it<?php
                if ($adoption['required'] > 0): ?>; <?= (int) $adoption['requiredOn'] ?> of the <?= (int) $adoption['required'] ?> it is required of<?php endif; ?>.
            </p>
        </div>
        <div class="field">
            <label class="label" for="f-grace">Grace period, in days</label>
            <input class="input" type="number" id="f-grace" name="grace_days" min="<?= TwoStep::GRACE_RANGE[0] ?>"
                   max="<?= TwoStep::GRACE_RANGE[1] ?>" value="<?= h((string) $settings['grace_days']) ?>" required>
            <p class="form-help">From the first sign-in at which an account is asked, it may say "not now" for this
                many days; then it must set it up before anything else. 0: at that first sign-in.
                <?= $enforced ? '' : 'This is a development install: it asks, but never stops anyone.' ?></p>
        </div>
    </div>
    <div class="form-card__section">
        <?= panel_title('Remembered browsers', 'remembered-browsers') ?>
        <div class="field">
            <label class="label" for="f-remember">A browser skips the second step for</label>
            <select class="select" id="f-remember" name="remember_days">
                <?php foreach (TwoStep::REMEMBER_CHOICES as $days): ?>
                    <option value="<?= $days ?>"<?= (int) $settings['remember_days'] === $days ? ' selected' : '' ?>><?= $days ?> days</option>
                <?php endforeach; ?>
            </select>
            <p class="form-help">Only when its owner ticks the box after a right code. The password is asked for every time.</p>
        </div>
    </div>
    <div class="form-card__section">
        <?= panel_title('Codes by email', 'email-code') ?>
        <div class="field">
            <label class="label" for="f-minutes">An emailed code works for, in minutes</label>
            <input class="input" type="number" id="f-minutes" name="code_minutes" min="<?= TwoStep::CODE_MINUTES_RANGE[0] ?>"
                   max="<?= TwoStep::CODE_MINUTES_RANGE[1] ?>" value="<?= h((string) $settings['code_minutes']) ?>" required>
        </div>
    </div>
    <div class="form-card__section form-actions">
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn btn--primary">Save changes</button>
    </div>
</form>
