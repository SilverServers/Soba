<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Security\LoginUrl;
use Cms\Ui\SecurityScreens;

/**
 * SIGNING IN → SIGN-IN ADDRESS: where the sign-in page is, and where the old
 * addresses send people.
 *
 * @var array<string, string> $address   slug (in force, or as typed), redirect
 * @var bool                  $moved     is the sign-in page moved right now
 * @var string                $signInUrl where it is right now
 * @var string                $siteUrl   the site's address, with its slash
 * @var bool                  $typed
 */
?>
<form method="post" action="<?= h(SecurityScreens::href('address')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
        <div class="form-card__section">
            <div class="field">
                <label class="label" for="f-slug">Address</label>
                <?php // THE BOX IS THE SETTING. An address in it moves
                      // the sign-in page there; empty, the page stays
                      // at /admin/login. The site's address in front
                      // of the box, as it will be typed. Randomize
                      // puts an address nobody will guess IN the box,
                      // from LoginUrl's own parts (sign-in-address.js);
                      // the owner keeps it, edits it or types their
                      // own, and Save takes what the box holds. ?>
                <div class="prefixed">
                    <span class="prefixed__prefix"><?= h($siteUrl) ?></span>
                    <input class="input input--mono" type="text" id="f-slug" name="slug"
                           value="<?= h($address['slug']) ?>" autocomplete="off"
                           spellcheck="false" autocapitalize="none">
                    <button type="button" class="btn" data-randomize="f-slug"
                            data-words="<?= h(implode(' ', LoginUrl::WORDS)) ?>"
                            data-alphabet="<?= h(LoginUrl::ALPHABET) ?>"
                            data-length="<?= LoginUrl::TAIL ?>"><?= icon('shuffle', 'icon icon--sm') ?> Randomize</button>
                </div>
                <p class="form-help">
                    <?php if ($moved): ?>
                        The sign-in page is at <a href="<?= h($signInUrl) ?>"><?= h($signInUrl) ?></a>.
                        <code><?= h(Url::admin('login')) ?></code> shows the not-found page.
                        Empty the box and save to put it back there.
                    <?php else: ?>
                        The sign-in page is at <a href="<?= h($signInUrl) ?>"><?= h($signInUrl) ?></a>.
                        Type an address, or press Randomize for one nobody will guess, and save: then
                        only that address signs anyone in, and the old one shows the not-found page.
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <div class="form-card__section">
            <?= panel_title('Old addresses', 'old-addresses') ?>

            <div class="field">
                <label class="label" for="f-redirect">Send signed-out visitors to</label>
                <div class="prefixed">
                    <span class="prefixed__prefix"><?= h($siteUrl) ?></span>
                    <input class="input input--mono" type="text" id="f-redirect" name="redirect"
                           value="<?= h(ltrim($address['redirect'], '/')) ?>" autocomplete="off"
                           spellcheck="false" autocapitalize="none">
                </div>
                <?php // THE DEFAULT, SAID ONCE. A blank box is the
                      // not-found page — which is the point: a
                      // redirect is itself an answer ("something is
                      // here"), and the not-found page is what every
                      // address that does not exist gets. ?>
                <p class="form-help">
                    For <code>/admin</code> and everything under it. Leave blank
                    to show the not-found page; type <code>/</code> for the home page.
                </p>
            </div>
        </div>

        <div class="form-card__section form-actions">
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--primary">Save changes</button>
        </div>
</form>
<script src="<?= h(Asset::admin('js/sign-in-address.js')) ?>"></script>
