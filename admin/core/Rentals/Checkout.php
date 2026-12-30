<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Bookings\BookForm;
use Cms\Commerce\Countries;
use Cms\Commerce\PaymentMethods;
use Cms\Commerce\Regions;
use Cms\Commerce\Stripe;
use Cms\Commerce\TaxRates;
use Cms\Documents\Documents;
use Cms\Documents\Marks;
use Cms\Documents\Signing;
use Cms\Site\Words;

/**
 * ONE BASKET, TWO CHECKOUTS (`Commerce\Checkout` asks this): a basket with an
 * item reserved and paid in person, or one that cannot be paid by card, checks
 * out as a reservation request, its order paid in person (`PaymentMethods::
 * IN_PERSON`); any other basket with rentals is paid by card on Stripe's page.
 *
 * Its own checks (`problems()`): the documents that apply, each signed with a
 * typed full name, a drawn signature and I agree, at the version the page
 * showed; the cancellation terms agreed when the site has some; a delivery's
 * address when one is asked for. After the order is written (`afterOrder()`),
 * the documents are signed and kept as PDFs, and a request is told to the
 * renter and to staff.
 */
final class Checkout
{
    /**
     * The method a basket's rentals ask for, or null when it has none; and a
     * basket with a booking asked for on a day (`Bookings\Request`) is a
     * request too, paid in person.
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     */
    public static function method(array $items): ?string
    {
        foreach ($items as $line) {
            if (isset($line['rental'])) {
                return Basket::asRequest($items) ? PaymentMethods::IN_PERSON : Stripe::ID;
            }
        }

        return \Cms\Bookings\Request::inBasket($items) ? PaymentMethods::IN_PERSON : null;
    }

    /**
     * The documents a basket's rentals and bookings are signed for, each once,
     * with the items and offerings it covers (`covers`, their ids).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function documents(array $items): array
    {
        $ids       = [];
        $offerings = [];
        foreach ($items as $line) {
            if (isset($line['rental'])) {
                $ids[] = (int) $line['product']['id'];
            } elseif (($line['time'] ?? null) !== null) {
                $offerings[(int) $line['product']['id']] = true;
            }
        }
        $docs = [];
        foreach (Documents::forRentalItems($ids) as $doc) {
            $docs[(int) $doc['id']] = $doc;
        }
        foreach (array_keys($offerings) as $offeringId) {
            foreach (Documents::forBooking($offeringId) as $doc) {
                $docs[(int) $doc['id']] ??= $doc + ['covers' => []];
                $docs[(int) $doc['id']]['covers'][] = $offeringId;
            }
        }

        return array_values($docs);
    }

    /**
     * THE DOCUMENTS TO SIGN, as the checkout and a theme draw them: each one's
     * id, title, version, wording, its `parts` (the wording split at each mark
     * for initials), and `covers`, the titles of the basket's lines it is
     * signed for.
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     * @return list<array{id: int, title: string, version: string, wording: string, parts: list<array<string, string>>, covers: list<string>}>
     */
    public static function shown(array $items): array
    {
        $titles = [];
        foreach ($items as $line) {
            $titles[(int) $line['product']['id']] = (string) $line['product']['title'];
        }

        return array_map(static fn (array $d): array => self::drawn($d)
            + ['covers' => array_values(array_unique(array_map(static fn (int $id): string => $titles[$id] ?? '', $d['covers'])))], self::documents($items));
    }

    /**
     * One document as `shop/document.php` draws it to be signed: its wording
     * in its parts, each mark for initials a field (`{text}` or `{mark, label}`).
     *
     * @param array<string, mixed> $doc `Documents::find()`
     * @return array{id: int, title: string, version: string, wording: string, parts: list<array<string, string>>}
     */
    public static function drawn(array $doc): array
    {
        return ['id' => (int) $doc['id'], 'title' => (string) $doc['title'], 'version' => (string) $doc['version'], 'wording' => (string) $doc['wording'],
            'parts' => Marks::parts((string) $doc['wording'])];
    }

    /**
     * The questions the basket's rentals ask (`Questions`), once each.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function questions(array $items): array
    {
        return Questions::fields(Questions::typesIn($items));
    }

    /**
     * The renter's answers to them, read and checked (`Bookings\BookForm::read()`).
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, string>      $form `Commerce\Checkout::readForm()`
     * @return array{answers: array<string, array{label: string, value: string}>, typed: array<string, string>, errors: array<string, string>}
     */
    public static function answers(array $items, array $form): array
    {
        $posted = json_decode((string) ($form['rental_answers'] ?? ''), true);

        return BookForm::read(self::questions($items), is_array($posted) ? $posted : [], 'rent');
    }

    /**
     * WHERE A BASKET WITH RENTALS OR BOOKINGS IS TAXED (`Commerce\Checkout::
     * taxesHere()`): the shop's own place, where a rental is picked up and a
     * booking kept, or where its rentals are delivered, once that province is
     * known where it decides the rates (null until then). Never the billing
     * address: nothing is used there. One order is taxed in one place, so what
     * is bought beside them is taxed there too.
     *
     * @param array<string, string> $form `Commerce\Checkout::readForm()`
     * @return array{country: string, region: string}|null
     */
    public static function taxPlace(array $form): ?array
    {
        // A DELIVERY IS A RENTAL'S: a basket of bookings that posts one is taxed at the shop.
        if (($form['rental_delivery'] ?? '') !== '1' || !Settings::deliveryOffered() || Basket::stored() === []) {
            return TaxRates::home();
        }
        $country = strtoupper((string) ($form['rental_delivery_country'] ?? ''));
        $region  = Regions::code($country, (string) ($form['rental_delivery_region'] ?? ''));
        if (!Countries::isValid($country) || ($region === '' && TaxRates::dependOnRegion(TaxRates::all(), $country))) {
            return null;
        }

        return ['country' => $country, 'region' => $region];
    }

    /** Whether a delivery is asked for its country and province: only where the tax depends on them. */
    public static function asksPlace(): bool
    {
        return Settings::deliveryOffered() && TaxRates::dependOnPlace(TaxRates::all()) && \Cms\Commerce\Checkout::taxesHere();
    }

    /**
     * A delivery's address as its rental keeps it: as typed, and under it the
     * province and country chosen beside it, when they are not the shop's own.
     *
     * @param array<string, string> $form `Commerce\Checkout::readForm()`
     */
    public static function deliveryAddress(array $form): string
    {
        $typed = trim((string) ($form['rental_delivery_address'] ?? ''));
        $place = self::taxPlace($form);
        if ($typed === '' || $place === null || $place === TaxRates::home()) {
            return $typed;
        }

        return $typed . "\n" . implode(', ', array_filter([
            $place['region'] !== '' ? Regions::name($place['country'], $place['region']) : '', Countries::name($place['country'])]));
    }

    /**
     * The day the basket's rentals are picked up: the first of its lines'.
     *
     * @param list<array<string, mixed>> $items
     */
    public static function pickupDay(array $items): ?string
    {
        $days = [];
        foreach ($items as $line) {
            if (isset($line['rental'])) {
                $days[] = (string) $line['rental']['pickup'];
            }
        }

        return $days === [] ? null : min($days);
    }

    /**
     * What is wrong with each document as it was posted signed, by field
     * (`doc_{id}`, or `doc_{id}_mark_{n}` beside a mark for initials); [] when
     * every one is read, named, signed and agreed to at the version shown.
     *
     * @param list<array<string, mixed>> $docs
     * @return array<string, string>
     */
    public static function unsigned(array $docs): array
    {
        $errors = [];
        foreach ($docs as $doc) {
            $in   = self::signed($doc);
            $name = trim((string) ($in['name'] ?? ''));
            $marks = Marks::read((string) $doc['wording'], is_array($in['initials'] ?? null) ? $in['initials'] : []);
            if ((string) ($in['version'] ?? '') !== (string) $doc['version']) {
                $errors['doc_' . $doc['id']] = Words::of('doc_changed', ['title' => (string) $doc['title']]);
            } elseif ($marks['error'] !== null) {
                // Beside the mark it names, as a field's own message is.
                $errors['doc_' . $doc['id'] . '_mark_' . $marks['mark']] = $marks['error'];
            } elseif ($name === '') {
                $errors['doc_' . $doc['id']] = Words::of('doc_name_missing', ['title' => (string) $doc['title']]);
            } elseif (Signing::admit((string) ($in['signature'] ?? '')) === null) {
                $errors['doc_' . $doc['id']] = Words::of(trim((string) ($in['signature'] ?? '')) === '' ? 'doc_draw' : 'doc_unread', ['title' => (string) $doc['title']]);
            } elseif (empty($in['agree'])) {
                $errors['doc_' . $doc['id']] = Words::of('doc_tick', ['title' => (string) $doc['title']]);
            }
        }

        return $errors;
    }

    /**
     * EACH OF A RENTAL'S DOCUMENTS POSTED SIGNED, kept (`Signing::sign()`):
     * one that is not whole is left unsigned. The signatures' ids.
     *
     * @param array<string, mixed>       $rental
     * @param list<array<string, mixed>> $docs
     * @param string                     $where `Signing::WHERE`
     * @return list<int>
     */
    public static function keepSigned(array $rental, array $docs, string $ip, string $where): array
    {
        $covers = Counter::covers((int) $rental['id']);
        $kept   = [];
        foreach ($docs as $doc) {
            if (self::unsigned([$doc]) !== []) {
                continue;
            }
            $in     = self::signed($doc);
            $marks  = Marks::read((string) $doc['wording'], is_array($in['initials'] ?? null) ? $in['initials'] : []);
            $kept[] = Signing::sign($doc, (int) $rental['id'], null, trim((string) $in['name']), (string) Signing::admit((string) $in['signature']), $ip, $where, null, $covers,
                'Rental #' . (int) $rental['id'], $marks['marks'], $in['drawn'] ?? null);
        }

        return $kept;
    }

    /**
     * What is missing from a rental checkout, by field: each document signed,
     * the terms agreed, a delivery's address, the answers to the rental's
     * questions, and for a pickup its time and where it will be used, when
     * Settings → Rentals asks them.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, string>      $form `Commerce\Checkout::readForm()`
     * @return array<string, string>
     */
    public static function problems(array $items, array $form): array
    {
        $errors = self::unsigned(self::documents($items));
        // THE REST IS A RENTAL'S: its terms and its delivery.
        if (array_filter($items, static fn (array $l): bool => isset($l['rental'])) === []) {
            return $errors;
        }
        if (trim(Settings::get('terms')) !== '' && ($form['rental_terms'] ?? '') !== '1') {
            $errors['rental_terms'] = Words::of('rental_terms_tick');
        }
        if (($form['rental_delivery'] ?? '') === '1') {
            if (!Settings::deliveryOffered()) {
                $errors['rental_delivery'] = Words::of('rental_no_delivery');
            } elseif (trim((string) ($form['rental_delivery_address'] ?? '')) === '') {
                $errors['rental_delivery_address'] = Words::of('rental_deliver_missing');
            }
            if (self::asksPlace() && !isset($errors['rental_delivery']) && self::taxPlace($form) === null) {
                $country = strtoupper((string) ($form['rental_delivery_country'] ?? ''));
                $errors += Regions::listed($country)
                    ? ['rental_delivery_region' => Words::of('choose_region_' . strtolower($country) . '_delivery')]
                    : ['rental_delivery_country' => Words::of('choose_country_please')];
            }
        }
        foreach (self::answers($items, $form)['errors'] as $key => $problem) {
            $errors['answer_' . $key] = $problem;
        }
        // A PICKUP'S TIME AND WHERE IT WILL BE USED; a delivery's are staff's
        // to arrange, and its address is where.
        if (($form['rental_delivery'] ?? '') !== '1') {
            $day  = self::pickupDay($items);
            $time = trim((string) ($form['rental_pickup_time'] ?? ''));
            if (Settings::asksTime() && $time === '') {
                $errors['rental_pickup_time'] = Words::of('rent_time_missing');
            } elseif (Settings::asksTime() && $day !== null && ($problem = Availability::pickupTimeProblem($day, $time)) !== null) {
                $errors['rental_pickup_time'] = $problem;
            }
            if (Settings::asksJobsite() && trim((string) ($form['rental_jobsite'] ?? '')) === '') {
                $errors['rental_jobsite'] = Words::of('rental_jobsite_missing');
            }
        }

        return $errors;
    }

    /**
     * AFTER THE ORDER IS WRITTEN: its rentals' and its bookings' documents
     * signed and kept as PDFs; a reservation request told to the renter, with
     * their signed copies, and to staff. A paid-online rental is told once
     * Stripe says it is paid (`Lifecycle::paid()`), and a booking with its
     * confirmation (`Bookings\BookingMail::confirmed()`). Never throws: a
     * failure is on its history.
     *
     * @param array<string, mixed> $order
     */
    public static function afterOrder(array $order, string $ip): void
    {
        // WHAT IS KEPT AND EMAILED is written as the admin writes it, whatever language the checkout is in.
        Words::plainly(static function () use ($order, $ip): void {
            self::finish($order, $ip);
        });
    }

    /** @param array<string, mixed> $order */
    private static function finish(array $order, string $ip): void
    {
        foreach (Rental::forOrder((int) $order['id']) as $rental) {
            try {
                self::keepSigned($rental, Documents::unsignedFor((int) $rental['id']), $ip, 'checkout');
                if ((string) $rental['status'] === 'requested') {
                    RentalMail::requestReceived(Rental::find((int) $rental['id']) ?? $rental);
                    RentalMail::alert(Rental::find((int) $rental['id']) ?? $rental);
                }
            } catch (\Throwable $e) {
                error_log('Rentals: after order ' . (int) $order['id'] . ', rental ' . (int) $rental['id'] . ': ' . $e->getMessage());
                Rental::log((int) $rental['id'], 'After the checkout, something did not finish: ' . $e->getMessage());
            }
        }
        // EACH BOOKING'S DOCUMENTS, signed for it as a rental's are.
        foreach (\Cms\Bookings\Booking::forOrder((int) $order['id']) as $booking) {
            try {
                $what = (string) $booking['title'] . ', ' . \Cms\Bookings\Book::when(['day' => (string) $booking['day'], 'starts_at' => (string) $booking['starts_at']]);
                foreach (Documents::forBooking((int) $booking['offering_id']) as $doc) {
                    $in    = self::signed($doc);
                    $png   = Signing::admit((string) ($in['signature'] ?? ''));
                    $marks = Marks::read((string) $doc['wording'], is_array($in['initials'] ?? null) ? $in['initials'] : []);
                    if ($png !== null && $marks['error'] === null && trim((string) ($in['name'] ?? '')) !== '' && !empty($in['agree'])
                        && (string) ($in['version'] ?? '') === (string) $doc['version']) {
                        Signing::sign($doc, null, (int) $booking['id'], trim((string) $in['name']), $png, $ip, 'checkout', null, [$what],
                            'Booking #' . (int) $booking['id'], $marks['marks'], $in['drawn'] ?? null);
                    }
                }
            } catch (\Throwable $e) {
                error_log('Documents: after order ' . (int) $order['id'] . ', booking ' . (int) $booking['id'] . ': ' . $e->getMessage());
                \Cms\Bookings\Booking::log((int) $booking['id'], 'After the checkout, a document was not kept: ' . $e->getMessage(), 'Documents');
            }
        }
    }

    /**
     * AN ORDER'S RENTALS ON ITS CONFIRMATION (`shop/order-received.php`, and a
     * theme's): for each, what happens next with its dates, its signed copies
     * as PDFs, and its own page.
     *
     *   id, status (`Rental::STATUSES`), status_words, request (a reservation
     *   request), pickup, return, pickup_words, return_words (each day in
     *   words), delivery, times (`Times::ofRental()`: pickup_at or pickup_from,
     *   due_by, a sentence for each and the span in one line), next (list of
     *   sentences), details (`Questions::details()`, the time being in next),
     *   documents (list of title and url), url
     *
     * @param array<string, mixed> $order
     * @return list<array<string, mixed>>
     */
    public static function confirmation(array $order): array
    {
        $out = [];
        foreach (Rental::forOrder((int) $order['id']) as $rental) {
            $page = \Cms\Helpers\Url::page('rental/' . $rental['token']);
            $next = explode("\n", RentalMail::nextSteps($rental));
            if ((string) $rental['status'] === 'requested') {
                array_unshift($next, Words::of('rental_next_confirm'));
            } elseif ((string) $rental['status'] === 'pending') {
                array_unshift($next, Words::of('rental_next_payment'));
            }
            $out[] = [
                'id'           => (int) $rental['id'],
                'status'       => (string) $rental['status'],
                'status_words' => Rental::statusLabel((string) $rental['status']),
                'request'      => (string) $rental['kind'] === 'reserve',
                'pickup'       => (string) $rental['pickup_on'],
                'return'       => (string) $rental['return_on'],
                'pickup_words' => Basket::dayWords((string) $rental['pickup_on']),
                'return_words' => Basket::dayWords((string) $rental['return_on']),
                'delivery'     => !empty($rental['delivery']),
                'times'        => Times::ofRental($rental),
                // WHAT THE RENTER TOLD US (`Questions::details()`), the time being in `next`.
                'details'      => Questions::details($rental, false),
                'next'         => in_array((string) $rental['status'], ['declined', 'cancelled'], true)
                    ? [Words::of((string) $rental['status'] === 'declined' ? 'rental_was_declined' : 'rental_said_cancelled')] : $next,
                'documents'    => array_map(static fn (array $s): array => ['title' => (string) $s['title'], 'url' => $page . '/documents/' . (int) $s['id']],
                    Signing::forRental((int) $rental['id'])),
                'url'          => $page,
            ];
        }

        return $out;
    }

    /**
     * What the checkout sent for one document: `doc[id][name|signature|agree|version]`,
     * its marks' `initials[n]`, and `drawn`, the pictures `signature.js` adds of
     * a name or initials a signed copy has no letters for (`Signing::sign()`).
     *
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private static function signed(array $doc): array
    {
        $all = is_array($_POST['doc'] ?? null) ? $_POST['doc'] : [];

        return is_array($all[(int) $doc['id']] ?? null) ? $all[(int) $doc['id']] : [];
    }
}
