<?php

declare(strict_types=1);

use Cms\ContentType\FieldRenderer;
use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A DOCUMENT TO SIGN (`Controllers\Admin\DocumentController`): its title and
 * wording, kept by version, with what the signer sees beside it, and what it
 * is signed for: every rental, some items, or the items filed under some
 * categories. A changed title or wording is a new version; copies signed
 * before keep theirs.
 *
 * @var array<string, mixed>|null              $doc     null while it is new
 * @var array<string, mixed>                   $form    as stored, or as typed
 * @var array<string, string>                  $errors  field => message
 * @var array<int, string>                     $items   the entries it can apply to
 * @var array<int, string>                     $terms   the categories it can apply to
 * @var array{text: string, refused: bool}|null $said
 * @var bool                                   $isNew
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

    <form method="post" action="<?= h(Url::admin($isNew ? 'rentals/documents' : 'rentals/documents/' . (int) $doc['id'])) ?>" data-document-form>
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
                            <label class="check-list__row">
                                <input type="checkbox" name="applies_rentals" value="1"<?= !empty($form['applies_rentals']) ? ' checked' : '' ?>>
                                <span>Every rental</span>
                            </label>
                        </div>
                    </div>
                    <div class="field">
                        <span class="label">Or these items</span>
                        <?= FieldRenderer::chipPicker('applies_items', $items, $ids($form['applies_items'] ?? []), 'item') ?>
                    </div>
                    <div class="field">
                        <span class="label">Or the items in these categories</span>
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
</div>
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/document-wording.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
