<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Commerce\CustomerAccount;
use Cms\Content\Courses;
use Cms\Forms\Guard;
use Cms\Helpers\Template;
use Cms\Helpers\Theme;
use Cms\Helpers\Url;
use Cms\Http\Cache;
use Cms\Members\Access;
use Cms\Members\Links;
use Cms\Members\Member;
use Cms\Members\Session as MemberSession;
use Cms\Members\SignIn;
use Cms\Security\Csrf;
use Cms\Security\PasswordPolicy;
use Cms\Security\Session;
use Cms\SEO\Head;

/**
 * /account — A MEMBER'S ACCOUNT (`Members\*`, migration 152).
 *
 *   GET  /account/sign-in             the sign-in form (`?next=` a page of this site)
 *   POST /account/sign-in             email and password, under the sign-in limits
 *   GET  /account/join                the form to make an account, when anyone can
 *   POST /account/join                made, signed in, and sent a welcome to confirm the address
 *   POST /account/sign-out            this browser signed out
 *   GET  /account/forgot              the form that asks for a link to choose a new password
 *   POST /account/forgot              the same answer whatever was typed
 *   GET  /account/reset/{token}       the link: a page with the new password's form
 *   POST /account/reset/{token}       the password set, everywhere else signed out, this browser in
 *   GET  /account/confirm/{token}     the link: a page with one button
 *   POST /account/confirm/{token}     the address proved, and its orders the member's
 *   GET  /account/purchases           their orders
 *   GET  /account/settings            their name, address and password, and deleting the account
 *   POST /account/settings/details    name and address (a new address needs the password)
 *   POST /account/settings/password   the password (the current one first); other browsers signed out
 *   POST /account/delete              the account gone, its orders kept for the books
 *   POST /account/keep                a past buyer signed in by their link keeps an account
 *   POST /account/courses/start       a free course taken, and its first lesson opened
 *   POST /account/lessons/progress    a lesson marked done (and on to the next) or not done
 *
 * `GET /account` is `AccountController::show()`, which hands a member, or a
 * site with members, to `home()` and `signInPage()`.
 *
 * ── A THEME DRAWS EVERY ONE ─────────────────────────────────────────────────
 * Each page is `account/{view}.php`, found as every public body is
 * (`Template::locate()`: the theme's, the site's, the CMS's), inside
 * `base.php`; a whole-page theme's `account.php` draws the entire page
 * instead, given the same variables and `$view` (`render()`). Every answer is
 * `no-store, private`: it is one person's.
 *
 * Every POST carries the form's token and answers 303, as the basket's do.
 */
class MemberController
{
    // ── Signing in and out ──────────────────────────────────────────────────

    public function signInPage(array $vars = []): void
    {
        $this->requireMembers();
        if (Member::current() !== null) {
            $this->redirect(self::next((string) ($_GET['next'] ?? '')));
        }
        $this->render('sign-in', 'Sign in', [
            'next'   => self::nextPath((string) ($_GET['next'] ?? '')),
            'old'    => ['email' => ''],
            'errors' => [],
        ]);
    }

    public function signIn(array $vars = []): void
    {
        $this->requireMembers();
        $this->requireCsrf();
        $email = trim((string) ($_POST['email'] ?? ''));
        $next  = self::nextPath((string) ($_POST['next'] ?? ''));
        $try   = SignIn::attempt($email, (string) ($_POST['password'] ?? ''));
        if ($try['member'] === null) {
            http_response_code(422);
            $this->render('sign-in', 'Sign in', [
                'next' => $next, 'old' => ['email' => $email], 'errors' => ['form' => (string) $try['error']],
            ]);
            return;
        }
        $id = (int) $try['member']['id'];
        MemberSession::start($id);
        Member::claimOrders($id);
        $this->redirect(self::next($next));
    }

    public function signOut(array $vars = []): void
    {
        $this->requireCsrf();
        MemberSession::end();
        $this->notice('You are signed out.');
        $this->redirect(BASE_URL . '/account');
    }

    // ── Making an account ───────────────────────────────────────────────────

    public function joinPage(array $vars = []): void
    {
        if (!Member::open()) {
            $this->notFound();
        }
        if (Member::current() !== null) {
            $this->redirect(BASE_URL . '/account');
        }
        $this->render('join', 'Make an account', [
            'next' => self::nextPath((string) ($_GET['next'] ?? '')),
            'old'  => ['name' => '', 'email' => ''], 'errors' => [],
        ]);
    }

    public function join(array $vars = []): void
    {
        if (!Member::open()) {
            $this->notFound();
        }
        $this->requireCsrf();
        $name     = trim((string) ($_POST['name'] ?? ''));
        $email    = Member::normal((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $next     = self::nextPath((string) ($_POST['next'] ?? ''));
        $errors   = [];

        // A SCRIPT IS TURNED AWAY BEFORE ANY ANSWER IS READ: the decoys and the
        // time the page was open, as every form's are (`Forms\Guard`).
        $turned = Guard::screen($_POST, $_SERVER);
        if ($turned !== null || !SignIn::mayJoin()) {
            $errors['form'] = 'That did not go through. Please wait a moment and try again.';
        } else {
            if (($why = Member::nameProblem($name)) !== null) {
                $errors['name'] = $why;
            }
            if (($why = Member::emailProblem($email)) !== null) {
                $errors['email'] = $why;
            } elseif (Member::findByEmail($email) !== null) {
                $errors['email'] = 'An account already uses that address. Sign in, or choose a new password if you have forgotten it.';
            }
            $problems = PasswordPolicy::problems($password, ['email' => $email, 'display_name' => $name]);
            if ($problems !== []) {
                $errors['password'] = implode(' ', $problems);
            }
        }
        if ($errors !== []) {
            http_response_code(422);
            $this->render('join', 'Make an account', ['next' => $next, 'old' => ['name' => $name, 'email' => $email], 'errors' => $errors]);
            return;
        }

        $id = Member::create($name, $email, $password);
        SignIn::joined($id, $email);
        MemberSession::start($id);
        Links::sendConfirm($id, true);
        $this->notice('Welcome, ' . $name . '. Your account is ready; we have emailed you a link to confirm your address.');
        $this->redirect(self::next($next));
    }

    // ── A forgotten password ────────────────────────────────────────────────

    public function forgotPage(array $vars = []): void
    {
        $this->requireMembers();
        $this->render('forgot', 'Choose a new password', ['old' => ['email' => ''], 'errors' => []]);
    }

    public function forgot(array $vars = []): void
    {
        $this->requireMembers();
        $this->requireCsrf();
        $email = (string) ($_POST['email'] ?? '');
        if (Member::emailProblem($email) === null) {
            Links::sendReset($email);
        }
        // THE SAME SENTENCE WHATEVER WAS TYPED: the page never says who has an account.
        $this->notice('If that address has an account here, a link to choose a new password is on its way to it.');
        $this->redirect(BASE_URL . '/account/sign-in');
    }

    public function resetPage(array $vars = []): void
    {
        $token = (string) ($vars['token'] ?? '');
        $link  = Links::find($token, 'reset');
        $this->render('reset', 'Choose a new password', ['token' => $token, 'good' => $link !== null, 'errors' => []]);
    }

    public function reset(array $vars = []): void
    {
        $this->requireCsrf();
        $token  = (string) ($vars['token'] ?? '');
        $link   = Links::find($token, 'reset');
        $member = $link !== null ? Member::find((int) $link['member_id']) : null;
        if ($link === null || $member === null) {
            $this->render('reset', 'Choose a new password', ['token' => $token, 'good' => false, 'errors' => []]);
            return;
        }
        $password = (string) ($_POST['password'] ?? '');
        $problems = PasswordPolicy::problems($password, ['email' => (string) $member['email'], 'display_name' => (string) $member['name']]);
        if ($problems !== []) {
            http_response_code(422);
            $this->render('reset', 'Choose a new password', ['token' => $token, 'good' => true, 'errors' => ['password' => implode(' ', $problems)]]);
            return;
        }
        if (!Links::spend((int) $link['id'])) {
            $this->render('reset', 'Choose a new password', ['token' => $token, 'good' => false, 'errors' => []]);
            return;
        }
        $id = (int) $member['id'];
        Member::setPassword($id, $password);
        Links::forgetResets($id);
        // A NEW PASSWORD ENDS EVERY OLD WAY IN: each browser signed in, and
        // the account's lock, which the link was the way past.
        MemberSession::endAll($id);
        SignIn::lift((string) $member['email'], $id);
        // AND THE LINK PROVED THE ADDRESS it was sent to.
        Member::confirm($id, (string) $link['email']);
        if ((string) $member['status'] !== 'active') {
            $this->notice('Your new password is set.');
            $this->redirect(BASE_URL . '/account/sign-in');
        }
        SignIn::signedInByLink($id, (string) $member['email']);
        MemberSession::start($id);
        $this->notice('Your new password is set, and you are signed in.');
        $this->redirect(BASE_URL . '/account');
    }

    // ── Proving an address ──────────────────────────────────────────────────

    public function confirmPage(array $vars = []): void
    {
        $token = (string) ($vars['token'] ?? '');
        $this->render('confirm', 'Confirm your email address', ['token' => $token, 'good' => Links::find($token, 'confirm') !== null]);
    }

    public function confirm(array $vars = []): void
    {
        $this->requireCsrf();
        $token = (string) ($vars['token'] ?? '');
        $link  = Links::find($token, 'confirm');
        if ($link === null || !Links::spend((int) $link['id'])) {
            $this->render('confirm', 'Confirm your email address', ['token' => $token, 'good' => false]);
            return;
        }
        $this->notice(Member::confirm((int) $link['member_id'], (string) $link['email'])
            ? 'Your email address is confirmed.'
            : 'That link was for an address the account no longer has.');
        $this->redirect(BASE_URL . '/account');
    }

    // ── The account itself ──────────────────────────────────────────────────

    /** The account's front page, for a member (`AccountController::show()`). */
    public function home(array $vars = []): void
    {
        $member = $this->requireMember();
        $this->render('home', 'Your account', [
            'orders'  => array_slice(Member::orders((int) $member['id']), 0, 5),
            'courses' => self::courses((int) $member['id']),
        ]);
    }

    /**
     * A FREE COURSE TAKEN in one click, and its first lesson opened: a course
     * with no price, or none to pay, for the member signed in
     * (`Members\Access`). Anything else goes back to the course, told why.
     */
    public function startCourse(array $vars = []): void
    {
        $this->requireCsrf();
        $course = \Cms\Models\Post::find((int) ($_POST['course_id'] ?? 0));
        if ($course === null || !Courses::isCourseType((string) $course['post_type']) || !\Cms\Models\Post::reachable($course)) {
            $this->notice('That ' . Courses::noun($course !== null ? (string) $course['post_type'] : null) . ' is not on the site.');
            $this->redirect(BASE_URL . '/account');
        }
        // SIGNED OUT SINCE THE PAGE WAS DRAWN: signed in, they come back to the course.
        $member = Member::current();
        if ($member === null) {
            $this->redirect(Url::page('account/sign-in') . '?next=' . rawurlencode((string) (parse_url(Url::entry($course), PHP_URL_PATH) ?: '/')));
        }
        if (!Access::has((int) $member['id'], Courses::accessId($course))) {
            if (!Courses::isFree($course)) {
                $this->notice('"' . (string) $course['title'] . '" is not free: it is bought from its page.');
                $this->redirect(Url::entry($course));
            }
            Access::give((int) $member['id'], Courses::accessId($course), 'free');
        }
        $first = Courses::outline($course)['first'];
        $this->redirect($first !== null ? (string) $first['url'] : Url::entry($course));
    }

    /**
     * A LESSON MARKED DONE, or not done again, by a member its course is open
     * to (`Members\Progress`); done with `then=next`, on to the next lesson
     * they may open, or the course's page after the last.
     */
    public function markLesson(array $vars = []): void
    {
        $this->requireCsrf();
        $lesson = \Cms\Models\Post::find((int) ($_POST['lesson_id'] ?? 0));
        $course = $lesson !== null && Courses::isLessonType((string) $lesson['post_type']) ? Courses::courseOf($lesson) : null;
        if ($lesson === null || $course === null || !\Cms\Models\Post::reachable($lesson)) {
            $this->notice('That lesson is not on the site.');
            $this->redirect(BASE_URL . '/account');
        }
        $member = Member::current();
        if ($member === null) {
            $this->redirect(Url::page('account/sign-in') . '?next=' . rawurlencode(Courses::path($lesson, $course)));
        }
        // NOT THEIRS: the lesson's page says how to get in.
        if (!Access::has((int) $member['id'], Courses::accessId($course))) {
            $this->redirect(Courses::url($lesson, $course));
        }
        $done = ($_POST['done'] ?? '') === '1';
        \Cms\Members\Progress::mark((int) $member['id'], (int) $lesson['id'], $done);
        if ($done && ($_POST['then'] ?? '') === 'next') {
            $next = Courses::neighbours($lesson, $course)['next'];
            $this->redirect($next !== null ? (string) $next['url'] : Url::entry($course));
        }
        $this->redirect(Courses::url($lesson, $course));
    }

    /**
     * The courses open to a member that are on the site, for their account's
     * front page: each with its address, its type, when it was opened, and
     * how far they are through it, with the lesson to resume at.
     *
     * @return list<array{title: string, url: string, type: string, given_at: string, done: int, total: int, next: array<string, mixed>|null}>
     */
    private static function courses(int $memberId): array
    {
        $out = [];
        foreach (Access::forMember($memberId, true) as $row) {
            $course = \Cms\Models\Post::find((int) $row['course_id']);
            // The member's own: an Unlisted course they opened is theirs to resume.
            if ($course !== null && \Cms\Models\Post::reachable($course)) {
                $out[] = ['title' => (string) $course['title'], 'url' => Url::entry($course), 'type' => (string) $course['post_type'], 'given_at' => (string) $row['given_at']]
                       + \Cms\Members\Progress::summary($memberId, $course);
            }
        }

        return $out;
    }

    /** The sign-in page as `/account` draws it for a visitor, with the past buyer's link beside it. */
    public function accountSignIn(): void
    {
        $this->render('sign-in', 'Sign in', ['next' => '', 'old' => ['email' => ''], 'errors' => []]);
    }

    public function purchases(array $vars = []): void
    {
        $member = $this->requireMember();
        $this->render('purchases', 'Your purchases', ['orders' => Member::orders((int) $member['id'])]);
    }

    public function settingsPage(array $vars = []): void
    {
        $member = $this->requireMember();
        $this->render('settings', 'Account settings', [
            'old'      => ['name' => (string) $member['name'], 'email' => (string) $member['email']],
            'errors'   => [],
            'browsers' => MemberSession::count((int) $member['id']),
        ]);
    }

    public function saveDetails(array $vars = []): void
    {
        $this->requireCsrf();
        $member = $this->requireMember();
        $id     = (int) $member['id'];
        $name   = trim((string) ($_POST['name'] ?? ''));
        $email  = Member::normal((string) ($_POST['email'] ?? ''));
        $errors = [];
        if (($why = Member::nameProblem($name)) !== null) {
            $errors['name'] = $why;
        }
        $moving = $email !== (string) $member['email'];
        if ($moving) {
            if (($why = Member::emailProblem($email)) !== null) {
                $errors['email'] = $why;
            } elseif (($other = Member::findByEmail($email)) !== null && (int) $other['id'] !== $id) {
                $errors['email'] = 'Another account uses that address.';
            } elseif (!self::passwordIs($id, (string) ($_POST['email_password'] ?? ''))) {
                // A NEW ADDRESS IS A NEW WAY INTO THE ACCOUNT, so it asks for the
                // password, as a new password does: a browser left signed in is not enough.
                $errors['email_password'] = 'To change your email address, type your password.';
            }
        }
        if ($errors !== []) {
            http_response_code(422);
            $this->render('settings', 'Account settings', [
                'old' => ['name' => $name, 'email' => $email], 'errors' => $errors, 'browsers' => MemberSession::count($id),
            ]);
            return;
        }
        Member::setName($id, $name);
        $said = 'Your details are saved.';
        if ($moving) {
            $old = (string) $member['email'];
            Member::setEmail($id, $email);
            Links::sendConfirm($id, false);
            Links::tellOldAddress($old, $email);
            $said = 'Your details are saved. We have emailed ' . $email . ' a link to confirm it.';
        }
        MemberSession::reset();
        $this->notice($said);
        $this->redirect(BASE_URL . '/account/settings');
    }

    public function savePassword(array $vars = []): void
    {
        $this->requireCsrf();
        $member = $this->requireMember();
        $id     = (int) $member['id'];
        $errors = [];
        if (!self::passwordIs($id, (string) ($_POST['current_password'] ?? ''))) {
            $errors['current_password'] = 'That is not your current password.';
        }
        $new      = (string) ($_POST['password'] ?? '');
        $problems = PasswordPolicy::problems($new, ['email' => (string) $member['email'], 'display_name' => (string) $member['name']]);
        if ($problems !== []) {
            $errors['password'] = implode(' ', $problems);
        }
        if ($errors !== []) {
            http_response_code(422);
            $this->render('settings', 'Account settings', [
                'old' => ['name' => (string) $member['name'], 'email' => (string) $member['email']],
                'errors' => $errors, 'browsers' => MemberSession::count($id),
            ]);
            return;
        }
        Member::setPassword($id, $new);
        Links::forgetResets($id);
        $ended = MemberSession::endOthers($id);
        $this->notice($ended > 0
            ? 'Your password is changed, and every other browser you were signed in on is signed out.'
            : 'Your password is changed.');
        $this->redirect(BASE_URL . '/account/settings');
    }

    public function delete(array $vars = []): void
    {
        $this->requireCsrf();
        $member = $this->requireMember();
        $id     = (int) $member['id'];
        if (!self::passwordIs($id, (string) ($_POST['current_password'] ?? ''))) {
            http_response_code(422);
            $this->render('settings', 'Account settings', [
                'old' => ['name' => (string) $member['name'], 'email' => (string) $member['email']],
                'errors' => ['delete' => 'To delete your account, type your password.'], 'browsers' => MemberSession::count($id),
            ]);
            return;
        }
        MemberSession::end();
        $done = Member::delete($id, 'The member');
        // A RENTAL OR A BOOKING NOT YET OVER keeps their details until it is,
        // and says so: they still hold the equipment, or the time is to come.
        $did  = array_keys(array_filter(['bought' => true, 'rented' => $done['rentals'] + $done['rentals_kept'] > 0,
            'booked' => $done['bookings'] + $done['bookings_kept'] > 0]));
        $last = array_pop($did);
        $this->notice('Your account is deleted. What you ' . ($did !== [] ? implode(', ', $did) . ' or ' : '') . $last
            . ' stays in our books, without your name or address.'
            . ($done['rentals_kept'] + $done['bookings_kept'] > 0
                ? ' A rental or booking not yet over keeps them until it is, so we can reach you about it.' : ''));
        $this->redirect(BASE_URL . '/account');
    }

    /**
     * A PAST BUYER, signed in by the link to their orders, keeps an account:
     * their name and a password, the address already proved by the link.
     */
    public function keep(array $vars = []): void
    {
        $this->requireCsrf();
        $email = CustomerAccount::email();
        if ($email === null || !Member::open() || Member::findByEmail($email) !== null) {
            $this->redirect(BASE_URL . '/account');
        }
        $name     = trim((string) ($_POST['name'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $errors   = [];
        if (($why = Member::nameProblem($name)) !== null) {
            $errors['name'] = $why;
        }
        $problems = PasswordPolicy::problems($password, ['email' => $email, 'display_name' => $name]);
        if ($problems !== []) {
            $errors['password'] = implode(' ', $problems);
        }
        if ($errors !== []) {
            $_SESSION['account_keep_errors'] = $errors + ['name_value' => $name];
            $this->redirect(BASE_URL . '/account');
        }
        $id = Member::create($name, $email, $password, true);
        SignIn::joined($id, $email);
        CustomerAccount::leave();
        MemberSession::start($id);
        $this->notice('Your account is ready, ' . $name . '.');
        $this->redirect(BASE_URL . '/account');
    }

    // ── Plumbing ────────────────────────────────────────────────────────────

    /**
     * Every address a page of the account links or posts to, for a theme
     * drawing its own: the CMS's own pages use the same.
     *
     * @return array<string, string>
     */
    public static function links(): array
    {
        $u = static fn (string $p): string => Url::page($p);

        return [
            'account'   => $u('account'),
            'sign_in'   => $u('account/sign-in'),
            'sign_out'  => $u('account/sign-out'),
            'join'      => $u('account/join'),
            'forgot'    => $u('account/forgot'),
            'purchases' => $u('account/purchases'),
            'settings'  => $u('account/settings'),
            'details'   => $u('account/settings/details'),
            'password'  => $u('account/settings/password'),
            'delete'    => $u('account/delete'),
            'keep'      => $u('account/keep'),
            'link'      => $u('account'),
        ];
    }

    /**
     * Draw a page of the account: a whole-page theme's `account.php`, given
     * `$view`, or `account/{view}.php` inside `base.php`.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $view, string $title, array $data): void
    {
        Head::set([
            'title'  => $title . ' — ' . (string) (Head::globalTokens()['site_name'] ?? ''),
            'robots' => 'noindex, nofollow',
        ]);
        $vars = $data + [
            'view'    => $view,
            'title'   => $title,
            'member'  => Member::current(),
            'links'   => self::links(),
            'canJoin' => Member::open(),
            'csrf'    => Csrf::field(),
            'guard'   => $view === 'join' ? Guard::fields() : '',
            'hasShop' => \Cms\ContentType\Registry::withArchetype('product') !== [],
            'errors'  => [],
            'old'     => [],
        ];
        // AFTER THE FORM'S TOKEN, which may start the session: PHP's own
        // session headers would otherwise replace these.
        Cache::noStore(true);

        $whole = Theme::template('account');
        if ($whole !== null) {
            // ITS NOTICE, which base.php draws on every other page.
            $vars['notice'] = $_SESSION['shop_notice']['text'] ?? null;
            unset($_SESSION['shop_notice']);
            Theme::render($whole, $vars);
            return;
        }

        $pageTitle = $title;
        extract($vars, EXTR_SKIP);
        ob_start();
        require Template::locate('account/' . $view . '.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    /** Whether `$password` is the member's own. */
    private static function passwordIs(int $id, string $password): bool
    {
        $stmt = \Cms\Database\Database::getInstance()->prepare('SELECT password_hash FROM members WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $hash = (string) $stmt->fetchColumn();

        return $hash !== '' && \Cms\Auth\Password::verify($password, $hash);
    }

    /** @return array<string, mixed> */
    private function requireMember(): array
    {
        $member = Member::current();
        if ($member === null) {
            $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
            $this->redirect(Url::page('account/sign-in') . '?next=' . rawurlencode($path));
        }

        return $member;
    }

    /**
     * Where to go after signing in: `$next` when it is a page of this site
     * (a path under the site's own, never `//host` or a scheme), else the
     * account. Never an address elsewhere, so the sign-in cannot be used to
     * send someone to another site.
     */
    private static function next(string $next): string
    {
        $path = self::nextPath($next);

        return $path === '' ? BASE_URL . '/account' : substr(BASE_URL, 0, strlen(BASE_URL) - strlen(BASE_PATH)) . $path;
    }

    /** `$next` when it is a path on this site, else ''. */
    private static function nextPath(string $next): string
    {
        $next = trim($next);
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//') || str_contains($next, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $next) === 1 || mb_strlen($next) > 500) {
            return '';
        }
        $base = rtrim(BASE_PATH, '/');
        if ($base !== '' && $next !== $base && !str_starts_with($next, $base . '/')) {
            return '';
        }

        return $next;
    }

    private function notice(string $text): void
    {
        Session::ensure();
        $_SESSION['shop_notice'] = ['text' => $text, 'tone' => 'success', 'basket' => false];
    }

    private function requireCsrf(): void
    {
        if (!Csrf::validate()) {
            http_response_code(400);
            $this->render('expired', 'Please try again', []);
            exit;
        }
    }

    /** A site with no members has no member sign-in: its pages are not found, as an address nobody made. */
    private function requireMembers(): void
    {
        if (!Member::inUse()) {
            $this->notFound();
        }
    }

    /** The site's own not-found page, as an address nobody made is answered: making an account is off. */
    private function notFound(): never
    {
        Template::notFound();
        exit;
    }

    private function redirect(string $url): never
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}
