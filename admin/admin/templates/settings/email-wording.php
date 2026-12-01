<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Mail\Samples;
use Cms\Security\Csrf;

/**
 * ONE EMAIL'S WORDING (Settings → Email → Emails;
 * `Controllers\Admin\EmailWordingController`). A FRAGMENT: the controller
 * owns `ob_start()` and `layout.php`.
 *
 * The four parts staff word, each box holding the wording it sends with:
 * staff's own, else the CMS's, which a blank box gives back. Between the
 * opening and the closing, a line says what the CMS writes there; its words
 * are listed, each with what fills it. Preview draws it as typed, before it
 * is saved; under it, the preview itself, in the site's layout, from sample
 * values (`Mail\Samples`), in a frame of its own so the admin's styles never
 * reach it. Put back gives the CMS's wording back, asked first. Send a test
 * is its own form, with the saved wording, as Settings → Email's is.
 *
 * @var string                    $key
 * @var array<string, mixed>      $email   `Emails::LIST[$key]`
 * @var array<string, string>     $words   the wording in the boxes
 * @var array<string, string>     $mail    the preview's subject, heading and text
 * @var string                    $preview the preview's HTML
 * @var bool                      $edited
 * @var bool                      $off
 * @var array<string, string>|null $typed
 * @var list<string>              $errors
 * @var array<string, mixed>|null $note    what the last save, put back, test or preview did
 * @var array<string, mixed>|null $user
 */

$switch = $email['switch'] ?? null;
$middle = Emails::MIDDLES[$key] ?? '';
$signed = (string) $email['group'] === 'bookings'
    ? 'the Site title'
    : 'the business\'s name and address, as Settings → Business details has them, or the Site title';
$said   = (string) ($note['said'] ?? '');
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('settings/email')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Email
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h((string) $email['label']) ?></h1>
            <p class="page__subtitle"><?= h((string) $email['when']) ?></p>
            <?php if ($off && $switch !== null): ?>
                <p class="page__subtitle" data-email-off>Not sent now: it is off in <a class="link" href="<?= h(Url::admin((string) $switch[1])) ?>"><?= h((string) $switch[2]) ?></a>.</p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($said === 'saved'): ?>
        <div class="flashes"><div class="flash flash--success" data-email-saved>Saved. This email is sent worded so from now on.</div></div>
    <?php elseif ($said === 'reset'): ?>
        <div class="flashes"><div class="flash flash--success" data-email-reset>The CMS's wording is back.</div></div>
    <?php elseif ($said === 'tested' && !empty($note['ok'])): ?>
        <div class="flashes">
            <div class="flash flash--success" data-email-test="sent">
                The test to <?= h((string) $note['to']) ?> went to <?= h((string) $note['how']) ?>, with the saved wording and sample values.
            </div>
        </div>
    <?php elseif ($said === 'tested'): ?>
        <div class="alert alert--danger" data-email-test="failed">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">The test<?= (string) $note['to'] !== '' ? ' to ' . h((string) $note['to']) : '' ?> could not be sent</p>
                <p class="alert__text">Through <?= h((string) $note['how']) ?>: <?= h((string) $note['why']) ?></p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-email-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= $said === 'preview' ? 'As typed, this would not save' : 'Not saved' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('settings/email/' . $key)) ?>" data-email-wording>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Wording', 'email-wording') ?>
                    <div class="field">
                        <label class="label" for="f-email-subject">Subject</label>
                        <input class="input" type="text" id="f-email-subject" name="subject" maxlength="<?= Emails::MOST_LINE ?>"
                               value="<?= h($words['subject']) ?>" placeholder="<?= h((string) $email['subject']) ?>">
                    </div>
                    <div class="field">
                        <label class="label" for="f-email-heading">Heading</label>
                        <input class="input" type="text" id="f-email-heading" name="heading" maxlength="<?= Emails::MOST_LINE ?>"
                               value="<?= h($words['heading']) ?>"<?= (string) $email['heading'] !== '' ? ' placeholder="' . h((string) $email['heading']) . '"' : '' ?>>
                        <p class="form-help">Large, over the email. Left blank, <?= (string) $email['heading'] !== '' ? 'it is the CMS\'s.' : 'it has none.' ?></p>
                    </div>
                    <div class="field">
                        <label class="label" for="f-email-opening">Opening</label>
                        <textarea class="input" id="f-email-opening" name="opening" rows="4" maxlength="<?= Emails::MOST_TEXT ?>"><?= h($words['opening']) ?></textarea>
                        <?php if ($middle !== ''): ?>
                            <p class="form-help" data-email-middle>Then the CMS writes <?= h($middle) ?>.</p>
                        <?php endif; ?>
                    </div>
                    <div class="field">
                        <label class="label" for="f-email-closing">Closing</label>
                        <textarea class="input" id="f-email-closing" name="closing" rows="3" maxlength="<?= Emails::MOST_TEXT ?>"><?= h($words['closing']) ?></textarea>
                        <p class="form-help">Then <?= h($signed) ?>. A blank line parts paragraphs; a box left blank is the CMS's wording.</p>
                    </div>
                </div>

                <div class="form-card__section" data-email-words>
                    <?= panel_title('Words', 'email-words') ?>
                    <div class="kv-list">
                        <?php foreach ((array) $email['words'] as $word): ?>
                            <div class="kv-list__row">
                                <span class="kv-list__key"><code>{<?= h((string) $word) ?>}</code></span>
                                <span class="kv-list__val"><?= h(ucfirst(Emails::WORDS[$word] ?? '')) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="form-help">Filled in as each email is sent. One with nothing to fill it goes, with the space and comma before it.</p>
                </div>

                <div class="form-card__section form-actions">
                    <?php if ($edited): ?>
                        <button type="submit" class="link link--xs" form="email-reset" data-email-put-back>Put back the CMS's wording</button>
                    <?php endif; ?>
                    <div class="form-actions__spacer"></div>
                    <button type="submit" class="btn" name="do" value="preview" data-email-preview-button><?= icon('window-restore', 'icon icon--sm') ?>Preview</button>
                    <button type="submit" class="btn btn--primary" name="do" value="save">Save changes</button>
                </div>
            </div>
        </div>
    </form>

    <div class="form-main">
        <div class="form-card">
            <div class="form-card__section" data-email-preview>
                <?= panel_title('Preview', 'email-preview') ?>
                <p class="form-help" data-email-preview-state><?= $said === 'preview' ? 'As typed, not saved yet,' : 'As it is sent,' ?>
                    with sample values: <?= h(Samples::NAME) ?>, at <?= h(Samples::EMAIL) ?>. No link in it works.</p>
                <div class="kv-list">
                    <div class="kv-list__row">
                        <span class="kv-list__key">Subject</span>
                        <span class="kv-list__val" data-email-preview-subject><?= h($mail['subject']) ?></span>
                    </div>
                </div>
                <iframe class="email-preview" title="<?= h((string) $email['label']) ?>, as it is sent" sandbox="allow-same-origin"
                        srcdoc="<?= h($preview) ?>" data-email-preview-frame></iframe>
            </div>
        </div>
    </div>

    <form method="post" action="<?= h(Url::admin('settings/email/' . $key . '/test')) ?>" data-email-test-form>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Send a test', 'email-test') ?>
                    <div class="field">
                        <label class="label" for="f-email-test-to">Send to</label>
                        <div class="input-row input-row--fit">
                            <input class="input" type="email" id="f-email-test-to" name="test_to" required
                                   value="<?= h((string) ($note['to'] ?? ($user['email'] ?? ''))) ?>" autocomplete="email">
                            <button type="submit" class="btn"><?= icon('paper-plane', 'icon icon--sm') ?>Send test</button>
                        </div>
                    </div>
                    <p class="form-help">
                        This email with its saved wording and the sample values above, its subject starting [Test], through
                        <?= h(\Cms\Mail\Mailer::transportName()) ?>. Save a change before testing it. It goes even while Do not send is on.
                    </p>
                </div>
            </div>
        </div>
    </form>

</div>
<?php // PUT BACK, its own form outside the page's cards (`.page > form + form`
      // would draw it as a gap), sent by the button in the wording's actions. ?>
<?php if ($edited): ?>
    <form method="post" action="<?= h(Url::admin('settings/email/' . $key)) ?>" id="email-reset" hidden
          data-confirm="Put back the CMS's wording?"
          data-confirm-detail="This email's own subject, heading, opening and closing are removed."
          data-confirm-verb="Put back">
        <?= Csrf::field() ?>
        <input type="hidden" name="do" value="reset">
    </form>
<?php endif; ?>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/email-preview.js')) ?>"></script>
