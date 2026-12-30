<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Commerce\CustomerAccount;
use Cms\Commerce\Customers;
use Cms\Helpers\Template;
use Cms\Security\Csrf;
use Cms\Security\Session;
use Cms\SEO\Head;
use Cms\Site\Words;

/**
 * /account — A CUSTOMER'S ORDERS AND ADDRESSES, behind a link to their inbox
 * (`Commerce\CustomerAccount`).
 *
 *   GET  /account                 their orders, or the form that asks for a link
 *   POST /account                 a link asked for: the same answer whoever asks
 *   GET  /account/enter/{token}   the link: a page with one button
 *   POST /account/enter/{token}   the button: the link spent, the customer in
 *   POST /account/leave           signed out
 *
 * Every POST carries the CSRF token and answers 303, as the basket's do.
 */
class AccountController
{
    public function show(array $vars = []): void
    {
        // A MEMBER'S ACCOUNT, when one is signed in (`Members\*`); on a site
        // that has members, the sign-in for anyone who is not and has no
        // link session. A site with no members draws what it always drew.
        if (\Cms\Members\Member::current() !== null) {
            (new MemberController())->home();
            return;
        }
        $email = CustomerAccount::email();
        if ($email === null && \Cms\Members\Member::inUse()) {
            (new MemberController())->accountSignIn();
            return;
        }
        $orders = $email !== null ? Customers::orders($email) : [];
        $last   = $email !== null ? CustomerAccount::lastAddresses($email) : [];
        // A PAST BUYER MAY KEEP AN ACCOUNT, when anyone can make one and their
        // address has none: the link already proved it (`MemberController::keep()`).
        $canKeep    = $email !== null && \Cms\Members\Member::open() && \Cms\Members\Member::findByEmail($email) === null;
        $keepErrors = $_SESSION['account_keep_errors'] ?? [];
        unset($_SESSION['account_keep_errors']);

        $this->render('shop/account.php', Words::of('orders_title'), compact('email', 'orders', 'last', 'canKeep', 'keepErrors'));
    }

    public function requestLink(array $vars = []): void
    {
        $this->requireCsrf();
        CustomerAccount::sendLink((string) ($_POST['email'] ?? ''));
        // THE SAME SENTENCE WHATEVER WAS TYPED: the page never says who has
        // shopped here.
        $this->notice(Words::of('account_said_link'));
        $this->redirect(BASE_URL . '/account');
    }

    public function enterPage(array $vars = []): void
    {
        $token = (string) ($vars['token'] ?? '');
        $good  = CustomerAccount::linkIsGood($token);

        $this->render('shop/account-enter.php', Words::of('sign_in'), compact('token', 'good'));
    }

    public function enter(array $vars = []): void
    {
        $this->requireCsrf();
        $token = (string) ($vars['token'] ?? '');
        if (!CustomerAccount::enter($token)) {
            $this->redirect(BASE_URL . '/account/enter/' . $token);
        }
        // THE LINK PROVED THE ADDRESS: when a member has it, they are signed in
        // as that member, the address confirmed and its orders theirs.
        $email  = (string) CustomerAccount::email();
        $member = \Cms\Members\Member::findByEmail($email);
        if ($member !== null && (string) $member['status'] === 'active') {
            $id = (int) $member['id'];
            \Cms\Members\Member::confirm($id, $email);
            \Cms\Members\SignIn::signedInByLink($id, $email);
            CustomerAccount::leave();
            \Cms\Members\Session::start($id);
        }
        $this->redirect(BASE_URL . '/account');
    }

    public function leave(array $vars = []): void
    {
        $this->requireCsrf();
        CustomerAccount::leave();
        $this->notice(Words::of('account_said_out'));
        $this->redirect(BASE_URL . '/account');
    }

    // ── Plumbing, as the basket's ───────────────────────────────────────────

    /** @param array<string, mixed> $data */
    private function render(string $template, string $title, array $data): void
    {
        Head::set([
            'title'  => $title . ' — ' . (string) (Head::globalTokens()['site_name'] ?? ''),
            'robots' => 'noindex, nofollow',
        ]);
        $pageTitle = $title;
        extract($data, EXTR_SKIP);

        ob_start();
        require Template::locate($template);
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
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
            require Template::locate('404.php');
            exit;
        }
    }

    private function redirect(string $url): never
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}
