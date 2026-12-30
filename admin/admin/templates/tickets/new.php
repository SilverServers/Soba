<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * A TICKET FOR SOMEONE WHO PHONED OR CALLED IN (`TicketController::showCreate()`):
 * their problem goes in the pool like any other. It is assigned to whoever
 * opens it, and the customer is emailed their ticket's link unless that box
 * is cleared.
 *
 * @var list<string>          $topics
 * @var array<string, string> $old    what was typed, when it comes back to be fixed
 * @var array<string, string> $errors by field
 */

$pageTitle = 'New ticket';
$val = static fn (string $k): string => h((string) ($old[$k] ?? ''));
$bad = static fn (string $k): string => isset($errors[$k]) ? ' aria-invalid="true"' : '';

ob_start();
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('tickets')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Tickets
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">New ticket</h1>
        </div>
    </div>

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

    <form method="post" action="<?= h(Url::admin('tickets/new')) ?>" enctype="multipart/form-data" data-ticket-composer>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Customer', 'customer') ?>
                    <div class="form-grid form-grid--2">
                        <div class="field">
                            <label class="label" for="t-name">Name</label>
                            <input class="input" id="t-name" name="name" value="<?= $val('name') ?>" required autocomplete="off"<?= $bad('name') ?>>
                        </div>
                        <div class="field">
                            <label class="label" for="t-email">Email</label>
                            <input class="input" type="email" id="t-email" name="email" value="<?= $val('email') ?>" required autocomplete="off"<?= $bad('email') ?>>
                        </div>
                    </div>
                    <div class="form-grid form-grid--2">
                        <div class="field">
                            <label class="label" for="t-phone">Phone</label>
                            <input class="input" type="tel" id="t-phone" name="phone" value="<?= $val('phone') ?>" autocomplete="off">
                        </div>
                        <div class="field">
                            <label class="label" for="t-website">Website</label>
                            <input class="input" id="t-website" name="website" value="<?= $val('website') ?>" autocomplete="off">
                        </div>
                    </div>
                </div>

                <div class="form-card__section">
                    <?= panel_title('What they told you', 'conversation') ?>
                    <?php if ($topics !== []): ?>
                        <div class="field">
                            <label class="label" for="t-topic">Topic</label>
                            <select class="select" id="t-topic" name="topic">
                                <option value="">None</option>
                                <?php foreach ($topics as $topic): ?>
                                    <option<?= ($old['topic'] ?? '') === $topic ? ' selected' : '' ?>><?= h($topic) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="field">
                        <label class="label" for="t-subject">Subject</label>
                        <input class="input" id="t-subject" name="subject" maxlength="200" value="<?= $val('subject') ?>" required<?= $bad('subject') ?>>
                    </div>
                    <div class="field">
                        <label class="label" for="t-body">Message</label>
                        <textarea class="textarea" id="t-body" name="body" rows="8" required<?= $bad('body') ?>><?= $val('body') ?></textarea>
                    </div>
                    <div class="field">
                        <?php
                        $attachId  = 'ticket-files';
                        $uploadUrl = Url::admin('tickets/upload');
                        $fileError = '';
                        require ROOT_PATH . '/admin/templates/tickets/attach.php';
                        ?>
                    </div>
                    <div class="field">
                        <label class="check-list__row" for="t-notify">
                            <input type="checkbox" id="t-notify" name="notify" value="1"<?= ($old === [] || ($old['notify'] ?? '') === '1') ? ' checked' : '' ?>>
                            <span>Email them the ticket’s link</span>
                        </label>
                    </div>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn--primary">Open the ticket</button>
            </div>
        </div>
    </form>

</div>
<script src="<?= h(Asset::admin('js/tickets.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
