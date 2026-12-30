<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Site\AdobeFonts;

/**
 * SETTINGS → FONTS (`SettingsController::showFonts()`): an Adobe Fonts web
 * project's ID, and nothing else (`Site\AdobeFonts`). There is no box for code.
 *
 * @var string       $typed  what the box shows: the ID kept, or what was typed and refused
 * @var string       $kit    the ID kept, '' for none
 * @var bool         $saved
 * @var list<string> $errors
 */
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('settings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Settings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Fonts</h1>
            <p class="page__subtitle">Fonts the public site loads from Adobe Fonts.</p>
        </div>
    </div>

    <?php if ($saved && $errors === []): ?>
        <div class="flashes">
            <div class="flash flash--success">Settings saved.</div>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-fonts-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">One thing needs fixing</p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('settings/fonts')) ?>">
        <?= Csrf::field() ?>

        <div class="form-main">
            <div class="form-card">

                <div class="form-card__section">
                    <?= panel_title('Adobe Fonts', 'fonts') ?>
                    <div class="field">
                        <label class="label" for="f-adobe-fonts-kit">Web project ID</label>
                        <input class="input input--mono" type="text" id="f-adobe-fonts-kit" name="adobe_fonts_kit"
                               value="<?= h($typed) ?>" placeholder="abc1def" maxlength="200" autocomplete="off" spellcheck="false">
                        <p class="form-help">
                            From Adobe Fonts → Web projects: the letters and digits in the project's
                            embed code, as in <code>use.typekit.net/abc1def.css</code>. Every public
                            page then loads the project's fonts from Adobe, and the admin never does.
                            Leave it empty and nothing loads from Adobe.
                        </p>
                        <?php if ($kit !== ''): ?>
                            <p class="form-help" data-fonts-loads>
                                Each public page loads <code><?= h(AdobeFonts::stylesheet($kit)) ?></code>.
                            </p>
                        <?php endif; ?>
                    </div>
                    <?php // WHAT ADOBE ASKS OF THE PROJECT, so a site that shows no
                          // fonts knows where to look. ?>
                    <p class="form-help">
                        The project's owner needs an active Adobe plan, and the project must list
                        every domain the site answers on, a development copy's too, or its fonts do
                        not load there. The site's theme names the families in its CSS, as the
                        project names them. Name Adobe in the site's privacy policy: each visitor's
                        browser asks Adobe for the fonts.
                    </p>
                </div>

                <div class="form-card__section form-actions">
                    <div class="form-actions__spacer"></div>
                    <button type="submit" class="btn btn--primary">Save changes</button>
                </div>

            </div>
        </div>
    </form>
</div>
