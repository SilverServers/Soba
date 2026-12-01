<?php

declare(strict_types=1);

/**
 * ONE ROW OF A SEASON'S OR A CHANGE'S TIMES, for the repeater on its form
 * (`entry-form.js` clones the `<template>` copy, `__ROW__` numbered): the
 * time it starts and, where asked, how many groups can start then at once.
 *
 * @return \Closure(int|string, array{at: string, groups: string}|null, bool): string
 */
return static function (int|string $i, ?array $row, bool $groups): string {
    $row  = $row ?? ['at' => '', 'groups' => '1'];
    $name = 'times[' . $i . ']';

    return '<div class="repeater__row" data-repeater-row data-schedule-time>'
        . '<div class="repeater__fields form-grid form-grid--12">'
        . '<div class="field field--half"><label class="label">Starts</label>'
        . '<input class="input" type="time" name="' . $name . '[at]" value="' . h((string) $row['at']) . '"></div>'
        . ($groups
            ? '<div class="field field--half"><label class="label">Groups at once</label>'
              . '<input class="input" type="number" min="1" max="' . \Cms\Bookings\Schedule::MOST_AT_ONCE . '" name="' . $name . '[groups]" value="' . h((string) $row['groups']) . '"></div>'
            : '')
        . '</div>'
        . '<button type="button" class="icon-btn" data-repeater-remove data-tip="Remove this time" aria-label="Remove this time">'
        . \Cms\Ui\Icons::render('trash-can', 'icon icon--sm') . '</button></div>';
};
