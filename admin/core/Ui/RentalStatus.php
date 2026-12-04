<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Rentals\Rental;

/**
 * THE RENTAL-STATUS CHIP: the order chip's component (`OrderStatus`), with a
 * rental's vocabulary (`Rentals\Rental::STATUSES`). Byte for byte its markup,
 * as the booking chip's is, so a stylesheet change lands on all three.
 */
final class RentalStatus
{
    /** @return array<string, array{label: string, icon: string, class: string}> */
    public static function registry(): array
    {
        $marks = [
            // Waiting on the renter, paying: the order chip's wait.
            'pending'   => ['hourglass',              ''],
            // The one that needs staff: confirm it or decline it. Accent.
            'requested' => ['bell',                   'status--active'],
            'confirmed' => ['check',                  'status--active'],
            // With the renter.
            'out'       => ['arrow-right-arrow-left', 'status--active'],
            'returned'  => ['arrow-rotate-left',      'status--archived'],
            'declined'  => ['x',                      'status--archived'],
            'cancelled' => ['x',                      'status--archived'],
        ];
        $out = [];
        foreach (Rental::STATUSES as $key => $label) {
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
