<?php

declare(strict_types=1);

use Cms\Security\AddressRules;
use Cms\Security\Csrf;
use Cms\Ui\SecurityScreens;

/**
 * PROTECTION → BLOCKED ADDRESSES: who may reach the sign-in page and the admin
 * at all, by network address.
 *
 * @var array<string, mixed> $addresses AddressRules::settings(), or as typed
 * @var string               $mine      the address this page was asked from
 * @var bool                 $typed
 */
?>
<?php $modeGlyphs = ['off' => 'toggle-off', 'block' => 'location-crosshairs', 'allow' => 'check']; ?>
<form method="post" action="<?= h(SecurityScreens::href('addresses')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <div class="form-card__section">
        <div class="field">
            <span class="label">The list</span>
            <div class="check-list">
                <?php foreach (AddressRules::MODES as $mode => $label): ?>
                    <label class="check-list__row">
                        <input type="radio" name="mode" value="<?= h($mode) ?>"<?= $addresses['mode'] === $mode ? ' checked' : '' ?>>
                        <span class="check-list__name">
                            <?= icon($modeGlyphs[$mode], 'check-list__glyph icon') ?><?= h($label) ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="field">
            <label class="label" for="f-addresses">Addresses and ranges</label>
            <textarea class="textarea input--mono" id="f-addresses" name="list" rows="8"
                      spellcheck="false" autocapitalize="none"><?= h(implode("\n", $addresses['list'])) ?></textarea>
            <p class="form-help">One per line: an address (203.0.113.9), or a range (198.51.100.0/24,
                2001:db8::/48). It applies to the sign-in page and the admin, not the public site.
                Your address is <?= h($mine) ?>.</p>
        </div>
    </div>
    <div class="form-card__section">
        <?= panel_title('Message', 'block-message') ?>
        <div class="field">
            <label class="label" for="f-block-message">What a turned-away address sees</label>
            <input class="input" type="text" id="f-block-message" name="message" maxlength="255"
                   value="<?= h($addresses['message']) ?>" placeholder="<?= h(AddressRules::DEFAULT_MESSAGE) ?>">
        </div>
    </div>
    <div class="form-card__section form-actions">
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn btn--primary">Save changes</button>
    </div>
</form>
