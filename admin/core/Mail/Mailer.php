<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Models\Option;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * THE ONE PLACE THAT SENDS MAIL.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────
 * Forms and orders both send mail. With a transport each, Settings → Email
 * would configure one of them and silently not the other, and nobody would find
 * out until a shop's confirmations stopped arriving.
 *
 * It owns the TRANSPORT and nothing else. Each caller composes its own subject
 * and body, because a form notification and an order confirmation have nothing
 * in common but the envelope. One mechanism means one transport, not two
 * different messages pretending to be one.
 *
 * ── AN EMPTY SMTP HOST IS THE SWITCH, NOT A MISCONFIGURATION ────────────────
 * Blank means "use the server's own mail program", which is what PHPMailer does
 * when `isSMTP()` is never called, and what the Settings → Email hint says. The
 * SMTP server and its login are Settings → Email's, or config.php's when it
 * names them (`Mail\Smtp`).
 *
 * ── UNLESS config.php SENDS IT THROUGH BREVO ────────────────────────────────
 * `'mail_transport' => 'brevo'` with its `brevo_api_key` sends every message
 * through Brevo's API instead (`Mail\Brevo`), and the SMTP settings do not
 * apply. The sender is still Settings → Email's.
 *
 * ── OR THROUGH MICROSOFT 365 ────────────────────────────────────────────────
 * `'mail_transport' => 'microsoft'` with its `microsoft` block sends every
 * message from one Microsoft 365 mailbox (`Mail\Microsoft`), signed in as an
 * app rather than with the mailbox's password. The SMTP settings do not apply;
 * the sender is Settings → Email's, or the mailbox when it names none.
 *
 * ── OR KEEPS IT IN A LOG ────────────────────────────────────────────────────
 * `'mail_transport' => 'log'` sends nothing: every message, composed raw ones
 * included, is written to admin/logs/mail.log (`Mail\MailLog`), for a staging
 * copy or a development install. The SMTP settings do not apply there either.
 *
 * ── EVERY MESSAGE IS LOGGED, AND CAN BE HELD ────────────────────────────────
 * What came of each message handed to it with an address goes in the email
 * log (`Sent`, Tools → Email log); and while Settings → Email's Do not send is
 * ticked, nothing leaves: each message is held and logged as held, a test
 * email excepted.
 *
 * ── AND IT NEVER THROWS ─────────────────────────────────────────────────────
 * `send()` returns false and logs. A mail server that is down must not take the
 * order with it: the money and the customer's address are already committed by
 * the time anything is sent, and an exception here would show the buyer a 500
 * for an order that was placed successfully — they would order again.
 *
 * The RETURN VALUE is the point of it being a bool rather than void. The form
 * path has nowhere to put a failure and swallows it; the order path writes
 * "the confirmation could not be sent" into the order's own notes, so the owner
 * finds out on the screen they already read rather than in a log they do not.
 */
final class Mailer
{
    /** Why the last message was not sent; '' after one that was. */
    private static string $lastError = '';

    /** How the last message went, whether it did, and its own id: `lastResult()`. */
    private static string $lastVia = '';
    private static bool $lastSent = false;
    private static string $lastId = '';

    /**
     * WHY THE LAST MESSAGE WAS NOT SENT, in words a screen can show (Settings
     * → Email's test, a submission sent again): the transport's own reason —
     * Brevo's or Microsoft's status and what it answered, the SMTP server's
     * refusal — never a key or a password. '' when the last one went.
     */
    public static function lastError(): string
    {
        return self::$lastError;
    }

    /**
     * WHAT HAPPENED TO THE LAST MESSAGE, for a record a screen can show (a
     * form submission's emails): the way it went (brevo, microsoft, smtp,
     * server or log, as `transport()` names them; '' when it went nowhere),
     * whether it was sent (or kept, in the log), the id its transport gave it
     * (Brevo's messageId, the Message-ID the mail program sent it under; ''
     * where there is none, as from Microsoft 365) and why it was not
     * (`lastError()`).
     *
     * @return array{transport: string, sent: bool, id: string, error: string}
     */
    public static function lastResult(): array
    {
        return ['transport' => self::$lastVia, 'sent' => self::$lastSent, 'id' => self::$lastId, 'error' => self::$lastError];
    }

    /**
     * No message yet, as far as `lastResult()` says: for a caller about to ask
     * something else to send, which may send nothing at all (a form with no
     * address to send to), so that what it reads after is that one's result.
     */
    public static function clearResult(): void
    {
        self::$lastError = '';
        self::went('', false);
    }

    /** The last message went (or not) this way, under this id: `lastResult()`'s. */
    private static function went(string $via, bool $sent, string $id = ''): bool
    {
        self::$lastVia  = $via;
        self::$lastSent = $sent;
        self::$lastId   = $sent ? mb_substr(trim($id), 0, 255) : '';
        if ($via !== '') {
            self::keepLast($via, $sent);
        }

        return $sent;
    }

    /**
     * THE LAST MESSAGE, KEPT FOR SYSTEM HEALTH, past the request that sent it
     * (`lastSent()`): when, which way, whether it went and why not. In a file
     * beside the mail log, not in the database: a message is most often sent
     * by a form's own POST, and a write to the database there would read as
     * that form's change (`Security\Audit`).
     */
    public const LAST_FILE = 'mail-last.json';

    private static function keepLast(string $via, bool $sent): void
    {
        if (!defined('ROOT_PATH')) {
            return;
        }
        $dir = ROOT_PATH . '/logs';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        @file_put_contents($dir . '/' . self::LAST_FILE, json_encode(
            ['at' => time(), 'via' => $via, 'sent' => $sent, 'error' => $sent ? '' : mb_substr(self::$lastError, 0, 500)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
    }

    /**
     * How the last message this site sent went, as `went()` kept it: null
     * before one was kept.
     *
     * @return array{at: int, via: string, sent: bool, error: string}|null
     */
    public static function lastSent(): ?array
    {
        $raw = defined('ROOT_PATH') ? @file_get_contents(ROOT_PATH . '/logs/' . self::LAST_FILE) : false;
        $row = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($row) || !is_int($row['at'] ?? null)) {
            return null;
        }

        return ['at' => $row['at'], 'via' => (string) ($row['via'] ?? ''), 'sent' => ($row['sent'] ?? false) === true, 'error' => (string) ($row['error'] ?? '')];
    }

    /** Settings → Email's Do not send: while it is ticked, every message is held. */
    public const PAUSE_KEY = 'mail_paused';

    /** What `lastError()` says of a message held while sending is paused. */
    public const HELD = 'sending is paused: Settings → Email, Do not send';

    /** Whether sending is paused (Settings → Email, Do not send). */
    public static function paused(): bool
    {
        return (string) Option::get(self::PAUSE_KEY, '') === '1';
    }

    /**
     * Send one message, and write in the email log what came of it (`Sent`).
     *
     * WHILE SENDING IS PAUSED nothing leaves: the message is held, the log says
     * so, and the caller hears it was not sent (`HELD`). Only a test email
     * (`test`) still goes, so the settings can be tried with the pause on.
     *
     * @param list<string>         $to      addresses; invalid ones are skipped
     * @param array{reply_to?: string, reply_to_name?: string, from_email?: string, from_name?: string, to_names?: array<string, string>, test?: bool, log_subject?: string, attachments?: list<array{name: string, bytes: string, type: string}>, headers?: array<string, string>} $opts
     *        `to_names`: a recipient's name, by its address; `test`: Settings →
     *        Email's test, which the pause lets through; `log_subject`: the
     *        subject the log writes, for one that carries a sign-in code;
     *        `attachments`: files sent with it, each its name, bytes and type
     *        (a rental's signed copies, `Rentals\RentalMail`); `headers`: headers
     *        of its own beside the usual ones (`headers()`), a support ticket's
     *        threading (`Tickets\TicketMail`)
     * @return bool false when nothing was sent, for any reason
     */
    public static function send(array $to, string $subject, string $body, array $opts = []): bool
    {
        $logged = (string) ($opts['log_subject'] ?? $subject);
        if (self::paused() && empty($opts['test'])) {
            return self::hold($to, $logged);
        }
        $sent = self::transmit($to, $subject, $body, $opts);
        self::logged($to, $logged, $sent);

        return $sent;
    }

    /** A message held while sending is paused, said in the log. @param list<string> $to */
    private static function hold(array $to, string $subject): bool
    {
        $recipients = self::valid($to);
        self::$lastError = $recipients === [] ? 'there is no address to send it to' : self::HELD;
        self::went('', false);
        if ($recipients !== []) {
            Sent::record($recipients, $subject, 'held', '', self::HELD);
        }

        return false;
    }

    /**
     * What came of a message, in the log: one with no address to send to
     * was never tried, and is not written.
     *
     * @param list<string> $to
     */
    private static function logged(array $to, string $subject, bool $sent): void
    {
        $recipients = self::valid($to);
        if ($recipients === []) {
            return;
        }
        Sent::record($recipients, $subject, $sent ? (self::$lastVia === 'log' ? 'kept' : 'sent') : 'failed', self::$lastVia, $sent ? '' : self::$lastError);
    }

    /** @param list<string> $to @return list<string> the addresses a message can go to */
    private static function valid(array $to): array
    {
        return array_values(array_filter(array_map(static fn ($a): string => trim((string) $a), $to),
            static fn (string $a): bool => $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false));
    }

    /**
     * @param list<string>         $to
     * @param array<string, mixed> $opts
     */
    private static function transmit(array $to, string $subject, string $body, array $opts = []): bool
    {
        self::$lastError = '';
        self::went('', false);
        $recipients = [];
        foreach ($to as $address) {
            $address = trim((string) $address);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = $address;
            }
        }

        // NO VALID RECIPIENT IS NOT AN ERROR TO LOG LOUDLY. A form with no
        // notification address configured is a perfectly ordinary form, and a
        // shop with no admin address set has simply not set one. Returning
        // false lets the caller decide whether that matters.
        if ($recipients === []) {
            self::$lastError = 'there is no address to send it to';
            return false;
        }
        $toNames = is_array($opts['to_names'] ?? null) ? $opts['to_names'] : [];

        $log = self::log();
        if ($log !== null) {
            return self::sendLog($log, $recipients, $toNames, $subject, $body, $opts);
        }
        $brevo = Brevo::fromConfig(self::config());
        if ($brevo !== null) {
            return self::sendBrevo($brevo, $recipients, $toNames, $subject, $body, $opts);
        }
        $microsoft = self::microsoft();
        if ($microsoft !== null) {
            return self::sendMicrosoft($microsoft, $recipients, $toNames, $subject, $body, $opts);
        }

        $smtp = self::smtp();
        if ($smtp !== null && $smtp->problem() !== '') {
            self::$lastError = $smtp->problem();
            error_log('CMS mail error: ' . self::$lastError);

            return self::went('smtp', false);
        }
        $via  = $smtp !== null ? 'smtp' : 'server';
        $mail = new PHPMailer(true);

        try {
            if ($smtp !== null) {
                $smtp->carry($mail);
                self::settleAfter();
            }
            self::compose($mail, $recipients, $toNames, $subject, $body, $opts);
            $mail->send();

            return self::went($via, true, $mail->getLastMessageID());
        } catch (PHPMailerException $e) {
            error_log('CMS mail error: ' . $e->getMessage());
            self::$lastError = trim($e->getMessage()) !== '' ? trim($e->getMessage()) : 'the mail program gave no reason';

            return self::went($via, false);
        }
    }

    /**
     * The whole message (`send()`'s, already checked): who it is from and to,
     * its headers, its two parts and its files.
     *
     * @param list<string>          $recipients
     * @param array<string, string> $toNames
     * @param array<string, mixed>  $opts
     * @throws PHPMailerException
     */
    private static function compose(PHPMailer $mail, array $recipients, array $toNames, string $subject, string $body, array $opts): void
    {
        $fromEmail = trim((string) ($opts['from_email'] ?? Option::get('smtp_from_email', '')));
        $fromName  = trim((string) ($opts['from_name']  ?? (Option::get('smtp_from_name', '') ?: \Cms\SEO\Head::globalTokens()['site_name'])));
        if ($fromEmail !== '') {
            $mail->setFrom($fromEmail, $fromName);
            // THE ENVELOPE FOLLOWS THE FROM:
            // a relay that authenticates the sender checks the envelope,
            // and the server's default — the web user at the host — is
            // refused.
            $mail->Sender = $fromEmail;
        } elseif (($fallback = self::defaultFrom()) !== '') {
            // NOBODY NAMED IN SETTINGS → EMAIL: `defaultFrom()`, never an
            // empty From header. The envelope stays the server's — nobody
            // chose an address to vouch for.
            $mail->setFrom($fallback, $fromName, false);
        }

        foreach ($recipients as $address) {
            $mail->addAddress($address, trim((string) ($toNames[$address] ?? '')));
        }

        $replyTo = trim((string) ($opts['reply_to'] ?? ''));
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            // Under the sender's name, so a reply is addressed to a person.
            $mail->addReplyTo($replyTo, trim((string) ($opts['reply_to_name'] ?? '')));
        }
        foreach (self::headers($opts) as $name => $value) {
            if (strcasecmp($name, 'Message-ID') === 0) {
                $mail->MessageID = $value;
            } else {
                $mail->addCustomHeader($name, $value);
            }
        }

        $mail->Subject = $subject;
        // AS HTML IN THE SITE'S LAYOUT, THE TEXT BESIDE IT (`Layout`): a
        // mail program shows the part it can, and the plain-text part is
        // the message exactly as its sender wrote it, under its heading
        // when it has one (`Mail\Emails`).
        $heading = (string) ($opts['heading'] ?? '');
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Body    = Layout::html($subject, $body, $heading);
        $mail->AltBody = Layout::text($body, $heading);
        foreach (self::files($opts) as $file) {
            $mail->addStringAttachment($file['bytes'], $file['name'], PHPMailer::ENCODING_BASE64, $file['type']);
        }
    }

    /**
     * The same message through Microsoft 365: composed whole, and handed over
     * as it is.
     *
     * @param list<string>          $recipients
     * @param array<string, string> $toNames
     * @param array<string, mixed>  $opts
     */
    private static function sendMicrosoft(Microsoft $microsoft, array $recipients, array $toNames, string $subject, string $body, array $opts): bool
    {
        try {
            $mail = new PHPMailer(true);
            // AS FOR A MAIL SERVER: every header is in the message, and its
            // lines end as mail's do. `preSend()` only writes it; no server is
            // opened.
            $mail->isSMTP();
            self::compose($mail, $recipients, $toNames, $subject, $body, $opts);
            $mail->preSend();
            $sent = $microsoft->send($mail->getSentMIMEMessage());
            self::$lastError = $sent ? '' : $microsoft->error();
        } catch (PHPMailerException $e) {
            $sent = false;
            self::$lastError = trim($e->getMessage()) !== '' ? trim($e->getMessage()) : 'the message could not be written';
            error_log('CMS mail error: ' . self::$lastError);
        }

        return self::went('microsoft', $sent);
    }

    /**
     * The same message through Brevo (`send()`'s, already checked): from
     * Settings → Email's sender, or the site's own `noreply@` when it names
     * none, as the server's mail goes.
     *
     * @param list<string>          $recipients
     * @param array<string, string> $toNames
     * @param array<string, mixed>  $opts
     */
    private static function sendBrevo(Brevo $brevo, array $recipients, array $toNames, string $subject, string $body, array $opts): bool
    {
        $fromEmail = trim((string) ($opts['from_email'] ?? Option::get('smtp_from_email', '')));
        $fromEmail = $fromEmail !== '' ? $fromEmail : self::defaultFrom();
        if ($fromEmail === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            self::$lastError = 'mail goes through Brevo and there is no From address to send it from (Settings → Email)';
            error_log('CMS mail error: ' . self::$lastError);
            return self::went('brevo', false);
        }
        $fromName = trim((string) ($opts['from_name'] ?? (Option::get('smtp_from_name', '') ?: \Cms\SEO\Head::globalTokens()['site_name'])));

        $to = [];
        foreach ($recipients as $address) {
            $to[] = ['email' => $address, 'name' => trim((string) ($toNames[$address] ?? ''))];
        }
        $replyTo = trim((string) ($opts['reply_to'] ?? ''));
        $reply   = $replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)
            ? ['email' => $replyTo, 'name' => trim((string) ($opts['reply_to_name'] ?? ''))]
            : null;

        $heading = (string) ($opts['heading'] ?? '');
        // ONLY ITS OWN X- HEADERS: Brevo writes the message's id and threading
        // itself, and takes no standard header in their place.
        $own     = array_filter(self::headers($opts), static fn (string $name): bool => stripos($name, 'X-') === 0, ARRAY_FILTER_USE_KEY);
        $sent    = $brevo->send(['email' => $fromEmail, 'name' => $fromName], $to, $reply, $subject, Layout::text($body, $heading), Layout::html($subject, $body, $heading), self::files($opts), $own);
        self::$lastError = $sent ? '' : $brevo->error();

        return self::went('brevo', $sent, $brevo->messageId());
    }

    /**
     * The same message kept in the mail log (`send()`'s, already checked),
     * with the sender, recipients and Reply-To the server's own mail would
     * have given it.
     *
     * @param list<string>          $recipients
     * @param array<string, string> $toNames
     * @param array<string, mixed>  $opts
     */
    private static function sendLog(MailLog $log, array $recipients, array $toNames, string $subject, string $body, array $opts): bool
    {
        $fromEmail = trim((string) ($opts['from_email'] ?? Option::get('smtp_from_email', '')));
        $fromEmail = $fromEmail !== '' ? $fromEmail : self::defaultFrom();
        $fromName  = trim((string) ($opts['from_name'] ?? (Option::get('smtp_from_name', '') ?: \Cms\SEO\Head::globalTokens()['site_name'])));

        $headers = $fromEmail !== '' ? ['From: ' . MailLog::address($fromEmail, $fromName)] : [];
        $headers[] = 'To: ' . implode(', ', array_map(
            static fn (string $address): string => MailLog::address($address, trim((string) ($toNames[$address] ?? ''))), $recipients));
        $replyTo = trim((string) ($opts['reply_to'] ?? ''));
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: ' . MailLog::address($replyTo, trim((string) ($opts['reply_to_name'] ?? '')));
        }
        $headers[] = 'Subject: ' . trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $subject));
        foreach (self::headers($opts) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $headers[] = 'MIME-Version: 1.0';
        // BOTH PARTS, as a mail program is sent them: the text, then its HTML (`Layout`).
        $boundary  = 'part-' . bin2hex(random_bytes(8));
        $heading   = (string) ($opts['heading'] ?? '');
        $type      = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $mime = '--' . $boundary . "\n" . 'Content-Type: text/plain; charset=UTF-8' . "\n" . 'Content-Transfer-Encoding: 8bit' . "\n\n" . Layout::text($body, $heading) . "\n"
              . '--' . $boundary . "\n" . 'Content-Type: text/html; charset=UTF-8' . "\n" . 'Content-Transfer-Encoding: 8bit' . "\n\n" . Layout::html($subject, $body, $heading) . "\n"
              . '--' . $boundary . '--' . "\n";
        // AND ITS FILES, as the server's mail would carry them: the message and
        // each file one part of a multipart/mixed, the file's bytes in base64.
        $files = self::files($opts);
        if ($files !== []) {
            $outer = 'mixed-' . bin2hex(random_bytes(8));
            $mime  = '--' . $outer . "\n" . $type . "\n\n" . $mime;
            foreach ($files as $file) {
                $name  = str_replace(['"', "\r", "\n"], '', $file['name']);
                $mime .= '--' . $outer . "\n" . 'Content-Type: ' . $file['type'] . '; name="' . $name . '"' . "\n"
                       . 'Content-Disposition: attachment; filename="' . $name . '"' . "\n" . 'Content-Transfer-Encoding: base64' . "\n\n"
                       . chunk_split(base64_encode($file['bytes']), 76, "\n");
            }
            $mime .= '--' . $outer . '--' . "\n";
            $type  = 'Content-Type: multipart/mixed; boundary="' . $outer . '"';
        }
        $headers[] = $type;

        $kept = $log->write($fromEmail, $headers, $mime);
        self::$lastError = $kept ? '' : $log->error();

        return self::went('log', $kept);
    }

    /**
     * A message's own headers (`headers`): a name of letters, digits and
     * dashes, and a value on one line; anything else is left out, so no value
     * can start a header of its own.
     *
     * @param array<string, mixed> $opts
     * @return array<string, string>
     */
    private static function headers(array $opts): array
    {
        $out = [];
        foreach (is_array($opts['headers'] ?? null) ? $opts['headers'] : [] as $name => $value) {
            $name  = (string) $name;
            $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));
            if (preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $name) === 1 && $value !== '') {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /**
     * The files a message carries (`attachments`), each with a name, its bytes
     * and a type; one without bytes or a name is left out.
     *
     * @param array<string, mixed> $opts
     * @return list<array{name: string, bytes: string, type: string}>
     */
    private static function files(array $opts): array
    {
        $out = [];
        foreach (is_array($opts['attachments'] ?? null) ? $opts['attachments'] : [] as $file) {
            $name  = trim((string) ($file['name'] ?? ''));
            $bytes = (string) ($file['bytes'] ?? '');
            if ($name !== '' && $bytes !== '') {
                $type  = (string) ($file['type'] ?? '');
                $out[] = ['name' => $name, 'bytes' => $bytes,
                          'type' => preg_match('~^[a-z]+/[a-z0-9.+-]+$~', $type) === 1 ? $type : 'application/octet-stream'];
            }
        }

        return $out;
    }

    /** The mail log, when config.php keeps mail in one instead of sending it. */
    private static function log(): ?MailLog
    {
        return MailLog::fromConfig(self::config(), defined('ROOT_PATH') ? ROOT_PATH . '/logs' : '');
    }

    /** The SMTP server mail goes through, config.php's or Settings → Email's; null when neither names one. */
    public static function smtp(): ?Smtp
    {
        return Smtp::inUse(self::config());
    }

    /** The Microsoft 365 mailbox mail is sent from, when config.php sends it that way; null when it does not. */
    public static function microsoft(): ?Microsoft
    {
        return Microsoft::fromConfig(self::config());
    }

    /**
     * Whether the sending server is Settings → Email's to say: not when
     * config.php says where mail goes (`mail_transport`, `smtp`). The screen
     * then draws no boxes for one, and what is stored for them stays as it is.
     */
    public static function serverIsTyped(): bool
    {
        return in_array(self::transport(), ['smtp', 'server'], true) && Smtp::fromConfig(self::config()) === null;
    }

    /** A saved SMTP password put right (`Smtp::settle()`), by what config.php says now: what was done, or ''. */
    public static function settle(): string
    {
        return Smtp::settle(self::config());
    }

    /**
     * The same, once this request's page is done: a write to the database in
     * the middle of a form's own POST would read as that form's change
     * (`Security\Audit`).
     */
    private static function settleAfter(): void
    {
        static $asked = false;
        if (!$asked) {
            $asked = true;
            register_shutdown_function([self::class, 'settle']);
        }
    }

    /**
     * Why nothing can be sent the way mail goes now, whatever the message is;
     * '' when it can be tried.
     */
    public static function problem(): string
    {
        return match (self::transport()) {
            'brevo'     => self::brevoHasKey() ? '' : 'config.php names Brevo and gives it no API key, so nothing can be sent',
            'microsoft' => (string) self::microsoft()?->problem(),
            'smtp'      => (string) self::smtp()?->problem(),
            default     => '',
        };
    }

    /**
     * Where mail goes, for Settings → Email to say: 'log' when config.php
     * keeps it in the mail log, 'brevo' when it sends it through Brevo,
     * 'microsoft' when it sends it from a Microsoft 365 mailbox, 'smtp' when
     * config.php or Settings → Email names an SMTP server, and 'server' for
     * the server's own mail program.
     */
    public static function transport(): string
    {
        if (self::log() !== null) {
            return 'log';
        }
        if (Brevo::fromConfig(self::config()) !== null) {
            return 'brevo';
        }
        if (self::microsoft() !== null) {
            return 'microsoft';
        }
        return self::smtp() !== null ? 'smtp' : 'server';
    }

    /**
     * Where mail goes, in words: "the mail log (admin/logs/mail.log)",
     * "Brevo", "Microsoft 365", "the SMTP server mail.example.com", "the
     * server's own mail program".
     */
    public static function transportName(): string
    {
        return match (self::transport()) {
            'log'       => 'the mail log (admin/logs/' . MailLog::FILE . ')',
            'brevo'     => 'Brevo',
            'microsoft' => 'Microsoft 365',
            'smtp'      => (string) self::smtp()?->host !== '' ? 'the SMTP server ' . self::smtp()?->host : 'an SMTP server',
            default     => "the server's own mail program",
        };
    }

    /** Whether config.php gives Brevo a key, for Settings → Email to say. */
    public static function brevoHasKey(): bool
    {
        return Brevo::fromConfig(self::config())?->hasKey() ?? false;
    }

    /** config.php, read once; empty where there is none. @return array<string, mixed> */
    private static function config(): array
    {
        static $config = null;
        if ($config === null) {
            $read   = defined('ROOT_PATH') ? \Cms\Site\ConfigFile::read(ROOT_PATH . '/config/config.php') : null;
            $config = is_array($read) ? $read : [];
        }
        return $config;
    }

    /**
     * Send a message a site composed itself, exactly as written
     * (`Forms\Notify`): its own headers and
     * MIME body, through the server's own mail program, which is how a
     * site's own lead handler may already send. The SMTP settings do not apply.
     * With mail kept in the log, it is written there as composed instead; and
     * a site whose mail goes from its Microsoft 365 mailbox sends this from
     * there too, since what leaves any other way fails its domain's checks.
     *
     * The composer is the site's own trusted code, but the subject is still
     * refused if it holds a line break that is not header folding (CRLF and a
     * space or tab): that is what a header injection looks like.
     *
     * Held while sending is paused, and written in the email log, as `send()`'s are.
     *
     * @param list<string> $to  addresses; invalid ones are skipped
     */
    public static function sendRaw(array $to, string $subject, string $headers, string $body, string $envelopeFrom = ''): bool
    {
        $logged = (string) preg_replace('/\r\n[ \t]+/', ' ', $subject);
        if (self::paused()) {
            return self::hold($to, $logged);
        }
        $sent = self::transmitRaw($to, $subject, $headers, $body, $envelopeFrom);
        if (self::$lastError !== 'the site\'s composed subject has a line break in it') {
            self::logged($to, $logged, $sent);
        }

        return $sent;
    }

    /** @param list<string> $to */
    private static function transmitRaw(array $to, string $subject, string $headers, string $body, string $envelopeFrom): bool
    {
        self::$lastError = '';
        self::went('', false);
        $recipients = array_values(array_filter(array_map('trim', $to),
            static fn (string $a): bool => $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false));
        if ($recipients === []) {
            self::$lastError = 'there is no address to send it to';
            return false;
        }
        if (preg_match('/\r\n(?![ \t])|\r(?!\n)|(?<!\r)\n/', $subject) === 1) {
            self::$lastError = 'the site\'s composed subject has a line break in it';
            return false;
        }
        // AS mail() WOULD HAND IT ON: the recipients and subject, then the
        // composer's own headers, a folded one kept with the line it
        // continues.
        $lines = ['To: ' . implode(', ', $recipients), 'Subject: ' . (string) preg_replace('/\r\n[ \t]+/', ' ', $subject)];
        foreach (preg_split('/\r\n(?![ \t])|\r(?!\n)|(?<!\r)\n(?![ \t])/', trim($headers, "\r\n")) ?: [] as $line) {
            if (trim($line) !== '') {
                $lines[] = $line;
            }
        }
        $log = self::log();
        if ($log !== null) {
            $kept = $log->write(filter_var($envelopeFrom, FILTER_VALIDATE_EMAIL) !== false ? $envelopeFrom : '', $lines, $body);
            self::$lastError = $kept ? '' : $log->error();

            return self::went('log', $kept);
        }
        $microsoft = self::microsoft();
        if ($microsoft !== null) {
            // One that names no sender is from the mailbox.
            if (preg_grep('/^From:/i', $lines) === []) {
                $lines[] = 'From: ' . $microsoft->mailbox();
            }
            $sent = $microsoft->send(str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", implode("\n", $lines) . "\n\n" . $body)));
            self::$lastError = $sent ? '' : $microsoft->error();

            return self::went('microsoft', $sent);
        }
        $params = $envelopeFrom !== '' && filter_var($envelopeFrom, FILTER_VALIDATE_EMAIL) ? '-f' . $envelopeFrom : '';
        $sent   = @mail(implode(', ', $recipients), $subject, $body, $headers, $params);
        if (!$sent) {
            self::$lastError = 'the server\'s mail program refused the site\'s composed message';
            error_log('Mail error: the server\'s mail program refused a composed message');
        }

        // ITS ID IS THE ONE ITS COMPOSER WROTE, when it wrote one.
        return self::went('server', $sent, preg_match('/^Message-ID:[ \t]*(\S[^\r\n]*)/mi', $headers, $m) === 1 ? $m[1] : '');
    }

    /**
     * Who mail is from when Settings → Email names nobody: the Microsoft 365
     * mailbox where that is how mail goes, which may send as itself; or
     * noreply@ the site's own domain. Left empty, PHPMailer writes an empty
     * From header, which a receiving server refuses.
     * '' when the site has no domain to send from (an IP address, a bare host
     * name).
     *
     * A SENDER, NOT A RECIPIENT: nothing is sent to this address and replies
     * go to Reply-To, so it is not the guessed `admin@` `adminAddress()` will
     * not write to.
     */
    public static function defaultFrom(): string
    {
        $microsoft = self::microsoft();
        if ($microsoft !== null) {
            return filter_var($microsoft->mailbox(), FILTER_VALIDATE_EMAIL) !== false ? $microsoft->mailbox() : '';
        }
        $host = strtolower((string) parse_url(defined('BASE_URL') ? (string) BASE_URL : '', PHP_URL_HOST));
        $host = (string) preg_replace('/^www\./', '', $host);
        if ($host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return '';
        }
        $address = 'noreply@' . $host;

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : '';
    }

    /**
     * The address the shop writes to when it has something to report.
     *
     * Falls back through: an explicitly configured shop address, then the
     * sender address from Settings → Email, then nothing. NOT to a guessed
     * `admin@` — a bounced order notification is worse than a missing one,
     * because it looks like it was delivered.
     */
    public static function adminAddress(): string
    {
        foreach (['commerce_admin_email', 'smtp_from_email'] as $key) {
            $value = trim((string) Option::get($key, ''));
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return $value;
            }
        }

        return '';
    }
}
