<?php

declare(strict_types=1);

use Cms\Site\Words;

/**
 * A TICKET THIS BROWSER CANNOT OPEN: it has no key for it, or the link's key
 * is wrong. Find my tickets sends the links again.
 *
 * @var string $number
 * @var array{fields: array<string, string>, errors: array<string, string>, say: string, found: bool} $state
 */

$title = Words::of('ticket_number', ['number' => $number]);
?>
<section class="portal__page portal__page--narrow">
    <p class="portal__kicker"><?= h($title) ?></p>
    <h1 class="portal__title"><?= Words::say('ticket_locked') ?></h1>
    <?php require __DIR__ . '/find.php'; ?>
</section>
