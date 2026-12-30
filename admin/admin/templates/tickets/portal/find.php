<?php

declare(strict_types=1);

use Cms\Forms\Guard;
use Cms\Site\Words;
use Cms\Tickets\Portal;

/**
 * FIND MY TICKETS: an address in, its tickets' links out, by email to that
 * address alone. The answer is the same whether or not it has any.
 *
 * @var array{fields: array<string, string>, errors: array<string, string>, say: string, found: bool} $state
 */

$findError = (string) ($state['errors']['find_email'] ?? '');
?>
<form class="portal-find" method="post" action="<?= h(Portal::url('/find')) ?>" data-ticket-form="find" data-say-failed="<?= Words::say('form_failed') ?>" novalidate>
    <?= Guard::fields() ?>
    <div class="field">
        <label class="label" for="ticket-find"><?= Words::say('ticket_have') ?></label>
        <div class="portal-find__row">
            <input class="input" type="email" id="ticket-find" name="email" required autocomplete="email" placeholder="<?= Words::say('ticket_email') ?>"
                   value="<?= h((string) ($state['fields']['find_email'] ?? '')) ?>"<?= $findError !== '' ? ' aria-invalid="true" aria-describedby="ticket-find-error"' : '' ?>>
            <button type="submit" class="btn"><?= Words::say('ticket_send_links') ?></button>
        </div>
        <p class="portal-error" id="ticket-find-error" data-ticket-error="email"<?= $findError === '' ? ' hidden' : '' ?>><?= icon('circle-exclamation', 'icon icon--sm') ?><span><?= h($findError) ?></span></p>
    </div>
    <p class="portal-error" data-ticket-say<?= $state['say'] === '' ? ' hidden' : '' ?>><?= icon('circle-exclamation', 'icon icon--sm') ?><span><?= h($state['say']) ?></span></p>
    <p class="portal-sent" role="status" data-ticket-sent<?= empty($state['found']) ? ' hidden' : '' ?>><?= icon('check', 'icon icon--sm') ?><span><?= Words::say('ticket_links_sent') ?></span></p>
</form>
