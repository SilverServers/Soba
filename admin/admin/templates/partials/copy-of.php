<?php

declare(strict_types=1);

use Cms\Helpers\Url;

/**
 * A COPY LOOKS LIKE ITS ORIGINAL, so its screen says which it is: what it
 * starts from, that none of it is saved yet, and what comes along that no box
 * here shows. Inside the form that creates it, which is told the original too.
 *
 * @var array{id: int, title: string, edit: string, create: string, along?: string} $copyOf
 *      the original, its own screen's path in the admin, the words on the
 *      button that creates the copy, and what else comes along
 */
?>
<input type="hidden" name="copy_of" value="<?= $copyOf['id'] ?>">
<div class="flash flash--info" data-copy-of>
    A copy of <a class="link" href="<?= h(Url::admin($copyOf['edit'])) ?>"><?= h($copyOf['title']) ?></a>.
    Nothing is saved until you press <?= h($copyOf['create']) ?>.<?= ($copyOf['along'] ?? '') !== '' ? ' ' . h($copyOf['along']) : '' ?>

</div>
