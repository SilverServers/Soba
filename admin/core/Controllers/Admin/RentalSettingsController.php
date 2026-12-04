<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Commerce\Money;
use Cms\Helpers\Url;
use Cms\Models\Option;
use Cms\Rentals\Pricing;
use Cms\Rentals\Settings;

/**
 * SETTINGS → RENTALS — how the site rents (`Rentals\Settings`): the
 * turnaround after a return, how a span is priced and whether a closed day is
 * charged, the days a span may start and end, how long a paid-online basket's
 * units are held, how deposits are taken, delivery, what a Shop manager may do
 * at the counter, where reservation requests go, and the cancellation and
 * refund terms for the fee; for administrators, once a type is Rentable.
 *
 *   GET  /admin/settings/rentals   the settings
 *   POST /admin/settings/rentals   saved, or refused saying why, nothing kept
 *
 * The front controller checks every POST's token.
 */
class RentalSettingsController
{
    public const ROLE = 'admin';

    private const SAVED = 'rental_settings_saved';

    /** The longest the terms and the delivery terms may be, in characters. */
    public const LONGEST = 20000;

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $form = Settings::all();
        $form['deposit_cap'] = (int) $form['deposit_cap'] > 0 ? Money::edit((int) $form['deposit_cap']) : '';
        $form['manager']     = Settings::managerMay();
        $saved = !empty($_SESSION[self::SAVED]);
        unset($_SESSION[self::SAVED]);
        $this->render($form, [], $saved);
    }

    public function save(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $text = static fn (string $key): string => trim((string) ($_POST[$key] ?? ''));
        $form = [
            'gap_days'        => $text('gap_days'),
            'rule'            => $text('rule'),
            'closed_free'     => !empty($_POST['closed_free']) ? '1' : '0',
            'hours'           => $text('hours'),
            'hold_minutes'    => $text('hold_minutes'),
            'hold_days'       => $text('hold_days'),
            'deposit_cap'     => $text('deposit_cap'),
            'reserve_deposit' => $text('reserve_deposit'),
            'delivery'        => !empty($_POST['delivery']) ? '1' : '0',
            'delivery_terms'  => str_replace("\r\n", "\n", (string) ($_POST['delivery_terms'] ?? '')),
            'most_days'       => $text('most_days'),
            'manager'         => array_values(array_intersect(array_keys(Settings::MANAGER), array_map('strval', (array) ($_POST['manager'] ?? [])))),
            'alert_email'     => $text('alert_email'),
            'terms'           => str_replace("\r\n", "\n", (string) ($_POST['terms'] ?? '')),
        ];

        $errors = [];
        if (!ctype_digit($form['gap_days']) || (int) $form['gap_days'] > 30) {
            $errors['gap_days'] = 'The turnaround is whole days, from 0 to 30.';
        }
        if (!isset(Pricing::RULES[$form['rule']])) {
            $errors['rule'] = 'Choose how a span is priced.';
        }
        if (!in_array($form['hours'], ['open', 'any'], true)) {
            $errors['hours'] = 'Choose the days a rental can start and end.';
        }
        if (!ctype_digit($form['hold_minutes']) || (int) $form['hold_minutes'] < Settings::LEAST_HOLD || (int) $form['hold_minutes'] > 1440) {
            $errors['hold_minutes'] = 'Units are held while they are paid for ' . Settings::LEAST_HOLD . ' minutes at least, and a day at most.';
        }
        if (!ctype_digit($form['hold_days']) || (int) $form['hold_days'] < 1 || (int) $form['hold_days'] > 6) {
            $errors['hold_days'] = 'A deposit is held on a card for 1 to 6 days: a hold the renter approved lasts 7.';
        }
        $cap = 0;
        if ($form['deposit_cap'] !== '') {
            $cap = Money::parse($form['deposit_cap']);
            if ($cap === null || $cap < 0) {
                $errors['deposit_cap'] = 'The most a rental\'s deposits come to is an amount, or blank for no cap.';
                $cap = 0;
            }
        }
        if (!in_array($form['reserve_deposit'], ['in_person', 'card'], true)) {
            $errors['reserve_deposit'] = 'Choose how a reservation\'s deposit is taken.';
        }
        if (!ctype_digit($form['most_days']) || (int) $form['most_days'] < 1 || (int) $form['most_days'] > 365) {
            $errors['most_days'] = 'The longest rental online is 1 to 365 days.';
        }
        if ($form['alert_email'] !== '' && filter_var($form['alert_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['alert_email'] = 'Requests go to an email address, or blank for the site\'s own.';
        }
        foreach (['terms' => 'The terms', 'delivery_terms' => 'The delivery terms'] as $key => $words) {
            if (mb_strlen($form[$key]) > self::LONGEST) {
                $errors[$key] = $words . ' are longer than ' . number_format(self::LONGEST) . ' characters.';
            }
        }
        if ($errors !== []) {
            http_response_code(422);
            $this->render($form, $errors, false);
            return;
        }

        $keep = [];
        foreach ($form as $key => $value) {
            $keep[Settings::PREFIX . $key] = match ($key) {
                'manager'     => json_encode($value, JSON_THROW_ON_ERROR),
                'deposit_cap' => (string) $cap,
                'gap_days', 'hold_minutes', 'hold_days', 'most_days' => (string) (int) $value,
                default       => (string) $value,
            };
        }
        Option::setMany($keep);
        Settings::forget();
        $_SESSION[self::SAVED] = true;
        header('Location: ' . Url::admin('settings/rentals'), true, 303);
        exit;
    }

    /**
     * @param array<string, mixed>  $form
     * @param array<string, string> $errors
     */
    private function render(array $form, array $errors, bool $saved): void
    {
        $pageTitle   = 'Rentals';
        $currentPage = 'settings/rentals';
        require ROOT_PATH . '/admin/templates/settings/rentals.php';
    }
}
