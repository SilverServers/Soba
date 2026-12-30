<?php

declare(strict_types=1);

/**
 * AN UNLISTED PAGE'S OR ENTRY'S ADDRESS, to copy and give (`Post::UNLISTED`).
 *
 * Revealed by entry-form.js for that status alone, as the password box is.
 * The box has no name, so it never posts.
 *
 * @var string|null $viewUrl       its address, null while it has none
 * @var string      $status        the status chosen
 * @var string      $unlistedNone  what is said while it has none
 */
?>
<div class="field" data-unlisted-field<?= $status === \Cms\Models\Post::UNLISTED ? '' : ' hidden' ?>>
    <?php if ($viewUrl !== null): ?>
        <label class="label" for="f-unlisted-address">Address</label>
        <div class="input-row">
            <input class="input input--mono" type="text" id="f-unlisted-address" value="<?= h($viewUrl) ?>"
                   readonly spellcheck="false"<?= $status === \Cms\Models\Post::UNLISTED ? '' : ' disabled' ?>>
            <button type="button" class="btn btn--sm" data-copy="#f-unlisted-address">Copy</button>
        </div>
        <p class="form-help">Anyone with it can read this, signed in or not, for as long as it is Unlisted.</p>
    <?php else: ?>
        <span class="label">Address</span>
        <p class="form-help"><?= h($unlistedNone) ?></p>
    <?php endif; ?>
</div>
