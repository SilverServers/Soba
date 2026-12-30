<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Auth\Auth;
use Cms\Commerce\Webhooks;
use Cms\Controllers\Admin\SecurityController;
use Cms\ContentType\Registry;
use Cms\Helpers\Modules;
use Cms\Helpers\Slug;
use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Rentals\Item;
use Cms\Site\Language;
use Cms\Site\SettingsPages;
use Cms\Site\Words;

/**
 * WHAT IS ON EACH SCREEN OF SETTINGS, for Find: every section by its heading,
 * the settings in it by theirs, and other words people have for it. Security's
 * sections are here by `SecurityScreens`, a site's own settings pages by what
 * they declare, and an account's own screen by its panels.
 *
 * A heading listed here has an address of its own on its screen (`id()`, which
 * `panel_title()` prints), so what Find opens is the section and not the top of
 * a long page. `admin/bin/check-find.php` holds the list to the screens, both
 * ways: a heading or a setting on a screen and not here fails it, and so does
 * one here that no screen has.
 */
final class SettingsSections
{
    /**
     * Screen => heading => [the settings under it, other words for it, and the
     * tab it is on]. `{second}` is the second language's name.
     *
     * @var array<string, array<string, array{0: list<string>, 1?: string, 2?: string}>>
     */
    public const SCREENS = [
        'settings/general' => [
            'Identity'         => [['Site title', 'Tagline', 'Footer text', 'Site language', 'Second language'], 'name logo copyright bilingual translate french'],
            'In {second}'      => [['Site title in {second}', 'Tagline in {second}', 'Footer text in {second}'], 'translation'],
            'Dates and times'  => [['Timezone', 'Date format', 'Time format'], 'time zone clock'],
            'Reading'          => [['Entries per page'], 'posts pagination'],
            'Media'            => [['Every picture needs alt text'], 'images accessibility'],
            'Membership'       => [['Anyone can make an account'], 'members register sign up registration'],
            'Assistant'        => [['Monthly spend limit'], 'ai budget'],
            'Spam protection'  => [['Sign-in pages', 'Forms\' Captcha field', 'Site key', 'Secret key'], 'captcha recaptcha hcaptcha bots'],
        ],
        'settings/branding' => [
            'Logo'         => [['For light backgrounds', 'For dark backgrounds'], 'brand'],
            'Sign-in page' => [['Theme', 'Words of the site\'s own'], 'login'],
        ],
        'settings/admin-themes' => [
            'Make a theme' => [['Theme name', 'Start from'], 'colours colors appearance dark'],
        ],
        'settings/business' => [
            'Name'            => [['Business name', 'Short name']],
            'Contact'         => [['Email', 'Phone numbers'], 'telephone text messages'],
            'Opening hours'   => [['By appointment', 'Hours as written', 'Opens', 'Closes'], 'open closed schedule holidays'],
            'Place'           => [['Street address', 'Town or city', 'Province or state', 'Postal code', 'Country'], 'location map'],
            'Service areas'   => [[], 'towns regions'],
            'Social profiles' => [[], 'facebook instagram linkedin youtube x twitter'],
        ],
        'settings/seo' => [
            'Homepage'                  => [['Homepage title', 'Homepage description'], 'meta'],
            'Sharing image'             => [['Default image', 'Or an image elsewhere, by its address'], 'open graph og social preview'],
            'Title patterns'            => [['Separator'], 'meta templates', 'titles'],
            'Archives'                  => [['Archive title', 'Archive description', 'Archive sharing image', 'Or an image elsewhere, by its address'], 'lists meta', 'archives'],
            'Organisation'              => [['Organisation type', 'Organisation name', 'Website', 'Organisation logo', 'Or a logo elsewhere, by its address'], 'schema structured data organization json-ld', 'schema'],
            'robots.txt'                => [['Contents'], 'crawlers search engines index', 'robots'],
            'Analytics and Tag Manager' => [['Google Analytics measurement ID', 'Tag Manager container ID'], 'ga4 gtm statistics visitors tracking', 'google'],
            'Search Console'            => [['Verification code'], 'google webmaster', 'google'],
            'Asking visitors'           => [['Ask visitors before measuring', 'What the question says', 'The page it links to'], 'cookie consent banner privacy gdpr', 'google'],
            'Events'                    => [['Send clicks on phone numbers and email addresses'], 'conversions analytics', 'google'],
        ],
        'settings/permalinks' => [
            'Address ending'      => [['End addresses with a slash'], 'trailing url'],
            'Pages'               => [[], 'url address'],
            'Content types'       => [[], 'url address slug'],
            'Changing an address' => [[], 'redirect move url'],
        ],
        'settings/fonts' => [
            'Adobe Fonts' => [['Web project ID'], 'typekit typeface typography'],
        ],
        'settings/email' => [
            'Sending'           => [['Do not send'], 'mail delivery brevo smtp microsoft 365'],
            'Sender'            => [['From address', 'From name'], 'reply'],
            'Sending server'    => [['SMTP host', 'Port', 'Encryption', 'Username', 'Password'], 'mail server brevo microsoft 365 office outlook'],
            'Test submissions'  => [['Test address', 'Test inbox'], 'forms'],
            'Send a test email' => [['Send to'], 'mail check'],
        ],
        'settings/commerce' => [
            'Money'                         => [['Currency', 'Shop country', 'Shop province or state', 'Order notifications'], 'dollars'],
            'Delivery'                      => [['Delivery country', 'Delivery province or state', 'Delivery costs', 'Free over', 'Customers can collect their order', 'Where and when to collect', 'What to tell customers'], 'shipping postage pickup rates zones'],
            'Tax'                           => [['Tax country', 'Tax province or state', 'Tax name', 'Rate (%)', 'My prices already include tax'], 'gst pst hst vat'],
            'How customers pay'             => [['What to call it', 'How to pay'], 'payment methods e-transfer cheque cash'],
            'Unpaid orders'                 => [['Cancel an unpaid order after', 'Remind the customer to pay the day before'], 'reminder'],
            'Google Shopping and Instagram' => [['Product feed'], 'merchant catalogue facebook'],
            'Card payments'                 => [[], 'stripe credit card checkout'],
            'Receipts and the checkout'     => [['Business name', 'Address', 'Tax registration name', 'Registration number', 'Tax registration numbers', 'Terms a customer agrees to', 'Offer a box for news and offers at the checkout'], 'invoice newsletter conditions'],
            'Emails to customers'           => [['Payment received', 'Sent or collected', 'Refunded'], 'order mail'],
            'Stock'                         => [['Running low at', 'Email me when a product or option runs low, and when it sells out'], 'inventory'],
            'Wording'                       => [[], 'basket cart bag buy button thank you words'],
        ],
        'settings/bookings' => [
            'Groups'             => [['Gap after a group', 'People out at once'], 'capacity party size'],
            'Booking online'     => [['Closes', 'A place is held while it is paid for'], 'cut-off reservation'],
            'Cancellation terms' => [[], 'refund policy'],
            'Waiver'             => [['A Shop manager may', 'Change the documents customers sign'], 'liability release documents'],
            'Emails'             => [['Requests go to', 'Reminder', 'Thank-you', 'Review link'], 'booking mail'],
        ],
        'settings/rentals' => [
            'Days and prices'               => [['A span is priced by', 'Days we are closed are not charged', 'Pickup and return', 'Due back by', 'Turnaround', 'Longest rental online'], 'closed hours'],
            'Paying and deposits'           => [['Units are held while they are paid for', 'A deposit is held on the card for up to', 'The most a rental\'s deposits come to', 'A reservation\'s deposit'], 'damage hold payment'],
            'Fees'                          => [['Fee name'], 'charges amount tax cleaning insurance'],
            'Charges at return'             => [[], 'late damage'],
            'Delivery'                      => [['Renters can ask for delivery', 'Delivery terms'], 'drop off'],
            'The checkout asks'             => [['The renter\'s street address', 'The renter\'s country and province', 'The time they pick up', 'Where it will be used'], 'questions'],
            'At the counter'                => [['A Shop manager may'], 'pick up photo identification documents'],
            'Reservation requests'          => [['Requests go to'], 'email'],
            'Cancellation and refund terms' => [[], 'policy'],
        ],
        'settings/api' => [
            'Keys'                  => [['Make a key for', 'It may also write: set counts and move orders'], 'token access integration'],
            'Webhooks'              => [['Tell this address', 'When'], 'integration notify'],
            'Deliveries'            => [[], 'webhook log'],
            'How a program uses it' => [[], 'documentation'],
        ],
        'tickets/settings' => [
            'Notifications'                      => [['New tickets email'], 'mail alerts'],
            'Topics'                             => [['One per line'], 'departments categories'],
            'Where customers read their tickets' => [['Host name', 'Page with the form'], 'address portal'],
            'Mailbox for email replies'          => [['Address', 'Password', 'Mail server (IMAP)', 'Port', 'Filed replies go to'], 'imap inbox'],
        ],
        // A person's own account (Users → Edit, on themselves).
        self::ACCOUNT => [
            'Account'                        => [['Username', 'Name shown on posts', 'Email', 'Role', 'Last seen'], 'my profile'],
            'Admin theme'                    => [['Admin theme', 'Corners'], 'dark colours colors rounded appearance'],
            'Password'                       => [['Current password', 'New password', 'Confirm new password'], 'change my'],
            'Two-step sign-in'               => [['Browsers that skip the second step'], 'authenticator app 2fa mfa two-factor code phone backup codes'],
            'Passkeys'                       => [['Name of a passkey'], 'sign in fingerprint face touch id windows hello security key webauthn'],
            'Where this account is signed in' => [[], 'sessions devices browsers sign out everywhere'],
        ],
    ];

    /** The key of a person's own account among the screens. */
    public const ACCOUNT = 'account';

    /** @var array<string, array{0: list<string>, 1: string}> Security's section => [the settings in it, other words for it] */
    public const SECURITY = [
        'passkeys'  => [['Name of a passkey'], 'sign in fingerprint face touch id windows hello security key webauthn'],
        'two-step'  => [['Authentication methods', 'Authenticator app', 'A code by email', 'Who must use it', 'Required for', 'Grace period', 'Remembered browsers', 'Codes by email', 'A browser skips the second step for', 'An emailed code works for'], 'sign in 2fa mfa two-factor'],
        'by-email'  => [['Who may'], 'sign in passwordless magic link'],
        'passwords' => [['Minimum length', 'Also require', 'Capital and small letters', 'A number', 'A symbol', 'Refuse', 'The passwords everybody tries first', 'Passwords made of the account\'s own name or the site\'s', 'Ask for a new password at sign-in when an old one breaks this rule', 'Everyone chooses a new password'], 'policy reset'],
        'address'   => [['Address', 'Old addresses', 'Send signed-out visitors to'], 'sign in log in login url hide slug'],
        'redirects' => [['Send accounts where the rules say', 'Rules', 'When a rule\'s page is gone', 'The fallback address', 'Who it is for', 'After signing in', 'After signing out', 'A rule\'s order'], 'login redirect logout'],
        'attempts'  => [['Limit sign-in attempts', 'Attempts before a lockout', 'Lockout (minutes)', 'Longer lockout', 'After this many lockouts in a day', 'Lock out for (hours)', 'Per username', 'Limit attempts on one username', 'Lock the username for (minutes)', 'Lockout message', 'What a locked-out visitor reads'], 'login protection brute force lock'],
        'captcha'   => [['The sign-in pages ask a question'], 'recaptcha hcaptcha bots'],
        'addresses' => [['The list', 'Addresses and ranges', 'What a turned-away address sees'], 'blocking ip ban allow'],
        'usernames' => [['Refuse these usernames', 'Usernames', 'Lock out an address that signs in as one of them', 'Where usernames are given away'], 'enumeration author'],
        'https'     => [['Tell browsers to use only HTTPS on this site', 'Browsers remember it for', 'Every subdomain too', 'Ask to be preloaded'], 'hsts ssl certificate'],
        'files'     => [['What differs'], 'integrity malware changed'],
        'temporary' => [['Give someone temporary access', 'Temporary accounts'], 'contractor developer guest link'],
        'inactive'  => [['Suspend an account nobody has used', 'Suspended accounts'], 'dormant unused'],
        'forms'     => [['Who reads submissions', 'Who changes forms'], 'inbox entries roles permissions privacy'],
        'alerts'    => [['Who alerts go to', 'A new sign-in', 'Signing secret', 'Send when'], 'notifications slack webhook email'],
    ];

    /** The id a heading has on its screen: where a link to its section lands. */
    public static function id(string $title): string
    {
        $slug = Slug::clean($title);

        // A heading in letters an address has none of still has one of its own.
        return 'section-' . ($slug !== '' ? $slug : substr(md5($title), 0, 8));
    }

    /** The id of a heading drawn on the page being answered, or null when Find has none of that name there. */
    public static function idHere(string $title): ?string
    {
        $path = AdminMenu::here();
        if (preg_match('~^/admin/users/\d+/edit$~', $path) === 1) {
            return isset(self::SCREENS[self::ACCOUNT][$title]) ? self::id($title) : null;
        }
        $key = substr($path, strlen('/admin/'));
        if (str_starts_with($key, 'site-settings/')) {
            return self::id($title);
        }

        return isset(self::on($key)[$title]) ? self::id($title) : null;
    }

    /**
     * What a screen of settings has, as it is drawn now: heading => [settings,
     * other words, tab]. A section drawn only where there is something for it
     * is left out where there is not.
     *
     * @return array<string, array{0: list<string>, 1: string, 2: string}>
     */
    public static function on(string $screen): array
    {
        $second = Language::ALL[Language::second()] ?? '';
        $out    = [];
        foreach (self::SCREENS[$screen] ?? [] as $title => $section) {
            if (str_contains($title, '{second}') && $second === '') {
                continue;
            }
            if (match ($screen . ' ' . $title) {
                'settings/general Assistant'        => !Modules::enabled('assistant'),
                'settings/permalinks Content types' => Registry::all() === [],
                'settings/api Deliveries'           => Webhooks::recent() === [],
                default                             => false,
            }) {
                continue;
            }
            $named = static fn (string $words): string => str_replace('{second}', $second, $words);
            $out[$named($title)] = [array_map($named, $section[0]), $section[1] ?? '', $section[2] ?? ''];
        }
        // WHO CHANGES THE DOCUMENTS is among the counter's steps where something is rented.
        if ($screen === 'settings/bookings' && Item::types() !== []) {
            $out['Waiver'][0] = [];
        }
        // THE LISTS THAT ARE KEPT ELSEWHERE: each email a site sends, and each word.
        if ($screen === 'settings/email') {
            foreach (Emails::shown() as $group => $keys) {
                $out[Emails::GROUPS[$group]] = [array_map(static fn (string $key): string => (string) Emails::LIST[$key]['label'], $keys), 'wording mail', ''];
            }
        }
        if ($screen === 'settings/words') {
            foreach (Words::sources() as $source) {
                foreach ($source['parts'] as $part) {
                    $out[$part['title']] = [array_map(static fn (string $key): string => Words::about($key)[0], array_merge(...array_values($part['groups']))), 'wording words labels translate', ''];
                }
            }
        }

        return $out;
    }

    /**
     * Every section the signed-in account may open, of the screens `$rows` has.
     *
     * @param array<string, string> $rows  an admin address => what the column calls the screen there
     * One of the site's phrases is opened by itself, `each` and the phrase: its
     * screen's search starts with it.
     *
     * @return list<array{title: string, settings: list<string>, words: string, screen: string, href: string, each?: string}>
     */
    public static function all(array $rows): array
    {
        $out = [];
        $add = static function (string $title, array $settings, string $words, string $screen, string $href) use (&$out): void {
            $out[] = ['title' => $title, 'settings' => array_values($settings), 'words' => $words, 'screen' => $screen, 'href' => $href];
        };
        foreach ([...array_diff(array_keys(self::SCREENS), [self::ACCOUNT]), 'settings/words'] as $screen) {
            $called = $rows['/admin/' . $screen] ?? null;
            if ($called === null) {
                continue;
            }
            foreach (self::on($screen) as $title => [$settings, $words, $tab]) {
                $add($title, $settings, $words, $called, Url::admin($screen) . ($tab !== '' ? '?tab=' . $tab : '') . '#' . self::id($title));
                if ($screen === 'settings/words') {
                    $out[array_key_last($out)]['each'] = Url::admin($screen) . '?find=';
                }
            }
        }
        foreach (SettingsPages::all() as $key => $page) {
            $called = $rows['/admin/site-settings/' . $key] ?? null;
            if ($called === null) {
                continue;
            }
            foreach ((array) $page['sections'] as $section) {
                $title = (string) $section['label'];
                $add($title, array_map(static fn (array $field): string => (string) ($field['label'] ?? ''), (array) $section['fields']), '', $called,
                    Url::admin('site-settings/' . $key) . '#' . self::id($title));
            }
        }
        foreach (SecurityScreens::SECTIONS as $screen => $sections) {
            $called = $rows['/admin/security/' . $screen] ?? null;
            if ($called === null) {
                continue;
            }
            foreach ($sections as $section => [$title]) {
                $add($title, self::SECURITY[$section][0], self::SECURITY[$section][1], $called, SecurityScreens::href($section));
            }
        }
        if (isset($rows['/admin/security/activity'])) {
            foreach (array_diff_key(SecurityController::LOG_TABS, SecurityScreens::SECTIONS['activity']) as $tab => $title) {
                $add($title, [], 'log history audit', $rows['/admin/security/activity'], Url::admin('security/activity') . '?tab=' . $tab);
            }
        }
        // ONE'S OWN ACCOUNT, whatever the role: each may open it.
        $me = (int) (Auth::user()['id'] ?? 0);
        if ($me > 0) {
            foreach (self::SCREENS[self::ACCOUNT] as $title => $section) {
                $add($title === 'Account' ? 'Your account' : $title, $section[0], $section[1] ?? '', 'Your account', Url::admin('users/' . $me . '/edit') . '#' . self::id($title));
            }
        }

        return $out;
    }
}
