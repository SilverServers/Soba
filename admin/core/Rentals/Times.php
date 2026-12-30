<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Site\Words;

/**
 * WHEN A SPAN IS PICKED UP AND WHEN IT IS DUE BACK, by the one rule every
 * quote, basket, checkout, email and screen reads.
 *
 *   pickup   at the time chosen at the checkout or the counter
 *            (`rentals.pickup_time`), else from the business's opening on the
 *            pickup day (`Availability::hoursOn()`). No time on a day with no
 *            hours, or for a delivery, whose time is arranged with the renter.
 *   due back by Settings → Rentals' own time where one is set (`Settings::dueBy()`),
 *            else by the business's closing on the return day. No time on a
 *            day open by appointment, or, with no time of the site's own, on a
 *            day with no hours: the day alone, as the agreement prints it.
 *
 * Lateness is not counted here: a rental is late from the day after its
 * return day (`Charges`).
 */
final class Times
{
    /**
     * A span's times, as data and in words:
     *
     *   pickup_at     the time chosen, 'HH:MM', or null
     *   pickup_from   the day's opening, 'HH:MM', where no time was chosen; or null
     *   due_by        the time it is due back by, 'HH:MM', or null
     *   pickup_words  "Pick up Thu, Dec 17 from 8:00 AM" (or "at 9:00 AM"); a
     *                 delivery's "Delivery on Thu, Dec 17"
     *   back_words    "Back by 4:30 PM the same day", or "Back by 4:30 PM on Fri, Dec 18"
     *   words         the span in one line: "Thu, Dec 17 from 8:00 AM to Fri,
     *                 Dec 18 by 4:30 PM", or "Thu, Dec 17 from 8:00 AM, back by
     *                 4:30 PM the same day"; with no times, `Basket::spanWords()`
     *
     * @return array{pickup_at: ?string, pickup_from: ?string, due_by: ?string, pickup_words: string, back_words: string, words: string}
     */
    public static function span(string $pickup, string $return, ?string $chosen = null, bool $delivered = false): array
    {
        $chosen = $chosen !== null && preg_match('/^\d{2}:\d{2}/', $chosen) === 1 ? substr($chosen, 0, 5) : null;
        $at     = $delivered ? null : $chosen;
        $from   = $delivered || $at !== null ? null : (Availability::hoursOn($pickup)['opens'] ?? null);
        $due    = self::dueBy($return);
        [$first, $last] = self::days($pickup, $return);
        $start  = $at !== null ? Words::label('rent_day_at', ['day' => $first, 'time' => Availability::timeName($at)])
            : ($from !== null ? Words::label('rent_day_from', ['day' => $first, 'time' => Availability::timeName($from)]) : $first);
        $by     = $due !== null ? Availability::timeName($due) : null;
        $same   = $pickup === $return;

        return [
            'pickup_at'    => $at,
            'pickup_from'  => $from,
            'due_by'       => $due,
            'pickup_words' => Words::label($delivered ? 'rent_delivery_on' : 'rent_pick_up', ['day' => $start]),
            'back_words'   => Words::label(($same ? 'rent_back_same' : 'rent_back') . ($by !== null ? '_by' : '') . ($same ? '' : '_on'), ['time' => (string) $by, 'day' => $last]),
            'words'        => $same ? Words::label('rent_same_day' . ($by !== null ? '_by' : ''), ['day' => $start, 'time' => (string) $by])
                : Words::label('span_day', ['from' => $start, 'to' => $by !== null ? Words::label('rent_day_by', ['day' => $last, 'time' => $by]) : $last]),
        ];
    }

    /**
     * A rental's span, or one of its lines': the time chosen counts on the
     * rental's own pickup day.
     *
     * @param array<string, mixed>      $rental a `rentals` row
     * @param array<string, mixed>|null $line   a `rental_lines` row, else the rental's whole span
     * @return array{pickup_at: ?string, pickup_from: ?string, due_by: ?string, pickup_words: string, back_words: string, words: string}
     */
    public static function ofRental(array $rental, ?array $line = null): array
    {
        $pickup = (string) ($line['pickup_on'] ?? $rental['pickup_on']);
        $chosen = $pickup === (string) $rental['pickup_on'] ? ($rental['pickup_time'] ?? null) : null;

        return self::span($pickup, (string) ($line['return_on'] ?? $rental['return_on']), $chosen !== null ? (string) $chosen : null, !empty($rental['delivery']));
    }

    /** The time a span is due back by on its return day, 'HH:MM'; null for the day alone. */
    public static function dueBy(string $day): ?string
    {
        if (Availability::byAppointment($day)) {
            return null;
        }

        return Settings::dueBy() ?? (Availability::hoursOn($day)['closes'] ?? null);
    }

    /** "by 4:30 PM", or '' for the day alone. */
    public static function dueTime(string $day): string
    {
        $due = self::dueBy($day);

        return $due !== null ? Words::label('rent_by', ['time' => Availability::timeName($due)]) : '';
    }

    /** When it is due back: "Tue, Dec 22, by 5:00 PM", or the day alone. */
    public static function dueWords(string $day): string
    {
        $by = self::dueTime($day);

        return Basket::dayWords($day) . ($by !== '' ? ', ' . $by : '');
    }

    /**
     * A span's two days in words, each with its year where the two years
     * differ or are not this one, as `Basket::spanWords()` writes them.
     *
     * @return array{0: string, 1: string}
     */
    public static function days(string $pickup, string $return): array
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $pickup);
        $to   = \DateTimeImmutable::createFromFormat('!Y-m-d', $return);
        if ($from === false || $to === false) {
            return [$pickup, $return];
        }
        $year = $from->format('Y') !== $to->format('Y') || $from->format('Y') !== date('Y');

        return [Words::dayWords($from, $year), Words::dayWords($to, $year)];
    }
}
