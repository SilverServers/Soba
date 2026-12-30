<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Mail\Emails;
use Cms\Mail\Mailer;
use Cms\Site\Words;

/**
 * A TICKET'S EMAILS. Each goes with Reply-To the mailbox the reader files
 * (Tickets → Settings), so an answer from anyone lands under the ticket it
 * answers (`Mailbox`), and the reader files it only when it is the ticket's
 * own customer's.
 *
 *   to the customer   the ticket opened (their copy and its link), a reply,
 *                     their tickets' links when asked: worded on Settings →
 *                     Email as every customer email is (`Mail\Emails`)
 *   to the admin      a new ticket (the alert address); the customer wrote
 *                     again (the assignee, or the alert address while nobody
 *                     has it): in their own words, as the CMS's other alerts
 *
 * THE SUBJECT ALWAYS CARRIES [#number], whatever the wording: it is how the
 * reader knows a reply whose thread was lost.
 *
 * THREADING: a ticket has one anchor, <ticket.482913@example.com>, named in
 * every one of its emails' References and In-Reply-To, so a mail program
 * keeps them together, and each Message-ID is <ticket.482913.<random>@…>, so
 * the reader knows a reply to any of them by that alone. Where the mail goes
 * through Brevo, which writes its own ids, or Microsoft 365, which does not
 * say whether it keeps these, the subject's number carries it.
 * An X-Ticket header marks each as the site's own, which the reader leaves.
 */
final class TicketMail
{
    /** The domain the ids are written under: the site's own. */
    private static function domain(): string
    {
        $host = strtolower((string) parse_url(defined('BASE_URL') ? (string) BASE_URL : '', PHP_URL_HOST));
        $host = (string) preg_replace('/^www\./', '', $host);
        return $host !== '' ? $host : 'localhost';
    }

    public static function anchor(array $t): string
    {
        return '<ticket.' . $t['number'] . '@' . self::domain() . '>';
    }

    /** The pattern a ticket's email ids match, for the reader. */
    public static function idPattern(): string
    {
        return '/<ticket\.([1-9][0-9]{5})(?:\.[a-z0-9]+)?@' . preg_quote(self::domain(), '/') . '>/i';
    }

    private static function site(): string
    {
        return (string) (\Cms\SEO\Head::globalTokens()['site_name'] ?? '');
    }

    /** The subject with the ticket's number in it, wherever the wording left it out. */
    private static function numbered(array $t, string $subject): string
    {
        $tag = '[#' . $t['number'] . ']';
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $subject));
        return str_contains($subject, $tag) ? $subject : $tag . ' ' . $subject;
    }

    /**
     * Sends one; returns the email's id when it went, null when it did not.
     *
     * @param list<string>         $to
     * @param array<string, mixed> $opts Mailer's, beside the ticket's headers
     */
    private static function send(array $t, array $to, string $subject, string $text, string $heading, string $kind, bool $auto, array $opts = []): ?string
    {
        $id = '<ticket.' . $t['number'] . '.' . strtolower(Store::random(16)) . '@' . self::domain() . '>';
        $headers = [
            'Message-ID'  => $id,
            'In-Reply-To' => self::anchor($t),
            'References'  => self::anchor($t),
            'X-Ticket'    => $t['number'] . ' ' . $kind,
        ];
        if ($auto) {
            // An automatic message: an out-of-office or another helpdesk must not answer it.
            $headers['Auto-Submitted']           = 'auto-replied';
            $headers['X-Auto-Response-Suppress'] = 'All';
        }
        $mailbox = Settings::get('mailbox');
        if (Text::validEmail($mailbox)) {
            $opts['reply_to']      = $mailbox;
            $opts['reply_to_name'] = self::site();
        }
        $sent = Mailer::send($to, $subject, $text, $opts + ['heading' => $heading, 'headers' => $headers]);
        if (!$sent) {
            return null;
        }
        // Brevo writes its own id, which is the one a reply names.
        $result = Mailer::lastResult();
        return ($result['transport'] ?? '') === 'brevo' && ($result['id'] ?? '') !== '' ? (string) $result['id'] : $id;
    }

    /** A message's files as lines, each with its address. */
    private static function filesPart(array $files): string
    {
        if ($files === []) {
            return '';
        }
        $lines = ['ATTACHED'];
        foreach ($files as $f) {
            $lines[] = $f['name'] . ' (' . Words::plainly(static fn (): string => Text::size((int) $f['bytes'])) . ')';
            $lines[] = Portal::fileUrl($f, true);
        }
        return implode("\n", $lines);
    }

    /** What the customer's emails fill their words with. @return array<string, string> */
    private static function words(array $t, array $more = []): array
    {
        $name = (string) $t['name'];
        return [
            'site'           => self::site(),
            'name'           => $name,
            'first name'     => Emails::firstName($name),
            'ticket'         => '#' . $t['number'],
            'ticket subject' => (string) $t['subject'],
        ] + $more;
    }

    // ── TO THE CUSTOMER ──────────────────────────────────────────────────────

    /**
     * One of the customer's emails, composed: what it sends, and what
     * Settings → Email previews.
     *
     * @param array{body?: string, files?: list<array<string, mixed>>, replier?: string, tickets?: list<array<string, mixed>>} $more
     * @return array{subject: string, heading: string, text: string}
     */
    public static function compose(string $key, array $t, array $more = []): array
    {
        $link  = Portal::link($t);
        $reply = Settings::get('mailbox') !== '' ? 'Read it and reply on your ticket\'s page, or answer this email:' : 'Read it and reply on your ticket\'s page:';
        [$middle, $words] = match ($key) {
            'ticket-opened' => [
                "Your ticket's page:\n" . $link . "\n\nYOUR MESSAGE\n" . trim((string) ($more['body'] ?? '')) . "\n\n" . self::filesPart($more['files'] ?? []),
                [],
            ],
            'ticket-reply' => [
                trim((string) ($more['body'] ?? '')) . "\n\n" . self::filesPart($more['files'] ?? []) . "\n\n" . $reply . "\n" . $link,
                ['replier' => (string) ($more['replier'] ?? '')],
            ],
            'ticket-links' => [self::linksPart($more['tickets'] ?? [$t]), []],
            default => throw new \InvalidArgumentException('Not one of a ticket\'s emails: ' . $key),
        };
        $filled = Emails::fill($key, self::words($t, $words));
        $subject = $key === 'ticket-links' ? $filled['subject'] : self::numbered($t, $filled['subject']);
        return ['subject' => $subject, 'heading' => $filled['heading'], 'text' => Emails::text($filled, $middle, '')];
    }

    /** @param list<array<string, mixed>> $tickets */
    private static function linksPart(array $tickets): string
    {
        $out = [];
        foreach ($tickets as $t) {
            $out[] = '#' . $t['number'] . ' · ' . $t['subject'] . "\n"
                . Words::plainly(static fn (): string => Store::customerLabel((string) $t['status'])) . ' · opened ' . \Cms\Helpers\Dates::short((string) $t['created_at']) . "\n"
                . Portal::link($t);
        }
        return implode("\n\n", $out);
    }

    /** The customer's copy of the ticket they opened, with its link. */
    public static function opened(array $t, int $messageId): bool
    {
        $m = Store::message($messageId);
        $c = self::compose('ticket-opened', $t, ['body' => (string) ($m['body'] ?? ''), 'files' => Files::ofMessage($messageId)]);
        return self::send($t, [(string) $t['email']], $c['subject'], $c['text'], $c['heading'], 'opened', true,
            ['to_names' => [(string) $t['email'] => (string) $t['name']]]) !== null;
    }

    /** A reply, to the customer, from whoever wrote it; the message keeps whether it went. */
    public static function reply(array $t, int $messageId): bool
    {
        $m = Store::message($messageId);
        if ($m === null) {
            return false;
        }
        $who = (string) $m['author'];
        $c   = self::compose('ticket-reply', $t, ['body' => (string) $m['body'], 'files' => Files::ofMessage($messageId), 'replier' => $who]);
        $id  = self::send($t, [(string) $t['email']], $c['subject'], $c['text'], $c['heading'], 'reply', false,
            ['from_name' => $who . ' (' . self::site() . ')', 'to_names' => [(string) $t['email'] => (string) $t['name']]]);
        Store::mailed($messageId, $id !== null, $id);
        return $id !== null;
    }

    /**
     * The links to every ticket under an address, sent to that address only,
     * so asking tells the asker nothing.
     *
     * @param list<array<string, mixed>> $tickets
     */
    public static function links(string $email, array $tickets): bool
    {
        if ($tickets === []) {
            return false;
        }
        $c = self::compose('ticket-links', $tickets[0], ['tickets' => $tickets]);
        return Mailer::send([$email], $c['subject'], $c['text'], [
            'heading' => $c['heading'],
            'headers' => ['X-Ticket' => $tickets[0]['number'] . ' links', 'Auto-Submitted' => 'auto-replied', 'X-Auto-Response-Suppress' => 'All'],
        ]);
    }

    // ── TO THE ADMIN ─────────────────────────────────────────────────────────

    /** Who hears about a customer's message: the assignee, or the alert address while nobody has it. @return list<string> */
    private static function adminTo(array $t, bool $new): array
    {
        if (!$new && !empty($t['assigned_to'])) {
            $person = Store::assignable()[(int) $t['assigned_to']] ?? null;
            if ($person !== null && Text::validEmail($person['email'])) {
                return [$person['email']];
            }
        }
        return Settings::alertTo();
    }

    /** The alert's text: the message, its files, who sent it and the link into the admin. */
    private static function alertText(array $t, int $messageId): string
    {
        $m = Store::message($messageId);
        $details = ['Name: ' . $t['name'], 'Email: ' . $t['email']];
        foreach (['phone' => 'Phone', 'website' => 'Website', 'topic' => 'Topic'] as $k => $label) {
            if ((string) $t[$k] !== '') {
                $details[] = $label . ': ' . $t[$k];
            }
        }
        return "MESSAGE\n" . trim((string) ($m['body'] ?? '')) . "\n\n"
            . self::filesPart(Files::ofMessage($messageId)) . "\n\n"
            . "DETAILS\n" . implode("\n", $details) . "\n\n"
            . "Open it in the admin:\n" . \Cms\Helpers\Url::admin('tickets/' . $t['number']) . "\n";
    }

    /** A new ticket, to the alert address. */
    public static function alertNew(array $t, int $messageId): bool
    {
        $to = self::adminTo($t, true);
        if ($to === []) {
            return false;
        }
        return self::send($t, $to, self::numbered($t, 'New ticket: ' . $t['subject']), self::alertText($t, $messageId),
            'New ticket #' . $t['number'] . ' from ' . $t['name'], 'alert_new', true, ['from_name' => $t['name'] . ' via ' . self::site()]) !== null;
    }

    /** The customer wrote again: to the assignee, or the alert address. */
    public static function alertCustomer(array $t, int $messageId): bool
    {
        $to = self::adminTo($t, false);
        if ($to === []) {
            return false;
        }
        return self::send($t, $to, 'Re: ' . self::numbered($t, (string) $t['subject']), self::alertText($t, $messageId),
            $t['name'] . ' wrote on #' . $t['number'], 'alert_customer', true, ['from_name' => $t['name'] . ' via ' . self::site()]) !== null;
    }
}
