<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Forms\Guard;
use Cms\Helpers\Url;
use Cms\Mail\Mailer;
use Cms\Models\Option;
use PDO;

/**
 * A REQUEST, TOLD TO STAFF: each booking requested online (paid offline, so
 * it waits for staff) is emailed to the address Settings → Bookings names,
 * else the site's own, with one-tap Confirm and Decline links.
 *
 * ── THE LINKS ───────────────────────────────────────────────────────────────
 * Each carries its booking, its action, when it stops working (72 hours on)
 * and a fingerprint of the booking as it stood when the email went (its
 * status and when it last changed), keyed with the site's secret: a link
 * works on that booking as it was, and once it is confirmed, declined, moved
 * or changed in any way, every link to it stops working. A link opens a page
 * that asks (`Controllers\Public\BookingActController`), so a mail program
 * that opens links to look at them does nothing; no sign-in is needed.
 */
final class Alert
{
    /** Where requests go; blank is the site's own address (`Mailer::adminAddress()`). */
    public const KEY = 'booking_alert_email';

    /** How long a link works: 72 hours. */
    public const LASTS = 259200;

    public const ACTIONS = ['confirm', 'decline'];

    public static function address(): string
    {
        $set = trim((string) Option::get(self::KEY, ''));

        return $set !== '' ? $set : Mailer::adminAddress();
    }

    /** An order's bookings waiting for staff, told to them in one email, each with its links. Whether it went. */
    public static function forOrder(int $orderId): bool
    {
        $to    = self::address();
        $waits = array_values(array_filter(Booking::forOrder($orderId), static fn (array $b): bool => (string) $b['status'] === 'requested'));
        if ($waits === [] || $to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $links = [];
        foreach ($waits as $b) {
            $links[(int) $b['id']] = ['confirm' => self::link((int) $b['id'], 'confirm'), 'decline' => self::link((int) $b['id'], 'decline')];
        }

        return BookingMail::alert($waits, $to, $links);
    }

    /** A link's address, working from now for `LASTS`. */
    public static function link(int $id, string $action): string
    {
        return Url::page('booking/act/' . self::token($id, $action));
    }

    /** A link's token: "id.action.until.fingerprint.key". */
    public static function token(int $id, string $action, ?int $until = null): string
    {
        $payload = $id . '.' . $action . '.' . ($until ?? time() + self::LASTS) . '.' . self::version($id);

        return $payload . '.' . Guard::mac('booking-act|' . $payload);
    }

    /**
     * What a link may do: its booking and its action, or null when it is not
     * one, was altered, has run out, or its booking has changed since.
     *
     * @return array{id: int, action: string}|null
     */
    public static function check(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 5) {
            return null;
        }
        [$id, $action, $until, $version, $mac] = $parts;
        if (!ctype_digit($id) || !ctype_digit($until) || !in_array($action, self::ACTIONS, true) || (int) $until < time()) {
            return null;
        }
        if (!hash_equals(Guard::mac('booking-act|' . $id . '.' . $action . '.' . $until . '.' . $version), $mac)
            || !hash_equals(self::version((int) $id), $version)) {
            return null;
        }

        return ['id' => (int) $id, 'action' => $action];
    }

    /** The booking as it stands: its status and when it last changed. */
    private static function version(int $id): string
    {
        $stmt = Database::getInstance()->prepare('SELECT status, updated_at FROM bookings WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? substr(sha1((string) $row['status'] . '|' . (string) $row['updated_at']), 0, 12) : 'none';
    }
}
