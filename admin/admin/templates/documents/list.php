<?php

declare(strict_types=1);

use Cms\Helpers\Url;

/**
 * DOCUMENTS TO SIGN (`Controllers\Admin\DocumentController::index()`): each
 * document, its version, what it is signed for and how often it has been.
 *
 * @var list<array<string, mixed>>            $documents
 * @var array<int, int>                       $signed    document id => signatures
 * @var array{text: string, refused: bool}|null $said
 * @var bool                                  $may       whether this account may change them (`Rentals\Settings::lets()`)
 */

$for = static function (array $applies): string {
    $parts = [];
    if ($applies['rentals']) {
        $parts[] = 'Every rental';
    }
    if ($applies['bookings']) {
        $parts[] = 'Every booking';
    }
    // WHAT EACH CHOSEN ONE IS: a rental's item, or an offering booked
    // (`Bookings\Offering`), counted apart, as the document's screen names them.
    $offerings = 0;
    foreach ($applies['items'] as $id) {
        $offerings += \Cms\Bookings\Offering::isType((string) (\Cms\Models\Post::find((int) $id)['post_type'] ?? '')) ? 1 : 0;
    }
    $items = count($applies['items']) - $offerings;
    if ($items > 0) {
        $parts[] = $items . ' item' . ($items === 1 ? '' : 's');
    }
    if ($offerings > 0) {
        $parts[] = $offerings . ' offering' . ($offerings === 1 ? '' : 's');
    }
    if ($applies['terms'] !== []) {
        $parts[] = count($applies['terms']) . ' categor' . (count($applies['terms']) === 1 ? 'y' : 'ies');
    }

    return implode(', ', $parts);
};

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Documents</h1>
            <p class="page__subtitle">Signed in the checkout, or at the counter, and kept as PDFs.</p>
        </div>
        <?php if ($may): ?>
        <div class="page__header-actions">
            <a class="btn btn--primary" href="<?= h(Url::admin('rentals/documents/new')) ?>" data-documents-new>
                <?= icon('plus', 'icon icon--sm') ?>New document
            </a>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($said !== null): ?>
        <?php if ($said['refused']): ?>
            <div class="alert alert--danger" data-documents-said><?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?><div class="alert__body"><p class="alert__text"><?= h($said['text']) ?></p></div></div>
        <?php else: ?>
            <div class="flashes"><div class="flash flash--success" data-documents-said><?= h($said['text']) ?></div></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($documents === []): ?>
        <div class="empty" data-documents-empty>
            <?= icon('file-pdf', 'empty__glyph', '', 28) ?>
            <p class="empty__title">No document yet</p>
            <p class="empty__text">A rental agreement or a waiver made here is signed by each customer it applies to, as they check out.</p>
        </div>
    <?php else: ?>
        <div class="list entry-list" id="document-list">
            <?php foreach ($documents as $d): ?>
                <?php $href = Url::admin('rentals/documents/' . (int) $d['id'] . '/edit'); ?>
                <div class="list__row" data-document-row="<?= (int) $d['id'] ?>">
                    <div class="entry-list__main">
                        <a class="list__row-link list__row-title" href="<?= h($href) ?>"><?= h((string) $d['title']) ?></a>
                        <div class="list__row-sub"><?= h($for($d['applies'])) ?> · version <?= h((string) $d['version']) ?></div>
                    </div>
                    <div class="list__row-meta">
                        <span data-document-signed><?= (int) ($signed[(int) $d['id']] ?? 0) ?> signed</span>
                    </div>
                    <div class="list__row-actions">
                        <a class="btn btn--sm" href="<?= h($href) ?>"><?= $may ? 'Edit' : 'Read' ?></a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
