<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Helpers\Url;

/**
 * AN EMAIL FROM SAMPLE VALUES, for its preview and its test (Settings →
 * Email → Emails): written by its own sender's `compose()` from a made-up
 * order, member, course or booking, so what staff see is what a customer is
 * sent, but for whose it is. The site's own name, business, payment method,
 * course and review link are used where it has them. Nothing is saved, and
 * no link in it works.
 */
final class Samples
{
    public const NAME  = 'Alex Sample';
    public const EMAIL = 'alex@example.com';

    /** @return array{subject: string, heading: string, text: string} */
    public static function compose(string $key): array
    {
        return match (true) {
            str_starts_with($key, 'order-')   => \Cms\Commerce\OrderMail::compose($key, self::order(), self::items(), self::more($key)),
            $key === 'customer-link'          => \Cms\Commerce\CustomerAccount::compose(Url::page('account/enter/sample')),
            str_starts_with($key, 'member-')  => \Cms\Members\Links::compose($key, self::person(),
                Url::page(in_array($key, ['member-welcome', 'member-confirm'], true) ? 'account/confirm/sample' : 'account/reset/sample'),
                ['new address' => 'alex.new@example.com']),
            $key === 'course-open'            => \Cms\Members\Access::compose(self::person(), self::course()),
            str_starts_with($key, 'booking-') => \Cms\Bookings\BookingMail::compose($key, [self::booking()], \Cms\Bookings\Reminders::settings()['review'],
                self::orderAlone($key), self::booked()),
            $key === 'rental-delivery-fee'    => \Cms\Rentals\RentalMail::compose($key, ['delivery' => 1, 'delivery_address' => "123 Example Street\nExample City", 'delivery_fee' => 4500] + self::rental(), [], self::rentalLines()),
            $key === 'rental-charges'         => \Cms\Rentals\RentalMail::compose($key, ['status' => 'returned', 'charges_status' => 'settled', 'deposit_kept' => 25000, 'charges_owed' => 9000,
                'statement' => self::statement()] + self::rental(), [], self::rentalLines()),
            $key === 'rental-moved'           => \Cms\Rentals\RentalMail::compose($key, self::rental(), ['was' => self::rentalWas(), 'sign' => 'Rental terms'], self::rentalLines()),
            str_starts_with($key, 'rental-')  => \Cms\Rentals\RentalMail::compose($key, self::rental() + ['order' => self::orderAlone($key), 'items' => self::rented()],
                ['reason' => 'The dates asked for are booked.'], self::rentalLines()),
            str_starts_with($key, 'ticket-')  => \Cms\Tickets\TicketMail::compose($key, self::ticket(), [
                'body'    => $key === 'ticket-reply' ? "Thanks for the screenshot. The form's page is fixed; try it again and tell us how it goes." : 'The contact form on our home page shows an error when I send it.',
                'replier' => 'Sam Example', 'files' => []]),
            default                           => throw new \InvalidArgumentException('No such email: ' . $key),
        };
    }

    /** @return array<string, mixed> */
    private static function person(): array
    {
        return ['name' => self::NAME, 'email' => self::EMAIL];
    }

    /**
     * An order waiting to be paid, by the shop's first way to pay that is not
     * a card, so Order received shows how to pay as it would.
     *
     * @return array<string, mixed>
     */
    private static function order(): array
    {
        $methods = \Cms\Commerce\PaymentMethods::enabled();
        $offline = array_diff_key($methods, [\Cms\Commerce\Stripe::ID => true]);
        $method  = (string) (array_key_first($offline) ?? array_key_first($methods) ?? 'bacs');
        $address = ['name' => self::NAME, 'line1' => '123 Example Street', 'line2' => '', 'city' => 'Example City', 'region' => '', 'post' => '', 'country' => ''];
        $order   = [
            'id' => 1001, 'status' => 'on-hold', 'payment_method' => $method,
            'payment_method_title' => \Cms\Commerce\PaymentMethods::describe($method)['title'],
            'created_at' => gmdate('Y-m-d H:i:s'), 'currency' => \Cms\Commerce\Money::currency(),
            'subtotal' => 6500, 'discount_total' => 0, 'shipping_total' => 1000, 'tax_total' => 0, 'tax_inclusive' => 0,
            'tax_label' => '', 'tax_rate' => 0, 'tax_lines' => [], 'fees' => [], 'coupon_code' => '', 'total' => 7500,
            'shipping_method' => 'flat_rate', 'shipping_method_title' => 'Standard delivery', 'customer_note' => '',
            'email' => self::EMAIL, 'phone' => '', 'terms_agreed' => '', 'marketing_opt_in' => 0,
            'tracking_carrier' => 'Sample Post', 'tracking_number' => '1234 5678', 'tracking_url' => '',
        ];
        foreach ($address as $field => $value) {
            $order['billing_' . $field]  = $value;
            $order['shipping_' . $field] = '';
        }

        return $order;
    }

    /**
     * The order behind a sample rental's or booking's email, which is all it
     * has in it: paid by card for one confirmed, at the counter for a receipt,
     * and still to be paid for a request, a booking's by the shop's first way
     * to pay that is not a card.
     *
     * @return array<string, mixed>
     */
    private static function orderAlone(string $key): array
    {
        $way = match ($key) {
            'rental-confirmed', 'booking-confirmed' => ['status' => 'processing', 'payment_method' => \Cms\Commerce\Stripe::ID,
                'payment_method_title' => \Cms\Commerce\PaymentMethods::describe(\Cms\Commerce\Stripe::ID)['title']],
            'rental-paid', 'booking-paid'           => ['status' => 'processing', 'payment_method' => \Cms\Commerce\PaymentMethods::IN_PERSON, 'taken' => 'in person, by card'],
            'booking-requested'                     => [],
            default                                 => ['payment_method' => \Cms\Commerce\PaymentMethods::IN_PERSON],
        };

        return $way + ['subtotal' => 15000, 'shipping_total' => 0, 'total' => 15000, 'shipping_method' => '', 'shipping_method_title' => ''] + self::order();
    }

    /** The sample rental's line on its order. @return list<array<string, mixed>> */
    private static function rented(): array
    {
        $line = self::rentalLines()[0];

        return [['name' => $line['title'] . ' — ' . \Cms\Rentals\Basket::spanWords((string) $line['pickup_on'], (string) $line['return_on']),
            'variation_label' => '', 'quantity' => 1, 'line_total' => 15000]];
    }

    /** The sample booking's line on its order. @return list<array<string, mixed>> */
    private static function booked(): array
    {
        $b = self::booking();

        return [['name' => $b['title'] . ' — ' . \Cms\Bookings\Book::when(['day' => $b['day'], 'starts_at' => $b['starts_at']]),
            'variation_label' => '', 'quantity' => (int) $b['party'], 'line_total' => 15000]];
    }

    /** @return list<array<string, mixed>> */
    private static function items(): array
    {
        return [
            ['name' => 'A sample product', 'variation_label' => '', 'quantity' => 2, 'line_total' => 4000],
            ['name' => 'Another sample product', 'variation_label' => 'Large', 'quantity' => 1, 'line_total' => 2500],
        ];
    }

    /** @return array<string, mixed> */
    private static function more(string $key): array
    {
        return match ($key) {
            'order-refunded' => ['refund' => ['amount' => 2000, 'shipping' => 0, 'taxLines' => [], 'reason' => 'One came back.',
                'items' => [['name' => 'A sample product', 'variation_label' => '', 'quantity' => 1]]]],
            'order-note'     => ['note' => 'The note written on the order goes here.'],
            'order-reminder' => ['lapses_at' => time() + 86400],
            default          => [],
        };
    }

    /** The site's first course, else a made-up one. @return array<string, mixed> */
    private static function course(): array
    {
        $first = \Cms\Content\Courses::all()[0] ?? null;
        $post  = $first !== null ? \Cms\Models\Post::find((int) $first['id']) : null;

        return is_array($post) ? $post
            : ['title' => 'A sample course', 'post_type' => \Cms\Content\Courses::courseTypes()[0] ?? '', 'slug' => 'a-sample-course', 'lang' => ''];
    }

    /** A ticket opened today, for the ticket emails' previews. @return array<string, mixed> */
    private static function ticket(): array
    {
        return ['id' => 0, 'number' => 482913, 'access_key' => str_repeat('0', 32), 'subject' => 'The contact form shows an error',
            'status' => 'waiting', 'name' => self::NAME, 'email' => self::EMAIL, 'created_at' => gmdate('Y-m-d H:i:s')];
    }

    /**
     * A rental from tomorrow for four days, held on the card at pickup, with
     * part of its deposit kept, for the emails' previews.
     *
     * @return array<string, mixed>
     */
    private static function rental(): array
    {
        $day = static fn (int $n): string => (new \DateTimeImmutable('today', \Cms\Helpers\Dates::zone()))->modify('+' . $n . ' days')->format('Y-m-d');

        return ['id' => 1001, 'token' => str_repeat('0', 32), 'status' => 'confirmed', 'kind' => 'online', 'name' => self::NAME, 'email' => self::EMAIL,
            'pickup_on' => $day(1), 'return_on' => $day(4), 'delivery' => 0, 'deposit_total' => 25000, 'deposit_how' => 'hold',
            'deposit_kept' => 7500, 'deposit_reason' => 'A cracked guard, replaced.'];
    }

    /** The days the sample rental had before it was moved, in words. */
    private static function rentalWas(): string
    {
        $line = self::rentalLines()[0];
        $back = static fn (string $day): string => \Cms\Rentals\Availability::plusDays($day, -1);

        return \Cms\Rentals\Basket::spanWords($back((string) $line['pickup_on']), $back((string) $line['return_on']));
    }

    /**
     * The sample rental's charges at return, as a statement lists them: three
     * hours over, a day late, its fuel waived and cleaning, the deposit kept
     * whole and the rest owed.
     *
     * @return list<array{kind: string, label: string, value: string}>
     */
    private static function statement(): array
    {
        $m    = static fn (int $minor): string => \Cms\Commerce\Money::format($minor);
        $unit = self::rentalLines()[0]['title'] . ' 1';

        return [
            ['kind' => 'hours', 'label' => $unit . ': 3 hours over the 8 included in 1 day, at ' . $m(6000) . ' an hour', 'value' => $m(18000)],
            ['kind' => 'late', 'label' => $unit . ': 1 day late, at ' . $m(15000) . ' a day', 'value' => $m(15000)],
            ['kind' => 'fuel', 'label' => $unit . ': fuel back at 1/2, out at Full', 'value' => 'Waived'],
            ['kind' => 'fee', 'label' => 'Cleaning', 'value' => $m(1000)],
            ['kind' => 'total', 'label' => 'Total', 'value' => $m(34000)],
            ['kind' => 'kept', 'label' => 'Kept from your deposit of ' . $m(25000), 'value' => $m(25000)],
            ['kind' => 'owed', 'label' => 'Owed', 'value' => $m(9000)],
        ];
    }

    /** The sample rental's one line: the site's first item rented by the day when it has one. @return list<array<string, mixed>> */
    private static function rentalLines(): array
    {
        $title = 'A sample item';
        foreach (\Cms\Rentals\Item::types() as $type) {
            $stmt = \Cms\Database\Database::getInstance()->prepare("SELECT title FROM posts WHERE post_type = ? AND status = 'published' ORDER BY id LIMIT 1");
            $stmt->execute([$type]);
            $found = $stmt->fetchColumn();
            if (is_string($found) && trim($found) !== '') {
                $title = $found;
                break;
            }
        }
        $rental = self::rental();

        return [['title' => $title, 'quantity' => 1, 'pickup_on' => $rental['pickup_on'], 'return_on' => $rental['return_on']]];
    }

    /** Tomorrow at 9:00, for two, of the site's first offering when it has one. @return array<string, mixed> */
    private static function booking(): array
    {
        $title = 'A sample offering';
        foreach (\Cms\Bookings\Offering::types() as $type) {
            $stmt = \Cms\Database\Database::getInstance()->prepare(
                "SELECT title FROM posts WHERE post_type = ? AND status = 'published' ORDER BY id LIMIT 1");
            $stmt->execute([$type]);
            $found = $stmt->fetchColumn();
            if (is_string($found) && trim($found) !== '') {
                $title = $found;
                break;
            }
        }

        return ['id' => 0, 'title' => $title, 'day' => (new \DateTimeImmutable('tomorrow', \Cms\Helpers\Dates::zone()))->format('Y-m-d'),
            'starts_at' => '09:00:00', 'party' => 2, 'name' => self::NAME, 'email' => self::EMAIL, 'token' => 'sample'];
    }
}
