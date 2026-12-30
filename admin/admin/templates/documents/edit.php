<?php

declare(strict_types=1);

use Cms\ContentType\FieldRenderer;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A DOCUMENT TO SIGN (`Controllers\Admin\DocumentController`): its title and
 * wording, kept by version, with what the signer sees beside it, and what it
 * is signed for: every rental, every booking, some items or offerings, or
 * those filed under some categories. Each kind is offered once the site has
 * it. A changed title or wording is a new version; copies signed before keep
 * theirs. An account that may only read them sees the wording and what it is
 * signed for, with nothing to change.
 *
 * @var array<string, mixed>|null              $doc     null while it is new
 * @var array<string, mixed>                   $form    as stored, or as typed
 * @var array<string, string>                  $errors  field => message
 * @var array<int, string>                     $items   the entries it can apply to
 * @var array<int, string>                     $terms   the categories it can apply to
 * @var array{text: string, refused: bool}|null $said
 * @var bool                                   $isNew
 * @var list<string>                           $missing   characters asked about before it is saved
 * @var list<string>                           $unprinted characters it was saved with all the same
 * @var bool                                   $may     whether this account may change it (`Rentals\Settings::lets()`)
 */

$ids = static fn ($list): array => array_values(array_map('intval', is_array($list) ? $list : []));

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('rentals/documents')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Documents
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($isNew ? 'New document' : (string) $doc['title']) ?></h1>
            <?php if (!$isNew): ?>
                <p class="page__subtitle" data-document-version>Version <?= h((string) $doc['version']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <div class="flashes"><div class="flash flash--success" data-document-said><?= h($said['text']) ?></div></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-document-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $field => $error): ?>
                        <li data-document-error="<?= h($field) ?>"><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($missing !== []): ?>
        <div class="alert alert--danger" data-document-missing>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Not saved yet: a signed copy can't print every character</p>
                <p class="alert__text">It has the letters of Western European languages only, and would print <?= h(\Cms\Controllers\Admin\DocumentController::asPrinted($missing)) ?>. Change the wording, or save it as it is.</p>
                <div class="alert__actions">
                    <button type="submit" class="btn btn--sm" form="document-form" name="anyway" value="<?= h(implode('', $missing)) ?>" data-document-anyway>Save anyway</button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!$may): ?>
        <div class="form-main">
            <div class="form-card" data-document-read>
                <div class="form-card__section">
                    <?= panel_title('The document', 'document-wording') ?>
                    <div class="sign__wording" data-document-preview><?php
                        $parts = \Cms\Documents\Marks::parts((string) $form['wording']); $idBase = 'f-document-preview'; $posted = null; $typed = [];
                        require ROOT_PATH . '/admin/templates/documents/wording.php'; ?></div>
                    <p class="form-help" data-document-not-mine><?= h(\Cms\Controllers\Admin\DocumentController::notYours()) ?></p>
                </div>
                <div class="form-card__section">
                    <?= panel_title('Signed for', 'document-applies') ?>
                    <?php // EACH BY NAME: every rental or booking, then the entries, then the categories.
                    $covers = array_merge(
                        array_keys(array_filter(['Every rental' => !empty($form['applies_rentals']), 'Every booking' => !empty($form['applies_bookings'])])),
                        array_values(array_intersect_key($items, array_flip($ids($form['applies_items'])))),
                        array_values(array_intersect_key($terms, array_flip($ids($form['applies_terms']))))
                    ); ?>
                    <div class="list" data-document-covers>
                        <?php foreach ($covers as $cover): ?><div class="list__row"><div class="list__row-title"><?= h($cover) ?></div></div><?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
    <form method="post" action="<?= h(Url::admin($isNew ? 'rentals/documents' : 'rentals/documents/' . (int) $doc['id'])) ?>" id="document-form" data-document-form>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('The document', 'document-wording') ?>
                    <div class="field">
                        <label class="label" for="f-document-title">Title</label>
                        <input class="input" type="text" id="f-document-title" name="title" maxlength="190" required value="<?= h((string) ($form['title'] ?? '')) ?>">
                    </div>
                    <?php // THE WORDING AND, BESIDE IT, WHAT THE SIGNER SEES: each
                          // mark for initials drawn as its field (`Documents\Marks`,
                          // `documents/wording.php`), drawn again as it is typed
                          // (`document-wording.js`). ?>
                    <div class="form-grid form-grid--2" data-document-wording>
                        <div class="field">
                            <label class="label" for="f-document-wording">Wording</label>
                            <textarea class="textarea" id="f-document-wording" name="wording" rows="16" required><?= h((string) ($form['wording'] ?? '')) ?></textarea>
                            <p class="form-help">What a customer reads and signs. A blank line starts a new paragraph. A line of its own reading [initials: what they initial] asks for the signer's initials there.</p>
                            <?php if ($unprinted !== []): ?>
                                <p class="form-help" data-document-unprinted>A signed copy prints <?= h(\Cms\Controllers\Admin\DocumentController::asPrinted($unprinted)) ?>.</p>
                            <?php endif; ?>
                        </div>
                        <div class="field">
                            <span class="label" id="f-document-preview-label">As the signer sees it</span>
                            <div class="sign__wording" data-document-preview role="region" aria-labelledby="f-document-preview-label" tabindex="0"><?php
                                $parts = \Cms\Documents\Marks::parts((string) ($form['wording'] ?? '')); $idBase = 'f-document-preview'; $posted = null; $typed = [];
                                require ROOT_PATH . '/admin/templates/documents/wording.php'; ?></div>
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Signed for', 'document-applies') ?>
                    <div class="field">
                        <div class="check-list" data-document-applies>
                            <?php if (\Cms\Rentals\Item::types() !== [] || !empty($form['applies_rentals'])): ?>
                            <label class="check-list__row">
                                <input type="checkbox" name="applies_rentals" value="1"<?= !empty($form['applies_rentals']) ? ' checked' : '' ?>>
                                <span>Every rental</span>
                            </label>
                            <?php endif; ?>
                            <?php if (\Cms\Bookings\Offering::types() !== [] || !empty($form['applies_bookings'])): ?>
                            <label class="check-list__row">
                                <input type="checkbox" name="applies_bookings" value="1"<?= !empty($form['applies_bookings']) ? ' checked' : '' ?> data-document-bookings>
                                <span>Every booking</span>
                            </label>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php // WHAT THE SITE HAS, by name: items it rents, offerings it books, or both.
                    $things = match (true) {
                        \Cms\Rentals\Item::types() !== [] && \Cms\Bookings\Offering::types() !== [] => 'items and offerings',
                        \Cms\Bookings\Offering::types() !== [] => 'offerings',
                        default => 'items',
                    }; ?>
                    <div class="field">
                        <span class="label">Or these <?= h($things) ?></span>
                        <?= FieldRenderer::chipPicker('applies_items', $items, $ids($form['applies_items'] ?? []), 'item') ?>
                    </div>
                    <div class="field">
                        <span class="label">Or the <?= h($things) ?> in these categories</span>
                        <?= FieldRenderer::chipPicker('applies_terms', $terms, $ids($form['applies_terms'] ?? []), 'category') ?>
                        <p class="form-help">A category covers the categories under it.</p>
                    </div>
                </div>

                <div class="form-card__section form-actions">
                    <span class="form-actions__spacer"></span>
                    <button type="submit" class="btn btn--primary">Save</button>
                </div>
            </div>
        </div>
    </form>

    <?php if (!$isNew): ?>
        <form method="post" action="<?= h(Url::admin('rentals/documents/' . (int) $doc['id'] . '/delete')) ?>" class="form-actions form-actions--bare"
              data-confirm="Delete this document?" data-confirm-detail="A document someone has signed is kept with their signed copies." data-confirm-verb="Delete">
            <?= Csrf::field() ?>
            <button type="submit" class="btn btn--danger" data-document-delete><?= icon('trash-can', 'icon icon--sm') ?>Delete</button>
        </form>
    <?php endif; ?>
    <?php endif; ?>
</div>
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/document-wording.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
