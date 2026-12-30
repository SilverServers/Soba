<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;

/**
 * SETTINGS → EMAIL.
 *
 * A FRAGMENT — the controller owns `ob_start()` and `layout.php`.
 *
 * ── WHAT ACTUALLY READS THESE ───────────────────────────────────────────────
 * One reader, `Mail\Mailer`, for every message the site sends: host, port,
 * encryption, username and password (`Mail\Smtp`). A blank host is not a
 * broken configuration, it is the switch that leaves PHPMailer on PHP's own
 * `mail()`, and the hint below says so.
 *
 * ── THE PASSWORD FIELD IS BLANK ON PURPOSE, AND SAYS SO ─────────────────────
 * `handleEmail()` only writes `smtp_password` when the posted value is
 * non-empty, precisely so a blank means "keep it". Rendering the stored password
 * into a `value=""` would put a live credential in the page source of every
 * settings visit — and this file is served over the dev gate to anyone with the
 * preview login. Blank, with the behaviour stated, is the only safe pairing:
 * without the sentence, a blank box looks like the password was lost. It is
 * kept encrypted; one that no longer opens is asked for again at the top.
 *
 * ── UNLESS config.php SENDS MAIL THROUGH BREVO ──────────────────────────────
 * Then every message goes through Brevo's API (`Mail\Brevo`), the sending
 * server's fields do not apply and are not drawn, and the screen says so. The
 * key is config.php's alone: nothing here shows or takes it.
 *
 * ── OR THROUGH MICROSOFT 365 ────────────────────────────────────────────────
 * The same: the screen names the mailbox it is sent from, or what config.php
 * leaves out (`Mail\Microsoft`), and never the app's secret.
 *
 * ── OR NAMES THE SMTP SERVER ITSELF ─────────────────────────────────────────
 * config.php's `smtp`: the screen names the server and who it signs in as, and
 * draws no boxes for either. The password is in that file alone.
 *
 * ── OR KEEPS IT IN THE MAIL LOG ─────────────────────────────────────────────
 * `'mail_transport' => 'log'`: nothing is sent, every message is written to
 * admin/logs/mail.log (`Mail\MailLog`), and the screen says that in the
 * sending server's place, as it does for Brevo.
 *
 * ── AND A TEST EMAIL ─────────────────────────────────────────────────────────
 * A card of its own under the settings, its own form (forms do not nest):
 * one message to the address typed, through the saved settings
 * (`SettingsController::handleEmailTest()`). What came of it shows at the top,
 * once: sent, or the transport's reason it was not.
 *
 * @var array<string, string|null> $options  EMAIL_KEYS, defaults applied
 * @var array<string, mixed>|null  $tested   the last test email's result, once
 * @var bool                       $saved
 * @var list<string>               $errors
 * @var array<string, mixed>       $user
 */

$opt = static fn (string $k, string $fallback = ''): string
    => (string) ($options[$k] ?? $fallback);

$hasPassword = $opt(\Cms\Mail\Smtp::PASSWORD_KEY) !== '';
$encryption  = $opt('smtp_encryption', 'tls');
$transport   = \Cms\Mail\Mailer::transport();
$smtp        = $transport === 'smtp' ? \Cms\Mail\Mailer::smtp() : null;
$tested      = $tested ?? null;
?>
<div class="page">

    <a class="page__back" href="<?= h(Url::admin('settings')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Settings
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Email</h1>
            <?php if (\Cms\Mail\Mailer::paused()): ?>
                <p class="page__subtitle" data-mail-paused>Sending is paused: nothing leaves the site, and the email log says what was held.</p>
            <?php endif; ?>
        </div>
        <div class="page__header-actions">
            <a class="btn" href="<?= h(Url::admin('tools/email-log')) ?>" data-mail-log-link><?= icon('list-ol', 'icon icon--sm') ?>Email log</a>
        </div>
    </div>

    <?php if ($saved && $errors === []): ?>
        <div class="flashes">
            <div class="flash flash--success">Settings saved.</div>
        </div>
    <?php endif; ?>

    <?php if ($tested !== null && !empty($tested['ok'])): ?>
        <div class="flashes">
            <div class="flash flash--success" data-email-test="sent">
                The test email to <?= h((string) $tested['to']) ?> went to <?= h((string) $tested['how']) ?>.
                <?= h(match (\Cms\Mail\Mailer::transport()) {
                    'log'       => 'Nothing left the server: config.php keeps mail in that file instead of sending it.',
                    'brevo'     => 'If it does not arrive within a few minutes, the site did its part: look in Brevo\'s log of sent email.',
                    'microsoft' => 'If it does not arrive within a few minutes, the site did its part: look in the mailbox\'s Sent Items.',
                    'smtp'      => 'If it does not arrive within a few minutes, the site did its part: look in the mail provider\'s log.',
                    default     => 'If it does not arrive within a few minutes, the site did its part: ask the host why the server\'s mail did not deliver it.',
                }) ?>
            </div>
        </div>
    <?php elseif ($tested !== null): ?>
        <div class="alert alert--danger" data-email-test="failed">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">The test email<?= (string) $tested['to'] !== '' ? ' to ' . h((string) $tested['to']) : '' ?> could not be sent</p>
                <p class="alert__text">Through <?= h((string) $tested['how']) ?>: <?= h((string) $tested['why']) ?></p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert--danger">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">
                    <?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?>
                </p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($smtp !== null && $smtp->passwordLost()): ?>
        <div class="alert alert--danger" data-smtp-lost>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">Type the SMTP password again</p>
                <p class="alert__text">The saved one was encrypted with another <code>app_secret</code> than config.php has now, so it no longer opens and no email is being sent.</p>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= h(Url::admin('settings/email')) ?>">
        <?= Csrf::field() ?>

        <div class="form-main">
            <div class="form-card">

                <?php // THE PAUSE, its box the switch: on a copy being tried, or while
                      // something is put right, nothing leaves (`Mailer::paused()`). ?>
                <div class="form-card__section" data-mail-pause>
                    <?= panel_title('Sending', 'mail-sending') ?>
                    <label class="check-list__row check-list__row--stacked" for="f-mail-paused">
                        <input type="checkbox" id="f-mail-paused" name="mail_paused" value="1"<?= $opt(\Cms\Mail\Mailer::PAUSE_KEY) === '1' ? ' checked' : '' ?>>
                        <span class="check-list__body">
                            <span class="check-list__name">Do not send</span>
                            <span class="check-list__note">Nothing leaves the site: each email is held, and the email log says so. Sign-in links and codes are held too; a test email still goes.</span>
                        </span>
                    </label>
                </div>

                <div class="form-card__section">
                    <?= panel_title('Sender', 'sender') ?>

                    <div class="field">
                        <label class="label" for="f-from-email">From address</label>
                        <input class="input" type="email" id="f-from-email"
                               name="smtp_from_email" value="<?= h($opt('smtp_from_email')) ?>">
                        <?php // WHAT A BLANK MEANS, AS `Mailer::send()` DOES IT. This
                              // said "the server's default sender" while the mail
                              // went out with an empty From header. ?>
                        <?php $defaultFrom = \Cms\Mail\Mailer::defaultFrom(); ?>
                        <p class="form-help">
                            Who form notifications appear to come from.
                            <?php if ($defaultFrom !== ''): ?>
                                Left blank, mail comes from <code><?= h($defaultFrom) ?></code>, <?= $transport === 'microsoft' ? 'the Microsoft 365 mailbox' : "at the site's own domain" ?>.
                            <?php else: ?>
                                Left blank, mail goes out with no sender address, which many mail servers refuse.
                            <?php endif; ?>
                        </p>
                    </div>

                    <div class="field">
                        <label class="label" for="f-from-name">From name</label>
                        <input class="input" type="text" id="f-from-name"
                               name="smtp_from_name" value="<?= h($opt('smtp_from_name')) ?>">
                    </div>
                </div>

                <?php if ($transport === 'log'): ?>
                <div class="form-card__section" data-mail-transport="log">
                    <?= panel_title('Sending server', 'sending-server') ?>
                    <p class="form-help">
                        Nothing is sent. config.php keeps every message this site would send in
                        <code>admin/logs/<?= h(\Cms\Mail\MailLog::FILE) ?></code> instead, as it would have gone out.
                    </p>
                </div>
                <?php elseif ($transport === 'brevo'): ?>
                <div class="form-card__section" data-mail-transport="brevo">
                    <?= panel_title('Sending server', 'sending-server') ?>
                    <p class="form-help">
                        Mail goes through Brevo, set in config.php: every message this site sends, from the
                        From address above, which Brevo must know as one of the account's senders.
                    </p>
                    <?php if (!\Cms\Mail\Mailer::brevoHasKey()): ?>
                        <p class="form-help">
                            config.php gives no <code>brevo_api_key</code>, so no mail can be sent until it does.
                        </p>
                    <?php endif; ?>
                </div>
                <?php elseif ($transport === 'microsoft'): ?>
                <?php $microsoft = \Cms\Mail\Mailer::microsoft(); ?>
                <div class="form-card__section" data-mail-transport="microsoft">
                    <?= panel_title('Sending server', 'sending-server') ?>
                    <?php if ($microsoft->problem() !== ''): ?>
                        <p class="form-help"><?= h($microsoft->problem()) ?>.</p>
                    <?php else: ?>
                        <p class="form-help">
                            Mail goes through Microsoft 365, set in config.php: every message this site sends, from the
                            mailbox <?= h($microsoft->mailbox()) ?>, which keeps each in its Sent Items. For a From address
                            above that is not that mailbox's own, Exchange has to let it send as that address.
                        </p>
                    <?php endif; ?>
                </div>
                <?php elseif (!\Cms\Mail\Mailer::serverIsTyped()): ?>
                <div class="form-card__section" data-mail-transport="smtp">
                    <?= panel_title('Sending server', 'sending-server') ?>
                    <?php if ((string) $smtp?->problem() !== ''): ?>
                        <p class="form-help">
                            config.php's <code>smtp</code> names no host, so no mail can be sent until it does.
                        </p>
                    <?php else: ?>
                        <p class="form-help">
                            Mail goes through <?= h($smtp->host) ?><?= $smtp->username !== '' ? ', signed in as ' . h($smtp->username) : '' ?>:
                            every message this site sends, from the From address above. The server and its password are
                            set in config.php, and neither is kept in the database or its backups.
                        </p>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="form-card__section">
                    <?= panel_title('Sending server', 'sending-server') ?>

                    <div class="field">
                        <label class="label" for="f-smtp-host">SMTP host</label>
                        <input class="input" type="text" id="f-smtp-host" name="smtp_host"
                               value="<?= h($opt('smtp_host')) ?>" spellcheck="false"
                               autocomplete="off">
                        <?php // THE SWITCH, STATED AS ONE. This is the field that
                              // decides whether SMTP is used at all (`Mail\Smtp`),
                              // and nothing about an empty text box says so. ?>
                        <p class="form-help">
                            Leave blank to send through the server's own mail
                            program. Fill it in to send through a mail provider
                            instead, and complete the three fields below.
                        </p>
                    </div>

                    <div class="form-grid form-grid--2">
                        <div class="field">
                            <label class="label" for="f-smtp-port">Port</label>
                            <input class="input" type="text" id="f-smtp-port" name="smtp_port"
                                   value="<?= h($opt('smtp_port', '587')) ?>"
                                   inputmode="numeric" autocomplete="off">
                        </div>

                        <div class="field">
                            <label class="label" for="f-smtp-encryption">Encryption</label>
                            <select class="select" id="f-smtp-encryption" name="smtp_encryption">
                                <?php // EXACTLY THE THREE VALUES handleEmail()
                                      // ACCEPTS — '', 'tls', 'ssl'. A fourth option
                                      // here would silently become 'tls' on save. ?>
                                <option value="tls"<?= $encryption === 'tls' ? ' selected' : '' ?>>STARTTLS (usually port 587)</option>
                                <option value="ssl"<?= $encryption === 'ssl' ? ' selected' : '' ?>>SSL/TLS (usually port 465)</option>
                                <option value=""<?= $encryption === '' ? ' selected' : '' ?>>None</option>
                            </select>
                        </div>
                    </div>

                    <div class="field">
                        <label class="label" for="f-smtp-username">Username</label>
                        <input class="input" type="text" id="f-smtp-username"
                               name="smtp_username" value="<?= h($opt('smtp_username')) ?>"
                               spellcheck="false" autocomplete="off">
                    </div>

                    <div class="field">
                        <label class="label" for="f-smtp-password">Password</label>
                        <input class="input" type="password" id="f-smtp-password"
                               name="smtp_password" value="" autocomplete="new-password">
                        <p class="form-help">
                            <?php // THE THREE STATES ARE DIFFERENT FACTS. "Leave blank
                                  // to keep it" is meaningless when there is nothing
                                  // to keep, or when what is kept no longer opens,
                                  // and an empty box with no explanation reads as a
                                  // lost password when there is one. ?>
                            <?php if ($smtp?->passwordLost()): ?>
                                The saved one no longer opens, so type it again.
                            <?php elseif ($hasPassword): ?>
                                A password is saved<?= \Cms\Security\Sealed::isSealed($opt(\Cms\Mail\Smtp::PASSWORD_KEY)) ? ', encrypted' : '' ?>.
                                Leave this blank to keep it, or type a new one to replace it.
                            <?php else: ?>
                                No password is saved yet.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <?php endif; ?>

                <?php // A TEST (`Forms\Notify::testInbox()`), for every form
                      // that names none of its own. ?>
                <div class="form-card__section">
                    <?= panel_title('Test submissions', 'test-submissions') ?>
                    <div class="form-grid form-grid--2">
                        <div class="field">
                            <label class="label" for="f-test-address">Test address</label>
                            <input class="input" type="email" id="f-test-address" name="forms_test_address"
                                   value="<?= h($opt('forms_test_address')) ?>" autocomplete="off">
                        </div>
                        <div class="field">
                            <label class="label" for="f-test-inbox">Test inbox</label>
                            <input class="input" type="email" id="f-test-inbox" name="forms_test_inbox"
                                   value="<?= h($opt('forms_test_inbox')) ?>" autocomplete="off">
                        </div>
                    </div>
                    <p class="form-help">
                        A submission whose reply-to field holds the test address is a test: it is handled as a real
                        one, its email goes to the test inbox alone, and the submissions list marks it. A form can
                        name its own, under Notifications.
                    </p>
                </div>

                <div class="form-card__section form-actions">
                    <a class="link link--xs" href="<?= h(Url::admin('settings')) ?>">Cancel</a>
                    <div class="form-actions__spacer"></div>
                    <button type="submit" class="btn btn--primary">Save changes</button>
                </div>

            </div>
        </div>
    </form>

    <?php // SEND A TEST EMAIL: its own form, after the settings one. ?>
    <form method="post" action="<?= h(Url::admin('settings/email/test')) ?>" data-email-test-form>
        <?= Csrf::field() ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Send a test email', 'test-email') ?>
                    <div class="field">
                        <label class="label" for="f-test-to">Send to</label>
                        <?php // THE ADDRESS AND SEND, ON ONE ROW: the one thing to
                              // do with the address, beside it. ?>
                        <div class="input-row input-row--fit">
                            <input class="input" type="email" id="f-test-to" name="test_to" required
                                   value="<?= h((string) ($tested['to'] ?? ($user['email'] ?? ''))) ?>" autocomplete="email">
                            <button type="submit" class="btn">Send test email</button>
                        </div>
                    </div>
                    <p class="form-help">
                        One message, through <?= h(\Cms\Mail\Mailer::transportName()) ?>, as the settings above are saved:
                        save a change before testing it. If it arrives, form notifications and order emails go out the same way.
                    </p>
                </div>
            </div>
        </div>
    </form>

    <?php // WHAT EACH EMAIL SAYS (`Mail\Emails`): the emails customers and
          // members get, a section for each group the site has, each email
          // worded, previewed and tested on its own screen. A list is the
          // rest of its section (`--bleed`). ?>
    <?php $emailGroups = \Cms\Mail\Emails::shown(); ?>
    <?php if ($emailGroups !== []): ?>
        <div class="form-main" data-emails>
            <div class="form-card">
                <?php foreach ($emailGroups as $group => $keys): ?>
                    <div class="form-card__section" data-emails-group="<?= h($group) ?>">
                        <?= panel_title(\Cms\Mail\Emails::GROUPS[$group], 'emails-' . $group) ?>
                        <div class="list list--bleed entry-list">
                            <?php foreach ($keys as $key): ?>
                                <?php $mail = \Cms\Mail\Emails::LIST[$key]; ?>
                                <div class="list__row" data-email-row="<?= h($key) ?>">
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h(Url::admin('settings/email/' . $key)) ?>"><?= h((string) $mail['label']) ?></a>
                                        <div class="list__row-sub"><?= h((string) $mail['when']) ?></div>
                                    </div>
                                    <div class="list__row-meta">
                                        <?php if (\Cms\Mail\Emails::edited($key)): ?><span data-email-edited>Your wording</span><?php endif; ?>
                                        <?php if (\Cms\Mail\Emails::isOff($key)): ?><span data-email-off>Off</span><?php endif; ?>
                                    </div>
                                    <div class="list__row-actions"></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

</div>
