<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Bookings\Booking;
use Cms\Bookings\Staff;
use Cms\Database\Database;
use Cms\Documents\Signing;
use Cms\Helpers\Dates;
use Cms\Models\Order;
use Cms\Rentals\Charges;
use Cms\Rentals\Questions;
use Cms\Rentals\Rental;
use PDO;

/**
 * WHAT THE SHOP HOLDS ABOUT A CUSTOMER: given to them, or taken away.
 *
 * ── THEIRS TO SEE ───────────────────────────────────────────────────────────
 * `export()` is everything kept under their address: each order with what was
 * bought, the addresses and telephone, the notes they were sent, and any
 * sold-out size they asked to hear about; each rental with its days, its
 * items, where it was delivered, what they told us and answered, the
 * documents they signed and the agreements written; and each booking with
 * what and when, the party, their answers and the terms and waiver agreed.
 * What a customer is entitled to ask for, in a file the shop can send them.
 *
 * ── THEIRS TO HAVE ERASED, AND THE BOOKS KEPT ───────────────────────────────
 * `erase()` takes their name, email, telephone, addresses and the note they
 * wrote off every order, and the address off the notes that named it, and
 * forgets their waiting list and sign-in links. From every rental it takes
 * the same and their street address, delivery address and notes, where it
 * was used, their answers and the card kept at Stripe, and from every
 * booking their name, email, telephone and answers, and the address out of
 * each one's history. What was sold, rented or booked, for how much, the tax
 * on it and when stay: the shop keeps its books for the tax years the law
 * asks. Each order, rental and booking notes that it was done.
 *
 * ── WHAT IS STILL UNDER WAY KEEPS THEM ──────────────────────────────────────
 * A rental not yet over (`underWay()`) and a booking still to come
 * (`toCome()`) keep their details, so staff can reach the renter about the
 * equipment they hold or the time they booked; the erase counts them, and
 * erasing again once they are over takes the rest.
 *
 * ── THE SIGNED RECORD STAYS ─────────────────────────────────────────────────
 * A document they signed and a rental's agreement are the business's signed
 * record of what was agreed, as the books are its record of what was sold:
 * each signed copy, its typed name, initials and drawn signature, and the
 * agreement's PDFs are kept, and the download lists them.
 */
final class CustomerPrivacy
{
    /** The columns of an order that say who and where. */
    private const PERSONAL = [
        'email', 'phone', 'customer_note',
        'billing_name', 'billing_line1', 'billing_line2', 'billing_city', 'billing_post',
        'shipping_name', 'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_post',
    ];

    /** Where a rental's deposit is still to be given back or settled. */
    private const DEPOSIT_OPEN = ['asked', 'held', 'charged', 'taken'];

    /**
     * WHETHER A RENTAL IS STILL UNDER WAY: being paid, asked for, confirmed or
     * out, or back with its charges still to settle, its deposit still to
     * give back, or money still owed. Its details stay until it is over.
     *
     * @param array<string, mixed> $rental a `rentals` row
     */
    public static function underWay(array $rental): bool
    {
        $status = (string) $rental['status'];
        if (in_array($status, Rental::LIVE, true)) {
            return true;
        }
        if ($status !== 'returned') {
            return false;
        }

        return (string) ($rental['charges_status'] ?? '') === 'due'
            || in_array((string) $rental['deposit_status'], self::DEPOSIT_OPEN, true)
            || Charges::owed($rental) > 0;
    }

    /**
     * WHETHER A BOOKING IS STILL TO COME: asked for, confirmed or being paid,
     * on today or a later day. Its details stay until it has been.
     *
     * @param array<string, mixed> $booking a `bookings` row with its time's `day`
     */
    public static function toCome(array $booking): bool
    {
        return in_array((string) $booking['status'], ['pending', 'requested', 'confirmed'], true)
            && (string) $booking['day'] >= Dates::today();
    }

    /**
     * Everything kept under this address, as a file to send them.
     *
     * @return array<string, mixed>
     */
    public static function export(string $email): array
    {
        $email  = mb_strtolower(trim($email));
        $orders = [];
        foreach (Customers::orders($email) as $o) {
            $id       = (int) $o['id'];
            $orders[] = [
                'order'    => Order::number($o),
                'placed'   => (string) $o['created_at'],
                'status'   => Order::statusLabel((string) $o['status']),
                'currency' => (string) $o['currency'],
                'total'    => Money::edit((int) $o['total'], (string) $o['currency']),
                'items'    => array_map(static fn (array $i): array => [
                    'name'     => (string) $i['name'] . ((string) ($i['variation_label'] ?? '') !== '' ? ' — ' . (string) $i['variation_label'] : ''),
                    'quantity' => (int) $i['quantity'],
                    'total'    => Money::edit((int) $i['line_total'], (string) $o['currency']),
                ], Order::items($id)),
                'email'    => (string) $o['email'],
                'phone'    => (string) $o['phone'],
                'billing'  => self::address($o, 'billing'),
                'delivery' => self::address($o, 'shipping'),
                'note'     => (string) $o['customer_note'],
                'marketing_email' => (string) $o['marketing_opt_in'] === '1',
                'notes_sent_to_them' => array_values(array_map(static fn (array $n): string => (string) $n['body'],
                    array_filter(Order::notes($id), static fn (array $n): bool => !empty($n['is_customer_note'])))),
            ];
        }
        $waiting = Database::getInstance()->prepare(
            'SELECT p.title, v.label, w.created_at FROM stock_waitlist w JOIN posts p ON p.id = w.post_id
          LEFT JOIN product_variations v ON v.id = w.variation_id WHERE LOWER(w.email) = :e'
        );
        $waiting->execute([':e' => $email]);

        $rentals = [];
        foreach (Customers::rentals($email) as $r) {
            $id        = (int) $r['id'];
            $details   = [];
            foreach (Questions::details($r) as $d) {
                $details[$d['label']] = $d['value'];
            }
            $rentals[] = [
                'rental'   => 'Rental #' . $id,
                'made'     => (string) $r['created_at'],
                'status'   => Rental::STATUSES[(string) $r['status']] ?? (string) $r['status'],
                'pickup'   => (string) $r['pickup_on'],
                'return'   => (string) $r['return_on'],
                'items'    => array_map(static fn (array $l): array => ['name' => (string) $l['title'], 'quantity' => (int) $l['quantity']], Rental::lines($id)),
                'name'     => (string) $r['name'],
                'email'    => (string) $r['email'],
                'phone'    => (string) $r['phone'],
                'details'  => $details,
                'delivered'        => (int) $r['delivery'] === 1,
                'delivery_address' => (string) ($r['delivery_address'] ?? ''),
                'delivery_notes'   => (string) ($r['delivery_notes'] ?? ''),
                'documents_signed' => self::signed('rental_id', $id),
                'agreements'       => array_map(static fn (array $a): array => [
                    'written' => (string) $a['stage'] === 'back' ? 'With everything back' : 'At check-out',
                    'at'      => (string) $a['made_at'],
                ], self::agreements($id)),
            ];
        }

        $bookings = [];
        foreach (Customers::bookings($email) as $b) {
            $id         = (int) $b['id'];
            $answers    = [];
            $kept       = json_decode((string) ($b['answers'] ?? ''), true);
            foreach (is_array($kept) ? $kept : [] as $key => $answer) {
                if (is_array($answer) && trim((string) ($answer['value'] ?? '')) !== '') {
                    $answers[(string) ($answer['label'] ?? $key)] = (string) $answer['value'];
                }
            }
            $bookings[] = [
                'booking'  => (string) $b['title'],
                'when'     => Staff::when($b),
                'party'    => (int) $b['party'],
                'status'   => Booking::STATUSES[(string) $b['status']] ?? (string) $b['status'],
                'made'     => (string) $b['created_at'],
                'name'     => (string) $b['name'],
                'email'    => (string) $b['email'],
                'phone'    => (string) $b['phone'],
                'answers'  => $answers,
                'terms_agreed'  => $b['terms_agreed_at'] !== null ? ['version' => (string) $b['terms_version'], 'at' => (string) $b['terms_agreed_at']] : null,
                'waiver_agreed' => $b['waiver_agreed_at'] !== null ? ['version' => (string) $b['waiver_version'], 'at' => (string) $b['waiver_agreed_at']] : null,
                'documents_signed' => self::signed('booking_id', $id),
            ];
        }

        return [
            'email'       => $email,
            'exported_at' => gmdate('c'),
            'orders'      => $orders,
            'waiting_for' => array_map(static fn (array $w): string => (string) $w['title'] . ($w['label'] !== null ? ' — ' . (string) $w['label'] : ''),
                $waiting->fetchAll(PDO::FETCH_ASSOC)),
            'rentals'     => $rentals,
            'bookings'    => $bookings,
        ];
    }

    /**
     * The documents signed for one rental or booking, as the download lists
     * them: what, which version, the name and initials given, when and where.
     *
     * @return list<array<string, mixed>>
     */
    private static function signed(string $column, int $id): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT s.*, d.title FROM document_signatures s JOIN documents d ON d.id = s.document_id
              WHERE s.' . ($column === 'booking_id' ? 'booking_id' : 'rental_id') . ' = ? ORDER BY s.signed_at, s.id'
        );
        $stmt->execute([$id]);

        return array_map(static fn (array $s): array => [
            'document' => (string) $s['title'],
            'version'  => (string) $s['version'],
            'name'     => (string) $s['name'],
            'initials' => array_values(array_map(static fn ($i): array => [
                'clause'   => (string) (is_array($i) ? ($i['label'] ?? '') : ''),
                'initials' => (string) (is_array($i) ? ($i['initials'] ?? '') : $i),
            ], (array) (json_decode((string) ($s['initials'] ?? ''), true) ?: []))),
            'signed'   => (string) $s['signed_at'],
            'where'    => (string) $s['signed_where'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string, mixed>> a rental's agreements, as written */
    private static function agreements(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT stage, made_at FROM rental_agreements WHERE rental_id = ? ORDER BY made_at, id');
        $stmt->execute([$rentalId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Their personal details taken off everything kept under this address.
     *
     * @return array{orders: int, rentals: int, bookings: int, rentals_kept: int, bookings_kept: int}
     *         what was erased, and the rentals and bookings still under way that kept theirs
     */
    public static function erase(string $email, string $by, ?int $userId = null): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return ['orders' => 0, 'rentals' => 0, 'bookings' => 0, 'rentals_kept' => 0, 'bookings_kept' => 0];
        }
        $orders   = self::eraseOrders(array_map(static fn (array $o): int => (int) $o['id'], Customers::orders($email)), $email, $by);
        $rentals  = self::eraseRentals(array_map(static fn (array $r): int => (int) $r['id'], Customers::rentals($email)), $email, $userId);
        $bookings = self::eraseBookings(array_map(static fn (array $b): int => (int) $b['id'], Customers::bookings($email)), $email, $by);

        return ['orders' => $orders, 'rentals' => $rentals['erased'], 'bookings' => $bookings['erased'],
                'rentals_kept' => $rentals['kept'], 'bookings_kept' => $bookings['kept']];
    }

    /**
     * What an erase will take and leave, as its confirm says it before it is
     * sent: the customer's screen's, and a member's account deleted by staff.
     *
     * @param array<string, int> $n their orders, rentals and bookings, and the
     *        rentals and bookings not yet over (`rentals_kept`, `bookings_kept`)
     */
    public static function warning(array $n): string
    {
        $orders = (int) ($n['orders'] ?? 0);
        $more   = Customers::counted(['rentals' => (int) ($n['rentals'] ?? 0), 'bookings' => (int) ($n['bookings'] ?? 0)]);
        $held   = (int) ($n['rentals_kept'] ?? 0) + (int) ($n['bookings_kept'] ?? 0);
        $goes   = $orders > 0
            ? 'Their name, email, telephone, addresses and notes come off ' . ($orders === 1 ? 'their order' : 'all ' . $orders . ' of their orders')
            : '';
        if ($more !== '') {
            $goes .= ($goes !== '' ? ', and their details and answers off their ' : 'Their details and answers come off their ') . $more;
        }

        return ($goes !== '' ? $goes . ', and they are taken off any waiting list. ' : 'They are taken off any waiting list. ')
            . ($held > 0 ? Customers::counted(['rentals' => (int) ($n['rentals_kept'] ?? 0), 'bookings' => (int) ($n['bookings_kept'] ?? 0)])
                . ' not yet over ' . ($held === 1 ? 'keeps' : 'keep') . ' them until ' . ($held === 1 ? 'it is' : 'they are') . '. ' : '')
            . ($more !== '' ? 'What was sold, rented or booked, and for how much, and the documents they signed, are kept for the books. '
                            : 'What was sold, and for how much, is kept for the books. ')
            . 'This cannot be undone.';
    }

    /**
     * What an erase did, as the screen after it says it: what was erased,
     * what still under way kept their details, and what is kept for the books.
     *
     * @param array<string, int> $done `erase()`'s answer
     */
    public static function said(array $done): string
    {
        $erased = Customers::counted(['orders' => $done['orders'] ?? 0, 'rentals' => $done['rentals'] ?? 0, 'bookings' => $done['bookings'] ?? 0]);
        $books  = ($done['rentals'] ?? 0) + ($done['bookings'] ?? 0) > 0
            ? 'what was sold, rented or booked, and for how much, is kept, and so are the documents they signed.'
            : 'what was sold, and for how much, is kept.';
        $held   = ($done['rentals_kept'] ?? 0) + ($done['bookings_kept'] ?? 0);
        $wait   = $held > 0
            ? Customers::counted(['rentals' => $done['rentals_kept'] ?? 0, 'bookings' => $done['bookings_kept'] ?? 0]) . ' not yet over '
              . ($held === 1 ? 'keeps' : 'keep') . ' their details: erase them again once ' . ($held === 1 ? 'it is' : 'they are') . '.'
            : '';

        if ($erased === '') {
            return $wait !== '' ? 'Nothing is erased yet. ' . $wait : 'There was nothing of theirs to erase.';
        }

        return 'Their personal details are erased from ' . $erased . '; ' . $books . ($wait !== '' ? ' ' . $wait : '');
    }

    /**
     * The same erasure for orders named by id: a member's, who may have
     * ordered with more than one address (`Members\Member::delete()`). `$email`
     * is the address their notes and waiting list are cleared of.
     *
     * @param list<int> $ids
     */
    public static function eraseOrders(array $ids, string $email, string $by): int
    {
        $email = mb_strtolower(trim($email));
        $db    = Database::getInstance();

        $db->beginTransaction();
        try {
            $clear = $db->prepare('UPDATE orders SET ' . implode(', ', array_map(static fn (string $c): string => $c . " = ''", self::PERSONAL))
                . ', marketing_opt_in = 0 WHERE id = :id');
            $named = $db->prepare('UPDATE order_notes SET body = REPLACE(body, :e, :gone) WHERE order_id = :id');
            $own   = $db->prepare('SELECT email FROM orders WHERE id = :id');
            foreach ($ids as $id) {
                // EACH ORDER'S OWN ADDRESS TOO: a member may have ordered with
                // another than the one their account has now; as typed and
                // lower-cased, as a note may have written either.
                $own->execute([':id' => $id]);
                $typed     = (string) $own->fetchColumn();
                $addresses = array_unique(array_filter([$email, $typed, mb_strtolower($typed)]));
                $clear->execute([':id' => $id]);
                foreach ($addresses as $address) {
                    $named->execute([':e' => $address, ':gone' => '[erased]', ':id' => $id]);
                }
            }
            if ($email !== '') {
                $db->prepare('DELETE FROM stock_waitlist WHERE LOWER(email) = :e')->execute([':e' => $email]);
                $db->prepare('DELETE FROM customer_links WHERE email = :e')->execute([':e' => $email]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        foreach ($ids as $id) {
            Order::addNote($id, 'The customer\'s personal details were erased at their request; what was sold, and for how much, is kept.', false, $by);
        }

        return count($ids);
    }

    /**
     * THE SAME FOR RENTALS named by id: those over lose the renter's details,
     * their answers and the card kept at Stripe, and the address out of
     * their history; those still under way keep them (`underWay()`).
     *
     * @param list<int> $ids
     * @return array{erased: int, kept: int}
     */
    public static function eraseRentals(array $ids, string $email, ?int $userId = null, string $keptWhy = ''): array
    {
        $email  = mb_strtolower(trim($email));
        $db     = Database::getInstance();
        $erased = [];
        $kept   = 0;

        $db->beginTransaction();
        try {
            $clear = $db->prepare("UPDATE rentals SET name = '', email = '', phone = '', address = NULL, delivery_address = NULL,
                                   delivery_notes = NULL, answers = NULL, jobsite = NULL, stripe_customer = NULL WHERE id = :id");
            $named = $db->prepare('UPDATE rental_log SET body = REPLACE(body, :e, :gone) WHERE rental_id = :id');
            foreach ($ids as $id) {
                $rental = Rental::find($id);
                if ($rental === null) {
                    continue;
                }
                if (self::underWay($rental)) {
                    $kept++;
                    if ($keptWhy !== '') {
                        Rental::log($id, $keptWhy, $userId, $db);
                    }
                    continue;
                }
                $typed = (string) $rental['email'];
                $clear->execute([':id' => $id]);
                foreach (array_unique(array_filter([$email, $typed, mb_strtolower($typed)])) as $address) {
                    $named->execute([':e' => $address, ':gone' => '[erased]', ':id' => $id]);
                }
                $erased[] = $id;
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        foreach ($erased as $id) {
            Rental::log($id, 'The renter\'s personal details were erased at their request; what was rented, and for how much, is kept, and so are the documents they signed.', $userId);
        }

        return ['erased' => count($erased), 'kept' => $kept];
    }

    /**
     * THE SAME FOR BOOKINGS named by id: those that have been lose the
     * name, email, telephone and answers, and the address out of their
     * history; those still to come keep them (`toCome()`).
     *
     * @param list<int> $ids
     * @return array{erased: int, kept: int}
     */
    public static function eraseBookings(array $ids, string $email, string $by, string $keptWhy = ''): array
    {
        $email  = mb_strtolower(trim($email));
        $db     = Database::getInstance();
        $erased = [];
        $kept   = 0;

        $db->beginTransaction();
        try {
            $clear = $db->prepare("UPDATE bookings SET name = '', email = '', phone = '', answers = NULL WHERE id = :id");
            $named = $db->prepare('UPDATE booking_log SET body = REPLACE(body, :e, :gone) WHERE booking_id = :id');
            foreach ($ids as $id) {
                $booking = Booking::find($id);
                if ($booking === null) {
                    continue;
                }
                if (self::toCome($booking)) {
                    $kept++;
                    if ($keptWhy !== '') {
                        Booking::log($id, $keptWhy, $by);
                    }
                    continue;
                }
                $typed = (string) $booking['email'];
                $clear->execute([':id' => $id]);
                foreach (array_unique(array_filter([$email, $typed, mb_strtolower($typed)])) as $address) {
                    $named->execute([':e' => $address, ':gone' => '[erased]', ':id' => $id]);
                }
                $erased[] = $id;
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        foreach ($erased as $id) {
            Booking::log($id, 'Their personal details were erased at their request; what was booked, and for how much, is kept.', $by);
        }

        return ['erased' => count($erased), 'kept' => $kept];
    }

    /** An address as its lines. */
    private static function address(array $o, string $prefix): array
    {
        return array_values(array_filter([
            (string) $o[$prefix . '_name'], (string) $o[$prefix . '_line1'], (string) $o[$prefix . '_line2'],
            (string) $o[$prefix . '_city'], (string) $o[$prefix . '_region'], (string) $o[$prefix . '_post'],
            (string) $o[$prefix . '_country'] !== '' ? Countries::name((string) $o[$prefix . '_country']) : '',
        ], static fn (string $l): bool => trim($l) !== ''));
    }
}
