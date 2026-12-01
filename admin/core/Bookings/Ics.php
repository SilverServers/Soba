<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Content\Calendar;
use Cms\Helpers\Dates;
use Cms\SEO\Head;

/**
 * A CONFIRMED BOOKING AS A CALENDAR FILE (RFC 5545), for the customer's own
 * calendar: its offering, its start and its end, the party, and the address of
 * its page. Written as the events calendar writes its files
 * (`Content\Calendar::text()`, `fold()`). The day and the start are the
 * site's own wall-clock time, given in UTC so every calendar puts it right.
 */
final class Ics
{
    /** @param array<string, mixed> $booking from `Booking::find()` */
    public static function of(array $booking, string $pageUrl): string
    {
        $zone  = Dates::zone();
        $start = new \DateTimeImmutable((string) $booking['day'] . ' ' . (string) $booking['starts_at'], $zone);
        $end   = $start->modify('+' . max(1, (int) $booking['minutes']) . ' minutes');
        $utc   = static fn (\DateTimeImmutable $d): string => $d->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $site  = (string) (Head::globalTokens()['site_name'] ?? '');
        $host  = (string) (parse_url($pageUrl, PHP_URL_HOST) ?: 'localhost');
        $party = (int) $booking['party'];

        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//' . Calendar::text($site !== '' ? $site : $host) . '//Bookings//EN',
            'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:booking-' . (int) $booking['id'] . '-' . substr((string) $booking['token'], 0, 8) . '@' . $host,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . $utc($start),
            'DTEND:' . $utc($end),
            'SUMMARY:' . Calendar::text((string) $booking['title']),
            'DESCRIPTION:' . Calendar::text($party . ($party === 1 ? ' person' : ' people') . '. ' . $pageUrl),
            'URL:' . $pageUrl,
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map([Calendar::class, 'fold'], $lines)) . "\r\n";
    }
}
