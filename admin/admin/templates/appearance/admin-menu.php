<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\Icons;
use Cms\Ui\Sidebar;

/**
 * APPEARANCE → ADMIN MENU (`Controllers\Admin\ColumnController`).
 *
 * THE COLUMN AS A LIST, as the Menus screen draws a menu, and with its
 * classes: each heading and each row of the column in the order it is drawn,
 * dragged up and down to move and right or left to go under the heading
 * above or out from under it, each opening to its label, its mark, whether it
 * is shown, and the Move links that do what a drag does without a pointer.
 * A mark is chosen in one dialog for the whole list, the Menus screen's grid of
 * every mark with its search (`data-column-marks`); Its own takes the choice
 * away, and a heading added here then wears its first row's. The list is
 * kept in `items_json` by `column-editor.js`; with no script it posts back as
 * it was drawn.
 *
 * BESIDE IT, THE COLUMN AS ONE ROLE SEES IT, drawn from the list as it stands
 * before anything is saved: only the rows that role may open (each row's
 * `data-roles`, from the doors `AdminMenu::opensAs()` keeps), and a heading
 * only with a row under it.
 *
 * @var string                                $for           'everyone' or a role
 * @var array<string, string>                 $forLabels     who a tab arranges for, by key
 * @var bool                                  $fileInCharge  admin/config/admin-menu.php arranges the column
 * @var list<array<string, mixed>>            $items         the list (`ColumnArrangement`)
 * @var array<string, array<string, mixed>>   $rows          each row's words, mark, address, place and roles
 * @var array<string, array<string, mixed>>   $groups        the CMS's groups by key
 * @var array<string, string>                 $choices       + New's and the counts' choices
 * @var list<string>                          $newOff
 * @var list<string>                          $tilesOff
 * @var list<string>                          $roleOwns      the roles with an arrangement of their own
 * @var array<string, mixed>|null             $own           this tab's own arrangement
 * @var array<string, mixed>|null             $from          what the list starts from
 * @var string                                $done
 */

$plural = static fn (string $role): string => $role === 'everyone' ? 'everyone' : (string) $forLabels[$role] . 's';
$saved  = static fn (array $items): string => json_encode(array_map(static function (array $i): array {
    unset($i['new'], $i['name']);
    return $i;
}, $items), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$headings = 0;
foreach ($items as $item) {
    if (isset($item['heading']) && preg_match('/^h-(\d+)$/', (string) $item['heading'], $m) === 1) {
        $headings = max($headings, (int) $m[1]);
    }
}

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Admin menu</h1>
        </div>
    </div>

    <?php if ($fileInCharge): ?>
        <?php // THE FILE IS IN CHARGE: nothing here would change the column, so
              // nothing here is offered. ?>
        <div class="alert" data-column-file>
            <?= icon('circle-info', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">This site's column is arranged in admin/config/admin-menu.php</p>
                <p class="alert__text">While that file is there it is in charge of the column for every role, so it is changed there and not here. Take the file away, and the column is arranged on this screen.</p>
            </div>
        </div>
    <?php else: ?>

    <div class="tabs" data-column-tabs>
        <?php foreach ($forLabels as $key => $label): ?>
            <a class="tabs__tab<?= $key === $for ? ' is-active' : '' ?>"<?= $key === $for ? ' aria-current="page"' : '' ?>
               href="<?= h(Url::admin('appearance/admin-menu') . '?for=' . rawurlencode($key)) ?>"
               data-column-for="<?= h($key) ?>"><?= h($label) ?><?= in_array($key, $roleOwns, true) ? ' (its own)' : '' ?></a>
        <?php endforeach; ?>
    </div>

    <?php if ($done !== ''): ?>
        <div class="flashes" data-column-done="<?= h($done) ?>">
            <div class="flash flash--success"><?php
                if ($done === 'saved') {
                    echo h('Saved. The column is arranged for ' . $plural($for) . '.');
                } elseif ($done === 'default') {
                    echo h("The CMS's column is put back for " . $plural($for) . '.');
                } elseif ($done === 'everyone') {
                    echo h(ucfirst($plural($for)) . " have everyone's arrangement again.");
                } elseif (str_starts_with($done, 'heading:')) {
                    echo h((string) ($groups[substr($done, 8)]['label'] ?? 'The heading') . ' is put back as the CMS draws it.');
                }
            ?></div>
        </div>
    <?php endif; ?>

    <p class="form-help form-help--lead" data-column-whose><?php
        if ($for === 'everyone') {
            echo h($own === null
                ? "Nothing is arranged: every role has the CMS's column. Saving here arranges it for every role without an arrangement of its own."
                : 'This is the column for every role without an arrangement of its own.');
        } else {
            echo h($own !== null
                ? ucfirst($plural($for)) . ' have an arrangement of their own.'
                : ucfirst($plural($for)) . ' have ' . ($from !== null ? "everyone's arrangement" : "the CMS's column") . '. Saving here gives them their own.');
        }
    ?></p>

    <form method="post" action="<?= h(Url::admin('appearance/admin-menu')) ?>" data-column-editor>
        <?= Csrf::field() ?>
        <input type="hidden" name="for" value="<?= h($for) ?>">
        <input type="hidden" name="items_json" value="<?= h($saved($items)) ?>" data-column-json>

        <div class="panel__grid">
            <div class="form-main">
                <div class="form-card">
                    <div class="form-card__section">
                        <?= panel_title('The column', 'admin-menu') ?>
                        <p class="form-help form-help--lead">Drag a row up or down to move it, to the right to put it under the heading above, and to the left to take it out. Open a row to rename it, hide it or move it. Hiding a row hides only the row: its screen opens as before, and Find still finds it.</p>

                        <div class="menu-rows" data-column-rows data-headings="<?= (int) $headings ?>">
                            <?php foreach ($items as $item): ?>
                                <?php if (isset($item['heading'])):
                                    $gid    = (string) $item['heading'];
                                    $cmsGroup   = isset($groups[$gid]);
                                    $name   = $cmsGroup ? (string) $groups[$gid]['label'] : (string) ($item['label'] ?? $item['name'] ?? '');
                                    $shown  = (string) ($item['label'] ?? $name);
                                    $ownMark = $cmsGroup ? Sidebar::iconFor((string) $groups[$gid]['icon']) : '';
                                    $mark   = (string) ($item['icon'] ?? $ownMark); ?>
                                    <div class="menu-item column-heading" data-column-heading="<?= h($gid) ?>" data-depth="0" style="--menu-depth: 0"<?= !empty($item['new']) ? ' data-column-new' : '' ?>
                                         data-column-icon="<?= h((string) ($item['icon'] ?? '')) ?>" data-column-own-icon="<?= h($ownMark) ?>">
                                        <div class="menu-item__bar" data-column-grip>
                                            <span class="menu-item__title" data-column-title><?= h($shown) ?></span>
                                            <span class="menu-item__kind">
                                                <span class="menu-item__glyph" aria-hidden="true" data-column-glyph><?= $mark !== '' ? icon($mark, 'icon icon--sm') : '' ?></span>
                                                <span>Heading<?= !empty($item['new']) ? ' · new' : '' ?></span>
                                            </span>
                                            <button type="button" class="icon-btn menu-item__caret" data-column-caret aria-expanded="false"
                                                    data-tip="Show this heading's settings" aria-label="Show the settings of <?= h($shown) ?>">
                                                <?= icon('angle-down', 'icon icon--sm') ?>
                                            </button>
                                        </div>
                                        <div class="menu-item__body" data-column-body hidden>
                                            <div class="menu-fields">
                                                <label class="menu-fields__label" for="ch-<?= h($gid) ?>">Heading</label>
                                                <div class="menu-fields__control">
                                                    <input class="input input--sm" type="text" id="ch-<?= h($gid) ?>" data-column-label maxlength="60"
                                                           value="<?= h((string) ($item['label'] ?? ($cmsGroup ? '' : $name))) ?>"
                                                           placeholder="<?= h($cmsGroup ? $name : 'Its words') ?>"<?= $cmsGroup ? '' : ' required' ?> autocomplete="off">
                                                </div>
                                                <span class="menu-fields__label">Mark</span>
                                                <div class="menu-fields__control">
                                                    <button type="button" class="btn btn--sm" data-column-mark aria-haspopup="dialog">
                                                        <span class="menu-item__glyph" aria-hidden="true" data-column-mark-glyph><?= $mark !== '' ? icon($mark, 'icon icon--sm') : '' ?></span>
                                                        <span data-column-mark-name><?= h(isset($item['icon']) ? Icons::label((string) $item['icon']) : 'Its own') ?></span>
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="menu-item__move">
                                                <span class="menu-item__move-label">Move</span>
                                                <button type="button" class="link link--xs" data-column-up>Up one</button>
                                                <button type="button" class="link link--xs" data-column-down>Down one</button>
                                                <button type="button" class="link link--xs" data-column-top>To the top</button>
                                            </div>
                                            <div class="menu-item__foot">
                                                <span class="menu-item__orig"><?= $cmsGroup ? h("The CMS's " . $name . ', its own mark the CMS’s') : 'Added here, its own mark its first row’s' ?></span>
                                                <?php if ($cmsGroup): ?>
                                                    <button type="submit" class="link link--xs" name="action" value="heading:<?= h($gid) ?>" data-column-put-back>Put back as the CMS draws it</button>
                                                <?php endif; ?>
                                                <button type="button" class="link link--xs" data-column-remove>Remove the heading, its rows staying</button>
                                            </div>
                                        </div>
                                    </div>
                                <?php else:
                                    $id    = (string) $item['row'];
                                    $row   = $rows[$id] ?? null;
                                    if ($row === null) { continue; }
                                    $first = $id === \Cms\Ui\ColumnArrangement::FIRST;
                                    $label = (string) ($item['label'] ?? '');
                                    $depth = (int) $item['depth'];
                                    $ownMark = Sidebar::iconFor((string) $row['icon']);
                                    $mark  = (string) ($item['icon'] ?? $ownMark); ?>
                                    <div class="menu-item" data-column-row="<?= h($id) ?>" data-depth="<?= $depth ?>" style="--menu-depth: <?= $depth ?>"
                                         data-roles="<?= h(implode(' ', $row['roles'])) ?>"<?= $first ? ' data-column-first' : '' ?><?= !empty($item['new']) ? ' data-column-new' : '' ?>
                                         data-column-icon="<?= h((string) ($item['icon'] ?? '')) ?>" data-column-own-icon="<?= h($ownMark) ?>">
                                        <div class="menu-item__bar"<?= $first ? '' : ' data-column-grip' ?>>
                                            <span class="menu-item__title" data-column-title><?= h($label !== '' ? $label : (string) $row['label']) ?></span>
                                            <span class="menu-item__kind">
                                                <span class="menu-item__glyph" aria-hidden="true" data-column-glyph><?= icon($mark, 'icon icon--sm') ?></span>
                                                <span data-column-state><?= !empty($item['hidden']) ? 'Hidden' : '' ?><?= !empty($item['new']) ? (!empty($item['hidden']) ? ' · new' : 'New') : '' ?></span>
                                            </span>
                                            <button type="button" class="icon-btn menu-item__caret" data-column-caret aria-expanded="false"
                                                    data-tip="Show this row's settings" aria-label="Show the settings of <?= h((string) $row['label']) ?>">
                                                <?= icon('angle-down', 'icon icon--sm') ?>
                                            </button>
                                        </div>
                                        <div class="menu-item__body" data-column-body hidden>
                                            <div class="menu-fields">
                                                <label class="menu-fields__label" for="cr-<?= h($id) ?>">Label</label>
                                                <div class="menu-fields__control">
                                                    <input class="input input--sm" type="text" id="cr-<?= h($id) ?>" data-column-label maxlength="60"
                                                           value="<?= h($label) ?>" placeholder="<?= h((string) $row['label']) ?>" autocomplete="off">
                                                </div>
                                                <span class="menu-fields__label">Mark</span>
                                                <div class="menu-fields__control">
                                                    <button type="button" class="btn btn--sm" data-column-mark aria-haspopup="dialog">
                                                        <span class="menu-item__glyph" aria-hidden="true" data-column-mark-glyph><?= icon($mark, 'icon icon--sm') ?></span>
                                                        <span data-column-mark-name><?= h(isset($item['icon']) ? Icons::label((string) $item['icon']) : 'Its own') ?></span>
                                                    </button>
                                                </div>
                                                <?php if (!$first): ?>
                                                    <span class="menu-fields__label">Shown</span>
                                                    <div class="menu-fields__control">
                                                        <label class="check-list__row">
                                                            <input type="checkbox" data-column-shown<?= empty($item['hidden']) ? ' checked' : '' ?>>
                                                            <span>In the column</span>
                                                        </label>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($first): ?>
                                                <p class="form-help">Always first and always shown, so the way back is never hidden.</p>
                                            <?php else: ?>
                                                <div class="menu-item__move">
                                                    <span class="menu-item__move-label">Move</span>
                                                    <button type="button" class="link link--xs" data-column-up>Up one</button>
                                                    <button type="button" class="link link--xs" data-column-down>Down one</button>
                                                    <button type="button" class="link link--xs" data-column-in>Under the heading above</button>
                                                    <button type="button" class="link link--xs" data-column-out>Out from under</button>
                                                    <button type="button" class="link link--xs" data-column-top>To the top</button>
                                                </div>
                                            <?php endif; ?>
                                            <div class="menu-item__foot">
                                                <span class="menu-item__orig"><?= h((string) $row['label'] . ', in ' . $row['place'] . ' in the CMS’s column, at ' . (string) parse_url((string) $row['href'], PHP_URL_PATH)) ?></span>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>

                        <p><button type="button" class="btn btn--sm" data-column-add-heading><?= icon('plus', 'icon icon--sm') ?> Add a heading</button></p>

                        <template data-column-heading-template>
                            <div class="menu-item column-heading is-open" data-column-heading="" data-depth="0" style="--menu-depth: 0" data-column-icon="" data-column-own-icon="">
                                <div class="menu-item__bar" data-column-grip>
                                    <span class="menu-item__title" data-column-title>New heading</span>
                                    <span class="menu-item__kind"><span class="menu-item__glyph" aria-hidden="true" data-column-glyph></span><span>Heading</span></span>
                                    <button type="button" class="icon-btn menu-item__caret" data-column-caret aria-expanded="true"
                                            data-tip="Show this heading's settings" aria-label="Show this heading's settings">
                                        <?= icon('angle-down', 'icon icon--sm') ?>
                                    </button>
                                </div>
                                <div class="menu-item__body" data-column-body>
                                    <div class="menu-fields">
                                        <label class="menu-fields__label" data-column-label-for>Heading</label>
                                        <div class="menu-fields__control">
                                            <input class="input input--sm" type="text" data-column-label maxlength="60" placeholder="Its words" required autocomplete="off">
                                        </div>
                                        <span class="menu-fields__label">Mark</span>
                                        <div class="menu-fields__control">
                                            <button type="button" class="btn btn--sm" data-column-mark aria-haspopup="dialog">
                                                <span class="menu-item__glyph" aria-hidden="true" data-column-mark-glyph></span>
                                                <span data-column-mark-name>Its own</span>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="menu-item__move">
                                        <span class="menu-item__move-label">Move</span>
                                        <button type="button" class="link link--xs" data-column-up>Up one</button>
                                        <button type="button" class="link link--xs" data-column-down>Down one</button>
                                        <button type="button" class="link link--xs" data-column-top>To the top</button>
                                    </div>
                                    <div class="menu-item__foot">
                                        <span class="menu-item__orig">Added here, its own mark its first row’s</span>
                                        <button type="button" class="link link--xs" data-column-remove>Remove the heading, its rows staying</button>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="form-card__section">
                        <?= panel_title('+ New and the dashboard', 'add-new') ?>
                        <div class="form-grid form-grid--12">
                            <fieldset class="field field--half" data-column-new>
                                <legend class="label">+ New offers</legend>
                                <div class="check-list">
                                    <?php foreach ($choices as $key => $label): ?>
                                        <label class="check-list__row">
                                            <input type="checkbox" name="new_on[]" value="<?= h($key) ?>"<?= in_array($key, $newOff, true) ? '' : ' checked' ?>>
                                            <span><?= h($label) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                            <fieldset class="field field--half" data-column-tiles>
                                <legend class="label">The dashboard counts</legend>
                                <div class="check-list">
                                    <?php foreach ($choices as $key => $label): ?>
                                        <label class="check-list__row">
                                            <input type="checkbox" name="tiles_on[]" value="<?= h($key) ?>"<?= in_array($key, $tilesOff, true) ? '' : ' checked' ?>>
                                            <span><?= h($label) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                        </div>
                        <p class="form-help">A type left out of + New is still added from its own list, and one left out of the counts is still in the column.</p>
                    </div>

                    <div class="form-card__section form-actions">
                        <?php // EACH ASKS FIRST, in a form of its own (below), as
                              // Delete menu does on a menu's screen. ?>
                        <button type="submit" class="btn" form="column-default" data-column-default>Put back the CMS's column</button>
                        <?php if ($for !== 'everyone' && $own !== null): ?>
                            <button type="submit" class="btn" form="column-everyone" data-column-everyone>Use everyone's arrangement</button>
                        <?php endif; ?>
                        <span class="form-actions__spacer"></span>
                        <button type="submit" class="btn btn--primary" name="action" value="save" data-column-save>Save</button>
                    </div>
                </div>
            </div>

            <div class="form-aside">
                <div class="form-card">
                    <div class="form-card__section">
                        <?= panel_title('Preview', 'users') ?>
                        <div class="field">
                            <label class="label" for="column-as">As</label>
                            <select class="select" id="column-as" data-column-as>
                                <?php foreach ($forLabels as $key => $label): ?>
                                    <?php if ($key === 'everyone') { continue; } ?>
                                    <option value="<?= h($key) ?>"<?= ($for === 'everyone' ? 'admin' : $for) === $key ? ' selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <nav class="column-preview" data-column-preview aria-label="The column as this role sees it"></nav>
                        <p class="form-help">Drawn from the list as it stands, before saving: only the rows a role may open, and a heading only with a row under it. Your sales shows to anyone credited on a course.</p>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <form id="column-default" method="post" action="<?= h(Url::admin('appearance/admin-menu')) ?>"
          data-confirm="Put back the CMS's column for <?= h($plural($for)) ?>?"
          data-confirm-detail="Every row, label, mark and heading arranged here goes, and + New and the counts offer everything again."
          data-confirm-verb="Put it back">
        <?= Csrf::field() ?>
        <input type="hidden" name="for" value="<?= h($for) ?>">
        <input type="hidden" name="action" value="default">
    </form>
    <?php if ($for !== 'everyone' && $own !== null): ?>
        <form id="column-everyone" method="post" action="<?= h(Url::admin('appearance/admin-menu')) ?>"
              data-confirm="Give <?= h($plural($for)) ?> everyone's arrangement?"
              data-confirm-detail="Their own arrangement goes, and they have the column arranged for everyone."
              data-confirm-verb="Use everyone's">
            <?= Csrf::field() ?>
            <input type="hidden" name="for" value="<?= h($for) ?>">
            <input type="hidden" name="action" value="everyone">
        </form>
    <?php endif; ?>

    <?php // ONE DIALOG OF MARKS for the whole list, opened from a row's or a
          // heading's Mark: the Menus screen's grid of every mark, with its
          // search, and Its own first. Outside the form, so its radios are
          // never posted; Done writes the choice to the row
          // (`data-column-icon`), and `items_json` carries it. ?>
    <?php $allIcons = Icons::all(); ?>
    <dialog class="modal" data-column-marks aria-labelledby="column-marks-title">
        <div class="modal__inner">
            <h2 class="modal__title" id="column-marks-title">Mark</h2>
            <p class="modal__body" data-column-marks-for></p>
            <div class="icon-picker">
                <span class="icon-picker__preview" data-column-marks-preview></span>
                <input class="input input--sm input--search" type="search" data-column-marks-search autocomplete="off" spellcheck="false"
                       placeholder="Search <?= count($allIcons) ?> marks" aria-label="Search marks">
            </div>
            <p class="form-help mi-icons__chosen" data-column-marks-chosen>Its own</p>
            <div class="mi-icons" role="radiogroup" aria-labelledby="column-marks-title" data-column-marks-grid>
                <label class="mi-icons__cell mi-icons__cell--none" title="Its own">
                    <input type="radio" name="column-mark" value="" data-column-mark-choice aria-label="Its own">
                    <span>Its own</span>
                </label>
                <?php foreach ($allIcons as $slug): ?>
                    <?php $markName = Icons::label($slug); ?>
                    <label class="mi-icons__cell" title="<?= h($markName) ?>" data-column-mark-words="<?= h(strtolower($markName . ' ' . $slug)) ?>">
                        <input type="radio" name="column-mark" value="<?= h($slug) ?>" data-column-mark-choice aria-label="<?= h($markName) ?>">
                        <?= Icons::render($slug, 'icon icon--lg') ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="form-help" data-column-marks-empty hidden>No mark matches that.</p>
            <div class="modal__actions">
                <button type="button" class="btn" data-column-marks-cancel>Cancel</button>
                <button type="button" class="btn btn--primary" data-column-marks-done>Done</button>
            </div>
        </div>
    </dialog>
    <?php endif; ?>

</div>

<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/reorder.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/column-editor.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
