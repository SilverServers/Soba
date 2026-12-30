<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Commerce\Stripe;
use Cms\Documents\Documents;
use Cms\Documents\Signing;
use Cms\Helpers\Template;
use Cms\Helpers\Url;
use Cms\Rentals\Agreement;
use Cms\Rentals\Deposit;
use Cms\Rentals\Move;
use Cms\Rentals\Rental;
use Cms\Rentals\RentalMail;
use Cms\Security\Csrf;
use Cms\SEO\Head;
use Cms\Site\Words;

/**
 * A RENTER'S OWN PAGES, reached by the rental's token as a booking's are:
 *
 *   GET /rental/{token}                    the rental: what is rented and when,
 *                                          what happens next, the deposit, the
 *                                          signed copies (`templates/rental.php`)
 *   GET /rental/{token}/deposit            the deposit's approval: to Stripe's
 *                                          page (`Rentals\Deposit::session()`);
 *                                          the code at the counter opens it
 *   GET /rental/{token}/documents/{sid}    a signed copy, as a PDF, for the
 *                                          renter alone: a private library
 *                                          file is never served by `/files`
 *                                          to someone who is not staff
 *   GET /rental/{token}/agreements/{aid}   the renter's copy of its rental
 *                                          agreement, as a PDF; never the
 *                                          business's, which names serials
 *   GET, POST /rental/{token}/sign         its documents signed again, once it
 *                                          is moved to other days (`Rentals\Move`)
 *
 * Never indexed, never kept by a browser's cache.
 */
class RentalController
{
    public function show(array $vars = []): void
    {
        $rental = $this->rental($vars);

        // BACK FROM STRIPE'S DEPOSIT PAGE: asked of Stripe now, so the page
        // says it is held whether or not its event has arrived yet.
        if (($_GET['deposit'] ?? '') === '1' && is_string($_GET['session'] ?? null) && $_GET['session'] === (string) $rental['deposit_session']
            && in_array((string) $rental['deposit_status'], ['due', 'asked'], true)) {
            $session = Stripe::call('/v1/checkout/sessions/' . rawurlencode((string) $_GET['session']), null, null);
            if ($session['error'] === '' && (($session['body']['metadata']['rental_id'] ?? '') === (string) (int) $rental['id'])) {
                Deposit::sessionDone($rental, $session['body']);
                $rental = Rental::find((int) $rental['id']) ?? $rental;
            }
        }

        $lines   = Rental::lines((int) $rental['id']);
        $signed  = Signing::forRental((int) $rental['id']);
        $agreements = Agreement::forRental((int) $rental['id']);
        $depositUrl = Deposit::approvalUrl($rental);
        $signUrl   = self::toSign($rental) !== [] ? Url::page('rental/' . $rental['token'] . '/sign') : '';
        $pageTitle = Words::of('rental_title', ['n' => (int) $rental['id']]);
        Head::set(['title' => $pageTitle, 'robots' => 'noindex, nofollow']);
        \Cms\Http\Cache::noStore(true);
        ob_start();
        require Template::locate('rental.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    public function deposit(array $vars = []): void
    {
        $rental = $this->rental($vars);
        \Cms\Http\Cache::noStore(true);
        $error = null;
        $url   = in_array((string) $rental['deposit_status'], ['due', 'asked'], true) ? Deposit::session($rental, $error) : null;
        if ($url !== null) {
            header('Location: ' . $url, true, 303);
            exit;
        }
        \Cms\Security\Session::ensure();
        $_SESSION['shop_notice'] = ['text' => $error ?? Words::of('rental_deposit_is', ['status' => Deposit::statusInline((string) $rental['deposit_status'])]),
            'tone' => $error !== null ? 'error' : 'success', 'basket' => false];
        header('Location: ' . Url::page('rental/' . $rental['token']), true, 303);
        exit;
    }

    /**
     * WHAT WAS SIGNED FOR OTHER DAYS, SIGNED AGAIN: each of the rental's
     * documents its renter signed before it was moved, as the checkout draws
     * and reads them. The signed copies are emailed as the counter's are.
     */
    public function sign(array $vars = []): void
    {
        $rental    = $this->rental($vars);
        $documents = self::toSign($rental);
        $page      = Url::page('rental/' . $rental['token']);
        \Cms\Security\Session::ensure();
        if ($documents === []) {
            header('Location: ' . $page, true, 303);
            exit;
        }
        $errors = [];
        $notice = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::validate()) {
                $notice = Words::of('account_expired');
            } else {
                $errors = \Cms\Rentals\Checkout::unsigned($documents);
                if ($errors === []) {
                    $kept = Words::plainly(static fn (): array => \Cms\Rentals\Checkout::keepSigned($rental, $documents, \Cms\Security\ClientIp::get(), 'page'));
                    RentalMail::signedCopies(Rental::find((int) $rental['id']) ?? $rental, $kept);
                    $_SESSION['shop_notice'] = ['text' => Words::of('rental_signed'), 'tone' => 'success', 'basket' => false];
                    header('Location: ' . $page, true, 303);
                    exit;
                }
            }
            http_response_code(422);
        }
        $lines     = Rental::lines((int) $rental['id']);
        $documents = array_map([\Cms\Rentals\Checkout::class, 'drawn'], $documents);
        $pageTitle = Words::of('rental_sign');
        Head::set(['title' => $pageTitle, 'robots' => 'noindex, nofollow']);
        \Cms\Http\Cache::noStore(true);
        ob_start();
        require Template::locate('rental-sign.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    /** What a rental not yet out is to have signed again. @param array<string, mixed> $rental @return list<array<string, mixed>> */
    private static function toSign(array $rental): array
    {
        return in_array((string) $rental['status'], Move::FROM, true) ? Documents::againFor((int) $rental['id']) : [];
    }

    public function document(array $vars = []): void
    {
        $rental    = $this->rental($vars);
        $signature = Signing::find((int) ($vars['sid'] ?? 0));
        if ($signature === null || (int) $signature['rental_id'] !== (int) $rental['id'] || ($bytes = Signing::pdfBytes($signature)) === null) {
            Template::notFound();
            return;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . Signing::fileName($signature) . '"');
        \Cms\Http\Cache::noStore(true);
        header('X-Robots-Tag: noindex');
        echo $bytes;
    }

    public function agreement(array $vars = []): void
    {
        $rental    = $this->rental($vars);
        $agreement = Agreement::find((int) ($vars['aid'] ?? 0));
        if ($agreement === null || (int) $agreement['rental_id'] !== (int) $rental['id'] || ($bytes = Agreement::pdfBytes($agreement)) === null) {
            Template::notFound();
            return;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . Agreement::fileName($agreement) . '"');
        \Cms\Http\Cache::noStore(true);
        header('X-Robots-Tag: noindex');
        echo $bytes;
    }

    /** @return array<string, mixed> */
    private function rental(array $vars): array
    {
        $rental = Rental::byToken((string) ($vars['token'] ?? ''));
        if ($rental === null) {
            Template::notFound();
            exit;
        }

        return $rental;
    }
}
