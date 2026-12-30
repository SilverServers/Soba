<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Http\Cache;
use Cms\Rentals\Alert;
use Cms\Rentals\Counter;
use Cms\Rentals\Rental;
use Cms\Security\Csrf;

/**
 * A RESERVATION REQUEST CONFIRMED OR DECLINED FROM THE EMAIL STAFF WERE SENT
 * (`Rentals\Alert`), as a booking request is: the link opens a page that asks
 * before it does anything, and works for 72 hours while the rental is still a
 * request.
 *
 *   GET  /rental/act/{token}   the request, and Confirm or Decline it?
 *   POST /rental/act/{token}   done, or why not
 */
final class RentalActController
{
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
        $rental = Rental::find($may['id']);
        $why    = $rental === null ? 'That rental is gone.'
            : ($may['action'] === 'confirm' ? Counter::confirm($rental, null) : Counter::decline($rental, trim((string) ($_POST['reason'] ?? '')), null));
        $this->page($token, null, ['done' => $why === null, 'text' => $why ?? ($may['action'] === 'confirm' ? 'Confirmed. The renter was told.' : 'Declined. The renter was told.'), 'id' => $may['id']]);
    }

    /**
     * @param array{id: int, action: string}|null $may
     * @param array<string, mixed>|null           $result
     */
    private function page(string $token, ?array $may, ?array $result): void
    {
        Cache::noStore();
        header('X-Robots-Tag: noindex, nofollow');
        $id     = $may['id'] ?? (int) ($result['id'] ?? (int) explode('.', $token)[0]);
        $rental = $id > 0 ? Rental::find($id) : null;
        $lines  = $rental !== null ? Rental::lines($id) : [];
        // ITS SESSION BEFORE A WORD IS DRAWN: the form's token is kept in it, and
        // a server that sends the page as it is written has sent its headers by then.
        \Cms\Security\Session::ensure();
        // THE ADMIN'S OWN PAGE, opened from an email: its words are the admin's, not the site's.
        \Cms\Site\Language::draw('');
        require ROOT_PATH . '/admin/templates/rentals/act.php';
        exit;
    }
}
