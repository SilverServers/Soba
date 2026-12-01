<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Mail\Layout;
use Cms\Mail\Mailer;
use Cms\Mail\Samples;

/**
 * ONE EMAIL'S WORDING (Settings → Email → Emails, `Mail\Emails`): its
 * subject, heading, opening and closing, saved as typed, or put back to the
 * CMS's; previewed in the site's layout from sample values as it is typed,
 * before it is saved (`Mail\Samples`, written by the email's own sender); and
 * sent as a test, with the saved wording, to an address typed, even while
 * Do not send is on, as Settings → Email's test is. For administrators, as
 * Settings → Email is.
 *
 *   GET  /admin/settings/email/{key}        its screen
 *   POST /admin/settings/email/{key}        do=save | preview | reset
 *   POST /admin/settings/email/{key}/test   a test to test_to
 */
final class EmailWordingController
{
    public const ROLE = 'admin';

    /** What the last save, put back or test did, shown once. */
    private const NOTE = 'email_wording';

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $key  = $this->key($vars);
        $note = is_array($_SESSION[self::NOTE] ?? null) && ($_SESSION[self::NOTE]['key'] ?? '') === $key ? $_SESSION[self::NOTE] : null;
        unset($_SESSION[self::NOTE]);
        $this->render($key, null, [], $note);
    }

    public function save(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $key   = $this->key($vars);
        $typed = [];
        foreach (Emails::PARTS as $part) {
            $typed[$part] = (string) ($_POST[$part] ?? '');
        }
        $do = (string) ($_POST['do'] ?? 'save');
        if ($do === 'reset') {
            Emails::reset($key);
            $this->back($key, ['said' => 'reset']);
        }
        if ($do === 'preview') {
            $this->render($key, $typed, Emails::problems($key, $typed), ['said' => 'preview']);
            return;
        }
        $errors = Emails::save($key, $typed);
        if ($errors !== []) {
            http_response_code(422);
            $this->render($key, $typed, $errors, null);
            return;
        }
        $this->back($key, ['said' => 'saved']);
    }

    public function test(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $key = $this->key($vars);
        $to  = trim((string) ($_POST['test_to'] ?? ''));
        $how = Mailer::transportName();
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->back($key, ['said' => 'tested', 'ok' => false, 'to' => $to, 'how' => $how, 'why' => 'that is not an email address']);
        }
        $mail = Samples::compose($key);
        // A TEST GOES EVEN WHILE SENDING IS PAUSED, so the wording can be tried first.
        $ok = Mailer::send([$to], '[Test] ' . $mail['subject'], $mail['text'],
            ['heading' => $mail['heading'], 'test' => true, 'reply_to' => Mailer::adminAddress()]);
        $this->back($key, ['said' => 'tested', 'ok' => $ok, 'to' => $to, 'how' => $how, 'why' => $ok ? '' : Mailer::lastError()]);
    }

    /** An email this site sends, else the admin's not-found page. */
    private function key(array $vars): string
    {
        $key = (string) ($vars['key'] ?? '');
        if (!Emails::exists($key) || !Emails::groupShown((string) Emails::LIST[$key]['group'])) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            exit;
        }

        return $key;
    }

    /** Back to its screen, saying once what was done; a reload does nothing again. @param array<string, mixed> $note */
    private function back(string $key, array $note): never
    {
        $_SESSION[self::NOTE] = ['key' => $key] + $note;
        header('Location: ' . Url::admin('settings/email/' . $key), true, 303);
        exit;
    }

    /**
     * Its screen: the wording as typed, or as it sends; and its preview, from
     * sample values, worded the same.
     *
     * @param array<string, string>|null $typed
     * @param list<string>               $errors
     * @param array<string, mixed>|null  $note
     */
    private function render(string $key, ?array $typed, array $errors, ?array $note): void
    {
        $user    = Auth::user();
        $email   = Emails::LIST[$key];
        $words   = $typed ?? Emails::wording($key);
        $mail    = $typed !== null ? Emails::trying($key, $typed, static fn (): array => Samples::compose($key)) : Samples::compose($key);
        $preview = Layout::html($mail['subject'], $mail['text'], $mail['heading']);
        $edited  = Emails::edited($key);
        $off     = Emails::isOff($key);

        $pageTitle   = (string) $email['label'];
        $currentPage = 'settings/email';

        ob_start();
        require ROOT_PATH . '/admin/templates/settings/email-wording.php';
        $pageContent = ob_get_clean();
        require ROOT_PATH . '/admin/templates/layout.php';
    }
}
