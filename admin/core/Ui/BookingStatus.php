<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Bookings\Booking;

/**
 * THE BOOKING-STATUS CHIP: the order chip's component (`OrderStatus`), with a
 * booking's vocabulary (`Bookings\Booking::STATUSES`). Byte for byte its
 * markup, so a stylesheet change lands on both.
 */
final class BookingStatus
{
    /** @return array<string, array{label: string, icon: string, class: string}> */
    public static function registry(): array
    {
        $marks = [
            // Waiting on the customer, paying: the order chip's wait.
            'pending'   => ['hourglass',         ''],
            // The one that needs staff: confirm it or decline it. Accent.
            'requested' => ['bell',              'status--active'],
            'confirmed' => ['check',             'status--active'],
            'cancelled' => ['x',                 'status--archived'],
            // Money going back the way it came, as the order chip's.
            'refunded'  => ['arrow-rotate-left', 'status--archived'],
            // Nobody came.
            'no_show'   => ['user-slash',        'status--archived'],
        ];
        $out = [];
        foreach (Booking::STATUSES as $key => $label) {
            [$icon, $class] = $marks[$key] ?? ['circle-info', ''];
            $out[$key] = ['label' => $label, 'icon' => $icon, 'class' => $class];
        }

        return $out;
    }

    /** @return array<string, string> status => icon slug */
    public static function glyphs(): array
    {
        return array_map(static fn (array $s): string => $s['icon'], self::registry());
    }

    public static function render(string $status): string
    {
        $s   = self::registry()[$status] ?? ['label' => $status, 'icon' => 'circle-info', 'class' => ''];
        $cls = 'status' . ($s['class'] !== '' ? ' ' . $s['class'] : '');
        if (str_contains(trim($s['label']), ' ')) {
            $cls .= ' status--phrase';
        }

        return '<span class="' . View::escape($cls) . '">'
            . Icons::render($s['icon'], 'status__icon icon', '', 12)
            . View::escape($s['label'])
            . '</span>';
    }
}
