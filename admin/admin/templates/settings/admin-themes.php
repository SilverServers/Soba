<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\Theme;

/**
 * SETTINGS → ADMIN THEMES: every theme the site has, the ones the CMS ships
 * and the site's own alike, each with its name, its colours as dots and how
 * many accounts wear it. A row says nothing of where its theme comes from or
 * whether it is light or dark: the dots show it. Each is edited, copied and
 * deleted from its row; one is in use, and it alone has no Delete. A new theme starts as a copy of any of them. A shipped
 * theme the site deleted is listed under the rest, to put back.
 *
 * @var list<string>                     $errors
 * @var string                           $said     what was just done, or ''
 * @var array<string, string>            $form     name and from, for the form that makes a theme
 * @var list<array<string, mixed>>       $themes   Theme::all()
 * @var string                           $inUse    the key of the theme in use
 * @var list<string>                     $offered  the keys the site offers
 * @var array<string, int>               $wearers  accounts wearing each theme
 * @var list<string>                     $named    config.php's 'admin_themes'
 * @var list<string>                     $removed  the shipped themes the site deleted
 */
$inUseName = (string) Theme::get($inUse)['label'];
?>
<div class="page">
    <a class="page__back" href="<?= h(Url::admin('settings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Settings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Admin themes</h1>
            <p class="page__subtitle">Every theme an account can choose. Each can be edited, copied and deleted, except the one in use.</p>
        </div>
    </div>

    <?php if ($said !== ''): ?>
        <div class="flashes">
            <div class="flash flash--success"><?= h($said) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger">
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

    <?php if ($named !== []): ?>
        <div class="alert alert--info">
            <?= icon('circle-info', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__text">This site offers only the themes config.php names in <code>admin_themes</code> (<?= h(implode(', ', $named)) ?>). A new theme is on every account's list once its key is added there.</p>
            </div>
        </div>
    <?php endif; ?>

    <div class="form-main theme-make">
    <form class="form-card" method="post" action="<?= h(Url::admin('settings/admin-themes')) ?>" data-theme-make>
        <?= Csrf::field() ?>
        <div class="form-card__section">
            <?= panel_title('Make a theme', 'admin-theme') ?>
            <div class="form-grid form-grid--3">
                <div class="field">
                    <label class="label" for="f-theme-name">Name</label>
                    <input class="input" id="f-theme-name" name="name" maxlength="60" value="<?= h($form['name']) ?>" placeholder="As accounts will see it">
                </div>
                <div class="field">
                    <label class="label" for="f-theme-from">Start from</label>
                    <select class="select" id="f-theme-from" name="from">
                        <?php foreach ($themes as $t): ?>
                            <option value="<?= h($t['key']) ?>"<?= $t['key'] === $form['from'] ? ' selected' : '' ?>><?= h($t['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field theme-make__go">
                    <button type="submit" class="btn btn--primary">Make theme</button>
                </div>
            </div>
            <p class="form-help">A copy of the theme chosen, under the new name: its colours and its logos, then yours to change.</p>
        </div>
    </form>
    </div>

    <div class="list theme-list">
        <?php foreach ($themes as $t): ?>
            <?php
            $key     = (string) $t['key'];
            $label   = (string) $t['label'];
            $tokens  = Theme::tokens($key);
            $accent  = (string) ($tokens['root']['--accent'] ?? '');
            $shipped = in_array($key, Theme::SHIPPED, true);
            $count   = (int) ($wearers[$key] ?? 0);
            $current = $key === $inUse;
            $isOffered = in_array($key, $offered, true);
            $wornBy  = $count === 0 ? 'No account wears it.' : ($count === 1 ? 'The account that wears it' : 'The ' . $count . ' accounts that wear it') . ' will wear ' . $inUseName . ', the theme in use.';
            ?>
            <div class="list__row" data-theme-row="<?= h($key) ?>">
                <div class="theme-list__swatches" aria-hidden="true">
                    <span class="theme-swatch" style="--swatch: <?= h((string) $t['chrome']['nav']) ?>"></span>
                    <span class="theme-swatch" style="--swatch: <?= h((string) $t['chrome']['rail']) ?>"></span>
                    <span class="theme-swatch" style="--swatch: <?= h((string) $t['bg']) ?>"></span>
                    <span class="theme-swatch" style="--swatch: <?= h($accent) ?>"></span>
                </div>
                <div class="theme-list__names">
                    <a class="list__row-link list__row-title" href="<?= h(Url::admin('settings/admin-themes/' . $key)) ?>"><?= h($label) ?></a>
                </div>
                <div class="theme-list__state">
                    <?php if ($current): ?>
                        <span class="status status--phrase status--active" data-theme-in-use>In use</span>
                    <?php elseif (!$isOffered): ?>
                        <span class="status status--phrase status--archived">Not offered</span>
                    <?php endif; ?>
                    <span class="list__row-sub"><?= $count === 1 ? '1 account' : $count . ' accounts' ?></span>
                </div>
                <div class="list__row-actions">
                    <a class="btn btn--sm theme-list__edit" href="<?= h(Url::admin('settings/admin-themes/' . $key)) ?>">Edit</a>
                    <form class="form-inline theme-list__copy" method="post" action="<?= h(Url::admin('settings/admin-themes')) ?>">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="from" value="<?= h($key) ?>">
                        <input type="hidden" name="name" value="<?= h('Copy of ' . $label) ?>">
                        <button type="submit" class="btn btn--sm">Duplicate</button>
                    </form>
                    <?php if (!$current && $isOffered): ?>
                        <form class="form-inline theme-list__use" method="post" action="<?= h(Url::admin('settings/admin-themes/' . $key . '/use')) ?>">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn--sm">Use this theme</button>
                        </form>
                    <?php endif; ?>
                    <?php if (!$current): ?>
                        <form class="form-inline theme-list__delete" method="post"
                              action="<?= h(Url::admin('settings/admin-themes/' . $key . '/delete')) ?>"
                              data-confirm="Delete the <?= h($label) ?> theme?"
                              data-confirm-detail="<?= h($wornBy . ($shipped ? ' It ships with the CMS, so it can be put back from this page.' : ' Its stylesheet is removed, and it cannot be put back.')) ?>"
                              data-confirm-verb="Delete theme">
                            <?= Csrf::field() ?>
                            <button type="submit" class="link link--xs">Delete</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($removed !== []): ?>
        <div class="list theme-list theme-list--removed">
            <?php foreach ($removed as $key): ?>
                <div class="list__row" data-theme-removed="<?= h($key) ?>">
                    <div class="theme-list__names">
                        <span class="list__row-title"><?= h(ucfirst($key)) ?></span>
                        <div class="list__row-sub">Deleted from this site</div>
                    </div>
                    <div class="list__row-actions">
                        <form class="form-inline" method="post" action="<?= h(Url::admin('settings/admin-themes/' . $key . '/put-back')) ?>">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn--sm">Put back</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/confirm.js')) ?>"></script>
