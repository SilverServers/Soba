<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Auth\Auth;
use Cms\Bookings\Staff;
use Cms\Forms\Access as FormAccess;

/**
 * WHO SEES A LIBRARY FILE THAT CAME IN WITH SOMETHING ELSE.
 *
 * Some private files are not the library's own: they were sent with a form,
 * or made as something was rented or booked. `attachments.belongs_to` names
 * which (migrations 188 and 190), and each is seen by whoever sees what it
 * came with:
 *
 *   form    a file or a signature sent with a form: whoever reads submissions
 *           (`Forms\Access`).
 *   rental  a signed copy, a drawn signature, a rental agreement, a photo
 *           taken at check-out or check-in: whoever opens a rental or a
 *           booking (`Bookings\Staff::ROLE`, `RentalController::ROLE`).
 *
 * The library's lists, counts, pickers, API and a file's own address all ask
 * here (`opens()`, `sql()`). Once someone who sees such a file makes it
 * public, or puts it out for members, it is the library's like any other.
 */
final class Access
{
    /** `attachments.belongs_to` of a file made for a rental or a booking (migration 190). */
    public const RENTAL = 'rental';

    /**
     * What a private file can have come in with, and whether the signed-in
     * account sees it. A script run on the server, where nobody is signed in,
     * sees everything.
     *
     * @return array<string, bool>
     */
    private static function seen(): array
    {
        return [
            FormAccess::FILE => FormAccess::reads(),
            self::RENTAL     => Auth::check() ? Auth::roleAllows(Auth::role(), Staff::ROLE) : PHP_SAPI === 'cli',
        ];
    }

    /**
     * May the signed-in account see this library file?
     *
     * @param array<string, mixed> $file a row of `attachments`
     */
    public static function opens(array $file): bool
    {
        return ($file['visibility'] ?? '') !== 'private' || (self::seen()[(string) ($file['belongs_to'] ?? '')] ?? true);
    }

    /** The same rule for a list: a condition on the columns of `attachments`. */
    public static function sql(): string
    {
        $kept = array_keys(array_filter(self::seen(), static fn (bool $sees): bool => !$sees));

        return $kept === [] ? '1' : "NOT (visibility = 'private' AND COALESCE(belongs_to, '') IN ('" . implode("', '", $kept) . "'))";
    }
}
