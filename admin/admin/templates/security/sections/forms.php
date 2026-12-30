<?php

declare(strict_types=1);

use Cms\Forms\Access;
use Cms\Security\Csrf;
use Cms\Ui\SecurityScreens;

/**
 * PEOPLE AND ACCESS → FORMS AND SUBMISSIONS: the least role that reads what the
 * site's forms bring in, and the least that changes the forms (`Forms\Access`).
 * One choice of each for every form.
 *
 * @var array{read: string, change: string} $roles what is stored, or as typed after a refused save
 * @var bool                                $typed
 */
$choose = static function (string $chosen): void {
    foreach (Access::choices() as $role => $label): ?>
        <option value="<?= h($role) ?>"<?= $role === $chosen ? ' selected' : '' ?>><?= h($label) ?></option>
    <?php endforeach;
};
?>
<form method="post" action="<?= h(SecurityScreens::href('forms')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <div class="form-card__section">
        <div class="form-grid form-grid--2">
            <div class="field">
                <label class="label" for="f-forms-read">Who reads submissions</label>
                <select class="select" id="f-forms-read" name="read">
                    <?php $choose($roles['read']); ?>
                </select>
                <p class="form-help">Every form's submissions, Spam, the exports and the files people send.
                    Anyone else doesn't see Forms.</p>
            </div>
            <div class="field">
                <label class="label" for="f-forms-change">Who changes forms</label>
                <select class="select" id="f-forms-change" name="change">
                    <?php $choose($roles['change']); ?>
                </select>
                <p class="form-help">Adding, editing, copying and deleting. A form's settings say where its
                    submissions are emailed, so this can't be a lower role than the first.</p>
            </div>
        </div>
    </div>

    <div class="form-card__section form-actions">
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn btn--primary">Save changes</button>
    </div>
</form>
