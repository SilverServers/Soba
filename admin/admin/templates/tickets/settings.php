<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Tickets\Portal;
use Cms\Tickets\Settings;

/**
 * TICKET SETTINGS (`TicketController::settings()`): who hears about a new
 * ticket, the topics a ticket can have, where customers read their tickets,
 * and the mailbox their email replies go to and are filed from (`Mailbox`, in
 * Soba's due work). The mailbox's password is sealed when saved and never
 * shown again.
 *
 * @var array<string, string>     $set
 * @var array<string, string>     $errors by field
 * @var array<string, mixed>|null $report what "Check the mailbox now" found
 */

$pageTitle   = 'Ticket settings';
$bad         = static fn (string $k): string => isset($errors[$k]) ? ' aria-invalid="true"' : '';
$hasPassword = (string) ($set['mailbox_password'] ?? '') !== '';
$lost        = Settings::passwordLost();
$last        = json_decode((string) ($set['mailbox_last'] ?? ''), true);
$siteHost    = (string) parse_url((string) BASE_URL, PHP_URL_HOST);

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('tickets')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Tickets
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Ticket settings</h1>
        </div>
    </div>

    <?php if (isset($_GET['saved'])): ?>
        <div class="flashes"><div class="flash flash--success">Settings saved.</div></div>
    <?php endif; ?>
    <?php if ($report !== null): ?>
        <?php if (!empty($report['failed'])): ?>
            <div class="alert alert--danger" data-mailbox-report="failed">
                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                <div class="alert__body">
                    <p class="alert__title">The mailbox could not be read</p>
                    <p class="alert__text"><?= h((string) $report['summary']) ?></p>
                </div>
            </div>
        <?php else: ?>
            <div class="flashes"><div class="flash flash--success" data-mailbox-report="ok"><?= h((string) $report['summary']) ?></div></div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" role="alert">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($lost): ?>
        <div class="alert alert--danger" data-mailbox-lost>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Type the mailbox’s password again</p>
                <p class="alert__text">The one saved was sealed under another secret key and no longer opens, so the mailbox is not being read.</p>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('tickets/settings')) ?>">
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Notifications', 'notifications') ?>
                    <div class="field">
                        <label class="label" for="s-alert">New tickets email</label>
                        <input class="input" id="s-alert" name="alert_to" value="<?= h((string) $set['alert_to']) ?>" autocomplete="off"<?= $bad('alert_to') ?>>
                        <p class="form-help">Email addresses, separated by commas. A customer’s later messages go to whoever has the ticket, and here while nobody does. Left empty, no email goes, and Tickets still counts each one.</p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Topics', 'topics') ?>
                    <div class="field">
                        <label class="label" for="s-topics">One per line</label>
                        <textarea class="textarea" id="s-topics" name="topics" rows="6"><?= h((string) $set['topics']) ?></textarea>
                        <p class="form-help">What a ticket can be about, chosen on the ticket. A form's field named topic fills it in.</p>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Where customers read their tickets', 'ticket-pages') ?>
                    <div class="form-grid form-grid--2">
                        <div class="field">
                            <label class="label" for="s-host">Host name</label>
                            <input class="input" id="s-host" name="host" value="<?= h((string) $set['host']) ?>" autocomplete="off" placeholder="support.<?= h((string) preg_replace('/^www\./', '', $siteHost)) ?>"<?= $bad('host') ?>>
                            <p class="form-help">A host name of their own, pointed at this site’s web folder. Left empty, they are on this site at <?= h(rtrim((string) BASE_URL, '/') . Portal::PATH) ?>/.</p>
                        </div>
                        <div class="field">
                            <label class="label" for="s-page">Page with the form</label>
                            <input class="input" id="s-page" name="page" value="<?= h((string) $set['page']) ?>" autocomplete="off" placeholder="/support/"<?= $bad('page') ?>>
                            <p class="form-help">The page where a ticket is opened. The customers’ pages link to it as Open a ticket; left empty, they don’t.</p>
                        </div>
                    </div>
                    <p class="form-help">Now at <a class="link" href="<?= h(Portal::base() . '/') ?>" target="_blank" rel="noopener"><?= h(Portal::base() . '/') ?></a></p>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Mailbox for email replies', 'mailbox') ?>
                    <p class="form-help">Every ticket email names this address to reply to. Each reply from the ticket’s own customer is filed under it and moved to the folder below; anything else is left where it is.</p>
                    <div class="form-grid form-grid--2">
                        <div class="field">
                            <label class="label" for="s-mailbox">Address</label>
                            <input class="input" type="email" id="s-mailbox" name="mailbox" value="<?= h((string) $set['mailbox']) ?>" autocomplete="off"<?= $bad('mailbox') ?>>
                        </div>
                        <div class="field">
                            <label class="label" for="s-password">Password</label>
                            <input class="input" type="password" id="s-password" name="mailbox_password" autocomplete="new-password"
                                   placeholder="<?= $hasPassword && !$lost ? 'Saved' : 'Not set' ?>">
                            <p class="form-help"><?= $hasPassword && !$lost ? 'Kept sealed. Type a new one to change it.' : 'Kept sealed once saved, and never shown.' ?></p>
                        </div>
                    </div>
                    <div class="form-grid form-grid--3">
                        <div class="field">
                            <label class="label" for="s-server">Mail server (IMAP)</label>
                            <input class="input" id="s-server" name="mailbox_host" value="<?= h((string) $set['mailbox_host']) ?>" autocomplete="off" placeholder="mail.example.com"<?= $bad('mailbox_host') ?>>
                        </div>
                        <div class="field">
                            <label class="label" for="s-port">Port</label>
                            <input class="input input--count" type="number" id="s-port" name="mailbox_port" min="1" max="65535" value="<?= h((string) $set['mailbox_port']) ?>"<?= $bad('mailbox_port') ?>>
                        </div>
                        <div class="field">
                            <label class="label" for="s-folder">Filed replies go to</label>
                            <input class="input" id="s-folder" name="mailbox_folder" value="<?= h((string) $set['mailbox_folder']) ?>" autocomplete="off">
                        </div>
                    </div>
                    <?php if (is_array($last) && isset($last['at'])): ?>
                        <p class="form-help" data-mailbox-last>Last read <?= h(\Cms\Helpers\Dates::stamp((string) $last['at'])) ?>: <?= h((string) ($last['summary'] ?? '')) ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn--primary">Save</button>
                <?php if (Settings::mailboxReady()): ?>
                    <button type="submit" class="btn" formaction="<?= h(Url::admin('tickets/settings/check-mail')) ?>">Check the mailbox now</button>
                <?php endif; ?>
            </div>
        </div>
    </form>

</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
