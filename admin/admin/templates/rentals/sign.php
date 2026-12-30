<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * SIGNING AT THE COUNTER (`Controllers\Admin\RentalController::sign()`), on a
 * tablet or a phone handed to the renter: each document the rental still has
 * to sign, its wording with the renter's initials in each mark it has
 * (`documents/wording.php`), the renter's typed full name, a signature drawn
 * with a finger (`signature.js`, the form builder's pad) and I agree. All are
 * signed at once, or none, saying what is missing.
 *
 * @var array<string, mixed>       $rental
 * @var list<array<string, mixed>> $documents `Documents::unsignedFor()`
 * @var array<int, string>         $errors    document id => what is missing
 * @var array<mixed>               $typed     as typed, after a refusal
 */

$id = (int) $rental['id'];

ob_start();
?>
<div class="page" data-rental-sign="<?= $id ?>">

    <a class="page__back" href="<?= h(Url::admin('rentals/' . $id)) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Rental #<?= $id ?>
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Sign</h1>
            <p class="page__subtitle"><?= h((string) $rental['name']) ?>, please read each document, type your full name, sign with your finger and tick I agree.</p>
        </div>
    </div>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-rental-sign-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Nothing was signed yet</p>
                <ul class="alert__text"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($documents === []): ?>
        <div class="empty" data-rental-sign-none>
            <?= icon('check', 'empty__glyph', '', 28) ?>
            <p class="empty__title">Every document is signed</p>
        </div>
    <?php else: ?>
        <form method="post" action="<?= h(Url::admin('rentals/' . $id . '/sign')) ?>" data-rental-sign-form>
            <?= Csrf::field() ?>
            <div class="form-main">
                <div class="form-card">
                    <?php $given = $typed; // `wording.php` takes a `$typed` of its own ?>
                    <?php foreach ($documents as $doc): ?>
                        <?php $did = (int) $doc['id']; $in = is_array($given[$did] ?? null) ? $given[$did] : []; ?>
                        <div class="form-card__section" data-sign-document="<?= $did ?>">
                            <h2 class="form-card__title"><?= icon('file-pdf', 'icon icon--sm') ?><?= h((string) $doc['title']) ?></h2>
                            <input type="hidden" name="doc[<?= $did ?>][version]" value="<?= h((string) $doc['version']) ?>">
                            <div class="sign__wording" tabindex="0" aria-label="<?= h((string) $doc['title']) ?>"><?php
                                $parts = \Cms\Documents\Marks::parts((string) $doc['wording']); $idBase = 'f-sign-' . $did; $posted = 'doc[' . $did . ']';
                                $typed = is_array($in['initials'] ?? null) ? $in['initials'] : [];
                                require ROOT_PATH . '/admin/templates/documents/wording.php'; ?></div>
                            <div class="field">
                                <label class="label" for="f-sign-name-<?= $did ?>">Full name</label>
                                <input class="input" type="text" id="f-sign-name-<?= $did ?>" name="doc[<?= $did ?>][name]" autocomplete="name" value="<?= h((string) ($in['name'] ?? $rental['name'])) ?>" data-sign-name>
                            </div>
                            <div class="field">
                                <span class="label">Signature</span>
                                <div class="sign__pad" data-signature>
                                    <canvas class="sign__canvas" data-signature-pad width="600" height="200" aria-label="Signature for <?= h((string) $doc['title']) ?>"></canvas>
                                    <input type="hidden" name="doc[<?= $did ?>][signature]" data-signature-value>
                                    <button type="button" class="btn btn--sm" data-signature-clear>Clear</button>
                                </div>
                            </div>
                            <div class="field">
                                <div class="check-list">
                                    <label class="check-list__row"><input type="checkbox" name="doc[<?= $did ?>][agree]" value="1" data-sign-agree><span>I agree</span></label>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-card__section form-actions">
                        <span class="form-actions__spacer"></span>
                        <button type="submit" class="btn btn--primary" data-rental-sign-go>Sign</button>
                    </div>
                </div>
            </div>
        </form>
        <script src="<?= h(Asset::site('assets/js/signature.js')) ?>"></script>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
