<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\AccountLock;
use Cms\Security\Csrf;
use Cms\Security\SecurityLog;
use Cms\Security\Throttle;
use Cms\Ui\SecurityScreens;

/**
 * PROTECTION → ATTEMPT LIMITS: attempts, lockout and message, a longer lockout
 * after repeated ones, and the same for one username from every address.
 *
 * @var array<string, string> $limit  enabled, attempts, minutes, escalate_after, escalate_hours,
 *                                    account_enabled, account_attempts, account_minutes, message
 * @var int                   $active how many are locked out now
 * @var bool                  $typed
 */
?>
<form method="post" action="<?= h(SecurityScreens::href('attempts')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
        <div class="form-card__section">
            <div class="field">
                <label class="check-list__row" for="f-limit">
                    <input type="checkbox" id="f-limit" name="enabled" value="1"
                           <?= $limit['enabled'] === '1' ? 'checked' : '' ?>>
                    <span>Limit sign-in attempts</span>
                </label>
            </div>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label class="label" for="f-attempts">Attempts</label>
                    <input class="input" type="number" id="f-attempts" name="attempts"
                           min="<?= Throttle::LIMITS[Throttle::ATTEMPTS_KEY][0] ?>"
                           max="<?= Throttle::LIMITS[Throttle::ATTEMPTS_KEY][1] ?>"
                           value="<?= h($limit['attempts']) ?>" inputmode="numeric">
                </div>
                <div class="field">
                    <label class="label" for="f-minutes">Lockout (minutes)</label>
                    <input class="input" type="number" id="f-minutes" name="minutes"
                           min="<?= Throttle::LIMITS[Throttle::MINUTES_KEY][0] ?>"
                           max="<?= Throttle::LIMITS[Throttle::MINUTES_KEY][1] ?>"
                           value="<?= h($limit['minutes']) ?>" inputmode="numeric">
                </div>
            </div>
            <?php // Exactly `Throttle::failures()`: per address, the
                  // last WINDOW_HOURS, restarted by a sign-in or a
                  // lockout from that address. ?>
            <p class="form-help">
                Failures from one address in the last
                <?= (int) Throttle::WINDOW_HOURS ?> hours count, starting again
                after a successful sign-in or a lockout.
                <?= $active === 0 ? 'Nobody is' : ($active === 1 ? 'One address or name is' : (int) $active . ' addresses or names are') ?> locked out now:
                <a class="link link--xs" href="<?= h(Url::admin('security/activity') . '?tab=lockouts') ?>">Activity and alerts → Lockouts</a>.
            </p>
        </div>

        <div class="form-card__section">
            <?= panel_title('Longer lockout', 'longer-lockout') ?>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label class="label" for="f-escalate-after">After this many lockouts in a day</label>
                    <input class="input" type="number" id="f-escalate-after" name="escalate_after"
                           min="<?= Throttle::LIMITS[Throttle::ESCALATE_AFTER_KEY][0] ?>"
                           max="<?= Throttle::LIMITS[Throttle::ESCALATE_AFTER_KEY][1] ?>"
                           value="<?= h($limit['escalate_after']) ?>" inputmode="numeric">
                </div>
                <div class="field">
                    <label class="label" for="f-escalate-hours">Lock out for (hours)</label>
                    <input class="input" type="number" id="f-escalate-hours" name="escalate_hours"
                           min="<?= Throttle::LIMITS[Throttle::ESCALATE_HOURS_KEY][0] ?>"
                           max="<?= Throttle::LIMITS[Throttle::ESCALATE_HOURS_KEY][1] ?>"
                           value="<?= h($limit['escalate_hours']) ?>" inputmode="numeric">
                </div>
            </div>
            <p class="form-help">0 lockouts turns the longer lockout off.</p>
        </div>

        <?php // ONE USERNAME, EVERY ADDRESS (`AccountLock`): what the
              // limit above cannot see — guesses spread across many
              // addresses. The help is `AccountLock::failures()` and
              // `lockFor()` in words; change one, change the other. ?>
        <div class="form-card__section">
            <?= panel_title('Per username', 'name-limit') ?>

            <div class="field">
                <label class="check-list__row" for="f-account-limit">
                    <input type="checkbox" id="f-account-limit" name="account_enabled" value="1"
                           <?= $limit['account_enabled'] === '1' ? 'checked' : '' ?>>
                    <span>Limit attempts on one username, from every address</span>
                </label>
            </div>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label class="label" for="f-account-attempts">Attempts</label>
                    <input class="input" type="number" id="f-account-attempts" name="account_attempts"
                           min="<?= AccountLock::LIMITS[AccountLock::ATTEMPTS_KEY][0] ?>"
                           max="<?= AccountLock::LIMITS[AccountLock::ATTEMPTS_KEY][1] ?>"
                           value="<?= h($limit['account_attempts']) ?>" inputmode="numeric">
                </div>
                <div class="field">
                    <label class="label" for="f-account-minutes">Lock the username for (minutes)</label>
                    <input class="input" type="number" id="f-account-minutes" name="account_minutes"
                           min="<?= AccountLock::LIMITS[AccountLock::MINUTES_KEY][0] ?>"
                           max="<?= AccountLock::LIMITS[AccountLock::MINUTES_KEY][1] ?>"
                           value="<?= h($limit['account_minutes']) ?>" inputmode="numeric">
                </div>
            </div>
            <p class="form-help">
                Wrong passwords for one username from any address in the last
                <?= (int) Throttle::WINDOW_HOURS ?> hours count, starting again after it
                signs in, is locked or is unlocked. While it is locked it can still sign in from an
                address it has signed in from in the last <?= (int) SecurityLog::KEEP_DAYS ?> days,
                and its owner is emailed a link that unlocks it.
            </p>
        </div>

        <div class="form-card__section">
            <?= panel_title('Lockout message', 'lockout-message') ?>

            <div class="field">
                <label class="label" for="f-message">What a locked-out visitor reads</label>
                <input class="input" type="text" id="f-message" name="message" maxlength="200"
                       value="<?= h($limit['message']) ?>"
                       placeholder="<?= h(Throttle::defaultMessage()) ?>">
                <p class="form-help">
                    <code>{time}</code> becomes the time left, such as
                    &ldquo;20 minutes&rdquo;. Leave blank for the wording shown.
                </p>
            </div>
        </div>

        <div class="form-card__section form-actions">
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--primary">Save changes</button>
        </div>
</form>
