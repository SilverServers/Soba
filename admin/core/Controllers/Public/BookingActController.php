<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Bookings\Alert;
use Cms\Bookings\Booking;
use Cms\Bookings\Staff;
use Cms\Http\Cache;
use Cms\Security\Csrf;

/**
 * A REQUEST CONFIRMED OR DECLINED FROM THE EMAIL STAFF WERE SENT (`Bookings\
 * Alert`), with no sign-in: the link opens a page showing the booking and
 * asking, and only its button does it, so a mail program that opens links to
 * look at them changes nothing. A link that no longer works says so, and
 * where the booking is in the admin.
 *
 *   GET  /booking/act/{token}   the booking, and Confirm or Decline it?
 *   POST /booking/act/{token}   done, or why not
 */
final class BookingActController
{
    /** Who the booking's history says did it. */
    private const BY = 'The request email';

    public function show(array $vars = []): void
    {
        $token = (string) ($vars['token'] ?? '');
        $this->page($token, Alert::check($token), null);
    }

    public function act(array $vars = []): void
    {
        $token = (string) ($vars['token'] ?? '');
        $may   = Alert::check($token);
        // A PUBLIC ADDRESS, so its own token: the front controller checks the admin's and the API's.
        if ($may === null || !Csrf::validate()) {
            $this->page($token, $may, $may !== null ? ['done' => false, 'text' => 'That page had gone stale: press the button again.'] : null);
            return;
        }
        $why = $may['action'] === 'confirm'
            ? Staff::confirm($may['id'], self::BY)
            : Staff::decline($may['id'], self::BY, !empty($_POST['tell']));
        $this->page($token, null, ['done' => $why === null, 'text' => $why ?? ($may['action'] === 'confirm' ? 'Confirmed.' : 'Declined.'), 'id' => $may['id']]);
    }

    /**
     * @param array{id: int, action: string}|null $may    what the link may do, or null when it no longer works
     * @param array<string, mixed>|null           $result what pressing it did
     */
    private function page(string $token, ?array $may, ?array $result): void
    {
        Cache::noStore();
        header('X-Robots-Tag: noindex, nofollow');
        $id      = $may['id'] ?? (int) ($result['id'] ?? (int) explode('.', $token)[0]);
        $booking = $id > 0 ? Booking::find($id) : null;
        // ITS SESSION BEFORE A WORD IS DRAWN: the form's token is kept in it, and
        // a server that sends the page as it is written has sent its headers by then.
        \Cms\Security\Session::ensure();
        // THE ADMIN'S OWN PAGE, opened from an email: its words are the admin's, not the site's.
        \Cms\Site\Language::draw('');
        require ROOT_PATH . '/admin/templates/bookings/act.php';
        exit;
    }
}
