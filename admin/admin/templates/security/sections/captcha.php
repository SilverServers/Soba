<?php

declare(strict_types=1);

use Cms\Auth\Auth;
use Cms\Helpers\Url;
use Cms\Security\Challenge;
use Cms\Security\Csrf;
use Cms\Ui\SecurityScreens;

/**
 * PROTECTION → CAPTCHA: when the sign-in pages ask their own question.
 *
 * @var string $captcha Challenge mode, or as typed after a refused save
 * @var bool   $typed
 */
?>
<?php
$captchaGlyphs = ['failure' => 'x', 'always' => 'equals', 'off' => 'toggle-off'];
$captchaNotes  = [
    'failure' => 'from the same address; an owner signing in normally never sees it',
    'always'  => 'every sign-in answers it',
    'off'     => 'no question',
];
?>
<form method="post" action="<?= h(SecurityScreens::href('captcha')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <div class="form-card__section">
        <div class="field">
            <span class="label">The sign-in pages ask a question</span>
            <div class="check-list">
                <?php foreach (Challenge::MODES as $mode => $label): ?>
                    <label class="check-list__row">
                        <input type="radio" name="mode" value="<?= h($mode) ?>"<?= $captcha === $mode ? ' checked' : '' ?>>
                        <span class="check-list__name">
                            <?= icon($captchaGlyphs[$mode], 'check-list__glyph icon') ?><?= h($label) ?>
                        </span>
                        <span class="check-list__note"><?= h($captchaNotes[$mode]) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php // Challenge has why only the built-in question is
                  // used here; Forms\Captcha has the providers. ?>
            <p class="form-help">Sign in, lost password and its reset, and the emailed sign-in. A
                short sum; its answer stays on the server. Only this built-in question is used here,
                never hCaptcha or reCAPTCHA: their script would run on the page where the password is
                typed. A form's Captcha field is set in
                <a class="link" href="<?= h(Url::admin('settings/general')) ?>">Settings → General → Spam protection</a>,
                which shows this choice too. A hidden field that only scripts fill is always on the
                sign-in form.<?= Auth::enforcesPasswordChanges() ? '' : ' This is a development install: it never asks the question, because its test tools sign in by script.' ?></p>
        </div>
    </div>
    <div class="form-card__section form-actions">
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn btn--primary">Save changes</button>
    </div>
</form>
