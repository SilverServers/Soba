<?php

declare(strict_types=1);

namespace Cms\Bookings;

/**
 * THE BOOK FORM'S QUESTIONS: drawn as the checkout's fields are, read back
 * and checked, and what a refused form had typed kept for the page it goes
 * back to (`partials/book-form.php`, `ShopController::book()`).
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
    public static function question(array $field, string $value, string $error): string
    {
        $key      = (string) $field['key'];
        $id       = 'book-' . preg_replace('/[^a-z0-9_-]+/i', '-', $key);
        $name     = 'answers[' . $key . ']';
        $label    = (string) ($field['label'] ?? $key);
        $type     = (string) ($field['type'] ?? 'text');
        $required = !empty($field['required']);
        $help     = trim((string) ($field['instructions'] ?? ''));
        $invalid  = $error !== '' ? ' aria-invalid="true" aria-describedby="' . $id . '-err"' : '';
        $req      = $required ? ' required' : '';
        $e        = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);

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

        return '<div class="shop-field shop-field--wide' . ($error !== '' ? ' shop-field--error' : '') . '" data-book-question="' . $e($key) . '">'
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
     * @return array{answers: array<string, array{label: string, value: string}>, typed: array<string, string>, errors: array<string, string>}
     */
    public static function read(array $questions, array $posted): array
    {
        $answers = [];
        $typed   = [];
        $errors  = [];
        foreach ($questions as $field) {
            $key   = (string) $field['key'];
            $type  = (string) ($field['type'] ?? 'text');
            $label = (string) ($field['label'] ?? $key);
            $value = is_scalar($posted[$key] ?? null) ? mb_substr(trim((string) $posted[$key]), 0, self::LONGEST) : '';
            if ($type === 'checkbox') {
                $value = $value === '1' ? '1' : '';
            }
            $typed[$key] = $value;
            if ($value === '') {
                if (!empty($field['required'])) {
                    $errors[$key] = $type === 'checkbox' ? 'Tick this to book.' : 'Answer this to book.';
                }
                continue;
            }
            $problem = match ($type) {
                'number' => is_numeric($value) ? null : 'Give a number.',
                'email'  => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? null : 'Give an email address.',
                'date'   => Schedule::isDay($value) ? null : 'Give a date.',
                'select' => isset(((array) ($field['options'] ?? []))[$value]) ? null : 'Choose one of the list.',
                default  => null,
            };
            if ($problem !== null) {
                $errors[$key] = $problem;
                continue;
            }
            $answers[$key] = ['label' => $label, 'value' => $type === 'select' ? (string) $field['options'][$value] : ($type === 'checkbox' ? 'Yes' : $value)];
        }

        return ['answers' => $answers, 'typed' => $typed, 'errors' => $errors];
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
    private static function select(array $field, string $id, string $name, string $value, string $attrs): string
    {
        $e   = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $out = '<select class="shop-field__input" id="' . $id . '" name="' . $e($name) . '"' . $attrs . '><option value="">Choose…</option>';
        foreach ((array) ($field['options'] ?? []) as $optValue => $optLabel) {
            $out .= '<option value="' . $e((string) $optValue) . '"' . ((string) $optValue === $value ? ' selected' : '') . '>' . $e((string) $optLabel) . '</option>';
        }

        return $out . '</select>';
    }
}
