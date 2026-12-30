<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Commerce\CustomerPrivacy;
use Cms\Content\Courses;
use Cms\Helpers\Url;
use Cms\Members\Access;
use Cms\Members\Links;
use Cms\Members\Member;
use Cms\Members\Session as MemberSession;
use Cms\Members\SignIn;
use Cms\Security\Passkeys;

/**
 * MEMBERS — everyone with an account on the public site (`Members\*`,
 * migration 152), for whoever runs the shop and above: their details, their
 * orders, where they are signed in, a lock on their account, and every change
 * staff make to one, each asked first in words where it cannot be undone.
 *
 *   GET  /admin/members                   every member, searched and filtered by GET
 *   GET  /admin/members/new               add a member, who is sent a link to choose a password
 *   POST /admin/members                   added
 *   GET  /admin/members/{id}              one member
 *   POST /admin/members/{id}              their name and address
 *   POST /admin/members/{id}/link         a link to choose a new password, emailed
 *   POST /admin/members/{id}/sign-out     every browser they are signed in on, signed out
 *   POST /admin/members/{id}/passkeys/{passkey}/remove   one passkey removed, for a lost device, and signed out
 *   POST /admin/members/{id}/suspend      suspended, and signed out
 *   POST /admin/members/{id}/restore      restored
 *   POST /admin/members/{id}/lift         the lock on their account lifted
 *   POST /admin/members/{id}/delete       gone, their orders kept for the books
 *   POST /admin/members/{id}/courses      a course given to them, and emailed if asked
 *   POST /admin/members/{id}/courses/{course}/revoke   a course taken back, the record kept
 *   POST /admin/members/{id}/courses/{course}/restore  a course they had, open again
 *   POST /admin/members/bulk              one course given to every member ticked, each emailed if asked
 *
 * The front controller checks every POST's token. A member is never staff:
 * nothing here reads or writes `users`.
 */
class MemberController
{
    /** Who may open Members: the role that sees customers (`Ui\AdminMenu::admits()`). */
    public const ROLE = 'shop_manager';

    public function index(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $search  = trim((string) ($_GET['s'] ?? ''));
        $status  = (string) ($_GET['status'] ?? '');
        $status  = isset(Member::STATUSES[$status]) ? $status : '';
        $members = Member::all($search, $status);
        $total   = Member::count();
        $said    = $this->takeSaid();
        $courses = Courses::all();

        $pageTitle   = 'Members';
        $currentPage = 'members';
        require ROOT_PATH . '/admin/templates/members/index.php';
    }

    public function create(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $old    = ['name' => '', 'email' => ''];
        $errors = [];

        $pageTitle   = 'Add a member';
        $currentPage = 'members';
        require ROOT_PATH . '/admin/templates/members/new.php';
    }

    public function store(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $name   = trim((string) ($_POST['name'] ?? ''));
        $email  = Member::normal((string) ($_POST['email'] ?? ''));
        $errors = [];
        if (($why = Member::nameProblem($name)) !== null) {
            $errors['name'] = str_replace('your name', 'their name', $why);
        }
        if (($why = Member::emailProblem($email)) !== null) {
            $errors['email'] = str_replace('your email', 'their email', $why);
        } elseif (Member::findByEmail($email) !== null) {
            $errors['email'] = 'A member already has that address.';
        }
        if ($errors !== []) {
            http_response_code(422);
            $old = ['name' => $name, 'email' => $email];
            $pageTitle   = 'Add a member';
            $currentPage = 'members';
            require ROOT_PATH . '/admin/templates/members/new.php';
            return;
        }
        $id   = Member::create($name, $email, '');
        $sent = Links::sendFirstPassword($id);
        $this->say($sent
            ? $name . ' is added, and has been emailed a link to choose their password.'
            : $name . ' is added, but the email with their link could not be sent: send it again from their page.');
        $this->redirect(Url::admin('members/' . $id));
    }

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $id     = (int) $member['id'];
        $orders   = Member::orders($id);
        $browsers = MemberSession::count($id);
        $lock     = SignIn::lockOn((string) $member['email']);
        $old      = ['name' => (string) $member['name'], 'email' => (string) $member['email']];
        $errors   = [];
        $said     = $this->takeSaid();
        $access   = Access::forMember($id);
        $courses  = Courses::all();

        $pageTitle   = $member['name'] !== '' ? (string) $member['name'] : (string) $member['email'];
        $currentPage = 'members';
        require ROOT_PATH . '/admin/templates/members/show.php';
    }

    /** Their name and address. A new address is theirs to prove: it is sent its own link. */
    public function update(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $id     = (int) $member['id'];
        $name   = trim((string) ($_POST['name'] ?? ''));
        $email  = Member::normal((string) ($_POST['email'] ?? ''));
        $errors = [];
        if (($why = Member::nameProblem($name)) !== null) {
            $errors['name'] = str_replace('your name', 'their name', $why);
        }
        $moving = $email !== (string) $member['email'];
        if ($moving) {
            if (($why = Member::emailProblem($email)) !== null) {
                $errors['email'] = str_replace('your email', 'their email', $why);
            } elseif (Member::findByEmail($email) !== null) {
                $errors['email'] = 'Another member has that address.';
            }
        }
        if ($errors !== []) {
            http_response_code(422);
            $orders   = Member::orders($id);
            $browsers = MemberSession::count($id);
            $lock     = SignIn::lockOn((string) $member['email']);
            $old      = ['name' => $name, 'email' => $email];
            $said     = null;
            $access   = Access::forMember($id);
            $courses  = Courses::all();
            $pageTitle   = $member['name'] !== '' ? (string) $member['name'] : (string) $member['email'];
            $currentPage = 'members';
            require ROOT_PATH . '/admin/templates/members/show.php';
            return;
        }
        Member::setName($id, $name);
        if ($moving) {
            Member::setEmail($id, $email);
            Links::sendConfirm($id, false);
            Links::tellOldAddress((string) $member['email'], $email);
        }
        $this->say($moving ? 'Saved. Their new address has been sent a link to confirm it.' : 'Saved.');
        $this->redirect(Url::admin('members/' . $id));
    }

    public function sendLink(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $sent   = Links::sendFirstPassword((int) $member['id']);
        $this->say($sent
            ? 'A link to choose a new password has been emailed to ' . $member['email'] . '.'
            : 'The email could not be sent. Settings → Email says how this site sends mail.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    public function signOut(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $ended  = MemberSession::endAll((int) $member['id']);
        $this->say($ended === 1 ? 'Signed out on 1 browser.' : 'Signed out on ' . $ended . ' browsers.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    /** One of their passkeys, on a device they have lost: every browser goes with it, as an admin user's do. */
    public function removePasskey(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $id     = (int) $member['id'];
        $name   = Passkeys::remove($id, (int) ($vars['pid'] ?? 0), Passkeys::MEMBERS);
        if ($name !== null) {
            MemberSession::endAll($id);
            $this->say('The passkey “' . $name . '” is removed, and they are signed out everywhere.');
        }
        $this->redirect(Url::admin('members/' . $id));
    }

    public function suspend(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        Member::suspend((int) $member['id']);
        $this->say('Suspended: they are signed out, and cannot sign in until restored.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    public function restore(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        Member::restore((int) $member['id']);
        $this->say('Restored: they can sign in again.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    public function lift(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $this->say(SignIn::lift((string) $member['email'], (int) $member['id'])
            ? 'The lock is lifted: they can sign in from anywhere again.'
            : 'Their account was not locked.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    public function delete(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $user   = Auth::user();
        $done = Member::delete((int) $member['id'], (string) ($user['name'] ?? $user['username'] ?? ''));
        $this->say(($member['name'] !== '' ? $member['name'] : $member['email']) . '\'s account is deleted.'
            . (array_sum($done) > 0 ? ' ' . CustomerPrivacy::said($done) : ''));
        $this->redirect(Url::admin('members'));
    }

    // ── Their courses (`Members\Access`) ─────────────────────────────────────

    /** A course given to them by staff, and emailed to say so when asked. */
    public function giveCourse(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $course = $this->course((int) ($_POST['course_id'] ?? 0));
        if ($course === null) {
            $this->say('Choose a course to give.');
            $this->redirect(Url::admin('members/' . (int) $member['id']));
        }
        $did  = Access::give((int) $member['id'], (int) $course['id'], 'granted', null, $this->who());
        $told = $did !== 'already' && !empty($_POST['tell']) && Access::tell((int) $member['id'], (int) $course['id']);
        $this->say($did === 'already'
            ? $course['title'] . ' was open to them already.'
            : $course['title'] . ' is open to them' . ($did === 'restored' ? ' again' : '') . ($told ? ', and they have been emailed to say so.' : '.'));
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    public function revokeCourse(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $course = $this->course((int) ($vars['course'] ?? 0));
        $this->say($course !== null && Access::revoke((int) $member['id'], (int) $course['id'], $this->who())
            ? $course['title'] . ' is taken back: they cannot open it until it is restored.'
            : 'That course was not open to them.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    public function restoreCourse(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $member = $this->find($vars);
        $course = $this->course((int) ($vars['course'] ?? 0));
        $this->say($course !== null && Access::restore((int) $member['id'], (int) $course['id'])
            ? $course['title'] . ' is open to them again.'
            : 'That course was not taken back from them.');
        $this->redirect(Url::admin('members/' . (int) $member['id']));
    }

    /**
     * ONE COURSE TO EVERY MEMBER TICKED, from the list's bulk bar
     * (`bulk_action` is `give-{course}`), each emailed when asked; those it
     * was open to already are left as they were, and counted.
     */
    public function bulk(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $action = (string) ($_POST['bulk_action'] ?? '');
        $course = preg_match('/^give-(\d+)$/', $action, $m) === 1 ? $this->course((int) $m[1]) : null;
        $ids    = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        if ($course === null || $ids === []) {
            $this->say($course === null ? 'Choose a course to give.' : 'Tick the members to give it to.');
            $this->redirect(Url::admin('members'));
        }
        $given = $already = $told = 0;
        foreach ($ids as $id) {
            if (Member::find($id) === null) {
                continue;
            }
            $did = Access::give($id, (int) $course['id'], 'granted', null, $this->who());
            if ($did === 'already') {
                $already++;
                continue;
            }
            $given++;
            if (!empty($_POST['tell']) && Access::tell($id, (int) $course['id'])) {
                $told++;
            }
        }
        $this->say($given === 0
            ? $course['title'] . ' was open to ' . ($already === 1 ? 'them' : 'all ' . $already . ' of them') . ' already.'
            : $course['title'] . ' is open to ' . $given . ($given === 1 ? ' more member.' : ' more members.')
                . ($told > 0 ? ' ' . $told . ' emailed to say so.' : '')
                . ($already > 0 ? ' ' . $already . ' had it already.' : ''));
        $this->redirect(Url::admin('members'));
    }

    // ── Plumbing ────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null a course staff can give, by its id */
    private function course(int $id): ?array
    {
        foreach (Courses::all() as $course) {
            if ($course['id'] === $id) {
                return $course;
            }
        }

        return null;
    }

    private function who(): string
    {
        $user = Auth::user();

        return (string) ($user['name'] ?? $user['username'] ?? '');
    }

    /** @return array<string, mixed> */
    private function find(array $vars): array
    {
        $member = Member::find((int) ($vars['id'] ?? 0));
        if ($member === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            exit;
        }

        return $member;
    }

    private function say(string $text): void
    {
        $_SESSION['members_said'] = $text;
    }

    private function takeSaid(): ?string
    {
        $said = $_SESSION['members_said'] ?? null;
        unset($_SESSION['members_said']);

        return is_string($said) ? $said : null;
    }

    private function redirect(string $url): never
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}
