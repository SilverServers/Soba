<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Tickets\Store;

/**
 * THE TICKET-STATUS CHIP — the same one chip as `Ui\Status` and
 * `Ui\OrderStatus`, for support tickets (`Tickets\Store`).
 *
 * Read `OrderStatus`' header: accent plus a glyph, never a per-state hue, and
 * the labels from the model, never typed twice.
 *
 *   open      ACCENT   needs a reply: the one that wants somebody here
 *   waiting   neutral  open, and waiting on the customer
 *   closed    muted    done
 *   spam      muted    kept, never answered
 */
final class TicketStatus
{
    /** @return array<string, array{label: string, icon: string, class: string}> */
    public static function registry(): array
    {
        $marks = [
            'open'    => ['reply',                'status--active'],
            // Waiting on somebody else: an hourglass, as an order's pending.
            'waiting' => ['hourglass',            ''],
            'closed'  => ['check',                'status--archived'],
            'spam'    => ['triangle-exclamation', 'status--archived'],
        ];
        $out = [];
        foreach (Store::STATUSES as $key) {
            [$icon, $class] = $marks[$key];
            $out[$key] = ['label' => Store::label($key), 'icon' => $icon, 'class' => $class];
        }
        return $out;
    }

    /** slug map, for `Icons::assertTotal()`. @return array<string, string> */
    public static function glyphs(): array
    {
        return array_map(static fn (array $s): string => $s['icon'], self::registry());
    }

    /** The chip: `OrderStatus::render()`'s markup, a phrase kept as written. */
    public static function render(string $status): string
    {
        $s = self::registry()[$status] ?? ['label' => Store::label($status), 'icon' => 'reply', 'class' => ''];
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
