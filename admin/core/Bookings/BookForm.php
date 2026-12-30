<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Forms\Logic;
use Cms\Site\Words;

/**
 * THE BOOK FORM'S QUESTIONS, and a rental's at the checkout: drawn as the
 * checkout's fields are, read back and checked, and what a refused form had
 * typed kept for the page it goes back to (`partials/book-form.php`,
 * `ShopController::book()`, `Rentals\Checkout`).
 *
 * A QUESTION WITH A RULE (its field's logic in Structure → Field groups, read
 * by `Forms\Logic` as the admin's editor and a site's forms read it) is shown
 * only while its rule holds: a business's name only for a rental for a
 * business. `logic.js` shows and hides it as the renter answers; here it is
 * drawn as the answers so far say, and read only when shown, so a hidden
 * question is never required and never kept.
 */
final class BookForm
{
    private const KEPT = 'booking_form_kept';

    /** The most characters an answer keeps. */
    private const LONGEST = 2000;

    /**
     * One question, with its label, its error and what was typed, in the
     * checkout's own field markup.
     *
     * @param array<string, mixed> $field from `Questions::fields()`
     */
    public static function question(array $field, string $value, string $error, bool $shown = true): string
    {
        $key      = (string) $field['key'];
        $id       = 'book-' . preg_replace('/[^a-z0-9_-]+/i', '-', $key);
        $name     = 'answers[' . $key . ']';
        $label    = (string) ($field['label'] ?? $key);
        $type     = (string) ($field['type'] ?? 'text');
        $required = !empty($field['required']);
        $help     = trim((string) ($field['instructions'] ?? ''));
        $e        = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        // ITS RULE, for `logic.js`; while it does not hold, hidden and its control off, which the
        // browser neither posts nor holds to `required` until the question is shown.
        $logic    = Logic::parse($field['logic'] ?? null);
        $off      = $logic !== null && !$shown;
        $invalid  = ($error !== '' ? ' aria-invalid="true" aria-describedby="' . $id . '-err"' : '') . ($off ? ' disabled' : '');
        $req      = $required ? ' required' : '';

        if ($type === 'checkbox') {
            $control = '<label class="shop-check"><input type="checkbox" id="' . $id . '" name="' . $e($name) . '" value="1"'
                . ($value === '1' ? ' checked' : '') . $req . $invalid . '> <span>' . $e($label) . '</span></label>';
            $head = '';
        } else {
            $head    = '<label class="shop-field__label" for="' . $id . '">' . $e($label)
                . ($required ? '<span class="shop-field__req" aria-hidden="true">*</span>' : '') . '</label>';
            $control = match ($type) {
                'textarea' => '<textarea class="shop-field__input" id="' . $id . '" name="' . $e($name) . '" rows="3"' . $req . $invalid . '>' . $e($value) . '</textarea>',
                'select'   => self::select($field, $id, $name, $value, $req . $invalid),
                default    => '<input class="shop-field__input" type="' . match ($type) { 'number' => 'number', 'email' => 'email', 'phone' => 'tel', 'date' => 'date', default => 'text' }
                    . '" id="' . $id . '" name="' . $e($name) . '" value="' . $e($value) . '"' . $req . $invalid . '>',
            };
        }

        $rule = $logic !== null ? " data-logic='" . $e((string) json_encode($logic)) . "'" . ($off ? ' hidden' : '') : '';

        return '<div class="shop-field shop-field--wide' . ($error !== '' ? ' shop-field--error' : '') . '" data-book-question="' . $e($key) . '"' . $rule . '>'
            . $head . $control
            . ($help !== '' ? '<p class="book__help">' . $e($help) . '</p>' : '')
            . ($error !== '' ? '<p class="shop-field__error" id="' . $id . '-err">' . $e($error) . '</p>' : '')
            . '</div>';
    }

    /**
     * The answers a form posted, checked against its questions: each answer
     * kept under its key with its label, and each problem under its key.
     *
     * @param  list<array<string, mixed>> $questions
     * @param  array<string, mixed>       $posted    `$_POST['answers']`
     * @param  string                     $to        what the answers are for, in a refusal: book, rent
     * @return array{answers: array<string, array{label: string, value: string}>, typed: array<string, string>, errors: array<string, string>}
     */
    public static function read(array $questions, array $posted, string $to = 'book'): array
    {
        $answers = [];
        $typed   = self::typed($questions, $posted);
        $errors  = [];
        $shown   = self::shown($questions, $typed);
        foreach ($questions as $field) {
            $key   = (string) $field['key'];
            $type  = (string) ($field['type'] ?? 'text');
            $label = (string) ($field['label'] ?? $key);
            $value = $typed[$key];
            if (!$shown[$key]) {
                continue;
            }
            if ($value === '') {
                if (!empty($field['required'])) {
                    $errors[$key] = Words::label(($to === 'rent' ? 'rent' : 'book') . ($type === 'checkbox' ? '_tick' : '_answer'));
                }
                continue;
            }
            $problem = match ($type) {
                'number' => is_numeric($value) ? null : Words::label('answer_number'),
                'email'  => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? null : Words::label('answer_email'),
                'date'   => Schedule::isDay($value) ? null : Words::label('answer_date'),
                'select' => isset(((array) ($field['options'] ?? []))[$value]) ? null : Words::label('answer_choice'),
                default  => null,
            };
            if ($problem !== null) {
                $errors[$key] = $problem;
                continue;
            }
            $answers[$key] = ['label' => $label, 'value' => $type === 'select' ? (string) $field['options'][$value] : ($type === 'checkbox' ? Words::label('answer_yes') : $value)];
        }

        return ['answers' => $answers, 'typed' => $typed, 'errors' => $errors];
    }

    /**
     * Each question's answer as typed: its lines ended as the server ends them,
     * trimmed, cut to its length, a tick box
     * '1' or nothing.
     *
     * @param  list<array<string, mixed>> $questions
     * @param  array<string, mixed>       $posted
     * @return array<string, string>
     */
    public static function typed(array $questions, array $posted): array
    {
        $typed = [];
        foreach ($questions as $field) {
            $key   = (string) $field['key'];
            $value = is_scalar($posted[$key] ?? null) ? mb_substr(trim(str_replace("\r\n", "\n", (string) $posted[$key])), 0, self::LONGEST) : '';
            $typed[$key] = (string) ($field['type'] ?? 'text') === 'checkbox' ? ($value === '1' ? '1' : '') : $value;
        }

        return $typed;
    }

    /**
     * Which questions are shown for these answers: each with no rule, and each
     * whose rule holds for the answers as typed, as a form's are
     * (`Forms\Answers`).
     *
     * @param  list<array<string, mixed>> $questions
     * @param  array<string, string>      $typed
     * @return array<string, bool>
     */
    public static function shown(array $questions, array $typed): array
    {
        $shown = [];
        foreach ($questions as $field) {
            $shown[(string) $field['key']] = Logic::isVisible(Logic::parse($field['logic'] ?? null), $typed);
        }

        return $shown;
    }

    /**
     * What a refused form had, for the page it goes back to, once.
     *
     * @param array<string, mixed> $kept
     */
    public static function keep(int $offeringId, array $kept): void
    {
        \Cms\Security\Session::ensure();
        $_SESSION[self::KEPT] = ['offering' => $offeringId] + $kept;
    }

    /** @return array<string, mixed> what a refused form had, if it was this offering's; read once */
    public static function kept(int $offeringId): array
    {
        $kept = $_SESSION[self::KEPT] ?? null;
        unset($_SESSION[self::KEPT]);

        return is_array($kept) && (int) ($kept['offering'] ?? 0) === $offeringId ? $kept : [];
    }

    /** @param array<string, mixed> $field */
    /**
     * The same question in the admin's own field markup, for a form staff fill
     * in for the renter (`rentals/new.php`): a refusal is listed at the head
     * of that form, so none is drawn here.
     *
     * @param array<string, mixed> $field from `Questions::fields()`
     */
    public static function adminQuestion(array $field, string $value, bool $shown = true): string
    {
        $key   = (string) $field['key'];
        $id    = 'f-answer-' . preg_replace('/[^a-z0-9_-]+/i', '-', $key);
        $name  = 'answers[' . $key . ']';
        $label = (string) ($field['label'] ?? $key);
        $type  = (string) ($field['type'] ?? 'text');
        $help  = trim((string) ($field['instructions'] ?? ''));
        $e     = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $logic = Logic::parse($field['logic'] ?? null);
        $off   = $logic !== null && !$shown;
        $attrs = (!empty($field['required']) ? ' required' : '') . ($off ? ' disabled' : '');
        $rule  = $logic !== null ? " data-logic='" . $e((string) json_encode($logic)) . "'" . ($off ? ' hidden' : '') : '';

        $control = match ($type) {
            'checkbox' => '<div class="check-list"><label class="check-list__row"><input type="checkbox" id="' . $id . '" name="' . $e($name) . '" value="1"'
                . ($value === '1' ? ' checked' : '') . $attrs . '><span>' . $e($label) . '</span></label></div>',
            'textarea' => '<textarea class="textarea" id="' . $id . '" name="' . $e($name) . '" rows="2"' . $attrs . '>' . $e($value) . '</textarea>',
            'select'   => str_replace('class="shop-field__input"', 'class="select"', self::select($field, $id, $name, $value, $attrs)),
            default    => '<input class="input" type="' . match ($type) { 'number' => 'number', 'email' => 'email', 'phone' => 'tel', 'date' => 'date', default => 'text' }
                . '" id="' . $id . '" name="' . $e($name) . '" value="' . $e($value) . '"' . $attrs . '>',
        };

        return '<div class="field" data-book-question="' . $e($key) . '"' . $rule . '>'
            . ($type === 'checkbox' ? '' : '<label class="label" for="' . $id . '">' . $e($label) . '</label>')
            . $control
            . ($help !== '' ? '<p class="form-help">' . $e($help) . '</p>' : '')
            . '</div>';
    }

    private static function select(array $field, string $id, string $name, string $value, string $attrs): string
    {
        $e   = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $out = '<select class="shop-field__input" id="' . $id . '" name="' . $e($name) . '"' . $attrs . '><option value="">' . $e(Words::label('choose')) . '</option>';
        foreach ((array) ($field['options'] ?? []) as $optValue => $optLabel) {
            $out .= '<option value="' . $e((string) $optValue) . '"' . ((string) $optValue === $value ? ' selected' : '') . '>' . $e((string) $optLabel) . '</option>';
        }

        return $out . '</select>';
    }
}
