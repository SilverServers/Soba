<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Ui\AddonState;

/**
 * TOOLS → ADD-ONS (`AddonsController`, `Addons\Addons`): every folder in
 * admin/addons/, each row its name, what it
 * says it does, its version and author, its state, what it adds (its screens
 * and its public addresses), and Activate or Deactivate, and Delete once it is
 * inactive. The filter bar finds one by name and by state; the bulk bar does
 * any of the three to several at once. One that cannot be used says why on its
 * row, and still has Delete: no add-on listed here is read-only.
 *
 * @var array<string, array{name: string, dir: string, manifest: array<string, mixed>|null, problem: string|null, notes: list<string>, active: bool, since: string}> $addons
 * @var list<string> $errors
 * @var string       $said     what was just done, or ''
 * @var string       $release  this install's release
 */

// BY NAME: the name it gives itself, else its folder's.
$labelOf = static fn (array $record): string => (string) (($record['manifest']['name'] ?? '') !== '' ? $record['manifest']['name'] : $record['name']);
uasort($addons, static fn (array $a, array $b): int => strcasecmp($labelOf($a), $labelOf($b)) ?: strcmp($a['name'], $b['name']));

$counts = ['active' => 0, 'inactive' => 0, 'broken' => 0];
foreach ($addons as $record) {
    $counts[AddonState::of($record)]++;
}

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('tools')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Tools
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Add-ons</h1>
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
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing was not done' : count($errors) . ' things were not done' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($addons === []): ?>
        <div class="empty">
            <?= icon('laptop-code', 'empty__glyph', '', 28) ?>
            <p class="empty__title">No add-ons yet</p>
            <p class="empty__text">An add-on is a folder with its addon.php, put in admin/addons/ on the server. It is listed here to be activated.</p>
        </div>
    <?php else: ?>

        <div class="filterbar" data-list-filter="#addon-list">
            <div class="filterbar__group">
                <input class="input input--search" type="search"
                       placeholder="Filter add-ons&hellip;"
                       aria-label="Filter add-ons by name, author or what they do"
                       data-filter-text>
                <select class="select" aria-label="Filter by state" data-filter-attr="data-state">
                    <option value="">All (<?= count($addons) ?>)</option>
                    <?php foreach (AddonState::registry() as $key => $state): ?>
                        <?php if ($counts[$key] > 0): ?>
                            <option value="<?= h($key) ?>"><?= h($state['label']) ?> (<?= (int) $counts[$key] ?>)</option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filterbar__actions">
                <span class="filterbar__label" data-filter-count hidden></span>
                <a class="filterbar__reset" href="#" data-filter-reset hidden>Clear</a>
            </div>
        </div>

        <?php // ── SEVERAL AT ONCE: the rows' boxes join this form by `form=`. ?>
        <form id="addon-bulk" method="post" action="<?= h(Url::admin('tools/addons/bulk')) ?>"
              data-entry-bulk data-label-one="add-on" data-label-many="add-ons"
              data-ask-delete="Delete {n} and {its|their} data?"
              data-ask-delete-detail="{Its folder|Their folders} in admin/addons/, {its|their} data, public files, settings and tables are removed, and cannot be put back. An active add-on is not deleted: deactivate it first."
              data-ask-delete-verb="Delete {add-on|add-ons}">
            <?= Csrf::field() ?>
            <div class="bulk-bar">
                <label class="entry-list__check">
                    <input type="checkbox" data-bulk-all aria-label="Select every add-on shown">
                </label>
                <select class="select select--sm" name="bulk_action" aria-label="Bulk action" data-bulk-action>
                    <option value="">Bulk actions</option>
                    <option value="activate">Activate</option>
                    <option value="deactivate">Deactivate</option>
                    <option value="delete">Delete</option>
                </select>
                <button type="submit" class="btn btn--sm" data-bulk-apply disabled>Apply</button>
            </div>
        </form>

        <div class="list entry-list entry-list--select addon-list" id="addon-list">
            <?php foreach ($addons as $name => $record): ?>
                <?php
                $m       = $record['manifest'] ?? [];
                $label   = $labelOf($record);
                $state   = AddonState::of($record);
                $screens = (array) ($m['screens'] ?? []);
                $public  = array_keys((array) ($m['public'] ?? []));
                $byline  = array_values(array_filter([
                    ($m['version'] ?? '') !== '' ? 'Version ' . $m['version'] : '',
                    ($m['author'] ?? '') !== '' ? 'By ' . $m['author'] : '',
                ]));
                ?>
                <div class="list__row" data-state="<?= h($state) ?>" data-addon="<?= h($name) ?>"
                     data-text="<?= h($label . ' ' . $name . ' ' . ($m['author'] ?? '') . ' ' . ($m['description'] ?? '')) ?>">
                    <label class="entry-list__check">
                        <input type="checkbox" name="names[]" value="<?= h($name) ?>" form="addon-bulk" data-bulk-row
                               data-title="<?= h($label) ?>" aria-label="Select <?= h($label) ?>">
                    </label>

                    <div class="entry-list__main">
                        <span class="list__row-title"><?= h($label) ?></span>
                        <?php if (($m['description'] ?? '') !== ''): ?>
                            <div class="list__row-sub"><?= h((string) $m['description']) ?></div>
                        <?php endif; ?>
                        <div class="list__row-sub">
                            <?php if ($byline !== []): ?>
                                <?php if (($m['author_url'] ?? '') !== '' && ($m['author'] ?? '') !== ''): ?>
                                    <?= ($m['version'] ?? '') !== '' ? h('Version ' . $m['version']) . ' · ' : '' ?>By
                                    <a href="<?= h((string) $m['author_url']) ?>" target="_blank" rel="noopener noreferrer"><?= h((string) $m['author']) ?></a>
                                <?php else: ?>
                                    <?= h(implode(' · ', $byline)) ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (($m['url'] ?? '') !== ''): ?>
                                <?= $byline !== [] ? ' · ' : '' ?><a href="<?= h((string) $m['url']) ?>" target="_blank" rel="noopener noreferrer">Visit its site</a>
                            <?php endif; ?>
                            <?= $byline !== [] || ($m['url'] ?? '') !== '' ? ' · ' : '' ?><code>admin/addons/<?= h($name) ?>/</code>
                        </div>
                        <?php if ($record['problem'] !== null): ?>
                            <div class="list__row-sub entry-list__parent addon-list__why" data-addon-problem>
                                <?= icon('triangle-exclamation', 'icon icon--sm') ?><?= h((string) $record['problem']) ?>
                            </div>
                        <?php endif; ?>
                        <?php foreach ($record['notes'] as $note): ?>
                            <div class="list__row-sub entry-list__parent addon-list__why" data-addon-note>
                                <?= icon('circle-info', 'icon icon--sm') ?><?= h($note) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div><?= AddonState::render($state) ?></div>

                    <?php // WHAT IT ADDS: its screens by name, linked while it is
                          // active, and the public addresses it answers. ?>
                    <div class="list__row-meta">
                        <?php foreach ($screens as $path => $screen): ?>
                            <span>
                                <?= icon((string) (($screen['icon'] ?? '') !== '' ? $screen['icon'] : 'tools'), 'icon icon--sm') ?>
                                <?php if ($state === 'active'): ?>
                                    <a href="<?= h(Url::admin('tools/' . $path)) ?>"><?= h((string) $screen['label']) ?></a>
                                <?php else: ?>
                                    <?= h((string) $screen['label']) ?>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                        <?php foreach ($public as $address): ?>
                            <span>
                                <?= icon('up-right-from-square', 'icon icon--sm') ?>
                                <?php if ($state === 'active'): ?>
                                    <a href="<?= h(rtrim(BASE_URL, '/') . '/' . $address . '/') ?>" target="_blank" rel="noopener">/<?= h((string) $address) ?></a>
                                <?php else: ?>
                                    /<?= h((string) $address) ?>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </div>

                    <?php // TWO TRACKS, each verb in its own (admin.css): a row
                          // without one keeps its place with an empty span. ?>
                    <div class="list__row-actions">
                        <?php if ($state === 'inactive'): ?>
                            <form class="form-inline" method="post" action="<?= h(Url::admin('tools/addons/' . $name . '/activate')) ?>">
                                <?= Csrf::field() ?>
                                <button type="submit" class="btn btn--sm" data-addon-activate>Activate</button>
                            </form>
                        <?php elseif ($record['active']): ?>
                            <form class="form-inline" method="post" action="<?= h(Url::admin('tools/addons/' . $name . '/deactivate')) ?>">
                                <?= Csrf::field() ?>
                                <button type="submit" class="btn btn--sm" data-addon-deactivate>Deactivate</button>
                            </form>
                        <?php else: ?>
                            <span></span>
                        <?php endif; ?>
                        <?php if (!$record['active']): ?>
                            <form class="form-inline" method="post"
                                  action="<?= h(Url::admin('tools/addons/' . $name . '/delete')) ?>"
                                  data-confirm="Delete <?= h($label) ?> and its data?"
                                  data-confirm-detail="Its folder admin/addons/<?= h($name) ?>/, its data, its public files, its settings and its tables are removed, and cannot be put back."
                                  data-confirm-verb="Delete add-on">
                                <?= Csrf::field() ?>
                                <button type="submit" class="link link--xs" data-addon-delete>Delete</button>
                            </form>
                        <?php else: ?>
                            <span></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="form-help">To install an add-on, put its folder in admin/addons/ on the server. It is listed here, inactive, until it is activated. This is version <?= h($release) ?>.</p>

        <script src="<?= h(Asset::admin('js/list-filter.js')) ?>"></script>
        <script src="<?= h(Asset::admin('js/entry-bulk.js')) ?>"></script>
    <?php endif; ?>
</div>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
