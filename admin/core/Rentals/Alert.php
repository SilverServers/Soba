<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Database\Database;
use Cms\Helpers\Url;
use Cms\Forms\Guard;

/**
 * ONE-TAP LINKS TO CONFIRM OR DECLINE A RESERVATION REQUEST, in the email
 * that tells staff of it (`RentalMail::alert()`), as a booking request's are:
 * "id.action.until.state.key", signed by the site's key, working for 72 hours
 * and only while the rental is still a request. Each opens a page that asks
 * before it does anything (`Public\RentalActController`).
 */
final class Alert
{
    public const ACTIONS = ['confirm', 'decline'];

    /** How long a link works, in seconds. */
    public const LASTS = 72 * 3600;

    /** @param array<string, mixed> $rental */
    public static function url(array $rental, string $action): string
    {
        return Url::page('rental/act/' . self::token((int) $rental['id'], $action));
    }

    public static function token(int $id, string $action, ?int $until = null): string
    {
        $payload = $id . '.' . $action . '.' . ($until ?? time() + self::LASTS) . '.' . self::state($id);

        return $payload . '.' . Guard::mac('rental-act|' . $payload);
    }

    /**
     * What a link may do, or null when it is not one, was altered, has run
     * out, or its rental is no longer the request it was.
     *
     * @return array{id: int, action: string}|null
     */
    public static function check(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 5) {
            return null;
        }
        [$id, $action, $until, $state, $mac] = $parts;
        if (!ctype_digit($id) || !ctype_digit($until) || !in_array($action, self::ACTIONS, true) || (int) $until < time()) {
            return null;
        }
        if (!hash_equals(Guard::mac('rental-act|' . $id . '.' . $action . '.' . $until . '.' . $state), $mac)
            || !hash_equals(self::state((int) $id), $state)) {
            return null;
        }

        return ['id' => (int) $id, 'action' => $action];
    }

    /** The rental's status, as the link was made for it: a request confirmed or declined since is not one any more. */
    private static function state(int $id): string
    {
        $stmt = Database::getInstance()->prepare('SELECT status FROM rentals WHERE id = ?');
        $stmt->execute([$id]);

        return substr(sha1((string) ($stmt->fetchColumn() ?: 'none')), 0, 12);
    }
}
