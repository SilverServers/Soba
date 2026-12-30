<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Tickets\Files;
use Cms\Tickets\Portal;
use Cms\Tickets\Text;
use Cms\Ui\TicketStatus;

/**
 * ONE TICKET (`TicketController::show()`).
 *
 * The submission screen (`forms/submission.php`) with a conversation. The main
 * column is what was said, oldest first: the customer's messages, the replies
 * (emailed to them), internal notes (never sent) and a line for each change;
 * then the reply box. The aside is the order screen's: where it stands and who
 * has it, then who sent it, then what the form asked and they answered, in the
 * form's own labels, then where it came from.
 *
 * @var array<string, mixed>       $t
 * @var list<array<string, mixed>> $messages
 * @var array<string, mixed>|null  $form
 * @var array<int, array{id: int, name: string, email: string}> $people
 * @var list<string>               $topics
 */

$number = (int) $t['number'];
$base   = 'tickets/' . $number;
$data   = is_string($t['data'] ?? null) ? (array) json_decode((string) $t['data'], true) : [];
$labels = [];
foreach (\Cms\Forms\Embed::expand(is_array($form['fields'] ?? null) ? $form['fields'] : []) as $field) {
    if (is_array($field) && ($field['name'] ?? '') !== '') {
        $labels[(string) $field['name']] = (string) (($field['label'] ?? '') !== '' ? $field['label'] : $field['name']);
    }
}
$source  = ['web' => 'The website', 'email' => 'Email', 'staff' => 'Opened in the admin'][(string) $t['source']] ?? (string) $t['source'];
$refused = is_string($_GET['refused'] ?? null) ? mb_substr((string) $_GET['refused'], 0, 500) : '';

ob_start();
?>
<div class="page ticket">

    <a class="page__back" href="<?= h(Url::admin('tickets')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Tickets
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h((string) $t['subject']) ?></h1>
            <p class="page__subtitle">
                #<?= $number ?> · opened <?= h(Dates::stamp((string) $t['created_at'])) ?> · <?= h(mb_strtolower($source)) ?>
            </p>
        </div>
        <div class="page__header-actions">
            <form method="post" action="<?= h(Url::admin($base . '/unread')) ?>">
                <?= Csrf::field() ?>
                <button type="submit" class="btn">Mark as unread</button>
            </form>
            <form method="post" action="<?= h(Url::admin($base . '/delete')) ?>"
                  data-confirm="Delete ticket #<?= $number ?>?"
                  data-confirm-detail="Its conversation and files are removed permanently."
                  data-confirm-verb="Delete ticket">
                <?= Csrf::field() ?>
                <button type="submit" class="btn">Delete</button>
            </form>
        </div>
    </div>

    <?php if (isset($_GET['sent']) || isset($_GET['noted']) || isset($_GET['saved'])): ?>
        <div class="flashes">
            <div class="flash flash--success" data-ticket-flash><?= isset($_GET['sent']) ? 'Reply sent to ' . h((string) $t['email']) . '.' : (isset($_GET['noted']) ? 'Note added. The customer never sees it.' : 'Saved.') ?></div>
        </div>
    <?php elseif (isset($_GET['unsent'])): ?>
        <div class="alert alert--danger" data-ticket-flash="unsent">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">The reply is saved, but its email did not go</p>
                <p class="alert__text">The customer still sees it on their ticket’s page. Settings → Email says how this site sends mail.</p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($t['status'] === 'spam' && (string) ($t['spam_reason'] ?? '') !== ''): ?>
        <div class="alert">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Kept as spam</p>
                <p class="alert__text"><?= h((string) $t['spam_reason']) ?>. Nobody was emailed.</p>
            </div>
        </div>
    <?php endif; ?>

    <div class="panel__grid">
        <div class="form-main">
        <div class="form-card">

            <div class="form-card__section">
                <?= panel_title('Conversation', 'conversation') ?>
                <ol class="ticket-thread">
                    <?php foreach ($messages as $m): ?>
                        <?php if ($m['kind'] === 'event'): ?>
                            <li class="ticket-event">
                                <?= h((string) $m['body']) ?>
                                · <?= h((string) $m['author']) ?> · <?= h(Dates::stamp((string) $m['created_at'])) ?>
                            </li>
                            <?php continue; ?>
                        <?php endif; ?>
                        <li class="ticket-msg ticket-msg--<?= h((string) $m['kind']) ?>" id="m<?= (int) $m['id'] ?>">
                            <p class="ticket-msg__head">
                                <strong><?= h((string) $m['author']) ?></strong>
                                <?php if ($m['kind'] === 'reply'): ?>
                                    <span class="status status--active"><?= icon('reply', 'status__icon icon', '', 12) ?>Reply</span>
                                <?php elseif ($m['kind'] === 'note'): ?>
                                    <span class="status status--phrase"><?= icon('note-sticky', 'status__icon icon', '', 12) ?>Internal note</span>
                                <?php elseif ($m['via'] === 'email'): ?>
                                    <span class="status"><?= icon('envelope', 'status__icon icon', '', 12) ?>By email</span>
                                <?php endif; ?>
                                <time class="ticket-msg__when" datetime="<?= h(gmdate('c', (int) strtotime((string) $m['created_at'] . ' UTC'))) ?>"><?= h(Dates::stamp((string) $m['created_at'])) ?></time>
                            </p>
                            <?php if ($m['kind'] === 'reply' && $m['mailed'] !== null && (int) $m['mailed'] === 0): ?>
                                <p class="ticket-msg__warn"><?= icon('circle-exclamation', 'icon icon--sm') ?><span>Its email did not go; the customer sees it on their ticket’s page.</span></p>
                            <?php endif; ?>
                            <div class="ticket-msg__body"><?= Text::html((string) $m['body']) ?></div>
                            <?php if ($m['files'] !== []): ?>
                                <ul class="ticket-files">
                                    <?php foreach ($m['files'] as $f): ?>
                                        <li>
                                            <a class="ticket-file<?= Files::isPicture($f) ? ' ticket-file--picture' : '' ?>" href="<?= h(Files::url($f)) ?>" target="_blank" rel="noopener">
                                                <?php if (Files::isPicture($f)): ?>
                                                    <img src="<?= h(Files::url($f)) ?>" alt="" loading="lazy">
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
            </div>

            <form method="post" action="<?= h(Url::admin($base . '/reply')) ?>" class="form-card__section" id="composer" enctype="multipart/form-data" data-ticket-composer>
                <?= panel_title('Reply', 'reply') ?>
                <?php if (isset($_GET['empty'])): ?>
                    <p class="ticket-msg__warn"><?= icon('circle-exclamation', 'icon icon--sm') ?><span>Write something first, or attach a file.</span></p>
                <?php elseif (isset($_GET['spam'])): ?>
                    <p class="ticket-msg__warn"><?= icon('circle-exclamation', 'icon icon--sm') ?><span>This ticket is marked as spam. Mark it open before replying.</span></p>
                <?php elseif ($refused !== ''): ?>
                    <p class="ticket-msg__warn"><?= icon('circle-exclamation', 'icon icon--sm') ?><span><?= h($refused) ?></span></p>
                <?php endif; ?>
                <?= Csrf::field() ?>
                <div class="field">
                    <label class="label" for="ticket-body">To <?= h((string) $t['name']) ?> &lt;<?= h((string) $t['email']) ?>&gt;</label>
                    <textarea class="textarea" id="ticket-body" name="body" rows="7"></textarea>
                </div>
                <div class="field">
                    <?php
                    $attachId  = 'ticket-files';
                    $uploadUrl = Url::admin('tickets/upload');
                    $fileError = '';
                    require ROOT_PATH . '/admin/templates/tickets/attach.php';
                    ?>
                </div>
                <div class="form-actions form-actions--bare ticket-composer__actions">
                    <label class="ticket-composer__then">
                        <span class="label">Then</span>
                        <select class="select" name="after">
                            <option value="waiting" selected>Wait on the customer</option>
                            <option value="open">Still needs a reply</option>
                            <option value="closed">Close it</option>
                        </select>
                    </label>
                    <button type="submit" class="btn btn--primary" name="kind" value="reply">Send reply</button>
                    <button type="submit" class="btn" name="kind" value="note">Add as internal note</button>
                </div>
            </form>

        </div>
        </div>

        <div class="form-aside">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Status', 'order-status') ?>
                    <p class="order-status-now"><?= TicketStatus::render((string) $t['status']) ?></p>
                    <form method="post" action="<?= h(Url::admin($base . '/update')) ?>" class="ticket-update">
                        <?= Csrf::field() ?>
                        <div class="field">
                            <label class="label" for="ticket-status">Status</label>
                            <select class="select" id="ticket-status" name="status">
                                <optgroup label="Open">
                                    <?php foreach (['open', 'waiting'] as $key): ?>
                                        <option value="<?= h($key) ?>"<?= $t['status'] === $key ? ' selected' : '' ?>><?= h(\Cms\Tickets\Store::label($key)) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <?php foreach (['closed', 'spam'] as $key): ?>
                                    <option value="<?= h($key) ?>"<?= $t['status'] === $key ? ' selected' : '' ?>><?= h(\Cms\Tickets\Store::label($key)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label class="label" for="ticket-assigned">Assigned to</label>
                            <select class="select" id="ticket-assigned" name="assigned_to">
                                <option value="">Nobody</option>
                                <?php foreach ($people as $pid => $person): ?>
                                    <option value="<?= (int) $pid ?>"<?= (int) ($t['assigned_to'] ?? 0) === $pid ? ' selected' : '' ?>><?= h($person['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php $topicList = array_values(array_unique(array_merge($topics, (string) $t['topic'] !== '' ? [(string) $t['topic']] : []))); ?>
                        <?php if ($topicList !== []): ?>
                            <div class="field">
                                <label class="label" for="ticket-topic">Topic</label>
                                <select class="select" id="ticket-topic" name="topic">
                                    <option value="">None</option>
                                    <?php foreach ($topicList as $topic): ?>
                                        <option<?= $t['topic'] === $topic ? ' selected' : '' ?>><?= h($topic) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="form-actions form-actions--bare">
                            <button type="submit" class="btn">Save</button>
                        </div>
                    </form>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Customer', 'customer') ?>
                    <div class="kv-list ticket-facts">
                        <div class="kv-list__row">
                            <span class="kv-list__key">Name</span>
                            <span class="kv-list__val"><?= h((string) $t['name']) ?></span>
                        </div>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Email</span>
                            <span class="kv-list__val"><a class="link" href="mailto:<?= h((string) $t['email']) ?>"><?= h((string) $t['email']) ?></a></span>
                        </div>
                        <?php if ((string) $t['phone'] !== ''): ?>
                            <div class="kv-list__row">
                                <span class="kv-list__key">Phone</span>
                                <span class="kv-list__val"><a class="link" href="tel:<?= h((string) preg_replace('/[^0-9+]/', '', (string) $t['phone'])) ?>"><?= h((string) $t['phone']) ?></a></span>
                            </div>
                        <?php endif; ?>
                        <?php if ((string) $t['website'] !== ''): ?>
                            <div class="kv-list__row">
                                <span class="kv-list__key">Website</span>
                                <span class="kv-list__val"><?= h((string) $t['website']) ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Their page</span>
                            <span class="kv-list__val"><a class="link" href="<?= h(Portal::link($t)) ?>" target="_blank" rel="noopener noreferrer" data-ticket-link>Open as they see it</a></span>
                        </div>
                    </div>
                </div>

                <?php if ($data !== []): ?>
                    <div class="form-card__section">
                        <?= panel_title('Answers', 'answers') ?>
                        <div class="kv-list ticket-facts">
                            <?php foreach ($data as $key => $value): ?>
                                <?php $known = array_key_exists((string) $key, $labels); ?>
                                <div class="kv-list__row">
                                    <span class="kv-list__key"><?= h($known ? $labels[(string) $key] : (string) $key) ?><?php if (!$known && $form !== null): ?> <span class="kv-list__val--muted">(no longer on the form)</span><?php endif; ?></span>
                                    <span class="kv-list__val"><?= nl2br(h(is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value)) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="form-card__section">
                    <?= panel_title('Received', 'received') ?>
                    <div class="kv-list ticket-facts">
                        <div class="kv-list__row">
                            <span class="kv-list__key">When</span>
                            <span class="kv-list__val"><?= h(Dates::stamp((string) $t['created_at'])) ?></span>
                        </div>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Through</span>
                            <span class="kv-list__val">
                                <?php if ($form !== null && \Cms\Ui\AdminMenu::admits('forms/edit')): ?>
                                    <a class="link" href="<?= h(Url::admin('forms/' . (int) $form['id'] . '/edit')) ?>"><?= h((string) $form['title']) ?></a>
                                <?php elseif ($form !== null): ?>
                                    <?= h((string) $form['title']) ?>
                                <?php else: ?>
                                    <?= h($source) ?>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php if ((string) ($t['ip_address'] ?? '') !== ''): ?>
                            <div class="kv-list__row">
                                <span class="kv-list__key">From</span>
                                <span class="kv-list__val"><?= h((string) $t['ip_address']) ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ((string) ($t['user_agent'] ?? '') !== ''): ?>
                            <div class="kv-list__row">
                                <span class="kv-list__key">Browser</span>
                                <span class="kv-list__val"><?= h((string) $t['user_agent']) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>

<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/tickets.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
