<?php

declare(strict_types=1);

use Cms\ContentType\FieldRenderer;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\Branding;
use Cms\Ui\Theme;
use Cms\Ui\ThemeFile;

/**
 * SETTINGS → ADMIN THEMES → one theme, whole: its name; its logos for light
 * and dark backgrounds and, once there is a logo, where it stands on the top
 * bar and the sign-in page and how tall it is; and every colour of the page
 * (backgrounds, cards, borders, text, accent, alerts, title bands), the top
 * bar's and the sidebar's.
 *
 * A THEME IS ITS COLOURS AND ITS LOGOS, AND THIS SCREEN HAS NO OTHER FIELD:
 * no typeface, no corners (each account chooses its own), no size or effect
 * such as an edge's width or a shadow, no switch for light or dark (worked out
 * from each background, `Ui\ThemeFile`), and no box of CSS. Whatever else a
 * theme's stylesheet holds is kept as the file has it. `admin-theme.php
 * --self-test` fails on any other field.
 *
 * EVERY GROUP OF FIELDS IS ONE GRID (`form-grid`), so each row of fields
 * starts at one height and no field is wider than its column. The preview
 * beside the fields is painted from them as they change (`theme-editor.js`);
 * Save writes the stylesheet, refused with the reason when text would not
 * read (`Ui\ThemeFile`).
 *
 * @var string               $key
 * @var array<string, mixed> $def
 * @var list<string>         $errors
 * @var bool                 $saved
 * @var bool                 $made
 * @var bool                 $offered
 * @var bool                 $inUse      whether this is the theme in use
 * @var bool                 $shipped    whether the CMS ships a theme by this key
 * @var bool                 $changed    whether the site has a stylesheet of its own for it
 * @var list<string>         $unreadable text that would not read, said before Save refuses it
 */

$colour = static function (string $part, string $token, string $label, string $value): string {
    $id = 'f-' . $part . '-' . ltrim($token, '-');
    return '<div class="field theme-field">'
        . '<label class="label" for="' . h($id) . '">' . h($label) . '</label>'
        . '<div class="theme-field__row">'
        . '<input type="color" class="theme-field__pick" value="' . h(ThemeFile::pickable($value)) . '" data-pick-for="' . h($id) . '" aria-label="' . h($label) . ', picked" tabindex="-1">'
        . '<input class="input theme-field__value" id="' . h($id) . '" name="' . h($part) . '[' . h($token) . ']" value="' . h($value) . '" data-part="' . h($part) . '" data-token="' . h($token) . '" spellcheck="false" autocomplete="off">'
        . '</div></div>';
};
$group = static function (string $part, array $tokens, array $values) use ($colour): string {
    $out = '';
    foreach ($tokens as $token) {
        $out .= $colour($part, $token, ThemeFile::names($part)[$token], (string) ($values[$token] ?? ''));
    }
    return $out;
};
$style = static function (array $props): string {
    $out = '';
    foreach ($props as $name => $value) {
        if ($name !== '--picker-invert') {
            $out .= $name . ': ' . str_replace(['"', '<', '>', ';'], '', (string) $value) . '; ';
        }
    }
    return trim($out);
};
// THE BUTTON IN THE PREVIEW is painted as this theme paints one: with its solid
// colour, or, `initial`, with its accent. Always one of the two, since the page
// around the preview wears a theme of its own. Where the solid colour is the
// CMS's green, `theme-editor.js` takes it off, and puts it back, as the accent
// it belongs to is changed.
$solid = ThemeFile::solid($key, $def);
$cms   = Theme::green();
$green = array_filter(ThemeFile::solid($key, ['root' => ['--accent' => $cms['--accent'][0] ?? '']] + $def),
    static fn (?string $c, string $token): bool => in_array($c, $cms[$token], true), ARRAY_FILTER_USE_BOTH);
$barDark = Theme::isDark((string) $def['nav']['--surface']);
$logoUrl = static function (int $id): string {
    return $id > 0 && Branding::pictureProblem($id) === null ? (string) \Cms\Models\Media::getUrl($id) : '';
};
// THE BAR'S LOGO, chosen as `Branding::logoFor()` chooses it: the theme's own
// pair when it has either, else Settings → Branding's; of the pair, the
// version for the bar's background, else the other. With none at all there is
// nothing for a placement or a height to act on, so those fields wait for one.
$brand    = Branding::settings();
$siteLogo = ['light' => $logoUrl((int) $brand['logo_light']), 'dark' => $logoUrl((int) $brand['logo_dark'])];
$ownLogo  = ['light' => $logoUrl((int) $def['logo']), 'dark' => $logoUrl((int) $def['logo_dark'])];
$pair     = (int) $def['logo'] > 0 || (int) $def['logo_dark'] > 0 ? $ownLogo : $siteLogo;
$barLogo  = $barDark ? ($pair['dark'] ?: $pair['light']) : ($pair['light'] ?: $pair['dark']);
// EACH LOGO'S TILE IS THE GROUND IT STANDS ON in this theme: the top bar's
// background or the page's, the light one under the logo for light backgrounds
// and the dark one under its inverse, which a pale tile would hide. A theme
// with no such ground leaves that tile as every picker's (`theme-editor.js`
// keeps both in step with the two fields).
$tile = static function (bool $dark) use ($def): string {
    $ground = ThemeFile::ground($def, $dark);
    return $ground === '' ? '' : ' style="--theme-tile: ' . h($ground) . '"';
};
$site = (string) \Cms\SEO\Head::globalTokens()['site_name'];
$file = 'www/' . Theme::SITE_DIR . '/' . $key . '.css';
$where = !$shipped ? 'Saved as ' . $file . '.'
    : ($changed ? 'Ships with the CMS, changed on this site: ' . $file . '.' : 'Ships with the CMS. Saving it keeps this site\'s changes as ' . $file . '.');
$where .= $inUse ? ' The theme in use.' : ($offered ? '' : ' Not offered: add its key to config.php\'s admin_themes.');
?>
<div class="page page--theme-editor">
    <a class="page__back" href="<?= h(Url::admin('settings/admin-themes')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Admin themes
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h((string) $def['name']) ?></h1>
            <p class="page__subtitle"><?= h($where) ?></p>
        </div>
    </div>

    <?php if ($saved || $made): ?>
        <div class="flashes">
            <div class="flash flash--success"><?= $made ? 'Theme made. Change what you need, then save.' : 'Theme saved.' ?></div>
        </div>
    <?php endif; ?>

    <?php if ($unreadable !== []): ?>
        <div class="alert">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Text that would not read: Save is refused until it does</p>
                <ul class="alert__text">
                    <?php foreach ($unreadable as $line): ?>
                        <li><?= h($line) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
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

    <form method="post" action="<?= h(Url::admin('settings/admin-themes/' . $key)) ?>" class="theme-editor" data-theme-editor>
        <?= Csrf::field() ?>
        <div class="theme-editor__fields form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Theme', 'admin-theme') ?>
                    <div class="form-grid theme-grid">
                        <div class="field">
                            <label class="label" for="f-theme-name">Name</label>
                            <input class="input" id="f-theme-name" name="name" maxlength="60" value="<?= h((string) $def['name']) ?>" required>
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Logos', 'branding') ?>
                    <div class="form-grid theme-grid">
                        <div class="field" data-theme-logo="light"<?= $tile(false) ?>>
                            <span class="label">For light backgrounds</span>
                            <?= FieldRenderer::renderImage('logo', (int) $def['logo'], false) ?>
                            <p class="form-help">This theme's own logo, shown where its background is light.</p>
                        </div>
                        <div class="field" data-theme-logo="dark"<?= $tile(true) ?>>
                            <span class="label">For dark backgrounds</span>
                            <?= FieldRenderer::renderImage('logo_dark', (int) $def['logo_dark'], false) ?>
                            <p class="form-help">Its inverse, shown where the background is dark. With neither, Settings → Branding's logo is used.</p>
                        </div>
                    </div>
                    <div class="form-grid theme-grid" data-theme-needs-logo<?= $barLogo === '' ? ' hidden' : '' ?>>
                        <div class="field">
                            <label class="label" for="f-logo-place">On the top bar</label>
                            <select class="select" id="f-logo-place" name="logo_place" data-theme-place>
                                <?php foreach (ThemeFile::PLACES as $pk => $label): ?>
                                    <option value="<?= h($pk) ?>"<?= $def['logo_place'] === $pk ? ' selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label class="label" for="f-logo-height">Height on the top bar, in pixels</label>
                            <input class="input" type="number" min="16" max="64" id="f-logo-height" name="logo_height" value="<?= (int) $def['logo_height'] ?>" data-theme-logo-height>
                        </div>
                        <div class="field">
                            <label class="label" for="f-signin-place">On the sign-in page</label>
                            <select class="select" id="f-signin-place" name="signin_place">
                                <?php foreach (ThemeFile::PLACES as $pk => $label): ?>
                                    <option value="<?= h($pk) ?>"<?= $def['signin_place'] === $pk ? ' selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="form-help">When Settings → Branding gives the sign-in page this theme.</p>
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Page, cards and borders', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('root', ['--bg', '--surface', '--surface-2', '--border', '--border-strong'], $def['root']) ?></div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Text', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('root', ['--ink', '--ink-2', '--ink-3', '--ink-disabled'], $def['root']) ?></div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Accent and states', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('root', ['--accent', '--accent-strong', '--accent-soft', '--ink-on-strong', '--focus', '--hover', '--active'], $def['root']) ?></div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Alerts', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('root', ['--danger', '--danger-soft', '--warning', '--warning-soft'], $def['root']) ?></div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Title bands and insets', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('root', ['--surface-hero', '--ink-hero', '--surface-inset', '--ink-inset'], $def['root']) ?></div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Top bar', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('nav', ['--surface', '--surface-2', '--ink', '--ink-2', '--ink-3', '--ink-disabled', '--border', '--border-strong', '--hover', '--active'], $def['nav']) ?></div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Sidebar', 'admin-theme') ?>
                    <div class="form-grid theme-grid"><?= $group('rail', ['--bg', '--surface', '--surface-2', '--accent', '--ink', '--ink-2', '--ink-3', '--ink-disabled', '--border', '--border-strong', '--hover', '--active'], $def['rail']) ?></div>
                </div>

                <div class="form-card__section form-actions">
                    <a class="btn" href="<?= h(Url::admin('settings/admin-themes')) ?>">Cancel</a>
                    <div class="form-actions__spacer"></div>
                    <button type="submit" class="btn btn--primary">Save theme</button>
                </div>
            </div>
        </div>

        <aside class="theme-editor__preview form-main" aria-label="Preview">
            <div class="form-card">
            <div class="form-card__section">
            <?= panel_title('Preview', 'admin-theme') ?>
            <div class="theme-preview" data-theme-preview<?= $green === [] ? '' : ' data-green="' . h((string) json_encode(['of' => array_diff_key($cms, array_flip(Theme::SOLID)), 'solid' => $green])) . '"' ?> style="<?= h($style($def['root'] + array_map(static fn (?string $c): string => $c ?? 'initial', $solid) + ['--brand-mark-h' => (int) $def['logo_height'] . 'px'])) ?>">
                <div class="theme-preview__bar" data-preview-part="nav" style="<?= h($style($def['nav'])) ?>">
                    <span class="theme-preview__brand<?= $def['logo_place'] === 'logo' && $barLogo !== '' ? ' is-mark-only' : '' ?><?= $def['logo_place'] === 'name' ? ' is-name-only' : '' ?>" data-preview-brand>
                        <img class="theme-preview__mark" src="<?= h($barLogo) ?>" alt=""<?= $barLogo === '' ? ' hidden' : '' ?> data-preview-mark data-site-light="<?= h($siteLogo['light']) ?>" data-site-dark="<?= h($siteLogo['dark']) ?>">
                        <span class="theme-preview__name"><?= h($site) ?></span>
                    </span>
                    <span class="theme-preview__link">Dashboard</span>
                    <span class="theme-preview__find">Find</span>
                </div>
                <div class="theme-preview__body">
                    <div class="theme-preview__rail" data-preview-part="rail" style="<?= h($style($def['rail'])) ?>">
                        <?php // Each row with its glyph, as the sidebar draws it: the one you are on is the sidebar's accent. ?>
                        <?php foreach (['dashboard' => 'Dashboard', 'pages' => 'Pages', 'forms' => 'Forms', 'settings' => 'Settings'] as $slug => $label): ?>
                            <span class="theme-preview__row<?= $slug === 'dashboard' ? ' is-active' : '' ?>"><?= icon(\Cms\Ui\Sidebar::iconFor($slug), 'theme-preview__glyph icon') ?><span class="theme-preview__label"><?= h($label) ?></span></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="theme-preview__page form-main">
                        <div class="form-card">
                            <div class="form-card__section">
                                <h2 class="form-card__title">A card</h2>
                                <p class="theme-preview__text">Text on a card, <span class="theme-preview__ink-2">secondary text</span>, <span class="theme-preview__ink-3">muted text</span> and <span class="theme-preview__a">a link</span>.</p>
                                <input class="input" value="A field" aria-label="A field" readonly>
                            </div>
                            <div class="form-card__section form-actions">
                                <span class="btn">Cancel</span>
                                <span class="btn btn--primary">Save changes</span>
                            </div>
                        </div>
                        <div class="flash flash--success">Saved.</div>
                        <div class="alert"><div class="alert__body"><p class="alert__title">A warning</p><p class="alert__text">Something needs a look.</p></div></div>
                        <div class="list">
                            <div class="list__row"><span>A row</span></div>
                            <div class="list__row"><span>Another row</span></div>
                        </div>
                    </div>
                </div>
            </div>
            </div>
            </div>
        </aside>
    </form>
</div>
<?php // The media picker's dialog and behaviour, as on any entry form; and the preview. ?>
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/theme-editor.js')) ?>"></script>
