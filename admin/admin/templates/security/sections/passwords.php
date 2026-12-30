<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Security\PasswordPolicy;
use Cms\Ui\SecurityScreens;

/**
 * SIGNING IN → PASSWORD STRENGTH: length, the three composition boxes, the
 * blocklists, old passwords held to the rule, and a danger zone to ask everyone
 * for a new one.
 *
 * @var array<string, mixed> $passwords PasswordPolicy::settings() (min as typed, after a refused save)
 * @var array<string, int>   $pending   reason => accounts that still owe a new password
 * @var bool                 $enforced  does this install stop an account that owes one
 * @var bool                 $typed
 */
?>
<form method="post" action="<?= h(SecurityScreens::href('passwords')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
        <div class="form-card__section">
            <div class="field">
                <label class="label" for="f-min">Minimum length</label>
                <input class="input input--count" type="number" id="f-min" name="min"
                       min="<?= PasswordPolicy::MIN_RANGE[0] ?>"
                       max="<?= PasswordPolicy::MIN_RANGE[1] ?>"
                       value="<?= h((string) $passwords['min']) ?>" inputmode="numeric">
            </div>

            <div class="field">
                <span class="label">Also require</span>
                <div class="check-list">
                    <label class="check-list__row"><input type="checkbox" name="mixed_case" value="1" <?= $passwords['mixed_case'] ? 'checked' : '' ?>><span>Capital and small letters</span></label>
                    <label class="check-list__row"><input type="checkbox" name="digit" value="1" <?= $passwords['digit'] ? 'checked' : '' ?>><span>A number</span></label>
                    <label class="check-list__row"><input type="checkbox" name="symbol" value="1" <?= $passwords['symbol'] ? 'checked' : '' ?>><span>A symbol</span></label>
                </div>
            </div>

            <div class="field">
                <span class="label">Refuse</span>
                <div class="check-list">
                    <label class="check-list__row"><input type="checkbox" name="common" value="1" <?= $passwords['common'] ? 'checked' : '' ?>><span>The passwords everybody tries first</span></label>
                    <label class="check-list__row"><input type="checkbox" name="personal" value="1" <?= $passwords['personal'] ? 'checked' : '' ?>><span>Passwords made of the account's own name or the site's</span></label>
                </div>
            </div>

            <div class="field">
                <label class="check-list__row" for="f-existing">
                    <input type="checkbox" id="f-existing" name="existing" value="1"
                           <?= $passwords['existing'] ? 'checked' : '' ?>>
                    <span>Ask for a new password at sign-in when an old one breaks this rule</span>
                </label>
                <?php // The development tree does not ask (Auth::mustChange);
                      // saying so there, rather than promising it. ?>
                <?php if (!$enforced): ?>
                    <p class="form-help">This is a development install: it records who owes a new password but does not ask.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-card__section form-actions">
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--primary">Save changes</button>
        </div>
</form>
<div class="form-card__section">
    <?php // THE ONE CONTROL ON THE SCREEN THAT DOES NOT SAVE WITH THE
          // REST, so it is a card of its own — core.css §4's danger
          // zone, the only place a --danger button is legal. The confirm
          // dialog is the alert surface; the trigger does not shout. ?>
    <form class="form-card form-card--danger-zone" method="post"
          action="<?= h(Url::admin('security/passwords/reset-all')) ?>"
          data-confirm="Ask everyone for a new password?"
          data-confirm-detail="Every other account is signed out now, and must choose a new password at its next sign-in. Yours is not affected."
          data-confirm-verb="Ask everyone">
        <?= Csrf::field() ?>
        <div class="form-card__section">
            <?= panel_title('Everyone chooses a new password', 'reset-all') ?>
            <?php $owed = array_sum(array_map('intval', $pending)); ?>
            <p class="form-help">
                <?php if ($owed > 0): ?>
                    <?= $owed === 1 ? '1 account' : (int) $owed . ' accounts' ?> must already choose a new
                    one<?= isset($pending['seed']) ? ', including one still on the password every new site starts with' : '' ?>.
                <?php else: ?>
                    Every account has chosen its own password.
                <?php endif; ?>
            </p>
        </div>
        <div class="form-card__section form-actions">
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--danger">Ask everyone</button>
        </div>
    </form>
</div>
