<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Auth\Auth;
use Cms\Models\Option;

/**
 * HOW THE SITE RENTS, on Settings → Rentals: each of the business's own
 * answers a setting, with its default named here, read once a request.
 *
 *   gap_days       the turnaround: days a unit is kept after it comes back
 *                  before it goes out again. 0.
 *   rule           how a span is priced from the three rates (`Pricing::RULES`).
 *                  The cheapest mix of months, weeks and days.
 *   closed_free    whether a day the business is closed is charged. Charged.
 *   hours          pickup and return on the days Business details says the
 *                  business is open or open by appointment (`open`), or on any
 *                  day (`any`). Open days.
 *   due_by         the time a rental is due back by on its return day, 'HH:MM',
 *                  on every day but one open by appointment (`Times::dueBy()`).
 *                  The day's closing time in Business details when blank.
 *   hold_minutes   how long a paid-online basket's units are held while the
 *                  renter pays on Stripe's page. 35, the least: Stripe's page
 *                  lasts 30 minutes, and a card is never paid after its hold.
 *   hold_days      the longest a deposit is held on a card, in days from the
 *                  pickup day to the return day (`Pricing::daysBetween()`): a
 *                  rental whose return day is further from its pickup has its
 *                  deposit charged at pickup and refunded at check-in. 6, under
 *                  the 7 days a hold the renter approved lasts.
 *   deposit_cap    the most a rental's deposits come to, in minor units; 0 is
 *                  no cap, the deposits adding up. No cap.
 *   reserve_deposit how a reservation's deposit is taken: in person, or held
 *                  on the card at pickup as a paid-online rental's is. In person.
 *   delivery       whether a renter can ask for delivery. Yes.
 *   delivery_terms the site's delivery terms, in its own words, shown beside
 *                  the delivery choice at the checkout. A quoted fee is taken
 *                  in person and recorded on the rental. None.
 *   most_days      the longest span online, its pickup and return days both
 *                  counted (`Pricing::days()`). 365.
 *   manager        what a Shop manager may do at the counter besides an
 *                  administrator (`MANAGER`): every step but keeping a deposit
 *                  for damage.
 *   alert_email    where a reservation request is told to staff. The site's
 *                  own address when blank.
 *   terms          the cancellation and refund terms for the fee, shown and
 *                  agreed at the checkout. None.
 *   ask_street     whether the checkout asks a rental's renter for their street
 *                  address, as it asks it for a delivery, and a staff rental
 *                  asks it too. No.
 *   ask_place      whether a checkout of rentals alone asks for a billing
 *                  country and province. They are asked with the street
 *                  address, and with anything else in the basket, whatever
 *                  this says; a rental's tax needs neither
 *                  (`Checkout::taxPlace()`). No.
 *   ask_time       whether a pickup's time is asked, within the hours Business
 *                  details gives for the day. No.
 *   ask_jobsite    whether a pickup is asked where it will be used; a
 *                  delivery's address is where. No.
 */
final class Settings
{
    public const PREFIX = 'rental_';

    /** The counter's steps a Shop manager may be let take, and the documents behind it (`DocumentController`). */
    public const MANAGER = [
        'checkout' => 'Check a rental out',
        'checkin'  => 'Check a rental in',
        'payments' => 'Record a payment taken in person',
        'release'  => 'Release a deposit',
        'keep'     => 'Keep part of a deposit, for damage or the charges at return',
        'confirm'  => 'Confirm, decline, move or cancel a rental',
        'delivery' => 'Quote a delivery fee',
        'rent'     => 'Add a rental for a walk-in or a phone call',
        'service'  => 'Put a unit out of service for some days, and back',
        'documents' => 'Change the documents renters sign',
    ];

    /** What a Shop manager may do when nothing is set: every step but keeping a deposit and changing the documents, which they read. */
    public const MANAGER_DEFAULT = ['checkout', 'checkin', 'payments', 'release', 'confirm', 'delivery', 'rent', 'service'];

    public const DEFAULTS = [
        'gap_days'        => '0',
        'rule'            => 'cheapest',
        'closed_free'     => '0',
        'hours'           => 'open',
        'due_by'          => '',
        'hold_minutes'    => '35',
        'hold_days'       => '6',
        'deposit_cap'     => '0',
        'reserve_deposit' => 'in_person',
        'delivery'        => '1',
        'delivery_terms'  => '',
        'most_days'       => '365',
        'manager'         => '',
        'alert_email'     => '',
        'terms'           => '',
        'ask_street'      => '0',
        'ask_place'       => '0',
        'ask_time'        => '0',
        'ask_jobsite'     => '0',
    ];

    /** The least `hold_minutes`: Stripe's page lasts 30 minutes. */
    public const LEAST_HOLD = 35;

    /** @var array<string, string>|null */
    private static ?array $read = null;

    /** @return array<string, string> every setting, as stored or its default */
    public static function all(): array
    {
        if (self::$read === null) {
            $keys = array_map(static fn (string $k): string => self::PREFIX . $k, array_keys(self::DEFAULTS));
            $kept = Option::getMany(array_fill_keys($keys, null));
            self::$read = [];
            foreach (self::DEFAULTS as $key => $default) {
                $value = $kept[self::PREFIX . $key] ?? null;
                self::$read[$key] = $value === null || $value === '' ? $default : (string) $value;
            }
        }

        return self::$read;
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? (self::DEFAULTS[$key] ?? '');
    }

    public static function gapDays(): int
    {
        return max(0, min(30, (int) self::get('gap_days')));
    }

    public static function rule(): string
    {
        return isset(Pricing::RULES[self::get('rule')]) ? self::get('rule') : 'cheapest';
    }

    public static function closedFree(): bool
    {
        return self::get('closed_free') === '1';
    }

    /** Whether pickup and return keep to the days Business details says the business opens. */
    public static function openDaysOnly(): bool
    {
        return self::get('hours') !== 'any';
    }

    /** The site's own time a rental is due back by, 'HH:MM'; null for each day's closing time. */
    public static function dueBy(): ?string
    {
        $time = \Cms\Bookings\Schedule::time(self::get('due_by'));

        return $time !== null ? substr($time, 0, 5) : null;
    }

    public static function holdMinutes(): int
    {
        return max(self::LEAST_HOLD, min(1440, (int) self::get('hold_minutes')));
    }

    public static function holdDays(): int
    {
        return max(1, min(6, (int) self::get('hold_days')));
    }

    public static function depositCap(): int
    {
        return max(0, (int) self::get('deposit_cap'));
    }

    public static function mostDays(): int
    {
        return max(1, min(365, (int) self::get('most_days')));
    }

    public static function deliveryOffered(): bool
    {
        return self::get('delivery') !== '0';
    }

    /** @return list<string> the counter's steps a Shop manager may take (`MANAGER`) */
    public static function managerMay(): array
    {
        $set = self::get('manager');
        if ($set === '') {
            return self::MANAGER_DEFAULT;
        }
        $keys = json_decode($set, true);

        return is_array($keys) ? array_values(array_intersect(array_keys(self::MANAGER), array_map('strval', $keys))) : self::MANAGER_DEFAULT;
    }

    /**
     * The documents' step alone let to a Shop manager or kept, the others as
     * they are: a site with bookings and no rentals has it on Settings →
     * Bookings.
     */
    public static function letDocuments(bool $let): void
    {
        $now = self::managerMay();
        if (in_array('documents', $now, true) !== $let) {
            Option::set(self::PREFIX . 'manager', json_encode(array_values($let ? [...$now, 'documents'] : array_diff($now, ['documents'])), JSON_THROW_ON_ERROR));
        }
    }

    /** Whether the account signed in may take a counter step: an administrator any, a Shop manager those `managerMay()` names. */
    public static function lets(string $step): bool
    {
        return Auth::hasRole('admin') || (Auth::hasRole('shop_manager') && in_array($step, self::managerMay(), true));
    }

    /** Whether a rental's renter is asked for their street address. */
    public static function asksStreet(): bool
    {
        return self::get('ask_street') === '1';
    }

    /** Whether a checkout of rentals alone asks for a billing country and province. */
    public static function asksPlace(): bool
    {
        return self::get('ask_place') === '1';
    }

    /** Whether a pickup's time of day is asked. */
    public static function asksTime(): bool
    {
        return self::get('ask_time') === '1';
    }

    /** Whether a pickup is asked where it will be used. */
    public static function asksJobsite(): bool
    {
        return self::get('ask_jobsite') === '1';
    }

    /** Forget what was read, after a save. */
    public static function forget(): void
    {
        self::$read = null;
    }
}
