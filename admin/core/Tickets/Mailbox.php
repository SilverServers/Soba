<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Database\Database;
use Cms\Models\Option;

/**
 * THE MAILBOX READER: customers' email replies, filed under their tickets.
 * Every ticket email names the mailbox (Tickets → Settings) to reply to, so a
 * reply lands there. This reads what arrived since the last run over IMAP
 * (`Imap`) and, for each message:
 *
 *   the site's own (its From address, or a ticket's X-Ticket header)   left alone
 *   an automatic reply, a bounce                                       left alone
 *   no ticket ([#number] in the subject, or one of a ticket's ids)     left alone
 *   from anyone but the ticket's own address                           left alone: a
 *       reply from the admin is written in the admin, and a From line can be forged
 *   the customer, on their ticket                                      filed: the new
 *       words (the email they answered cut away) and their files; the assignee, or the
 *       alert address while nobody has it, hears of it; the email is moved to the
 *       folder Settings names
 *
 * Run by `admin/bin/run-due.php`, by visits at most every five minutes, and by
 * Settings → "Check the mailbox now". One run at a time (a lock in the
 * database); the last message read is remembered by its UID.
 */
final class Mailbox
{
    /** A bigger email is left for a person. */
    private const MAX_BYTES = 25 * 1024 * 1024;

    /** How often visits read it, at most. */
    private const EVERY = 300;

    /** When visits next read it (a lease, so two visits never read at once). */
    private const DUE_KEY = 'tickets_mailbox_due';

    private const LOCK = 'cms_tickets_mailbox';

    /** On a visit: a read when one is due, after the visitor's page. Never throws. */
    public static function onVisit(): void
    {
        try {
            if (!Settings::mailboxReady()) {
                return;
            }
            $due = (string) (Option::get(self::DUE_KEY, '') ?? '');
            if ($due !== '' && $due > gmdate('Y-m-d H:i:s')) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        register_shutdown_function(static function () use ($due): void {
            try {
                $next  = gmdate('Y-m-d H:i:s', time() + self::EVERY);
                $claim = $due === ''
                    ? Database::getInstance()->prepare('INSERT IGNORE INTO options (option_key, option_value) VALUES (:k, :lease)')
                    : Database::getInstance()->prepare('UPDATE options SET option_value = :lease WHERE option_key = :k AND option_value = :was');
                $claim->execute($due === '' ? [':k' => self::DUE_KEY, ':lease' => $next] : [':lease' => $next, ':k' => self::DUE_KEY, ':was' => $due]);
                if ($claim->rowCount() !== 1) {
                    return;
                }
                if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_write_close();
                    }
                    fastcgi_finish_request();
                }
                self::run();
            } catch (\Throwable $e) {
                error_log('Tickets: the mailbox read on a visit stopped: ' . $e->getMessage());
            }
        });
    }

    /**
     * One run. $o overrides the settings (a test points it at a stand-in
     * server): address, password, host, port, tls (false: plain, for a server
     * on this machine only), folder.
     *
     * @return array{summary: string, failed: bool, filed: int, left: int, errors: list<string>, lines: list<string>}
     */
    public static function run(array $o = []): array
    {
        $report = ['summary' => '', 'failed' => false, 'filed' => 0, 'left' => 0, 'errors' => [], 'lines' => []];
        $db     = Database::getInstance();
        $locked = false;
        try {
            $address  = (string) ($o['address'] ?? Settings::get('mailbox'));
            $password = $o['password'] ?? Settings::mailboxPassword();
            $host     = (string) ($o['host'] ?? Settings::get('mailbox_host'));
            $port     = (int) ($o['port'] ?? Settings::get('mailbox_port'));
            $folder   = (string) ($o['folder'] ?? Settings::get('mailbox_folder'));
            $tls      = (bool) ($o['tls'] ?? true);
            if ($address === '' || $host === '') {
                throw new \RuntimeException('No mailbox is set up yet (Tickets → Settings).');
            }
            if ($password === null || $password === '') {
                throw new \RuntimeException(Settings::passwordLost()
                    ? 'The saved password no longer opens; type it again on Tickets → Settings.'
                    : 'No mailbox password is saved yet (Tickets → Settings).');
            }
            $q = $db->prepare('SELECT GET_LOCK(?, 0)');
            $q->execute([self::LOCK]);
            if ((int) $q->fetchColumn() !== 1) {
                return ['summary' => 'Another read has the mailbox open right now.'] + $report;
            }
            $locked = true;
            self::read($address, (string) $password, $host, $port, $tls, $folder, $report);
            $report['summary'] = ($report['filed'] === 1 ? 'Filed 1 reply.' : 'Filed ' . $report['filed'] . ' replies.')
                . ($report['left'] > 0 ? ' ' . $report['left'] . ($report['left'] === 1 ? ' other email was' : ' other emails were') . ' left where ' . ($report['left'] === 1 ? 'it was.' : 'they were.') : '')
                . ($report['errors'] !== [] ? ' ' . count($report['errors']) . ' could not be read.' : '');
        } catch (\Throwable $e) {
            $report['failed']  = true;
            $report['summary'] = $e->getMessage();
            error_log('Tickets: the mailbox could not be read: ' . $e->getMessage());
        } finally {
            if ($locked) {
                $db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK]);
            }
        }
        try {
            Settings::save(['mailbox_last' => (string) json_encode(['at' => gmdate('Y-m-d H:i:s'), 'summary' => $report['summary'], 'failed' => $report['failed']],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        } catch (\Throwable $e) {
            error_log('Tickets: the mailbox read could not be noted: ' . $e->getMessage());
        }
        return $report;
    }

    /** @param array{filed: int, left: int, errors: list<string>, lines: list<string>} $report */
    private static function read(string $address, string $password, string $host, int $port, bool $tls, string $folder, array &$report): void
    {
        $imap = new Imap($host, $port, $tls);
        try {
            $imap->login($address, $password);
            [$validity, $next] = $imap->select('INBOX');

            // Where the last run stopped, in this mailbox (a new UIDVALIDITY means the numbers restarted).
            $state = json_decode(Settings::get('mailbox_state'), true);
            $state = is_array($state) && ($state['mailbox'] ?? '') === strtolower($address) && (int) ($state['validity'] ?? 0) === $validity ? $state : null;
            $uids  = $state !== null
                ? $imap->search('UID ' . ((int) $state['last'] + 1) . ':*')
                : $imap->search('SINCE ' . gmdate('j-M-Y', time() - 2 * 86400));   // a first run reads two days back
            $uids  = array_values(array_filter($uids, static fn (int $u): bool => $state === null || $u > (int) $state['last']));
            $last  = $state !== null ? (int) $state['last'] : max(0, $next - 1);

            $made = false;
            foreach ($uids as $uid) {
                $last = max($last, $uid);
                if ($imap->size($uid) > self::MAX_BYTES) {
                    $report['left']++;
                    $report['lines'][] = 'UID ' . $uid . ': over ' . (self::MAX_BYTES >> 20) . ' MB, left alone';
                    continue;
                }
                $raw = $imap->fetch($uid);
                try {
                    [$verdict, $why] = self::file($raw);
                } catch (\Throwable $e) {
                    [$verdict, $why] = ['left', 'could not be read: ' . $e->getMessage()];
                    $report['errors'][] = 'UID ' . $uid . ': ' . $e->getMessage();
                }
                $report['lines'][] = 'UID ' . $uid . ': ' . $why;
                if ($verdict === 'filed' || $verdict === 'again') {
                    // Filed now, or by an earlier run that stopped before moving it: moved either way.
                    $report['filed'] += $verdict === 'filed' ? 1 : 0;
                    if ($folder !== '') {
                        if (!$made) {
                            $imap->create($folder);
                            $made = true;
                        }
                        $imap->move($uid, $folder);
                    }
                } else {
                    $report['left']++;
                }
            }
            Settings::save(['mailbox_state' => (string) json_encode(['mailbox' => strtolower($address), 'validity' => $validity, 'last' => $last])]);
            $imap->logout();
        } finally {
            $imap->close();
        }
    }

    /** The address the site's own emails come from. */
    private static function ownFrom(): string
    {
        $from = trim((string) (Option::get('smtp_from_email', '') ?? ''));
        return strtolower($from !== '' ? $from : \Cms\Mail\Mailer::defaultFrom());
    }

    /**
     * One email: filed under its ticket, or why not. Returns [verdict, why]:
     * 'filed', 'again' (filed before: move it along), or 'left'.
     *
     * @return array{0: string, 1: string}
     */
    public static function file(string $raw): array
    {
        $mail = Mime::parse($raw);
        $h    = $mail['headers'];
        $from = Mime::address((string) ($h['from'][0] ?? ''));
        $id   = trim((string) ($h['message-id'][0] ?? ''));

        if (isset($h['x-ticket']) || ($from['email'] !== '' && $from['email'] === self::ownFrom())) {
            return ['left', 'the site\'s own'];
        }
        $auto = strtolower(trim((string) ($h['auto-submitted'][0] ?? 'no')));
        $prec = strtolower(trim((string) ($h['precedence'][0] ?? '')));
        if (($auto !== '' && $auto !== 'no') || in_array($prec, ['bulk', 'junk', 'auto_reply'], true) || isset($h['x-autoreply']) || isset($h['x-autorespond'])
            || preg_match('/^(mailer-daemon|postmaster)@/i', $from['email']) === 1
            || str_contains(strtolower((string) ($h['content-type'][0] ?? '')), 'report-type=delivery-status')) {
            return ['left', 'an automatic message'];
        }

        // The ticket: one of its ids in the thread, else [#number] in the subject.
        $thread  = (string) ($h['in-reply-to'][0] ?? '') . ' ' . (string) ($h['references'][0] ?? '');
        $number  = preg_match(TicketMail::idPattern(), $thread, $m) === 1 ? (int) $m[1] : null;
        $subject = (string) ($h['subject'][0] ?? '');
        if ($number === null && preg_match('/\[#([1-9][0-9]{5})\]/', $subject, $m) === 1) {
            $number = (int) $m[1];
        }
        $t = $number !== null ? Store::byNumber($number) : null;
        if ($t === null || $t['status'] === 'spam') {
            return ['left', $number === null ? 'no ticket number' : 'no ticket #' . $number];
        }
        if (strcasecmp($from['email'], (string) $t['email']) !== 0) {
            return ['left', '#' . $number . ': from ' . ($from['email'] !== '' ? $from['email'] : 'nobody') . ', not the ticket’s customer'];
        }
        if ($id !== '' && Store::hasEmail($id)) {
            return ['again', '#' . $number . ': filed before'];
        }

        // The new words, then the files.
        $text  = Mime::text($mail);
        $body  = self::replyPart($text, $t);
        $kept  = [];
        $notes = [];
        foreach (Mime::files($mail) as $f) {
            if (count($kept) >= Files::MOST) {
                $notes[] = $f['name'] . ' (more than ' . Files::MOST . ' files)';
                continue;
            }
            try {
                $kept[] = (string) Files::store($f['data'], $f['name'], (int) $t['id'])['folder'];
            } catch (\InvalidArgumentException $e) {
                $notes[] = $f['name'] . ' (' . rtrim($e->getMessage(), '.') . ')';
            }
        }
        if ($notes !== []) {
            $body .= "\n\n[Not attached: " . implode('; ', $notes) . ']';
        }
        if (trim($body) === '') {
            $body = $kept !== [] ? '(attached)' : Text::clean($text);
        }
        $mid = Store::add($t, 'customer', Text::clean($body) !== '' ? Text::clean($body) : '(no words)', (string) $t['name'], null, 'email', $kept,
            $id !== '' ? $id : null);
        TicketMail::alertCustomer(Store::get((int) $t['id']) ?? $t, $mid);
        return ['filed', '#' . $number . ': filed'];
    }

    /**
     * What the customer wrote, without the email they replied to: cut at the
     * first line that starts the quote ("On … wrote:", "-----Original
     * Message-----", Outlook's "From: … Sent: …" block, a run of "> " lines,
     * this site's own email's top: its name over a line with the ticket's
     * number), and without a signature after "-- " or "Sent from my …".
     */
    public static function replyPart(string $text, array $t): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        $cut   = count($lines);
        $site  = trim((string) (\Cms\SEO\Head::globalTokens()['site_name'] ?? ''));
        $opens = static function (int $i) use ($lines): bool {
            $l = trim($lines[$i]);
            for ($k = 1; $k <= 3; $k++) {
                $run = trim(implode(' ', array_map('trim', array_slice($lines, $i, $k))));
                if (preg_match('/^On\b.{0,300}\bwrote:$/u', $run) === 1 || preg_match('/^Le\b.{0,300}\ba écrit\s*:$/u', $run) === 1) {
                    return true;
                }
            }
            return preg_match('/^-{2,}\s*(Original Message|Forwarded message)\s*-{2,}/i', $l) === 1
                || preg_match('/^_{10,}$/', $l) === 1
                || (preg_match('/^\*?From:\*?\s/i', $l) === 1 && preg_match('/^\*?(Sent|Date):\*?\s/im', implode("\n", array_slice($lines, $i + 1, 4))) === 1)
                || ($i > 0 && str_starts_with($l, '>'));
        };
        $ours = static function (int $i) use ($lines, $site, $t): bool {
            return $site !== '' && trim($lines[$i]) === $site
                && str_contains(implode("\n", array_slice($lines, $i + 1, 3)), '#' . $t['number']);
        };
        for ($i = 0, $n = count($lines); $i < $n; $i++) {
            if ($opens($i) || $ours($i)) {
                $cut = $i;
                break;
            }
        }
        $lines = array_slice($lines, 0, $cut);
        foreach ($lines as $i => $l) {
            if ($l === '-- ' || $l === '--') {
                $lines = array_slice($lines, 0, $i);
                break;
            }
        }
        while ($lines !== [] && (trim((string) end($lines)) === '' || preg_match('/^(Sent from my |Get Outlook for )/i', trim((string) end($lines))) === 1)) {
            array_pop($lines);
        }
        return trim(implode("\n", $lines));
    }
}
