<?php

declare(strict_types=1);

use Cms\Helpers\Dates;
use Cms\Security\Passkeys;

/**
 * AN ACCOUNT'S PASSKEYS (migration 175, `Security\Passkeys`): each by the name
 * its owner gave it, when it was added and last used, and Remove; and, for the
 * account itself, the box that adds one. On two screens: the account's own
 * (Users → Edit) and an administrator's Security → Signing in. The forms its
 * buttons send are `passkeys-forms.php`, drawn outside any form of the page's.
 *
 * Added only by the account itself, on a site a browser can hold one for
 * (`WebAuthn::available()`), and never by a temporary account, which signs in
 * only by its link. An administrator sees anyone's, and removes one for a lost
 * device, as with two-step sign-in. The Add controls are drawn hidden and
 * shown by passkeys.js in a browser that has passkeys.
 *
 * @var string                     $passkeysOn   'account' | 'security', the screen it is on
 * @var list<array<string, mixed>> $passkeys     Passkeys::of()
 * @var bool                       $passkeysHere WebAuthn::available()
 * @var bool                       $canAdd
 * @var bool                       $isSelf       the account is the reader's own
 * @var bool                       $isAdmin
 */
?>
<div class="form-card__section">
    <?php if ($passkeysOn === 'account'): ?>
        <?= panel_title('Passkeys', 'passkeys') ?>
    <?php endif; ?>
    <?php if ($isSelf): ?>
        <p class="form-help">Sign in with this device's fingerprint, face or screen lock, in place of your password and second step. Add one on each device you use.</p>
    <?php endif; ?>
    <?php if ($isSelf && !$passkeysHere): ?>
        <p class="form-help">Passkeys need this site's address to start with https.</p>
    <?php endif; ?>
    <?php if ($passkeys !== []): ?>
        <div class="list list--bleed entry-list" data-passkeys>
            <?php foreach ($passkeys as $pk): ?>
                <div class="list__row" data-passkey="<?= (int) $pk['id'] ?>">
                    <div class="entry-list__main">
                        <span class="list__row-title"><?= h($pk['name']) ?></span>
                        <div class="list__row-sub">
                            Added <?= h(Dates::stamp($pk['created_at'])) ?><?php
                            if ($pk['last_used_at'] !== null): ?> · last used <?= h(Dates::stamp($pk['last_used_at'])) ?><?php endif; ?>
                        </div>
                    </div>
                    <div></div>
                    <div class="list__row-meta"></div>
                    <div class="list__row-actions">
                        <?php if ($isSelf || $isAdmin): ?>
                            <button type="submit" class="btn btn--sm" form="passkey-remove-<?= (int) $pk['id'] ?>">Remove</button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif (!$isSelf): ?>
        <p class="form-help">None.</p>
    <?php endif; ?>
</div>
<?php if ($canAdd): ?>
    <div class="form-card__section" hidden data-passkey-add>
        <div class="field">
            <label class="label" for="f-passkey-name">Name</label>
            <input class="input" type="text" id="f-passkey-name" name="name" form="passkey-add" required
                   maxlength="<?= Passkeys::NAME_MAX ?>" autocomplete="off"
                   value="<?= h(Passkeys::suggestedName()) ?>">
            <p class="form-help">To tell it from your other passkeys.</p>
        </div>
        <p class="form-help" role="status" hidden data-passkey-said></p>
    </div>
    <div class="form-card__section form-actions" hidden data-passkey-add>
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn" form="passkey-add"><?= icon('key', 'icon icon--sm') ?> Add a passkey</button>
    </div>
<?php endif; ?>
