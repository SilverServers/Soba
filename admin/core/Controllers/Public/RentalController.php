<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Commerce\Stripe;
use Cms\Documents\Signing;
use Cms\Helpers\Template;
use Cms\Helpers\Url;
use Cms\Rentals\Agreement;
use Cms\Rentals\Deposit;
use Cms\Rentals\Rental;
use Cms\SEO\Head;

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
        Head::set(['title' => 'Rental #' . (int) $rental['id'], 'robots' => 'noindex, nofollow']);
        \Cms\Http\Cache::noStore(true);
        $pageTitle = 'Rental #' . (int) $rental['id'];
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
        $_SESSION['shop_notice'] = ['text' => $error ?? 'The deposit is ' . strtolower(Deposit::STATUSES[(string) $rental['deposit_status']] ?? 'settled') . '.',
            'tone' => $error !== null ? 'error' : 'success', 'basket' => false];
        header('Location: ' . Url::page('rental/' . $rental['token']), true, 303);
        exit;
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
