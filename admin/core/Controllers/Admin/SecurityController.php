<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Forms\Access as FormAccess;
use Cms\Helpers\Paging;
use Cms\Helpers\Slug;
use Cms\Helpers\Url;
use Cms\Models\Option;
use Cms\Models\Page;
use Cms\Models\User;
use Cms\Security\AccountLock;
use Cms\Security\Accounts;
use Cms\Security\AddressRules;
use Cms\Security\Alerts;
use Cms\Security\Challenge;
use Cms\Security\ClientIp;
use Cms\Security\Enumeration;
use Cms\Security\FileCheck;
use Cms\Security\Hsts;
use Cms\Security\LoginRedirection;
use Cms\Security\LoginUrl;
use Cms\Security\Passkeys;
use Cms\Security\Passwordless;
use Cms\Security\PasswordPolicy;
use Cms\Security\SecurityLog;
use Cms\Security\Sessions;
use Cms\Security\TemporaryAccess;
use Cms\Security\Throttle;
use Cms\Security\TwoStep;
use Cms\Security\Usernames;
use Cms\Ui\SecurityScreens;

/**
 * SECURITY: five screens, each named for what a person is there to do.
 *
 *   /admin/security                         Overview: every protection, on or off
 *   /admin/security/signing-in              Signing in
 *   /admin/security/protection              Protection
 *   /admin/security/access                  People and access
 *   /admin/security/activity                Activity and alerts: the log's tabs,
 *                                           and who is told (?tab=alerts)
 *
 * The middle three are one page each, their sections in view and opened where
 * they stand (`SecurityScreens::SECTIONS`, `security/screen.php`). A section's
 * own address, /admin/security/protection/captcha, opens it, and is where its
 * form posts: `show()` and `save()` serve them all, `data()` gives each its
 * form, and a refused save comes back as typed, nothing written.
 *
 * "Overview" and not "Dashboard": the admin's first row is already called
 * Dashboard, and two rows with one name is a column that cannot say where you
 * are. Administrators only, like every screen that changes how the site is
 * reached, and every one with a setting on it asks for the password again
 * when it was not given in the last ten minutes.
 */
final class SecurityController
{
    /** @var array<string, string> tab => label, in the order shown */
    public const LOG_TABS = [
        'lockouts'    => 'Lockouts',
        'failed'      => 'Failed sign-ins',
        'sign-ins'    => 'Sign-ins',
        // Someone looking for usernames (`Enumeration`).
        'enumeration' => 'Username lookups',
        // Who changed what (`Audit`).
        'changes'     => 'Changes',
        // Who is told about the door's events, and how (`Alerts`).
        'alerts'      => 'Alerts',
    ];

    /** @var array<string, string> period => label, the Overview's filter */
    public const PERIODS = [
        'today'      => 'Today',
        '7'          => 'Last 7 days',
        '14'         => 'Last 14 days',
        'last-month' => 'Last month',
    ];

    // ── Overview ────────────────────────────────────────────────────────────

    public function overview(array $vars = []): void
    {
        Auth::requireRole('admin');
        $user = Auth::user();
        // Before anything is read, so a suspension the inactivity rule is due
        // is in the counts and the recent list alike (`Accounts`).
        Accounts::sweep();

        $period = (string) ($_GET['period'] ?? '7');
        if (!isset(self::PERIODS[$period])) {
            $period = '7';
        }

        // Days are the OWNER's days (Settings → General's time zone), so
        // "Today" starts at their midnight, not at UTC's.
        $zone  = \Cms\Helpers\Dates::zone();
        $utc   = static fn (string $when): string
            => gmdate('Y-m-d H:i:s', (new \DateTimeImmutable($when, $zone))->getTimestamp());
        $until = null;
        $since = match ($period) {
            'today' => $utc('today'),
            '14'    => gmdate('Y-m-d H:i:s', time() - 14 * 86400),
            'last-month' => $utc('first day of last month midnight'),
            default => gmdate('Y-m-d H:i:s', time() - 7 * 86400),
        };
        if ($period === 'last-month') {
            $until = $utc('first day of this month midnight');
        }

        $counts = [
            'failed'   => SecurityLog::count([SecurityLog::SIGN_IN_FAILED], $since, $until),
            'lockouts' => SecurityLog::count([SecurityLog::LOCKOUT, SecurityLog::ACCOUNT_LOCKED], $since, $until),
            'sign-ins' => SecurityLog::count([SecurityLog::SIGN_IN], $since, $until),
            'active'   => Throttle::activeCount(),
        ];

        $recent = SecurityLog::page(
            [SecurityLog::SIGN_IN, SecurityLog::SIGN_IN_FAILED, SecurityLog::LOCKOUT, SecurityLog::LOCKOUT_LIFTED,
             SecurityLog::ACCOUNT_LOCKED, SecurityLog::ACCOUNT_UNLOCKED,
             SecurityLog::PASSWORD_CHANGED, SecurityLog::PASSWORDS_RESET, SecurityLog::SIGN_IN_MOVED,
             SecurityLog::PASSWORD_RESET, SecurityLog::TWO_STEP_CHANGED, SecurityLog::PASSKEY_CHANGED,
             SecurityLog::ACCOUNT_SUSPENDED, SecurityLog::ACCOUNT_RESTORED, SecurityLog::FILES_CHANGED, SecurityLog::ACCESS_GIVEN],
            1,
            8
        )['items'];

        $this->render('security/overview.php', 'Security', compact('user', 'period', 'counts', 'recent'));
    }

    // ── The three screens of settings ───────────────────────────────────────

    /** GET /admin/security/{screen}[/{section}]: one screen, `{section}` open. */
    public function show(array $vars = []): void
    {
        Auth::requireRole('admin');
        [$screen, $open] = $this->where($vars);
        // Back to the same place after the password: a rule or an account
        // being edited is named in the address.
        $query = http_build_query(array_filter(['rule' => (int) ($_GET['rule'] ?? 0), 'renew' => (int) ($_GET['renew'] ?? 0)]));
        TwoStep::requireConfirmed('/admin/security/' . $screen . ($open !== '' ? '/' . $open : '') . ($query !== '' ? '?' . $query : ''));

        $this->screen($screen, $open);
    }

    /** POST /admin/security/{screen}/{section}: one section's form. */
    public function save(array $vars = []): void
    {
        Auth::requireRole('admin');
        [$screen, $section] = $this->where($vars);
        TwoStep::requireConfirmed('/admin/security/' . $screen . ($section !== '' ? '/' . $section : ''));

        if ($section === 'temporary') {
            $this->screen($screen, $section, $this->saveTemporary());
            return;
        }
        [$errors, $typed] = match ($section) {
            'two-step'  => $this->saveTwoStep(),
            'by-email'  => $this->saveByEmail(),
            'passwords' => $this->savePasswords(),
            'address'   => $this->saveAddress(),
            'redirects' => $this->saveRedirects(),
            'attempts'  => $this->saveAttempts(),
            'captcha'   => $this->saveCaptcha(),
            'addresses' => $this->saveAddresses(),
            'usernames' => $this->saveUsernames(),
            'https'     => $this->saveHttps(),
            'inactive'  => $this->saveInactive(),
            'forms'     => $this->saveForms(),
            // Passkeys post to `PasskeyController`, and Core files has nothing to save.
            default     => [null, []],
        };
        if ($errors === null) {
            header('Location: ' . Url::admin('security/' . $screen . ($section !== '' ? '/' . $section : '')), true, 303);
            exit;
        }

        // WHERE THE SIGN-IN PAGE IS NOW is the one thing not to leave this
        // screen without, so moving it says the address, as a link to keep.
        $moved = $section === 'address' && $errors === [] && LoginUrl::enabled();
        $this->screen($screen, $section, [
            'errors' => $errors,
            'typed'  => $typed,
            'notice' => $errors !== [] ? null : ($moved ? 'Saved. The sign-in page is now at' : 'Settings saved.'),
            'at'     => $moved ? LoginUrl::url() : null,
        ]);
    }

    /**
     * GET: an address a setting had before Security was five screens, to the
     * section it is now, with whatever else the address asked for.
     */
    public function moved(array $vars = []): void
    {
        Auth::requireRole('admin');
        $was  = trim((string) preg_replace('~^/admin/security/~', '', \Cms\Ui\AdminMenu::here()), '/');
        $tab  = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : '';
        $rest = array_filter(array_diff_key($_GET, ['tab' => 1]), 'is_string');

        header('Location: ' . SecurityScreens::href(SecurityScreens::movedTo($was, $tab) ?? 'address', http_build_query($rest)), true, 302);
        exit;
    }

    /**
     * The screen and the section an address names: the router's pattern has the
     * screens, and a section the screen does not have opens none.
     *
     * @return array{0: string, 1: string}
     */
    private function where(array $vars): array
    {
        $screen  = (string) ($vars['screen'] ?? '');
        $section = (string) ($vars['section'] ?? '');

        return [$screen, isset(SecurityScreens::SECTIONS[$screen][$section]) ? $section : ''];
    }

    /**
     * One screen drawn: every section with its state and its form, the one
     * named open. `$did` is what a save made of that one: its errors and what
     * was typed, a line to say, and temporary access's own (a link just made,
     * an account being renewed).
     *
     * @param array{errors?: list<string>, typed?: array<string, mixed>, notice?: string|null, at?: string|null, made?: array<string, mixed>|null, renew?: int|null} $did
     */
    private function screen(string $screen, string $open, array $did = []): void
    {
        // Whatever has run out, or gone unused too long, is ended before any
        // account is counted or listed (`Accounts`, `TemporaryAccess::sweep()`).
        if ($screen === 'access') {
            Accounts::sweep();
        }
        $notice = $did['notice'] ?? ($did === [] ? $this->said($open) : null);
        $parts  = [];
        foreach (SecurityScreens::SECTIONS[$screen] as $section => [$title, $mark]) {
            $here            = $section === $open;
            $parts[$section] = [
                'title'  => $title,
                'mark'   => $mark,
                'open'   => $here,
                'state'  => SecurityScreens::state($section),
                'notice' => $here ? $notice : null,
                'at'     => $here ? ($did['at'] ?? null) : null,
                'errors' => $here ? ($did['errors'] ?? []) : [],
                'typed'  => $here && ($did['errors'] ?? []) !== [],
                'data'   => $this->data($section, $here ? ($did['typed'] ?? []) : [], $here ? $did : []),
            ];
        }

        $this->render('security/screen.php', SecurityScreens::SCREENS[$screen], [
            'user' => Auth::user(), 'screen' => $screen, 'parts' => $parts,
        ]);
    }

    /** What a section says when something else sent the person here: a link, a restore, a passkey. */
    private function said(string $section): ?string
    {
        $asked = $_GET['asked'] ?? null;

        return match (true) {
            $section === 'passwords' && is_string($asked) && ctype_digit($asked)
                => ((int) $asked === 1 ? '1 account' : (int) $asked . ' accounts') . ' signed out and asked for a new password.',
            $section === 'inactive' && isset($_GET['restored']) => 'Restored. It can sign in again.',
            $section === 'passkeys'                             => Passkeys::DONE[(string) ($_GET['done'] ?? '')] ?? null,
            default                                             => null,
        };
    }

    /**
     * What a section's form is drawn from: what is stored, or what was typed
     * when a save was refused.
     *
     * @param array<string, mixed> $typed
     * @param array<string, mixed> $did
     * @return array<string, mixed>
     */
    private function data(string $section, array $typed, array $did): array
    {
        switch ($section) {
            case 'passkeys':
                return ['targetId' => (int) (Auth::user()['id'] ?? 0)];

            case 'two-step':
                return ['settings' => $typed !== [] ? array_merge(TwoStep::settings(), $typed) : TwoStep::settings(), 'adoption' => TwoStep::adoption(),
                        'ready' => TwoStep::ready(), 'enforced' => Auth::enforcesPasswordChanges()];

            case 'by-email':
                return ['form' => $typed !== [] ? $typed : Passwordless::settings(), 'emailSends' => Alerts::emailSends()];

            case 'passwords':
                return ['passwords' => $typed !== [] ? array_merge(PasswordPolicy::settings(), $typed) : PasswordPolicy::settings(),
                        'pending' => User::pendingPasswordChanges(), 'enforced' => Auth::enforcesPasswordChanges()];

            case 'address':
                return [
                    // THE ADDRESS IN FORCE, or what a refused save typed. One
                    // stored while the page was not moved (an earlier release's
                    // switch left off, `security.php login-url off`) is not
                    // shown: an address in the box says the page is there.
                    'address'   => ['slug' => $typed['slug'] ?? (LoginUrl::enabled() ? LoginUrl::slug() : ''), 'redirect' => $typed['redirect'] ?? LoginUrl::redirect()],
                    'moved'     => LoginUrl::enabled(),
                    'signInUrl' => LoginUrl::url(),
                    'siteUrl'   => rtrim(Url::public(), '/') . '/',
                ];

            // The rules, the pages and accounts a rule may name, and the rule
            // being edited: as typed after a refused save, or `?rule=ID`.
            case 'redirects':
                $redirection = LoginRedirection::settings();
                if (($typed['part'] ?? '') === 'settings') {
                    $redirection = ['on' => $typed['on'], 'fallback' => $typed['fallback'], 'fallback_url' => $typed['fallback_url']] + $redirection;
                }
                $editing = ($typed['part'] ?? '') === 'rule' ? $typed['rule'] : null;
                $wanted  = (int) ($_GET['rule'] ?? 0);
                foreach ($editing === null && $wanted > 0 ? $redirection['rules'] : [] as $r) {
                    $editing = (int) ($r['id'] ?? 0) === $wanted ? $r : $editing;
                }

                return ['redirection' => $redirection, 'editing' => $editing, 'redirectUsers' => User::all(),
                        'redirectPages' => array_values(array_filter(Page::all(), static fn (array $p): bool => \Cms\Models\Post::reachable($p)))];

            case 'attempts':
                $s = Throttle::settings();
                $a = AccountLock::settings();

                return ['limit' => $typed !== [] ? $typed : [
                    'enabled'          => $s['enabled'] ? '1' : '0',
                    'attempts'         => (string) $s['attempts'],
                    'minutes'          => (string) $s['minutes'],
                    'escalate_after'   => (string) $s['escalate_after'],
                    'escalate_hours'   => (string) $s['escalate_hours'],
                    'account_enabled'  => $a['enabled'] ? '1' : '0',
                    'account_attempts' => (string) $a['attempts'],
                    'account_minutes'  => (string) $a['minutes'],
                    'message'          => $s['message'],
                ], 'active' => Throttle::activeCount()];

            case 'captcha':
                return ['captcha' => (string) ($typed['mode'] ?? Challenge::mode())];

            case 'addresses':
                return ['addresses' => $typed !== [] ? $typed : AddressRules::settings(), 'mine' => ClientIp::display(ClientIp::get())];

            case 'usernames':
                return ['usernames' => Usernames::settings(), 'logging' => Enumeration::logging()];

            case 'https':
                return ['form' => $typed !== [] ? $typed : Hsts::settings(), 'https' => str_starts_with(strtolower((string) BASE_URL), 'https://'),
                        'header' => Hsts::value(Hsts::settings(), (string) BASE_URL)];

            case 'files':
                return ['result' => SecurityScreens::files(), 'last' => FileCheck::last()];

            case 'temporary':
                return $this->temporary($typed, $did);

            case 'inactive':
                $stored = Accounts::settings();

                return ['inactive' => $typed !== [] ? ['enabled' => $typed['enabled'] === '1', 'days' => $typed['days'], 'roles' => $typed['roles'], 'since' => $stored['since']] : $stored,
                        'suspended' => Accounts::suspended()];

            case 'forms':
                return ['roles' => $typed !== [] ? $typed : FormAccess::settings()];
        }

        return [];
    }

    // ── Signing in ──────────────────────────────────────────────────────────

    /**
     * Two-step sign-in, all of it in one form. The refusal that matters: roles
     * that must use it and no method to use, which would stop every account
     * the policy covers at a setup screen offering nothing.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveTwoStep(): array
    {
        $flag    = static fn (string $name): bool => ($_POST[$name] ?? '') === '1';
        $roles   = array_values(array_intersect(array_keys(TwoStep::ROLE_NAMES), array_map('strval', (array) ($_POST['roles'] ?? []))));
        $grace   = trim((string) ($_POST['grace_days'] ?? ''));
        $days    = (string) ($_POST['remember_days'] ?? '');
        $minutes = trim((string) ($_POST['code_minutes'] ?? ''));
        $typed   = ['app' => $flag('app'), 'email' => $flag('email'), 'remember' => $flag('remember'), 'roles' => $roles,
                    'grace_days' => $grace, 'remember_days' => (int) $days, 'code_minutes' => $minutes];
        $errors  = [];

        if ($roles !== [] && !$typed['app'] && !$typed['email']) {
            $errors[] = 'Keep the authenticator app or codes by email on while anyone must use two-step sign-in: with neither, nobody could set it up.';
        }
        [$lo, $hi] = TwoStep::GRACE_RANGE;
        if (!ctype_digit($grace) || (int) $grace < $lo || (int) $grace > $hi) {
            $errors[] = sprintf('The grace period must be a whole number of days from %d to %d.', $lo, $hi);
        }
        if (!in_array((int) $days, TwoStep::REMEMBER_CHOICES, true)) {
            $errors[] = 'Choose how long a browser is remembered.';
        }
        [$lo, $hi] = TwoStep::CODE_MINUTES_RANGE;
        if (!ctype_digit($minutes) || (int) $minutes < $lo || (int) $minutes > $hi) {
            $errors[] = sprintf('An emailed code must work for a whole number of minutes from %d to %d.', $lo, $hi);
        }
        if ($errors !== []) {
            return [$errors, $typed];
        }

        Option::setMany([
            TwoStep::APP_KEY           => $typed['app'] ? '1' : '0',
            TwoStep::EMAIL_KEY         => $typed['email'] ? '1' : '0',
            TwoStep::REMEMBER_KEY      => $typed['remember'] ? '1' : '0',
            TwoStep::ROLES_KEY         => implode(',', $roles),
            TwoStep::GRACE_KEY         => (string) (int) $grace,
            TwoStep::REMEMBER_DAYS_KEY => (string) (int) $days,
            TwoStep::CODE_MINUTES_KEY  => (string) (int) $minutes,
        ]);
        TwoStep::forget();

        return [[], []];
    }

    /**
     * A code or a link by email, both ways in one form.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveByEmail(): array
    {
        $typed  = [];
        $errors = [];
        foreach (['code' => 'A code', 'link' => 'A link'] as $way => $label) {
            $typed[$way]              = ($_POST[$way . '_on'] ?? '') === '1';
            $typed[$way . '_minutes'] = trim((string) ($_POST[$way . '_minutes'] ?? ''));
            $typed[$way . '_roles']   = Passwordless::parseRoles(implode(',', array_map('strval', (array) ($_POST[$way . '_roles'] ?? []))));
            [$min, $max] = Passwordless::LIMITS[$way];
            if (!ctype_digit($typed[$way . '_minutes']) || (int) $typed[$way . '_minutes'] < $min || (int) $typed[$way . '_minutes'] > $max) {
                $errors[] = sprintf('%s: minutes must be a whole number from %d to %d.', $label, $min, $max);
            }
            if ($typed[$way] && $typed[$way . '_roles'] === []) {
                $errors[] = $label . ': choose who may sign in this way, or switch it off.';
            }
        }
        if ($errors !== []) {
            return [$errors, $typed];
        }

        Option::setMany([
            Passwordless::CODE_KEY         => $typed['code'] ? '1' : '0',
            Passwordless::CODE_MINUTES_KEY => (string) (int) $typed['code_minutes'],
            Passwordless::CODE_ROLES_KEY   => implode(',', $typed['code_roles']),
            Passwordless::LINK_KEY         => $typed['link'] ? '1' : '0',
            Passwordless::LINK_MINUTES_KEY => (string) (int) $typed['link_minutes'],
            Passwordless::LINK_ROLES_KEY   => implode(',', $typed['link_roles']),
        ]);

        return [[], []];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function savePasswords(): array
    {
        // The rules ticked, as `PasswordPolicy::settings()` names them, so a
        // refused length brings them back as they were left.
        $posted = ['min' => trim((string) ($_POST['min'] ?? ''))];
        foreach (['mixed_case', 'digit', 'symbol', 'common', 'personal', 'existing'] as $rule) {
            $posted[$rule] = ($_POST[$rule] ?? '') === '1';
        }
        [$lo, $hi] = PasswordPolicy::MIN_RANGE;
        if (!ctype_digit($posted['min']) || (int) $posted['min'] < $lo || (int) $posted['min'] > $hi) {
            return [[sprintf('The minimum length must be a whole number from %d to %d.', $lo, $hi)], $posted];
        }

        $flag = static fn (string $name): string => $posted[$name] ? '1' : '0';
        Option::setMany([
            PasswordPolicy::MIN_KEY      => (string) (int) $posted['min'],
            PasswordPolicy::CASE_KEY     => $flag('mixed_case'),
            PasswordPolicy::DIGIT_KEY    => $flag('digit'),
            PasswordPolicy::SYMBOL_KEY   => $flag('symbol'),
            PasswordPolicy::COMMON_KEY   => $flag('common'),
            PasswordPolicy::PERSONAL_KEY => $flag('personal'),
            PasswordPolicy::EXISTING_KEY => $flag('existing'),
        ]);
        PasswordPolicy::forget();

        return [[], []];
    }

    /**
     * POST — every other account must choose a new password, and is signed out
     * now. The one pressing it is exempt: they are here, signed in, and just
     * proved it.
     */
    public function resetAllPasswords(array $vars = []): void
    {
        Auth::requireRole('admin');
        TwoStep::requireConfirmed('/admin/security/signing-in/passwords');
        $me = (int) (Auth::user()['id'] ?? 0);

        $n = User::flagEveryonePasswordChange($me);
        // The version bump above already ends those sessions; their rows go
        // too, or each account's "Where this account is signed in" would go on
        // listing browsers that are no longer signed in.
        Sessions::revokeEveryoneBut($me);
        SecurityLog::record(SecurityLog::PASSWORDS_RESET, null, $me, $n . ' accounts asked for a new password');

        header('Location: ' . SecurityScreens::href('passwords', 'asked=' . $n), true, 303);
        exit;
    }

    /**
     * Sign-in address. On failure nothing is written — the form comes back
     * with what was typed, so a refused address can be corrected in place.
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function saveAddress(): array
    {
        // AN ADDRESS IN THE BOX MOVES THE SIGN-IN PAGE THERE; AN EMPTY BOX
        // LEAVES IT AT /admin/login. There is no other switch. A tick box
        // beside the address, saying whether the address counted, was a
        // second control for one decision, and nobody ticked it.
        $typed       = trim((string) ($_POST['slug'] ?? ''));
        $slug        = Slug::clean((string) ($_POST['slug'] ?? ''));
        $enabled     = $slug !== '';
        $redirectRaw = trim((string) ($_POST['redirect'] ?? ''));
        $redirect    = $redirectRaw === '/' ? '/' : Slug::cleanPath($redirectRaw);
        $redirect    = ($redirect === '' || $redirect === '/') ? $redirect : '/' . $redirect;

        $posted = ['slug' => $enabled ? $slug : $typed, 'redirect' => $redirect];
        $errors = [];

        // Something typed that is no address at all ("!!!") is refused, not
        // read as an empty box: the owner meant to move the page.
        $problem = $enabled ? LoginUrl::problem($slug) : ($typed !== '' ? LoginUrl::problem($typed) : null);
        if ($problem !== null) {
            $errors[] = $problem;
        }

        if ($redirect !== '' && $redirect !== '/') {
            $first = explode('/', trim($redirect, '/'))[0];
            if ($first === 'admin' || $first === trim((string) ADMIN_URL_SLUG, '/') || $first === $slug) {
                // Sending a turned-away visitor to the admin loops them, and
                // sending them to the sign-in page hands them the address.
                $errors[] = 'Old addresses cannot be sent into the admin or to the sign-in page.';
            }
        }

        if ($errors !== []) {
            return [$errors, $posted];
        }

        $wasEnabled = LoginUrl::enabled();
        $wasSlug    = LoginUrl::slug();

        Option::setMany([
            LoginUrl::ENABLED_KEY  => $enabled ? '1' : '0',
            LoginUrl::SLUG_KEY     => $slug,
            LoginUrl::REDIRECT_KEY => $redirect,
        ]);
        LoginUrl::forget();

        // Into the log, so "who moved the door, and when" has an answer. The
        // address itself stays out of it: the log is a list anybody reviewing
        // attacks will read, and the address is the one thing being hidden.
        $me = (int) (Auth::user()['id'] ?? 0);
        if ($enabled && (!$wasEnabled || $wasSlug !== $slug)) {
            SecurityLog::record(SecurityLog::SIGN_IN_MOVED, null, $me, 'sign-in page moved');
        } elseif (!$enabled && $wasEnabled) {
            SecurityLog::record(SecurityLog::SIGN_IN_MOVED, null, $me, 'sign-in page back at /admin/login');
        }

        return [[], []];
    }

    /**
     * After signing in and out: the switch and the fallback, one rule, or a
     * rule deleted — `_part` says which. On failure nothing is written, and
     * the form comes back as typed.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveRedirects(): array
    {
        $s    = LoginRedirection::settings();
        $part = (string) ($_POST['_part'] ?? '');

        if ($part === 'settings') {
            $on       = ($_POST['enabled'] ?? '') === '1';
            $fallback = ($_POST['fallback'] ?? '') === 'url' ? 'url' : 'dashboard';
            $url      = trim((string) ($_POST['fallback_url'] ?? ''));
            $posted   = ['part' => 'settings', 'on' => $on, 'fallback' => $fallback, 'fallback_url' => $url];
            if ($fallback === 'url' && LoginRedirection::sitePath($url) === null) {
                return [['The fallback must be an address on this site, beginning with /.'], $posted];
            }
            Option::setMany([LoginRedirection::ON_KEY => $on ? '1' : '0', LoginRedirection::FALLBACK_KEY => $fallback,
                             LoginRedirection::FALLBACK_URL_KEY => $fallback === 'url' ? $url : '']);
            return [[], []];
        }

        if ($part === 'delete') {
            $id    = (int) ($_POST['rule'] ?? 0);
            $rules = array_values(array_filter($s['rules'], static fn (array $r): bool => (int) ($r['id'] ?? 0) !== $id));
            Option::set(LoginRedirection::RULES_KEY, (string) json_encode($rules, JSON_UNESCAPED_SLASHES));
            return [[], []];
        }

        // One rule, new or edited.
        $id     = (int) ($_POST['rule'] ?? 0);
        $who    = (string) ($_POST['who'] ?? '');
        $roles  = array_values(array_intersect(array_keys(LoginRedirection::ROLES), array_map('strval', (array) ($_POST['roles'] ?? []))));
        $known  = array_map(static fn (array $u): int => (int) $u['id'], User::all());
        $users  = array_values(array_intersect($known, array_map('intval', (array) ($_POST['users'] ?? []))));
        $target = static fn (string $event): array => [
            'type'  => (string) ($_POST[$event . '_type'] ?? ''),
            'value' => ($_POST[$event . '_type'] ?? '') === 'page' ? (string) (int) ($_POST[$event . '_page'] ?? 0) : trim((string) ($_POST[$event . '_url'] ?? '')),
        ];
        $rule   = ['id' => $id, 'who' => $who, 'roles' => $roles, 'users' => $users,
                   'login' => $target('login'), 'logout' => $target('logout'), 'order' => trim((string) ($_POST['order'] ?? '0'))];
        $posted = ['part' => 'rule', 'rule' => $rule];
        $errors = [];

        if (!isset(LoginRedirection::WHO[$who])) {
            $errors[] = 'Choose who the rule is for.';
        } elseif ($who === 'role' && $roles === []) {
            $errors[] = 'Choose at least one role.';
        } elseif ($who === 'user' && $users === []) {
            $errors[] = 'Choose at least one account.';
        }
        foreach (['login' => 'signing in', 'logout' => 'signing out'] as $event => $words) {
            $t = $rule[$event];
            if ($event === 'logout' && ($t['type'] === '' || $t['type'] === 'none')) {
                $rule['logout'] = ['type' => 'none', 'value' => ''];
                continue;
            }
            if ($t['type'] === 'page') {
                $page = Page::find((int) $t['value']);
                if ($page === null || !\Cms\Models\Post::reachable($page)) {
                    $errors[] = 'Choose a published or unlisted page for after ' . $words . '.';
                }
            } elseif ($t['type'] === 'url') {
                // Placeholders are filled at sign-in; the rest must already be a path on this site.
                if (LoginRedirection::sitePath(str_replace(LoginRedirection::PLACEHOLDERS, 'x', (string) $t['value'])) === null) {
                    $errors[] = 'The address after ' . $words . ' must be on this site, beginning with /.';
                }
            } else {
                $errors[] = 'Choose where to go after ' . $words . '.';
            }
        }
        if (!ctype_digit((string) $rule['order']) || (int) $rule['order'] > 999) {
            $errors[] = 'The order is a whole number from 0 to 999.';
        }
        $posted['rule'] = $rule;
        if ($errors !== []) {
            return [$errors, $posted];
        }

        $rule['order'] = (int) $rule['order'];
        $rule['roles'] = $who === 'role' ? $roles : [];
        $rule['users'] = $who === 'user' ? $users : [];
        $rules = $s['rules'];
        $found = false;
        foreach ($rules as $i => $r) {
            if ($id > 0 && (int) ($r['id'] ?? 0) === $id) {
                $rules[$i] = $rule;
                $found     = true;
            }
        }
        if (!$found) {
            $rule['id'] = max([0, ...array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rules)]) + 1;
            $rules[]    = $rule;
        }
        Option::set(LoginRedirection::RULES_KEY, (string) json_encode(array_values($rules), JSON_UNESCAPED_SLASHES));

        return [[], []];
    }

    // ── Protection ──────────────────────────────────────────────────────────

    /** @return array{0: list<string>, 1: array<string, string>} */
    private function saveAttempts(): array
    {
        $fields = [
            Throttle::ATTEMPTS_KEY       => 'attempts',
            Throttle::MINUTES_KEY        => 'minutes',
            Throttle::ESCALATE_AFTER_KEY => 'escalate_after',
            Throttle::ESCALATE_HOURS_KEY => 'escalate_hours',
        ];
        $labels = [
            'attempts'       => 'Attempts',
            'minutes'        => 'Lockout',
            'escalate_after' => 'Longer lockout after',
            'escalate_hours' => 'Longer lockout',
        ];

        $posted = ['enabled' => ($_POST['enabled'] ?? '') === '1' ? '1' : '0'];
        $errors = [];
        $save   = [Throttle::ENABLED_KEY => $posted['enabled']];

        foreach ($fields as $key => $name) {
            $raw           = trim((string) ($_POST[$name] ?? ''));
            $posted[$name] = $raw;
            [$min, $max]   = Throttle::LIMITS[$key];
            if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
                $errors[] = sprintf('%s must be a whole number from %d to %d.', $labels[$name], $min, $max);
                continue;
            }
            $save[$key] = (string) (int) $raw;
        }

        // Per username, from every address (`AccountLock`).
        $posted['account_enabled'] = ($_POST['account_enabled'] ?? '') === '1' ? '1' : '0';
        $save[AccountLock::ENABLED_KEY] = $posted['account_enabled'];
        foreach ([AccountLock::ATTEMPTS_KEY => ['account_attempts', 'Attempts on one username'],
                  AccountLock::MINUTES_KEY  => ['account_minutes', 'The username lock']] as $key => [$name, $label]) {
            $raw           = trim((string) ($_POST[$name] ?? ''));
            $posted[$name] = $raw;
            [$min, $max]   = AccountLock::LIMITS[$key];
            if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
                $errors[] = sprintf('%s must be a whole number from %d to %d.', $label, $min, $max);
                continue;
            }
            $save[$key] = (string) (int) $raw;
        }

        $message           = trim((string) ($_POST['message'] ?? ''));
        $posted['message'] = $message;
        if (mb_strlen($message) > 200) {
            $errors[] = 'The lockout message can be at most 200 characters.';
        }
        $save[Throttle::MESSAGE_KEY] = $message;

        if ($errors !== []) {
            return [$errors, $posted];
        }

        Option::setMany($save);
        Throttle::forget();
        AccountLock::forget();

        return [[], []];
    }

    /** @return array{0: list<string>, 1: array<string, string>} */
    private function saveCaptcha(): array
    {
        $mode = (string) ($_POST['mode'] ?? '');
        if (!isset(Challenge::MODES[$mode])) {
            return [['Choose when the question is asked.'], ['mode' => $mode]];
        }
        Option::set(Challenge::MODE_KEY, $mode);
        Challenge::forget();

        return [[], []];
    }

    /**
     * Blocked addresses. The refusal that matters: a list that would turn away
     * the very address saving it — the owner's door closed on the owner, from
     * the screen (`AddressRules` has the way back from the server).
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveAddresses(): array
    {
        $mode    = (string) ($_POST['mode'] ?? '');
        $typed   = (string) ($_POST['list'] ?? '');
        $message = trim((string) ($_POST['message'] ?? ''));
        $errors  = [];
        [$list, $bad] = AddressRules::parse($typed);

        if (!isset(AddressRules::MODES[$mode])) {
            $errors[] = 'Choose what the list means.';
        }
        if ($bad !== []) {
            $errors[] = 'Not an address or a range: ' . implode(', ', array_slice($bad, 0, 5))
                . (count($bad) > 5 ? ' and ' . (count($bad) - 5) . ' more' : '') . '.';
        }
        if (count($list) > AddressRules::MAX_ENTRIES) {
            $errors[] = 'A list holds at most ' . AddressRules::MAX_ENTRIES . ' addresses and ranges.';
        }
        if (mb_strlen($message) > 255) {
            $errors[] = 'The message can be at most 255 characters.';
        }
        if ($mode === 'allow' && $list === []) {
            $errors[] = 'Letting in only the addresses on an empty list would turn everyone away. Add an address first.';
        }
        $mine = ClientIp::get();
        if ($errors === [] && AddressRules::refuses($mine, ['mode' => $mode, 'list' => $list, 'message' => ''])) {
            $errors[] = $mode === 'block'
                ? 'Your own address, ' . ClientIp::display($mine) . ', is on the list. Saving would turn you away.'
                : 'Your own address, ' . ClientIp::display($mine) . ', is not on the list. Saving would turn you away; add it first.';
        }
        if ($errors !== []) {
            return [$errors, ['mode' => $mode, 'list' => preg_split('/\R/', trim($typed)) ?: [], 'message' => $message]];
        }

        Option::setMany([
            AddressRules::MODE_KEY    => $mode,
            AddressRules::LIST_KEY    => implode("\n", $list),
            AddressRules::MESSAGE_KEY => $message,
        ]);
        AddressRules::forget();

        return [[], []];
    }

    /**
     * The names nobody may have, and whether someone looking for the ones in
     * use is written down (`Usernames`, `Enumeration`).
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function saveUsernames(): array
    {
        Option::setMany([
            Usernames::ENABLED_KEY => ($_POST['enabled'] ?? '') === '1' ? '1' : '0',
            Usernames::LIST_KEY    => implode("\n", Usernames::parse((string) ($_POST['list'] ?? ''))),
            Usernames::TRAP_KEY    => ($_POST['trap'] ?? '') === '1' ? '1' : '0',
            Enumeration::LOG_KEY   => ($_POST['log'] ?? '') === '1' ? '1' : '0',
        ]);
        Usernames::forget();

        return [[], []];
    }

    /**
     * HTTPS only: HTTP Strict Transport Security, an owner's decision.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveHttps(): array
    {
        $typed = [
            'on'         => ($_POST['enabled'] ?? '') === '1',
            'max_age'    => (int) ($_POST['max_age'] ?? 0),
            'subdomains' => ($_POST['subdomains'] ?? '') === '1',
            'preload'    => ($_POST['preload'] ?? '') === '1',
        ];
        $errors = [];
        if (!isset(Hsts::AGES[$typed['max_age']])) {
            $errors[] = 'Choose how long browsers remember it.';
        }
        if ($typed['on'] && !str_starts_with(strtolower((string) BASE_URL), 'https://')) {
            $errors[] = 'This site\'s address is not HTTPS (config.php, base_url), so there is nothing to keep browsers on.';
        }
        if ($typed['preload'] && (!$typed['subdomains'] || $typed['max_age'] < Hsts::PRELOAD_MIN_AGE)) {
            $errors[] = 'A preload list takes only a year or more, with every subdomain.';
        }
        if ($errors !== []) {
            return [$errors, $typed];
        }

        Option::setMany([
            Hsts::ON_KEY => $typed['on'] ? '1' : '0', Hsts::MAX_AGE_KEY => (string) $typed['max_age'],
            Hsts::SUBDOMAINS_KEY => $typed['subdomains'] ? '1' : '0', Hsts::PRELOAD_KEY => $typed['preload'] ? '1' : '0',
        ]);

        return [[], []];
    }

    // ── People and access ───────────────────────────────────────────────────

    /**
     * Who reads submissions and who changes forms (`Forms\Access`), refused
     * when the second is a lower role than the first.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveForms(): array
    {
        $posted  = ['read' => is_string($_POST['read'] ?? null) ? $_POST['read'] : '', 'change' => is_string($_POST['change'] ?? null) ? $_POST['change'] : ''];
        $problem = FormAccess::problem($posted['read'], $posted['change']);
        if ($problem !== null) {
            return [[$problem], $posted];
        }
        Option::setMany([FormAccess::READ_KEY => $posted['read'], FormAccess::CHANGE_KEY => $posted['change']]);

        return [[], []];
    }

    /**
     * Inactive accounts (`Accounts`). On failure nothing is written; the form
     * comes back as typed.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function saveInactive(): array
    {
        $enabled = ($_POST['enabled'] ?? '') === '1';
        $raw     = trim((string) ($_POST['days'] ?? ''));
        $roles   = Accounts::parseRoles(implode(',', array_map('strval', (array) ($_POST['roles'] ?? []))));
        $posted  = ['enabled' => $enabled ? '1' : '0', 'days' => $raw, 'roles' => $roles];

        [$min, $max] = Accounts::DAYS_LIMITS;
        if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
            return [[sprintf('Days must be a whole number from %d to %d.', $min, $max)], $posted];
        }
        if ($enabled && $roles === []) {
            return [['Choose who the rule covers, or switch it off.'], $posted];
        }

        $save = [
            Accounts::ENABLED_KEY => $posted['enabled'],
            Accounts::DAYS_KEY    => (string) (int) $raw,
            Accounts::ROLES_KEY   => implode(',', $roles),
        ];
        // SWITCHED ON, THE CLOCK STARTS NOW: nobody is suspended for the
        // months that passed while the rule was off.
        if ($enabled && !Accounts::settings()['enabled']) {
            $save[Accounts::SINCE_KEY] = gmdate('Y-m-d H:i:s');
        }
        Option::setMany($save);

        return [[], []];
    }

    /**
     * Give, renew, a new link, or revoke — `_do` says which. A link is shown
     * on the page this returns, and never again: only its hash is kept.
     *
     * @return array{errors: list<string>, typed?: array<string, string>, notice?: string|null, made?: array<string, mixed>|null, renew?: int|null}
     */
    private function saveTemporary(): array
    {
        Accounts::sweep();

        $do     = (string) ($_POST['_do'] ?? 'give');
        $id     = (int) ($_POST['user_id'] ?? 0);
        $by     = (int) (Auth::user()['id'] ?? 0);
        $access = $id > 0 ? TemporaryAccess::of($id) : null;

        if ($do === 'revoke' && $access !== null) {
            $ended = TemporaryAccess::end($id, $by);

            return ['errors' => $ended ? [] : ['That access had already ended.'],
                    'notice' => $ended ? 'Revoked. Its browsers are signed out, and its link no longer works.' : null];
        }
        if ($do === 'link' && $access !== null) {
            $token = TemporaryAccess::newLink($id);

            return ['errors' => $token === null ? ['That access is used up or has ended. Renew it to make a new link.'] : [],
                    'made'   => $token === null ? null : ['user_id' => $id, 'link' => TemporaryAccess::link($token), 'how' => 'replaced']];
        }

        // Give, or renew: the same terms. Renewing keeps the account's own
        // address, name and role.
        $renew  = $do === 'renew' && $access !== null ? $id : null;
        $posted = [
            'email' => trim((string) ($_POST['email'] ?? '')),
            'name'  => trim((string) ($_POST['name'] ?? '')),
            'role'  => (string) ($_POST['role'] ?? ''),
            'count' => trim((string) ($_POST['count'] ?? '')),
            'unit'  => (string) ($_POST['unit'] ?? ''),
            'uses'  => trim((string) ($_POST['uses'] ?? '')),
        ];
        $errors  = [];
        $seconds = TemporaryAccess::lifespan($posted['count'], $posted['unit']);
        $uses    = TemporaryAccess::uses($posted['uses']);
        if ($renew === null) {
            if (!filter_var($posted['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter the email address of the person it is for.';
            } elseif (User::emailExists($posted['email'])) {
                $errors[] = 'An account already has that email address.';
            }
            if (mb_strlen($posted['name']) > 100) {
                $errors[] = 'The name can be at most 100 characters.';
            }
            if (!isset(TemporaryAccess::ROLES[$posted['role']])) {
                $errors[] = 'Choose Editor or Author.';
            }
        }
        if ($seconds === null) {
            $errors[] = 'It lasts from an hour to 365 days.';
        }
        if ($uses === null) {
            $errors[] = sprintf('Uses must be a whole number from %d to %d.', TemporaryAccess::USES[0], TemporaryAccess::USES[1]);
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'typed' => $posted, 'renew' => $renew];
        }

        if ($renew !== null) {
            $made = ['user_id' => $renew, 'link' => TemporaryAccess::link((string) TemporaryAccess::renew($renew, (int) $seconds, (int) $uses, $by)), 'how' => 'renewed'];
        } else {
            $new  = TemporaryAccess::create($posted['email'], $posted['name'], $posted['role'], (int) $seconds, (int) $uses, $by);
            $made = ['user_id' => $new['user_id'], 'link' => TemporaryAccess::link($new['token']), 'how' => 'given'];
        }

        return ['errors' => [], 'made' => $made];
    }

    /**
     * What Temporary access is drawn from: the accounts given it, a link just
     * made, shown this once, and the form, which `?renew=ID` or a refused
     * renewal turns into that account's.
     *
     * @param array<string, mixed> $typed
     * @param array<string, mixed> $did
     * @return array<string, mixed>
     */
    private function temporary(array $typed, array $did): array
    {
        $made = $did['made'] ?? null;
        if ($made !== null) {
            $made += ['access' => TemporaryAccess::of((int) $made['user_id']), 'account' => User::find((int) $made['user_id'])];
        }
        $renew = $did === [] ? (int) ($_GET['renew'] ?? 0) : (int) ($did['renew'] ?? 0);
        $of    = $renew > 0 ? TemporaryAccess::of($renew) : null;

        return [
            'made'     => $made,
            'renewing' => $of !== null ? ['access' => $of, 'account' => User::find($renew)] : null,
            'form'     => $typed !== [] ? $typed : [
                'email' => '', 'name' => '', 'role' => 'editor',
                'count' => (string) TemporaryAccess::DEFAULT_DAYS, 'unit' => 'days', 'uses' => (string) TemporaryAccess::DEFAULT_USES,
            ],
            'accesses' => TemporaryAccess::all(),
            'now'      => time(),
        ];
    }

    // ── Activity and alerts ─────────────────────────────────────────────────

    public function activity(array $vars = []): void
    {
        Auth::requireRole('admin');
        $user = Auth::user();

        $tab = (string) ($_GET['tab'] ?? 'lockouts');
        // The Alerts tab's address before it was called Alerts.
        if ($tab === 'notifications') {
            header('Location: ' . Url::admin('security/activity') . '?tab=alerts', true, 302);
            exit;
        }
        if (!isset(self::LOG_TABS[$tab])) {
            $tab = 'lockouts';
        }
        if ($tab === 'alerts') {
            // Settings, not a log: asked for again like every other
            // Security settings screen.
            TwoStep::requireConfirmed('/admin/security/activity?tab=alerts');
            $this->renderAlerts([], false);
            return;
        }

        // An admin list: `page`, whatever the site calls its own lists'.
        $page    = Paging::current('page');
        $perPage = 50;
        $result  = match ($tab) {
            'lockouts'    => Throttle::page($page, $perPage),
            'failed'      => SecurityLog::page([SecurityLog::SIGN_IN_FAILED], $page, $perPage),
            'enumeration' => SecurityLog::page([SecurityLog::ENUMERATION], $page, $perPage),
            'changes'     => SecurityLog::page([SecurityLog::CHANGE], $page, $perPage),
            default       => SecurityLog::page([SecurityLog::SIGN_IN], $page, $perPage),
        };
        $rows       = $result['items'];
        $total      = $result['total'];
        $totalPages = max(1, (int) ceil($total / $perPage));
        $lifted     = in_array($_GET['lifted'] ?? '', ['address', 'name'], true) ? (string) $_GET['lifted'] : '';

        $this->render('security/activity.php', SecurityScreens::SCREENS['activity'], compact(
            'user', 'tab', 'rows', 'total', 'page', 'totalPages', 'lifted'
        ));
    }

    /**
     * POST — the Alerts tab. Refused, nothing is written and the form
     * comes back as typed. A channel switched on starts reading the log at its
     * end: switching Slack on must not post a year of history.
     */
    public function saveAlerts(array $vars = []): void
    {
        Auth::requireRole('admin');
        TwoStep::requireConfirmed('/admin/security/activity?tab=alerts');

        $before = Alerts::settings();
        $save   = [Alerts::NEW_DEVICE_KEY => ($_POST['new_device'] ?? '') === '1' ? '1' : '0'];
        $errors = [];
        $end    = (string) (int) \Cms\Database\Database::getInstance()->query('SELECT COALESCE(MAX(id), 0) FROM security_log')->fetchColumn();

        foreach (Alerts::CHANNELS as $ch => $label) {
            $on     = ($_POST[$ch . '_on'] ?? '') === '1';
            $events = Alerts::eventList(implode(',', array_map('strval', (array) ($_POST[$ch . '_events'] ?? []))));
            $save[Alerts::key($ch, 'on')]     = $on ? '1' : '0';
            $save[Alerts::key($ch, 'events')] = implode(',', $events);
            if ($on && $events === []) {
                $errors[] = $label . ': choose what to send, or switch it off.';
            }

            if ($ch === 'email') {
                $typed = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($_POST['email_to'] ?? '')) ?: []), 'strlen'));
                $bad   = array_values(array_filter($typed, static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) === false));
                if ($bad !== []) {
                    $errors[] = 'Email: not an address — ' . implode(', ', array_slice($bad, 0, 5)) . '.';
                }
                $save[Alerts::key($ch, 'to')] = implode(', ', array_unique($typed));
            } else {
                $url = trim((string) ($_POST[$ch . '_url'] ?? ''));
                if (($on || $url !== '') && ($problem = Alerts::urlProblem($url)) !== null) {
                    $errors[] = $label . ': ' . $problem;
                }
                $save[Alerts::key($ch, 'url')] = $url;
            }

            if ($ch === 'webhook') {
                $secret = (string) ($_POST['webhook_secret'] ?? '');
                if (($_POST['webhook_secret_clear'] ?? '') === '1') {
                    $save[Alerts::key($ch, 'secret')] = '';
                } elseif ($secret !== '') {
                    if (strlen($secret) < 16 || strlen($secret) > 255) {
                        $errors[] = 'Webhook: a signing secret is 16 to 255 characters.';
                    }
                    $save[Alerts::key($ch, 'secret')] = $secret;
                }
            }

            if ($on && !$before[$ch]['on']) {
                $save[Alerts::key($ch, 'cursor')] = $end;
            }
        }

        if ($errors === []) {
            Option::setMany($save);
        }
        $this->renderAlerts($errors, $errors === [], $errors === [] ? [] : $_POST);
    }

    /** POST — one test message on one channel, with what is saved. Post / redirect / get. */
    public function testAlert(array $vars = []): void
    {
        Auth::requireRole('admin');
        TwoStep::requireConfirmed('/admin/security/activity?tab=alerts');

        $channel = (string) ($_POST['channel'] ?? '');
        if (isset(Alerts::CHANNELS[$channel])) {
            Alerts::sendTest($channel);
        }

        header('Location: ' . Url::admin('security/activity') . '?tab=alerts&tested=' . rawurlencode($channel), true, 303);
        exit;
    }

    /**
     * @param list<string>         $errors
     * @param array<string, mixed> $posted  what was sent, when a save was refused
     */
    private function renderAlerts(array $errors, bool $saved, array $posted = []): void
    {
        $tested = (string) ($_GET['tested'] ?? '');
        $this->render('security/activity.php', SecurityScreens::SCREENS['activity'], [
            'user'       => Auth::user(),
            'tab'        => 'alerts',
            'rows'       => [],
            'total'      => 0,
            'page'       => 1,
            'totalPages' => 1,
            'lifted'     => '',
            'alerts'     => Alerts::settings(),
            'newDevice'  => Alerts::newDeviceMail(),
            'errors'     => $errors,
            'saved'      => $saved,
            'posted'     => $posted,
            'tested'     => isset(Alerts::CHANNELS[$tested]) ? $tested : '',
            'admins'     => Alerts::recipients(''),
            'emailSends' => Alerts::emailSends(),
        ]);
    }

    /** POST — let a locked-out address, or a locked name, back in early. Post / redirect / get. */
    public function lift(array $vars = []): void
    {
        Auth::requireRole('admin');

        $row = Throttle::find((int) ($vars['id'] ?? 0));
        $url = Url::admin('security/activity') . '?tab=lockouts';
        if ($row !== null && Throttle::lift((int) $row['id'], (int) (Auth::user()['id'] ?? 0))) {
            $url .= '&lifted=' . ($row['username'] !== null ? 'name' : 'address');
        }

        header('Location: ' . $url, true, 303);
        exit;
    }

    // ── Rendering ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $data */
    private function render(string $template, string $pageTitle, array $data): void
    {
        extract($data, EXTR_SKIP);

        ob_start();
        require ROOT_PATH . '/admin/templates/' . $template;
        $pageContent = ob_get_clean();

        require ROOT_PATH . '/admin/templates/layout.php';
    }
}
