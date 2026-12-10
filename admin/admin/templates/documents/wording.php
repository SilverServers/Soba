<?php

declare(strict_types=1);

/**
 * A DOCUMENT'S WORDING AS THE SIGNER SEES IT, in the admin: its clauses, and
 * each mark for initials (`Documents\Marks`) a field where it stands. At the
 * counter (`rentals/sign.php`) the fields are the signer's to type in; in the
 * document's editor (`documents/edit.php`) the same is drawn as a preview, its
 * fields shown and never sent, and `document-wording.js` draws it again as
 * the wording is typed.
 *
 * @var list<array<string, mixed>> $parts   `Marks::parts()`
 * @var string                     $idBase  the ids' stem, unique on the page
 * @var string|null                $posted  the fields' name stem (`doc[4]`), null for a preview
 * @var array<mixed>               $typed   initials as typed, by mark, after a refusal
 */
?>
<?php foreach ($parts as $part): ?>
    <?php if (!isset($part['mark'])): ?>
        <div class="sign__text"><?= nl2br(h((string) $part['text'])) ?></div>
    <?php else: $n = (int) $part['mark']; ?>
        <div class="field sign__mark" data-sign-mark="<?= $n ?>">
            <label class="label" for="<?= h($idBase . '-mark-' . $n) ?>"><?= h((string) $part['label']) ?></label>
            <input class="input sign__initials" type="text" id="<?= h($idBase . '-mark-' . $n) ?>" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false"
                <?php if ($posted !== null): ?>
                   name="<?= h($posted . '[initials][' . $n . ']') ?>" value="<?= h(is_scalar($typed[$n] ?? null) ? (string) $typed[$n] : '') ?>" required
                <?php else: ?>
                   disabled
                <?php endif; ?>>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
