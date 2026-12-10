<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Bookings\BookForm;
use Cms\Commerce\PaymentMethods;
use Cms\Commerce\Stripe;
use Cms\Documents\Documents;
use Cms\Documents\Marks;
use Cms\Documents\Signing;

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
     * The method a basket's rentals ask for, or null when it has none.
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

        return null;
    }

    /**
     * The documents a basket's rentals are signed for, each with the items it
     * covers.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function documents(array $items): array
    {
        $ids = [];
        foreach ($items as $line) {
            if (isset($line['rental'])) {
                $ids[] = (int) $line['product']['id'];
            }
        }

        return Documents::forRentalItems($ids);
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
        $errors = [];
        foreach (self::documents($items) as $doc) {
            $in   = self::signed($doc);
            $name = trim((string) ($in['name'] ?? ''));
            $why  = null;
            $marks = Marks::read((string) $doc['wording'], is_array($in['initials'] ?? null) ? $in['initials'] : []);
            if ((string) ($in['version'] ?? '') !== (string) $doc['version']) {
                $errors['doc_' . $doc['id']] = $doc['title'] . ' changed while the page was open: read it again and sign it.';
            } elseif ($marks['error'] !== null) {
                // Beside the mark it names, as a field's own message is.
                $errors['doc_' . $doc['id'] . '_mark_' . $marks['mark']] = $marks['error'];
            } elseif ($name === '') {
                $errors['doc_' . $doc['id']] = 'Type your full name to sign ' . $doc['title'] . '.';
            } elseif (Signing::admit((string) ($in['signature'] ?? ''), $why) === null) {
                $errors['doc_' . $doc['id']] = ($why ?? 'Draw your signature.') . ' (' . $doc['title'] . ')';
            } elseif (empty($in['agree'])) {
                $errors['doc_' . $doc['id']] = 'Tick I agree to sign ' . $doc['title'] . '.';
            }
        }
        if (trim(Settings::get('terms')) !== '' && ($form['rental_terms'] ?? '') !== '1') {
            $errors['rental_terms'] = 'Agree to the cancellation and refund terms to go on.';
        }
        if (($form['rental_delivery'] ?? '') === '1') {
            if (!Settings::deliveryOffered()) {
                $errors['rental_delivery'] = 'Delivery is not offered: choose pickup.';
            } elseif (trim((string) ($form['rental_delivery_address'] ?? '')) === '') {
                $errors['rental_delivery_address'] = 'Give the address to deliver to.';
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
                $errors['rental_pickup_time'] = 'Give the time you will pick up.';
            } elseif (Settings::asksTime() && $day !== null && ($problem = Availability::pickupTimeProblem($day, $time)) !== null) {
                $errors['rental_pickup_time'] = $problem;
            }
            if (Settings::asksJobsite() && trim((string) ($form['rental_jobsite'] ?? '')) === '') {
                $errors['rental_jobsite'] = 'Say where it will be used.';
            }
        }

        return $errors;
    }

    /**
     * AFTER THE ORDER IS WRITTEN: its rental's documents signed and kept as
     * PDFs; a reservation request told to the renter, with their signed
     * copies, and to staff. A paid-online rental is told once Stripe says it
     * is paid (`Lifecycle::paid()`). Never throws: a failure is on its history.
     *
     * @param array<string, mixed> $order
     */
    public static function afterOrder(array $order, string $ip): void
    {
        foreach (Rental::forOrder((int) $order['id']) as $rental) {
            try {
                $covers = Counter::covers((int) $rental['id']);
                foreach (Documents::unsignedFor((int) $rental['id']) as $doc) {
                    $in    = self::signed($doc);
                    $png   = Signing::admit((string) ($in['signature'] ?? ''));
                    $marks = Marks::read((string) $doc['wording'], is_array($in['initials'] ?? null) ? $in['initials'] : []);
                    if ($png !== null && $marks['error'] === null && trim((string) ($in['name'] ?? '')) !== '' && !empty($in['agree'])
                        && (string) ($in['version'] ?? '') === (string) $doc['version']) {
                        Signing::sign($doc, (int) $rental['id'], null, trim((string) $in['name']), $png, $ip, 'checkout', null, $covers,
                            'Rental #' . (int) $rental['id'], $marks['marks']);
                    }
                }
                if ((string) $rental['status'] === 'requested') {
                    RentalMail::requestReceived(Rental::find((int) $rental['id']) ?? $rental);
                    RentalMail::alert(Rental::find((int) $rental['id']) ?? $rental);
                }
            } catch (\Throwable $e) {
                error_log('Rentals: after order ' . (int) $order['id'] . ', rental ' . (int) $rental['id'] . ': ' . $e->getMessage());
                Rental::log((int) $rental['id'], 'After the checkout, something did not finish: ' . $e->getMessage());
            }
        }
    }

    /**
     * AN ORDER'S RENTALS ON ITS CONFIRMATION (`shop/order-received.php`, and a
     * theme's): for each, what happens next with its dates, its signed copies
     * as PDFs, and its own page.
     *
     *   id, status (`Rental::STATUSES`), status_words, request (a reservation
     *   request), pickup, return, pickup_words, return_words, delivery,
     *   next (list of sentences), details (`Questions::details()`, the time
     *   being in next), documents (list of title and url), url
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
                array_unshift($next, 'We will confirm your request, or say why we cannot, by email. Nothing has been charged.');
            } elseif ((string) $rental['status'] === 'pending') {
                array_unshift($next, 'It is confirmed once your payment is through.');
            }
            $out[] = [
                'id'           => (int) $rental['id'],
                'status'       => (string) $rental['status'],
                'status_words' => Rental::STATUSES[(string) $rental['status']] ?? (string) $rental['status'],
                'request'      => (string) $rental['kind'] === 'reserve',
                'pickup'       => (string) $rental['pickup_on'],
                'return'       => (string) $rental['return_on'],
                'pickup_words' => Basket::dayWords((string) $rental['pickup_on']),
                'return_words' => Basket::dayWords((string) $rental['return_on']),
                'delivery'     => !empty($rental['delivery']),
                // WHAT THE RENTER TOLD US (`Questions::details()`), the time being in `next`.
                'details'      => Questions::details($rental, false),
                'next'         => in_array((string) $rental['status'], ['declined', 'cancelled'], true)
                    ? ['This rental was ' . strtolower(Rental::STATUSES[(string) $rental['status']]) . '.'] : $next,
                'documents'    => array_map(static fn (array $s): array => ['title' => (string) $s['title'], 'url' => $page . '/documents/' . (int) $s['id']],
                    Signing::forRental((int) $rental['id'])),
                'url'          => $page,
            ];
        }

        return $out;
    }

    /**
     * What the checkout sent for one document: `doc[id][name|signature|agree|version]`.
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
