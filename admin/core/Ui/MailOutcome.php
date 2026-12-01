<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Mail\Sent;

/**
 * WHAT CAME OF AN EMAIL, AS A CHIP (Tools → Email log): the order chip's
 * component (`OrderStatus`), with the email log's words (`Mail\Sent::OUTCOMES`).
 * Not sent is said in words and a mark, never in the alert colour, which is a
 * surface and not a state.
 */
final class MailOutcome
{
    /** @return array<string, array{label: string, icon: string, class: string}> */
    public static function registry(): array
    {
        $marks = [
            'sent'   => ['check',                'status--active'],
            // It did not go: the warning mark, in the chip's own colours.
            'failed' => ['triangle-exclamation', ''],
            // Held while sending is paused.
            'held'   => ['pause',                ''],
            // Written to the mail file instead of sent (config.php's 'log').
            'kept'   => ['file',                 'status--archived'],
        ];
        $out = [];
        foreach (Sent::OUTCOMES as $key => $label) {
            [$icon, $class] = $marks[$key] ?? ['circle-info', ''];
            $out[$key] = ['label' => $label, 'icon' => $icon, 'class' => $class];
        }

        return $out;
    }

    /** @return array<string, string> outcome => icon slug */
    public static function glyphs(): array
    {
        return array_map(static fn (array $s): string => $s['icon'], self::registry());
    }

    public static function render(string $outcome): string
    {
        $s   = self::registry()[$outcome] ?? ['label' => $outcome, 'icon' => 'circle-info', 'class' => ''];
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
