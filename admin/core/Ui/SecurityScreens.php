<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Auth\Auth;
use Cms\Forms\Access as FormAccess;
use Cms\Helpers\Modules;
use Cms\Helpers\Url;
use Cms\Models\User;
use Cms\Security\AccountLock;
use Cms\Security\Accounts;
use Cms\Security\AddressRules;
use Cms\Security\Alerts;
use Cms\Security\Challenge;
use Cms\Security\Enumeration;
use Cms\Security\FileCheck;
use Cms\Security\Hsts;
use Cms\Security\LoginRedirection;
use Cms\Security\LoginUrl;
use Cms\Security\Passkeys;
use Cms\Security\Passwordless;
use Cms\Security\PasswordPolicy;
use Cms\Security\TemporaryAccess;
use Cms\Security\Throttle;
use Cms\Security\TwoStep;
use Cms\Security\Usernames;
use Cms\Security\WebAuthn;

/**
 * SECURITY'S SCREENS AND THE SECTIONS ON EACH: the one list of them.
 *
 * Each screen is named for what a person is there to do, and is one page with
 * its sections in view, each opened where it stands. A section has an address
 * of its own (`/admin/security/protection/captcha`), which opens it, so a
 * link, the Overview and Find each lead to the setting and not to the top of
 * a page. Its form posts to that same address.
 *
 * Read by the Overview (every section, on or off, `state()`), the screens
 * themselves (`SecurityController`, `security/screen.php`), the change log,
 * which names the section a change was made in (`Security\Audit`), Find, and
 * the addresses these settings had before (`MOVED`). A new protection is one
 * row here, its state below, its form in `security/sections/`, and how it is
 * saved in the controller.
 */
final class SecurityScreens
{
    /** @var array<string, string> screen => its name, in the order shown; the log's own sections are its tabs */
    public const SCREENS = [
        'signing-in' => 'Signing in',
        'protection' => 'Protection',
        'access'     => 'People and access',
        'activity'   => 'Activity and alerts',
    ];

    /** @var array<string, array<string, array{0: string, 1: string}>> screen => section => its name, its mark (`Sections`) */
    public const SECTIONS = [
        'signing-in' => [
            'passkeys'  => ['Passkeys', 'passkeys'],
            'two-step'  => ['Two-step sign-in', 'two-step'],
            'by-email'  => ['A code or link by email', 'email-code'],
            'passwords' => ['Password strength', 'password-strength'],
            'address'   => ['Sign-in address', 'sign-in-address'],
            'redirects' => ['After signing in and out', 'login-redirection'],
        ],
        'protection' => [
            'attempts'  => ['Attempt limits', 'attempt-limit'],
            'captcha'   => ['CAPTCHA', 'captcha'],
            'addresses' => ['Blocked addresses', 'blocked-addresses'],
            'usernames' => ['Refused and hidden usernames', 'common-usernames'],
            'https'     => ['HTTPS only', 'hsts'],
            'files'     => ['Core files', 'file-check'],
        ],
        'access' => [
            'temporary' => ['Temporary access', 'temporary-access'],
            'inactive'  => ['Inactive and suspended accounts', 'inactive'],
            'forms'     => ['Forms and submissions', 'forms-access'],
        ],
        // The log's one tab that is settings, at the tab's own address.
        'activity' => [
            'alerts'    => ['Alerts', 'new-device'],
        ],
    ];

    /**
     * WHERE EACH SETTING WAS BEFORE: the screen's address under Security, then
     * its tab, '' for the screen opened with none, to the section it is now.
     *
     * @var array<string, array<string, string>>
     */
    public const MOVED = [
        'login-protection' => ['' => 'address', 'redirection' => 'redirects', 'attempts' => 'attempts', 'usernames' => 'usernames',
                               'passwords' => 'passwords', 'inactive' => 'inactive'],
        'two-step'         => ['' => 'two-step'],
        'passwordless'     => ['' => 'by-email'],
        'temporary-access' => ['' => 'temporary'],
        'blocking'         => ['' => 'captcha', 'addresses' => 'addresses', 'enumeration' => 'usernames'],
        'https'            => ['' => 'https'],
        'files'            => ['' => 'files'],
    ];

    /** @var array<string, mixed>|null|false what the file check found, compared once a request; false: not yet */
    private static array|null|false $files = false;

    /** The screen a section is on. */
    public static function screenOf(string $section): string
    {
        foreach (self::SECTIONS as $screen => $sections) {
            if (isset($sections[$section])) {
                return $screen;
            }
        }

        throw new \InvalidArgumentException('Security has no section "' . $section . '".');
    }

    /** A section's name. */
    public static function title(string $section): string
    {
        return self::SECTIONS[self::screenOf($section)][$section][0];
    }

    /** A section's path under the admin's address, which opens it: `security/protection/captcha`. */
    public static function path(string $section): string
    {
        $screen = self::screenOf($section);

        return $screen === 'activity' ? 'security/activity?tab=' . $section : 'security/' . $screen . '/' . $section;
    }

    /** Where a link to a section goes: its address, and its place on the page. */
    public static function href(string $section, string $query = ''): string
    {
        return Url::admin(self::path($section)) . ($query !== '' ? '?' . $query : '')
            . (self::screenOf($section) === 'activity' ? '' : '#' . $section);
    }

    /**
     * The section an admin path posts to or opens, else null.
     *
     * @return array{0: string, 1: string}|null  screen, section
     */
    public static function at(string $path): ?array
    {
        return preg_match('~^/admin/security/([a-z-]+)/([a-z-]+)$~', $path, $m) === 1 && isset(self::SECTIONS[$m[1]][$m[2]])
            ? [$m[1], $m[2]]
            : null;
    }

    /** Where the setting at an earlier address and tab is now, else null. */
    public static function movedTo(string $was, string $tab): ?string
    {
        return self::MOVED[$was][$tab] ?? self::MOVED[$was][''] ?? null;
    }

    /**
     * The CMS's files against what shipped (`FileCheck`), compared once a
     * request, and a difference no earlier check has seen put in the log.
     *
     * @return array<string, mixed>|null
     */
    public static function files(): ?array
    {
        if (self::$files === false) {
            self::$files = FileCheck::compare();
            FileCheck::note(self::$files);
        }

        return self::$files;
    }

    /**
     * HOW A SECTION STANDS: a line in words, and a chip of its glyph, its
     * word and the class it wears. The Overview's row and the section's own
     * heading are this one answer.
     *
     * @return array{says: string, chip: array{0: string, 1: string, 2: string}}
     */
    public static function state(string $section): array
    {
        $on  = static fn (string $word = 'On'): array => ['check', $word, 'status--active'];
        $off = static fn (string $word = 'Off'): array => ['toggle-off', $word, ''];
        $row = static fn (string $says, array $chip): array => ['says' => $says, 'chip' => $chip];
        $n   = static fn (int $count, string $one, string $many): string => $count === 1 ? '1 ' . $one : $count . ' ' . $many;

        switch ($section) {
            case 'passkeys':
                if (!WebAuthn::available()) {
                    return $row('They need this site\'s address to start with https', $off('Not here'));
                }
                $mine = count(Passkeys::of((int) (Auth::user()['id'] ?? 0)));

                return $row(
                    ($mine === 0 ? 'You have none yet' : 'You have ' . $mine) . ' · ' . $n(Passkeys::accounts(), 'account has', 'accounts have') . ' one',
                    $mine > 0 ? $on('Yours is on') : $off('None of yours')
                );

            // WHO MUST, AND HOW MANY DO. The chip counts the accounts the
            // policy covers that have not set it up, the number a person here
            // can do something about.
            case 'two-step':
                $adoption = TwoStep::adoption();
                $unset    = $adoption['required'] - $adoption['requiredOn'];

                return $row(TwoStep::policySummary() . ' · ' . (int) $adoption['on'] . ' of ' . (int) $adoption['total'] . ' accounts use it', match (true) {
                    !TwoStep::ready()          => ['triangle-exclamation', 'Needs an app_secret', ''],
                    $unset > 0                 => ['clock', $unset . ' to set up', ''],
                    $adoption['required'] > 0  => $on(),
                    default                    => $off('Optional'),
                });

            // On only where the sign-in page offers it: a development install
            // sends no mail, so a way switched on there is not offered.
            case 'by-email':
                $s    = Passwordless::settings();
                $ways = array_values(array_filter([$s['code'] ? 'a code' : null, $s['link'] ? 'a link' : null]));

                return match (true) {
                    $ways === []          => $row('Everyone signs in with a password or a passkey', $off()),
                    !Alerts::emailSends() => $row('Not offered: this is a development install, and it sends no email', $off()),
                    default               => $row(ucfirst(implode(' or ', $ways)) . ' by email', $on()),
                };

            // THE RULE, and how many accounts still owe a new password. The
            // starting one is named: it is the password every copy of this
            // software begins with.
            case 'passwords':
                $pending = User::pendingPasswordChanges();
                $owed    = array_sum(array_map('intval', $pending));

                return $row(PasswordPolicy::summary(), match (true) {
                    isset($pending['seed']) => ['triangle-exclamation', 'Starting password in use', ''],
                    $owed > 0               => ['clock', $owed . ' to change', ''],
                    default                 => $on(),
                });

            case 'address':
                return $row(parse_url(LoginUrl::url(), PHP_URL_PATH) ?: '/admin/login', LoginUrl::enabled() ? $on('Moved') : $off('Not moved'));

            case 'redirects':
                $s     = LoginRedirection::settings();
                $rules = count($s['rules']);

                return $s['on']
                    ? $row($rules === 0 ? 'No rules yet, so everyone lands on the dashboard' : $n($rules, 'rule', 'rules'), $on())
                    : $row('Everyone lands on the dashboard', $off());

            // Per address, then per username, each only when it is on, so
            // "off" is never described as a number.
            case 'attempts':
                $address = Throttle::settings();
                $name    = AccountLock::settings();
                $limits  = [];
                if ($address['enabled']) {
                    $limits[] = (int) $address['attempts'] . ' attempts, then ' . Throttle::duration((int) $address['minutes'])
                        . ((int) $address['escalate_after'] > 0
                            ? '; ' . Throttle::duration((int) $address['escalate_hours'] * 60) . ' after ' . (int) $address['escalate_after'] . ' lockouts in a day'
                            : '');
                }
                if ($name['enabled']) {
                    $limits[] = (int) $name['attempts'] . ' on one username, then ' . Throttle::duration((int) $name['minutes']);
                }

                return $row($limits === [] ? 'Any number of guesses' : implode(' · ', $limits), $limits === [] ? $off() : $on());

            case 'captcha':
                return $row(Challenge::MODES[Challenge::mode()], Challenge::mode() === 'off' ? $off() : $on());

            case 'addresses':
                $s      = AddressRules::settings();
                $listed = $n(count($s['list']), 'address or range', 'addresses and ranges');

                return $row(match ($s['mode']) {
                    'block' => $listed . ' turned away',
                    'allow' => 'Only ' . $listed . ' let in',
                    default => 'No address is turned away',
                }, $s['mode'] === 'off' ? $off() : $on());

            case 'usernames':
                $s = Usernames::settings();

                return $row(
                    ($s['enabled'] ? $n(count($s['list']), 'name', 'names') . ' refused' : 'Any name may be used')
                        . (Enumeration::logging() ? ' · lookups are logged' : ' · lookups are not logged'),
                    $s['enabled'] ? $on() : $off()
                );

            case 'https':
                $s = Hsts::settings();

                return match (true) {
                    !str_starts_with(strtolower((string) BASE_URL), 'https://') => $row('This site\'s address is not HTTPS', $off('Not here')),
                    $s['on'] => $row('Browsers remember it for ' . lcfirst((string) (Hsts::AGES[(int) $s['max_age']] ?? 'a time')), $on()),
                    default  => $row('Browsers are not told to refuse plain HTTP', $off()),
                };

            // A development tree has nothing to compare with, and says so.
            case 'files':
                $files = self::files();
                if ($files === null) {
                    return $row('Not an install: no release manifest to compare with', $off('Not an install'));
                }
                $differ = count($files['modified']) + count($files['missing']) + count($files['unknown']);

                return $row(FileCheck::summary($files), $differ > 0 ? ['file', $differ === 1 ? '1 differs' : $differ . ' differ', ''] : $on('As shipped'));

            // None is not a gap: it is given only when someone needs it.
            case 'temporary':
                $running = count(array_filter(TemporaryAccess::all(),
                    static fn (array $a): bool => in_array(TemporaryAccess::state($a, time()), ['active', 'used'], true)));

                return $running === 0
                    ? $row('Nobody is let in for a while', $off('None'))
                    : $row($running === 1 ? 'One account, signed in only by its link' : $running . ' accounts, each signed in only by its link',
                        ['stopwatch', $running . ' running', 'status--active']);

            // The rule, and how many accounts are suspended now, by it or by
            // an administrator.
            case 'inactive':
                $s         = Accounts::settings();
                $covered   = $s['enabled'] && $s['roles'] !== [];
                $suspended = count(Accounts::suspended());
                $whose     = array_map(static fn (string $name): string => mb_strtolower($name), array_values(array_intersect_key(Accounts::ROLES, array_flip($s['roles']))));
                $last      = array_pop($whose);

                return $row($covered
                    ? 'After ' . (int) $s['days'] . ' days unused: ' . ($whose === [] ? $last : implode(', ', $whose) . ' and ' . $last)
                    : 'Never suspended for going unused',
                    $suspended > 0 ? ['pause', $suspended . ' suspended', ''] : ($covered ? $on() : $off()));

            // Who reads what people send, and who changes the forms. Open to
            // every role is the one choice that limits nothing.
            case 'forms':
                $s     = FormAccess::settings();
                $words = FormAccess::choices();
                $says  = $s['read'] === $s['change']
                    ? $words[$s['read']] . ' read submissions and change forms'
                    : $words[$s['read']] . ' read submissions · ' . lcfirst($words[$s['change']]) . ' change forms';

                return match (true) {
                    !Modules::enabled('forms') => $row('Forms are switched off', $off('Not here')),
                    $s['read'] === 'author'    => $row($says, $off('Every role')),
                    default                    => $row($says, $on()),
                };

            case 'alerts':
                $s       = Alerts::settings();
                $sending = array_values(array_filter(array_map(
                    static fn (string $ch): ?string => $s[$ch]['on'] ? ['email' => 'email', 'slack' => 'Slack', 'webhook' => 'a webhook'][$ch] : null,
                    array_keys(Alerts::CHANNELS)
                )));

                return $sending === []
                    ? $row('Nobody is told what happens here', $off())
                    : $row('Sent by ' . (count($sending) > 1 ? implode(', ', array_slice($sending, 0, -1)) . ' and ' . end($sending) : $sending[0]), $on());
        }

        throw new \InvalidArgumentException('Security has no section "' . $section . '".');
    }
}
