<?php

declare(strict_types=1);

namespace Cms\Ui;

/**
 * WHETHER AN ADD-ON RUNS, AS A CHIP (Tools → Add-ons, `Addons\Addons`): the
 * order chip's component (`OrderStatus`), with the add-ons' three words. One
 * that cannot be used is said in words and a mark, never in the alert colour,
 * which is a surface and not a state.
 */
final class AddonState
{
    /** @return array<string, array{label: string, icon: string, class: string}> */
    public static function registry(): array
    {
        return [
            'active'   => ['label' => 'Active',         'icon' => 'toggle-on',            'class' => 'status--active'],
            'inactive' => ['label' => 'Inactive',       'icon' => 'toggle-off',           'class' => 'status--archived'],
            // It cannot run: the warning mark, in the chip's own colours.
            'broken'   => ['label' => 'Cannot be used', 'icon' => 'triangle-exclamation', 'class' => ''],
        ];
    }

    /** @return array<string, string> state => icon slug */
    public static function glyphs(): array
    {
        return array_map(static fn (array $s): string => $s['icon'], self::registry());
    }

    /** One add-on's state, from Tools → Add-ons' record of it. @param array{active: bool, problem: string|null} $record */
    public static function of(array $record): string
    {
        return $record['problem'] !== null ? 'broken' : ($record['active'] ? 'active' : 'inactive');
    }

    public static function render(string $state): string
    {
        $s   = self::registry()[$state] ?? ['label' => $state, 'icon' => 'circle-info', 'class' => ''];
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
