<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Models\Option;
use Cms\Security\Sealed;

/**
 * TICKETS → SETTINGS, kept as the site's other settings are (`options`, each
 * under `tickets_`): who hears of a new ticket, the topics a ticket can have,
 * where its customers' pages are, and the mailbox the customers' email replies
 * go to and are filed from (`Mailbox`).
 *
 * Nothing here is one site's own: every value is blank until an administrator
 * types it, but the mailbox's port and folder, which are what nearly every
 * mail host uses.
 *
 * THE MAILBOX'S PASSWORD IS SEALED (`Security\Sealed`), never stored or shown
 * in the clear: the reader opens it when it signs in. Sealed under another
 * `app_secret` it no longer opens, and the screen asks for it again.
 */
final class Settings
{
    private const PREFIX = 'tickets_';

    /** Every setting and the value it has until someone saves the screen. */
    public const DEFAULTS = [
        'alert_to'         => '',
        'topics'           => '',
        'host'             => '',
        // The page with the form that opens tickets, a path on the site: the
        // customers' pages link to it.
        'page'             => '',
        'mailbox'          => '',
        'mailbox_host'     => '',
        'mailbox_port'     => '993',
        'mailbox_folder'   => 'Tickets',
        'mailbox_password' => '',
        // Where the last read stopped, and how it went (`Mailbox::run()`).
        'mailbox_state'    => '',
        'mailbox_last'     => '',
    ];

    /** The most topics Settings keeps, and the longest. */
    public const TOPICS_MAX = 20;

    /** @var array<string, string>|null */
    private static ?array $all = null;

    /** @return array<string, string> every setting, saved or default */
    public static function all(bool $reload = false): array
    {
        if (self::$all === null || $reload) {
            $keys = [];
            foreach (self::DEFAULTS as $name => $default) {
                $keys[self::PREFIX . $name] = $default;
            }
            $out = [];
            foreach (Option::getMany($keys) as $key => $value) {
                $out[substr((string) $key, strlen(self::PREFIX))] = (string) $value;
            }
            self::$all = $out;
        }
        return self::$all;
    }

    public static function get(string $name): string
    {
        return self::all()[$name] ?? '';
    }

    /** @param array<string, string> $values name => value; a name it does not keep is refused */
    public static function save(array $values): void
    {
        $put = [];
        foreach ($values as $name => $value) {
            if (!array_key_exists($name, self::DEFAULTS)) {
                throw new \InvalidArgumentException('Not a ticket setting: ' . $name);
            }
            $put[self::PREFIX . $name] = $value;
        }
        Option::setMany($put);
        self::all(true);
    }

    /** @return list<string> the topics, in Settings' order; none until some are typed */
    public static function topics(): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", self::get('topics'))), 'strlen'));
    }

    /** @return list<string> the addresses a new ticket is emailed to */
    public static function alertTo(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', self::get('alert_to'))),
            static fn (string $a): bool => Text::validEmail($a)));
    }

    /** The mailbox's password, opened; null when none is saved or it no longer opens. */
    public static function mailboxPassword(): ?string
    {
        $sealed = self::get('mailbox_password');
        if ($sealed === '') {
            return null;
        }
        return Sealed::open($sealed);
    }

    /** A password is saved but cannot be opened (sealed under another `app_secret`). */
    public static function passwordLost(): bool
    {
        return self::get('mailbox_password') !== '' && self::mailboxPassword() === null;
    }

    public static function sealPassword(string $plain): string
    {
        return Sealed::seal($plain);
    }

    /** Is the mailbox set up enough to be read? */
    public static function mailboxReady(): bool
    {
        return self::get('mailbox') !== '' && self::get('mailbox_host') !== '' && self::mailboxPassword() !== null;
    }
}
