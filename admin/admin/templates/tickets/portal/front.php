<?php

declare(strict_types=1);

use Cms\Site\Words;
use Cms\Tickets\Settings;

/**
 * THE FRONT: Open a ticket, at the page with the form (Tickets → Settings),
 * and Find my tickets.
 *
 * @var array{fields: array<string, string>, errors: array<string, string>, say: string, found: bool} $state
 */

$title = Words::of('ticket_support');
$page  = trim(Settings::get('page'));
?>
<section class="portal__page portal__page--narrow">
    <h1 class="portal__title"><?= Words::say('ticket_tickets') ?></h1>
    <?php if ($page !== ''): ?>
        <p class="portal__actions">
            <a class="btn btn--primary" href="<?= h(rtrim((string) BASE_URL, '/') . '/' . ltrim($page, '/')) ?>"><?= Words::say('ticket_open') ?><?= icon('arrow-right', 'icon icon--sm') ?></a>
        </p>
    <?php endif; ?>
    <?php require __DIR__ . '/find.php'; ?>
</section>
