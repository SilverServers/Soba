<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Bookings\Booking;
use Cms\Bookings\Ics;
use Cms\Helpers\Template;
use Cms\Http\Cache;
use Cms\Models\Order;
use Cms\SEO\Head;

/**
 * A BOOKING'S OWN PAGE AND ITS CALENDAR FILE, found by the booking's token
 * as an order's page is by its key (`bookings.token`, unguessable, never the
 * id): what was booked, for whom and when, worded by where it stands, the
 * answers given and the terms agreed to, and once it is confirmed, its file
 * for the customer's calendar.
 *
 *   GET /booking/{token}               the page
 *   GET /booking/{token}/calendar.ics  its calendar file, once confirmed
 *
 * An unknown token answers as no page does, so a guess learns nothing.
 * Neither is indexed or kept by a cache: they name a person.
 */
final class BookingController
{
    public function show(array $vars = []): void
    {
        $booking = Booking::findByToken((string) ($vars['token'] ?? ''));
        if ($booking === null) {
            Template::notFound();
            return;
        }
        Cache::noStore();
        $order = $booking['order_id'] !== null ? Order::find((int) $booking['order_id']) : null;
        Head::set(['title' => (string) $booking['title'], 'robots' => 'noindex, nofollow']);
        $pageTitle = (string) $booking['title'];

        ob_start();
        require Template::locate('booking.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    /** GET /booking/{token}/documents/{sid} — a signed copy of the booking's, as its PDF. */
    public function document(array $vars = []): void
    {
        $booking   = Booking::findByToken((string) ($vars['token'] ?? ''));
        $signature = $booking !== null ? \Cms\Documents\Signing::find((int) ($vars['sid'] ?? 0)) : null;
        if ($signature === null || (int) $signature['booking_id'] !== (int) $booking['id'] || ($bytes = \Cms\Documents\Signing::pdfBytes($signature)) === null) {
            Template::notFound();
            return;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . \Cms\Documents\Signing::fileName($signature) . '"');
        header('X-Robots-Tag: noindex');
        Cache::noStore(true);
        echo $bytes;
    }

    public function calendar(array $vars = []): void
    {
        $booking = Booking::findByToken((string) ($vars['token'] ?? ''));
        if ($booking === null || (string) $booking['status'] !== 'confirmed') {
            Template::notFound();
            return;
        }
        Cache::noStore();
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="booking-' . (int) $booking['id'] . '.ics"');
        header('X-Robots-Tag: noindex');
        echo Ics::of($booking, Booking::pageUrl($booking));
    }
}
