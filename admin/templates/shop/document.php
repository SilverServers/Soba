<?php

declare(strict_types=1);

use Cms\Site\Words;

/**
 * A DOCUMENT TO READ AND SIGN: its wording, each mark for initials where it
 * stands, then a typed full name, a drawn signature (`signature.js`) and I
 * agree, posted as `doc[id][…]`. The checkout draws one for each of its
 * basket's documents, and a rental's page for each to be signed again.
 *
 * @var array<string, mixed>  $doc    `Rentals\Checkout::drawn()`: id, title, version, parts
 * @var string                $docFor what it is signed for, or '' where that goes without saying
 * @var array<string, string> $errors field => message: `doc_{id}`, and `doc_{id}_mark_{n}` for a mark's
 */

$err    = static fn (string $key): string => $errors[$key] ?? '';
$docIn  = is_array($_POST['doc'][$doc['id']] ?? null) ? $_POST['doc'][$doc['id']] : [];
$docErr = $err('doc_' . $doc['id']);
$docId  = 'co-doc-' . (int) $doc['id'];
?>
<section class="shop-panel rent-doc<?= $docErr !== '' ? ' shop-field--error' : '' ?>" data-rent-doc="<?= (int) $doc['id'] ?>">
    <h2 class="shop-panel__title"><?= htmlspecialchars((string) $doc['title']) ?></h2>
    <?php if (($docFor ?? '') !== ''): ?>
        <p class="u-text-muted u-text-sm"><?= Words::say('doc_for', ['what' => $docFor]) ?></p>
    <?php endif; ?>
    <?php // THE WORDING, each mark for initials a field where it
          // stands (`Documents\Marks`), its fault under it. ?>
    <div class="rent-doc__wording" tabindex="0" role="region" aria-label="<?= htmlspecialchars((string) $doc['title']) ?>"><?php
        foreach ($doc['parts'] as $part):
            if (!isset($part['mark'])): ?><div class="rent-doc__text"><?= nl2br(htmlspecialchars((string) $part['text'])) ?></div><?php continue; endif;
            $markN   = (int) $part['mark'];
            $markId  = $docId . '-mark-' . $markN;
            $markErr = $err('doc_' . (int) $doc['id'] . '_mark_' . $markN);
            $markIn  = is_array($docIn['initials'] ?? null) && is_scalar($docIn['initials'][$markN] ?? null) ? (string) $docIn['initials'][$markN] : ''; ?>
        <div class="shop-field rent-doc__mark<?= $markErr !== '' ? ' shop-field--error' : '' ?>" data-rent-doc-mark="<?= $markN ?>">
            <label class="shop-field__label" for="<?= $markId ?>"><?= htmlspecialchars((string) $part['label']) ?><span class="shop-field__req" aria-hidden="true">*</span></label>
            <input class="shop-field__input rent-doc__initials" type="text" id="<?= $markId ?>" name="doc[<?= (int) $doc['id'] ?>][initials][<?= $markN ?>]"
                   value="<?= htmlspecialchars($markIn) ?>" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" required
                   <?= $markErr !== '' ? 'aria-invalid="true" aria-describedby="' . $markId . '-err"' : '' ?>>
            <?php if ($markErr !== ''): ?>
                <p class="shop-field__error" id="<?= $markId ?>-err"><?= htmlspecialchars($markErr) ?></p>
            <?php endif; ?>
        </div><?php
        endforeach; ?></div>
    <input type="hidden" name="doc[<?= (int) $doc['id'] ?>][version]" value="<?= htmlspecialchars((string) $doc['version']) ?>">
    <div class="shop-field">
        <label class="shop-field__label" for="<?= $docId ?>-name"><?= Words::say('doc_name') ?></label>
        <input class="shop-field__input" type="text" id="<?= $docId ?>-name" name="doc[<?= (int) $doc['id'] ?>][name]" autocomplete="name"
               value="<?= htmlspecialchars((string) ($docIn['name'] ?? '')) ?>" required>
    </div>
    <div class="shop-field">
        <span class="shop-field__label" id="<?= $docId ?>-sig"><?= Words::say('doc_signature') ?></span>
        <div class="cms-form__signature" data-signature role="group" aria-labelledby="<?= $docId ?>-sig">
            <canvas class="cms-form__signature-pad" data-signature-pad width="600" height="200" aria-label="<?= Words::say('doc_signature_for', ['title' => (string) $doc['title']]) ?>"></canvas>
            <input type="hidden" name="doc[<?= (int) $doc['id'] ?>][signature]" data-signature-value>
            <button type="button" class="shop-btn shop-btn--quiet cms-form__signature-clear" data-signature-clear><?= Words::say('signature_clear') ?></button>
            <noscript><p class="cms-form__hint"><?= Words::say('signature_script') ?></p></noscript>
        </div>
    </div>
    <label class="shop-check shop-check--agree">
        <input type="checkbox" name="doc[<?= (int) $doc['id'] ?>][agree]" value="1" required<?= !empty($docIn['agree']) ? ' checked' : '' ?>>
        <span><?= Words::say('doc_agree', ['title' => (string) $doc['title']]) ?></span>
    </label>
    <?php if ($docErr !== ''): ?>
        <p class="shop-field__error" role="alert"><?= htmlspecialchars($docErr) ?></p>
    <?php endif; ?>
</section>
