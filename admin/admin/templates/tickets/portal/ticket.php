<?php

declare(strict_types=1);

use Cms\Forms\Guard;
use Cms\Helpers\Dates;
use Cms\Site\Words;
use Cms\Tickets\Files;
use Cms\Tickets\Portal;
use Cms\Tickets\Store;
use Cms\Tickets\Text;

/**
 * THE TICKET, as its customer sees it: the conversation (their messages and
 * the replies, never a note or a change), a box to answer in, and what they
 * told us when they opened it.
 *
 * @var array<string, mixed> $t
 * @var array{fields: array<string, string>, errors: array<string, string>, say: string, found: bool} $state
 */

$title    = Words::of('ticket_number', ['number' => (string) $t['number']]);
$messages = Store::messages($t, false);
$status   = (string) $t['status'];
$site     = (string) \Cms\SEO\Head::globalTokens()['site_name'];
$errors   = $state['errors'];
$chip     = match ($status) {
    'waiting' => ['status status--active', 'reply'],
    'closed'  => ['status status--archived', 'check'],
    default   => ['status', 'hourglass'],
};
$facts = array_filter([
    'status'  => Store::customerLabel($status),
    'opened'  => Dates::stamp((string) $t['created_at']),
    'topic'   => (string) $t['topic'],
    'website' => (string) $t['website'],
    'name'    => (string) $t['name'],
    'address' => (string) $t['email'],
    'phone'   => (string) $t['phone'],
], static fn (string $v): bool => $v !== '');
?>
<section class="portal__page ticket-page">
    <header class="ticket-page__head">
        <p class="portal__kicker">
            <span><?= h($title) ?></span>
            <span class="<?= h($chip[0]) ?>"><?= icon($chip[1], 'status__icon icon', '', 12) ?><?= h(Store::customerLabel($status)) ?></span>
        </p>
        <h1 class="portal__title"><?= h((string) $t['subject']) ?></h1>
        <?php if (isset($_GET['opened'])): ?>
            <p class="portal-sent" role="status"><?= icon('check', 'icon icon--sm') ?><span><?= Words::say('ticket_is_open') ?></span></p>
        <?php endif; ?>
    </header>

    <div class="ticket-page__layout">
        <div class="ticket-page__thread">
            <ol class="ticket-thread">
                <?php foreach ($messages as $m): ?>
                    <?php $ours = $m['kind'] === 'reply'; ?>
                    <li class="ticket-msg<?= $ours ? ' ticket-msg--reply' : '' ?>" id="m<?= (int) $m['id'] ?>">
                        <p class="ticket-msg__head">
                            <strong><?= h((string) $m['author']) ?></strong>
                            <?php if ($ours): ?>
                                <span class="u-text-muted"><?= h($site) ?></span>
                            <?php endif; ?>
                            <time class="ticket-msg__when" datetime="<?= h(gmdate('c', (int) strtotime((string) $m['created_at'] . ' UTC'))) ?>"><?= h(Dates::stamp((string) $m['created_at'])) ?></time>
                        </p>
                        <div class="ticket-msg__body"><?= Text::html((string) $m['body']) ?></div>
                        <?php if ($m['files'] !== []): ?>
                            <ul class="ticket-files">
                                <?php foreach ($m['files'] as $f): ?>
                                    <li>
                                        <a class="ticket-file<?= Files::isPicture($f) ? ' ticket-file--picture' : '' ?>" href="<?= h(Portal::fileUrl($f)) ?>" target="_blank" rel="noopener">
                                            <?php if (Files::isPicture($f)): ?>
                                                <img src="<?= h(Portal::fileUrl($f)) ?>" alt="" loading="lazy" decoding="async">
                                            <?php else: ?>
                                                <?= icon('paperclip', 'icon icon--sm') ?>
                                            <?php endif; ?>
                                            <span class="ticket-file__name"><?= h((string) $f['name']) ?></span>
                                            <span class="ticket-file__size"><?= h(Text::size((int) $f['bytes'])) ?></span>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>

            <form class="ticket-composer portal-reply" method="post" action="<?= h(Portal::url('/' . $t['number'] . '/')) ?>"
                  enctype="multipart/form-data" data-ticket-form="reply" data-say-failed="<?= Words::say('form_failed') ?>" data-token="<?= h(Portal::url('/token')) ?>" novalidate>
                <?= Guard::fields() ?>
                <div class="field">
                    <label class="label" for="ticket-reply"><?= Words::say($status === 'closed' ? 'ticket_again' : 'ticket_reply') ?></label>
                    <textarea class="textarea" id="ticket-reply" name="message" rows="6"<?= isset($errors['message']) ? ' aria-invalid="true" aria-describedby="ticket-reply-error"' : '' ?>><?= h((string) ($state['fields']['message'] ?? '')) ?></textarea>
                    <p class="portal-error" id="ticket-reply-error" data-ticket-error="message"<?= isset($errors['message']) ? '' : ' hidden' ?>><?= icon('circle-exclamation', 'icon icon--sm') ?><span><?= h((string) ($errors['message'] ?? '')) ?></span></p>
                </div>
                <?php
                $attachId  = 'ticket-reply-files';
                $uploadUrl = Portal::url('/' . $t['number'] . '/upload');
                $fileError = (string) ($errors['files'] ?? '');
                require ROOT_PATH . '/admin/templates/tickets/attach.php';
                ?>
                <p class="portal-error" data-ticket-say<?= $state['say'] === '' ? ' hidden' : '' ?>><?= icon('circle-exclamation', 'icon icon--sm') ?><span><?= h($state['say']) ?></span></p>
                <div class="form-actions form-actions--bare">
                    <button type="submit" class="btn btn--primary"><?= Words::say('ticket_send') ?><?= icon('arrow-right', 'icon icon--sm') ?></button>
                </div>
            </form>
        </div>

        <aside class="ticket-page__aside">
            <div class="kv-list ticket-facts">
                <?php foreach ($facts as $key => $value): ?>
                    <div class="kv-list__row">
                        <span class="kv-list__key"><?= Words::say('ticket_' . $key) ?></span>
                        <span class="kv-list__val"><?= h($value) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </aside>
    </div>
</section>
