<?php

declare(strict_types=1);

use Cms\Bookings\Schedule;

/**
 * THE BOOKINGS ON A TIME A SAVE CLOSED, or would close (`Schedule::apply()`'s
 * `affected`): each still holds its place, and staff decide with each
 * customer what happens to it, each a link to its own screen.
 *
 * @return \Closure(list<array<string, mixed>>, bool): string
 */
return static function (array $affected, bool $would): string {
    if ($affected === []) {
        return '';
    }
    $out = '<div class="list list--bleed entry-list schedule-list--read" data-schedule-affected>';
    foreach ($affected as $b) {
        $out .= '<div class="list__row" data-schedule-affected-booking="' . (int) $b['id'] . '">'
            . '<div class="entry-list__main"><a class="list__row-link list__row-title" href="' . h(\Cms\Helpers\Url::admin('bookings/' . (int) $b['id'])) . '">'
            . h(trim((string) $b['name']) !== '' ? (string) $b['name'] : 'Booking #' . (int) $b['id']) . '</a>'
            . '<div class="list__row-sub">' . h((string) $b['title']) . ' · ' . h(Schedule::dayName((string) $b['day'])) . ' · '
            . h(Schedule::timeName((string) $b['starts_at'])) . ' · ' . (int) $b['party'] . ((int) $b['party'] === 1 ? ' person' : ' people') . '</div></div>'
            . '<div class="list__row-meta"><span>' . h((string) $b['email']) . '</span>' . ((string) $b['phone'] !== '' ? '<span>' . h((string) $b['phone']) . '</span>' : '') . '</div>'
            . '</div>';
    }

    return '<p class="form-help">' . ($would ? 'These bookings are on times it would close; they keep their places:' : 'These bookings are on times it closed; they keep their places:') . '</p>' . $out . '</div>';
};
