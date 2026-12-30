<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Bookings\Alert;
use Cms\Bookings\Availability;
use Cms\Bookings\Reminders;
use Cms\Bookings\Terms;
use Cms\Helpers\Url;
use Cms\Models\Option;
use Cms\Rentals\Item;
use Cms\Rentals\Settings as RentalSettings;

/**
 * SETTINGS → BOOKINGS — the rules every booking is held to (`Bookings\
 * Availability`), what a customer agrees to as they book (`Bookings\Terms`),
 * and the emails bookings send on their own: requests to staff (`Bookings\
 * Alert`), reminders and thank-yous (`Bookings\Reminders`), for
 * administrators, once a type is Bookable.
 *
 *   GET  /admin/settings/bookings   the rules, the terms and the waiver
 *   POST /admin/settings/bookings   saved, or refused saying why
 *
 * The front controller checks every POST's token.
 */
class BookingSettingsController
{
    public const ROLE = 'admin';

    private const SAVED = 'booking_settings_saved';

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $rules  = Availability::rules();
        $form   = ['mode' => $rules['mode'], 'gap' => (string) $rules['gap'], 'pool' => (string) $rules['pool'], 'closes' => (string) $rules['closes'],
                   'hold' => (string) $rules['hold'], 'terms' => Terms::terms()['wording'], 'waiver' => (int) (Terms::waiver()['id'] ?? 0),
                   'documents' => in_array('documents', RentalSettings::managerMay(), true)] + $this->emails();
        $saved  = !empty($_SESSION[self::SAVED]);
        unset($_SESSION[self::SAVED]);
        $this->render($form, [], $saved);
    }

    public function save(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $form = [
            'mode'   => (string) ($_POST['mode'] ?? ''),
            'gap'    => trim((string) ($_POST['gap'] ?? '0')),
            'pool'   => trim((string) ($_POST['pool'] ?? '0')),
            'closes' => trim((string) ($_POST['closes'] ?? '')),
            'hold'   => trim((string) ($_POST['hold'] ?? '')),
            'terms'  => (string) ($_POST['terms'] ?? ''),
            'waiver' => (int) ($_POST['waiver'] ?? 0),
            'documents' => !empty($_POST['documents']),
        ];
        // THE EMAILS AS SENT, each one left out kept as it is.
        foreach ($this->emails() as $key => $now) {
            $form[$key] = trim((string) ($_POST[$key] ?? $now));
        }
        $errors = [];
        if (!isset(Availability::MODES[$form['mode']])) {
            $errors['mode'] = 'Choose how bookings fill a time.';
        }
        if (!ctype_digit($form['gap']) || (int) $form['gap'] > Availability::MOST_GAP) {
            $errors['gap'] = 'The gap after a group is whole minutes, from 0 to ' . Availability::MOST_GAP . '.';
        }
        if (!ctype_digit($form['pool'])) {
            $errors['pool'] = 'People out at once is a whole number, 0 for no limit.';
        }
        if (!isset(Availability::CLOSES[(int) $form['closes']]) || !ctype_digit($form['closes'])) {
            $errors['closes'] = 'Choose when booking online closes.';
        }
        if (!ctype_digit($form['hold']) || (int) $form['hold'] < Availability::LEAST_HOLD || (int) $form['hold'] > 1440) {
            $errors['hold'] = 'A place is held while it is paid for ' . Availability::LEAST_HOLD . ' minutes at least, and a day at most.';
        }
        if (mb_strlen($form['terms']) > Terms::LONGEST) {
            $errors['terms'] = 'The terms are longer than ' . number_format(Terms::LONGEST) . ' characters.';
        }
        if (($why = Terms::waiverProblem($form['waiver'])) !== null) {
            $errors['waiver'] = $why;
        }
        if ($form['alert'] !== '' && filter_var($form['alert'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['alert'] = 'Requests go to an email address, or blank for the site\'s own.';
        }
        if (!isset(Reminders::DAYS[(int) $form['remind_days']]) || !ctype_digit($form['remind_days']) || !in_array($form['remind_at'], Reminders::TIMES, true)) {
            $errors['remind'] = 'Choose when the reminder goes.';
        }
        if (!isset(Reminders::THANKS_DAYS[(int) $form['thanks_days']]) || !ctype_digit($form['thanks_days']) || !in_array($form['thanks_at'], Reminders::TIMES, true)) {
            $errors['thanks'] = 'Choose when the thank-you goes.';
        }
        if ($form['review'] !== '' && (filter_var($form['review'], FILTER_VALIDATE_URL) === false || preg_match('~^https?://~i', $form['review']) !== 1)) {
            $errors['review'] = 'The review link is a web address, starting https://.';
        }
        if ($errors !== []) {
            http_response_code(422);
            $this->render($form, $errors, false);
            return;
        }
        Option::setMany([
            Availability::MODE_KEY   => $form['mode'],
            Availability::GAP_KEY    => (string) (int) $form['gap'],
            Availability::POOL_KEY   => (string) (int) $form['pool'],
            Availability::CLOSES_KEY => (string) (int) $form['closes'],
            Availability::HOLD_KEY   => (string) (int) $form['hold'],
            Alert::KEY                 => $form['alert'],
            Reminders::DAYS_KEY        => (string) (int) $form['remind_days'],
            Reminders::AT_KEY          => $form['remind_at'],
            Reminders::THANKS_DAYS_KEY => (string) (int) $form['thanks_days'],
            Reminders::THANKS_AT_KEY   => $form['thanks_at'],
            Reminders::REVIEW_KEY      => $form['review'],
        ]);
        Terms::setTerms($form['terms']);
        Terms::setWaiver($form['waiver']);
        // WHO CHANGES THE DOCUMENTS, asked here on a site that rents nothing:
        // with rentals it is one of their steps (Settings → Rentals).
        if (Item::types() === []) {
            RentalSettings::letDocuments($form['documents']);
        }
        $_SESSION[self::SAVED] = true;
        header('Location: ' . Url::admin('settings/bookings'), true, 303);
        exit;
    }

    /** @return array<string, string> the emails' settings as stored, by the form's names */
    private function emails(): array
    {
        $r = Reminders::settings();

        return ['alert' => trim((string) Option::get(Alert::KEY, '')), 'remind_days' => (string) $r['days'], 'remind_at' => $r['at'],
                'thanks_days' => (string) $r['thanks_days'], 'thanks_at' => $r['thanks_at'], 'review' => $r['review']];
    }

    /**
     * @param array<string, mixed>  $form
     * @param array<string, string> $errors
     */
    private function render(array $form, array $errors, bool $saved): void
    {
        $terms       = Terms::terms();
        $waiver      = Terms::waiver();
        $pageTitle   = 'Bookings';
        $currentPage = 'settings/bookings';
        require ROOT_PATH . '/admin/templates/settings/bookings.php';
    }
}
