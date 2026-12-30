<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Helpers\Url;
use Cms\Models\Form;
use Cms\Tickets\Files;
use Cms\Tickets\Mailbox;
use Cms\Tickets\Portal;
use Cms\Tickets\Settings;
use Cms\Tickets\Store;
use Cms\Tickets\Text;
use Cms\Tickets\TicketMail;
use Cms\Tickets\Tickets;

/**
 * TICKETS: the support tickets' own pool, beside Forms (`Tickets\Tickets`).
 *
 *   /admin/tickets             the list (?status=open|needs|waiting|closed|all|spam, ?mine=1, ?q=…);
 *                              open is both kinds: needs a reply, and waiting on the customer
 *   /admin/tickets/{number}    a ticket: what they sent, the conversation, a reply or a note
 *   /admin/tickets/new         a ticket opened for someone who phoned or called in
 *   /admin/tickets/settings    alerts, topics, the customers' pages, the mailbox for email replies
 *
 * Editors and administrators see and answer tickets and can be assigned them;
 * Settings, with the mailbox's password and who is alerted, is the
 * administrators'. Every POST carries the admin's form token, which the front
 * controller checks before this runs.
 */
final class TicketController
{
    /** The list's filters: open is both kinds of open. */
    private const FILTERS = ['open', 'needs', 'waiting', 'closed', 'all', 'spam'];

    private const PER_PAGE = 25;

    /** @return array<string, mixed> the signed-in user */
    private function begin(string $role = 'editor'): array
    {
        Auth::requireRole($role);
        return Auth::user() ?? [];
    }

    private function ticket(array $vars): array
    {
        $t = Store::byNumber((int) ($vars['number'] ?? 0));
        if ($t === null) {
            $this->back('tickets');
        }
        return $t;
    }

    private function back(string $to): never
    {
        header('Location: ' . Url::admin($to), true, 303);
        exit;
    }

    // ----------------------------------------------------------------
    // The list
    // ----------------------------------------------------------------

    public function index(array $vars = []): void
    {
        $user   = $this->begin();
        $status = in_array($_GET['status'] ?? 'open', self::FILTERS, true) ? (string) ($_GET['status'] ?? 'open') : 'open';
        $mine   = ($_GET['mine'] ?? '') === '1';
        $q      = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
        $list   = Store::page($status, $mine ? (int) ($user['id'] ?? 0) : null, $q, max(1, (int) ($_GET['page'] ?? 1)), self::PER_PAGE);
        $counts = Store::counts();
        $people = Store::assignable();
        Files::sweep();

        $pageTitle = 'Tickets';
        require ROOT_PATH . '/admin/templates/tickets/list.php';
    }

    public function handleBulk(array $vars = []): void
    {
        $user   = $this->begin();
        $action = (string) ($_POST['bulk_action'] ?? '');
        $ids    = array_map('intval', array_filter((array) ($_POST['ids'] ?? []), 'is_numeric'));
        foreach ($ids as $number) {
            $t = Store::byNumber($number);
            if ($t === null) {
                continue;
            }
            match ($action) {
                'read'   => Store::markRead($t),
                'unread' => Store::markRead($t, false),
                'close'  => Store::setStatus($t, 'closed', (int) $user['id'], Tickets::who($user)),
                'delete' => Store::delete($t),
                default  => null,
            };
        }
        $return = (string) ($_POST['return'] ?? '');
        $this->back(preg_match('~^tickets(\?[A-Za-z0-9=&%._+-]*)?$~', $return) === 1 ? $return : 'tickets');
    }

    // ----------------------------------------------------------------
    // A ticket
    // ----------------------------------------------------------------

    public function show(array $vars = []): void
    {
        $this->begin();
        $t = $this->ticket($vars);
        if (!(bool) $t['is_read']) {
            Store::markRead($t);
            $t['is_read'] = 1;
        }
        $messages = Store::messages($t, true);
        $form     = $t['form_id'] !== null ? Form::find((int) $t['form_id']) : null;
        $people   = Store::assignable();
        $topics   = Settings::topics();

        $pageTitle   = 'Ticket #' . $t['number'];
        $sidebarHere = '/admin/tickets';
        require ROOT_PATH . '/admin/templates/tickets/show.php';
    }

    /** A reply to the customer (emailed), or an internal note (never sent). */
    public function handleReply(array $vars = []): void
    {
        $user    = $this->begin();
        $t       = $this->ticket($vars);
        $kind    = ($_POST['kind'] ?? 'reply') === 'note' ? 'note' : 'reply';
        $body    = Text::clean((string) ($_POST['body'] ?? ''));
        $folders = Files::posted($_POST);
        [$uploaded, $refused] = self::postedUploads();
        $folders = array_merge($folders, $uploaded);
        $to      = 'tickets/' . $t['number'];
        if ($refused !== []) {
            $this->back($to . '?refused=' . rawurlencode(implode(' ', $refused)) . '#composer');
        }
        if ($body === '' && $folders === []) {
            $this->back($to . '?empty=1#composer');
        }
        if ($kind === 'reply' && $t['status'] === 'spam') {
            $this->back($to . '?spam=1#composer');
        }
        $after = in_array($_POST['after'] ?? '', ['open', 'waiting', 'closed'], true) ? (string) $_POST['after'] : 'waiting';
        $mid   = Store::add($t, $kind, $body !== '' ? $body : '(attached)', Tickets::who($user), (int) $user['id'], 'staff', $folders, null,
            $kind === 'reply' ? $after : null);
        if ($kind === 'reply') {
            $sent = TicketMail::reply(Store::get((int) $t['id']) ?? $t, $mid);
            $this->back($to . '?' . ($sent ? 'sent' : 'unsent') . '=1#m' . $mid);
        }
        $this->back($to . '?noted=1#m' . $mid);
    }

    public function handleUpdate(array $vars = []): void
    {
        $user = $this->begin();
        $t    = $this->ticket($vars);
        $who  = Tickets::who($user);
        $uid  = (int) $user['id'];
        if (isset($_POST['status']) && in_array($_POST['status'], Store::STATUSES, true)) {
            Store::setStatus($t, (string) $_POST['status'], $uid, $who);
            $t = Store::get((int) $t['id']) ?? $t;
        }
        if (array_key_exists('assigned_to', $_POST)) {
            $to = (string) $_POST['assigned_to'] === '' ? null : (int) $_POST['assigned_to'];
            if ($to === null || isset(Store::assignable()[$to])) {
                Store::assign($t, $to, $uid, $who);
                $t = Store::get((int) $t['id']) ?? $t;
            }
        }
        if (isset($_POST['topic']) && is_string($_POST['topic'])) {
            Store::setTopic($t, $_POST['topic'], $uid, $who);
        }
        $this->back('tickets/' . $t['number'] . '?saved=1');
    }

    public function handleUnread(array $vars = []): void
    {
        $this->begin();
        Store::markRead($this->ticket($vars), false);
        $this->back('tickets');
    }

    public function handleDelete(array $vars = []): void
    {
        $this->begin();
        Store::delete($this->ticket($vars));
        $this->back('tickets?deleted=1');
    }

    // ----------------------------------------------------------------
    // A ticket for someone who phoned or called in
    // ----------------------------------------------------------------

    public function showCreate(array $vars = []): void
    {
        $this->begin();
        $topics = Settings::topics();
        $old    = [];
        $errors = [];
        $pageTitle = 'New ticket';
        require ROOT_PATH . '/admin/templates/tickets/new.php';
    }

    public function handleCreate(array $vars = []): void
    {
        $user = $this->begin();
        $old  = [];
        foreach (['name', 'email', 'phone', 'website', 'topic', 'subject', 'body', 'notify'] as $k) {
            $old[$k] = is_string($_POST[$k] ?? null) ? (string) $_POST[$k] : '';
        }
        $f = [
            'name'    => Text::clip($old['name'], 150),
            'email'   => strtolower(Text::clip($old['email'], 255)),
            'phone'   => Text::clip($old['phone'], 50),
            'website' => Text::clip($old['website'], 255),
            'topic'   => Text::clip($old['topic'], 80),
            'subject' => Text::clip($old['subject'], 200),
            'body'    => Text::clean($old['body']),
        ];
        $errors = [];
        if ($f['name'] === '') {
            $errors['name'] = 'Name: whose ticket it is.';
        }
        if (!Text::validEmail($f['email'])) {
            $errors['email'] = 'Email: an address they read, for the answers.';
        }
        if ($f['subject'] === '') {
            $errors['subject'] = 'Subject: a few words on what is wrong.';
        }
        if ($f['body'] === '') {
            $errors['body'] = 'What they told you.';
        }
        [$uploaded, $refused] = self::postedUploads();
        if ($refused !== []) {
            $errors['files'] = implode(' ', $refused);
        }
        if ($errors !== []) {
            foreach ($uploaded as $folder) {
                Files::removeFolder($folder);
            }
            $topics    = Settings::topics();
            $pageTitle = 'New ticket';
            http_response_code(422);
            require ROOT_PATH . '/admin/templates/tickets/new.php';
            return;
        }
        $who = Tickets::who($user);
        $uid = (int) $user['id'];
        $t   = Store::open($f + ['source' => 'staff', 'opened_by' => $uid, 'author' => $f['name'], 'is_read' => 1],
            array_merge(Files::posted($_POST), $uploaded));
        if (isset(Store::assignable()[$uid])) {
            Store::assign($t, $uid, $uid, $who);
            $t = Store::get((int) $t['id']) ?? $t;
        }
        Store::event($t, 'Opened for ' . $f['name'] . ' by ' . $who, $uid, $who);
        if ($old['notify'] === '1') {
            TicketMail::opened($t, Store::firstMessage($t));
        }
        $this->back('tickets/' . $t['number']);
    }

    // ----------------------------------------------------------------
    // Settings
    // ----------------------------------------------------------------

    public function settings(array $vars = []): void
    {
        $this->begin('admin');
        $set    = Settings::all(true);
        $errors = [];
        $report = null;
        $pageTitle = 'Ticket settings';
        require ROOT_PATH . '/admin/templates/tickets/settings.php';
    }

    public function handleSettings(array $vars = []): void
    {
        $this->begin('admin');
        $errors = [];
        $in     = static fn (string $k): string => is_string($_POST[$k] ?? null) ? trim((string) $_POST[$k]) : '';

        $alert = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $in('alert_to')) ?: []), 'strlen'));
        foreach ($alert as $a) {
            if (!Text::validEmail($a)) {
                $errors['alert_to'] = 'New tickets email: “' . $a . '” is not an email address.';
            }
        }
        $host = Portal::bare((string) preg_replace('~^https?://|/.*$~i', '', $in('host')));
        if ($host !== '' && !Portal::validHost($host)) {
            $errors['host'] = 'Host name: a name of its own, such as support.example.com, and not the site\'s.';
        }
        $page = $in('page');
        if ($page !== '' && preg_match('~^/(?![/\\\\])[^\s<>"\\\\]*$~', $page) !== 1) {
            $errors['page'] = 'Page with the form: an address on this site, starting with a slash, such as /support/.';
        }
        $mailbox = strtolower($in('mailbox'));
        if ($mailbox !== '' && !Text::validEmail($mailbox)) {
            $errors['mailbox'] = 'Mailbox address: that is not an email address.';
        }
        $server = strtolower($in('mailbox_host'));
        if ($server !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $server) !== 1) {
            $errors['mailbox_host'] = 'Mail server: a server name, such as mail.example.com.';
        }
        $port = $in('mailbox_port');
        if ($port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)) {
            $errors['mailbox_port'] = 'Port: a number from 1 to 65535.';
        }

        if ($errors === []) {
            $topics = array_slice(array_values(array_unique(array_filter(array_map(static fn (string $l): string => Text::clip($l, 80),
                explode("\n", str_replace("\r", '', (string) ($_POST['topics'] ?? '')))), 'strlen'))), 0, Settings::TOPICS_MAX);
            $save = [
                'alert_to'       => implode(', ', $alert),
                'topics'         => implode("\n", $topics),
                'host'           => $host,
                'page'           => $page,
                'mailbox'        => $mailbox,
                'mailbox_host'   => $server,
                'mailbox_port'   => $port !== '' ? (string) (int) $port : Settings::DEFAULTS['mailbox_port'],
                'mailbox_folder' => Text::clip($in('mailbox_folder'), 100) ?: Settings::DEFAULTS['mailbox_folder'],
            ];
            $password = (string) ($_POST['mailbox_password'] ?? '');
            if ($password !== '') {
                $save['mailbox_password'] = Settings::sealPassword($password);
            } elseif ($mailbox === '') {
                $save['mailbox_password'] = '';   // no mailbox, no password kept for it
            }
            Settings::save($save);
            $this->back('tickets/settings?saved=1');
        }

        $set = array_merge(Settings::all(true), array_map('strval', array_intersect_key($_POST,
            array_flip(['alert_to', 'topics', 'host', 'page', 'mailbox', 'mailbox_host', 'mailbox_port', 'mailbox_folder']))));
        $report    = null;
        $pageTitle = 'Ticket settings';
        http_response_code(422);
        require ROOT_PATH . '/admin/templates/tickets/settings.php';
    }

    /** Settings → "Check the mailbox now": one run of the reader, as Soba's due work runs it. */
    public function handleCheckMail(array $vars = []): void
    {
        $this->begin('admin');
        $report    = Mailbox::run();
        $set       = Settings::all(true);
        $errors    = [];
        $pageTitle = 'Ticket settings';
        require ROOT_PATH . '/admin/templates/tickets/settings.php';
    }

    // ----------------------------------------------------------------
    // An attachment, before the message it goes with
    // ----------------------------------------------------------------

    /** One file, as the reply box picks it (tickets.js): the raw file, its name in X-File-Name. */
    public function handleUpload(array $vars = []): void
    {
        $this->begin();
        $answer = static function (array $body, int $status = 200): never {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            \Cms\Http\Cache::noStore();
            echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        };
        $name   = rawurldecode((string) ($_SERVER['HTTP_X_FILE_NAME'] ?? ''));
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if (($why = Files::refusal(Files::displayName($name), $length)) !== null) {
            $answer(['ok' => false, 'say' => $why], 422);
        }
        $bytes = (string) file_get_contents('php://input', false, null, 0, Files::limit() + 1);
        if (strlen($bytes) !== $length) {
            $answer(['ok' => false, 'say' => 'That file didn’t arrive whole. Try it again.'], 400);
        }
        try {
            $f = Files::store($bytes, $name);
        } catch (\InvalidArgumentException $e) {
            $answer(['ok' => false, 'say' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            error_log('Tickets: an upload in the admin failed: ' . $e->getMessage());
            $answer(['ok' => false, 'say' => 'That file could not be kept. Try again.'], 500);
        }
        $answer(['ok' => true, 'file' => ['id' => $f['folder'], 'name' => $f['name'], 'size' => Text::size((int) $f['bytes'])]]);
    }

    /**
     * Files sent with the form itself, by a page without JavaScript. Returns
     * the kept files' folders and, by name, why any was refused.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function postedUploads(): array
    {
        $up = $_FILES['upload'] ?? null;
        if (!is_array($up) || !is_array($up['name'] ?? null)) {
            return [[], []];
        }
        $folders = [];
        $refused = [];
        foreach ($up['name'] as $i => $name) {
            $error = (int) ($up['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE || !is_string($name) || $name === '') {
                continue;
            }
            $shown = Files::displayName($name);
            $tmp   = (string) ($up['tmp_name'][$i] ?? '');
            if (count($folders) >= Files::MOST) {
                $refused[] = $shown . ': ' . Files::MOST . ' files at most.';
            } elseif ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                $refused[] = $shown . ': it didn’t arrive.';
            } else {
                try {
                    $folders[] = (string) Files::store((string) file_get_contents($tmp), $name)['folder'];
                } catch (\InvalidArgumentException $e) {
                    $refused[] = $shown . ': ' . $e->getMessage();
                }
            }
        }
        return [$folders, $refused];
    }
}
