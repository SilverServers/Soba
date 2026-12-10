<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Database\Database;
use PDO;

/**
 * THE SHOP'S CUSTOMERS, AS THEIR ORDERS, RENTALS AND BOOKINGS MAKE THEM.
 *
 * ── ONE CUSTOMER, ONE EMAIL ADDRESS ─────────────────────────────────────────
 * A checkout, a rental and a booking each take an email address and nothing
 * else that is the same each time, so a customer is every order, rental and
 * booking with one address, whatever the case it was typed in. A rental or a
 * booking staff made at the counter has no order, and its renter is a
 * customer all the same: theirs to see and to have erased like anyone's
 * (`CustomerPrivacy`). Their name and telephone are the most recent one's,
 * and where they are the most recent order's: what they told the shop last.
 *
 * ── WHAT THEY HAVE SPENT ────────────────────────────────────────────────────
 * The orders the shop was paid for, less what went back: Processing and
 * Completed, and Refunded, each at its total less its refunds — the Net the
 * orders spreadsheet gives each order. An order waiting for its money, on
 * hold, cancelled or failed is counted as an order and not as spending.
 *
 * ── NAMED IN AN ADDRESS BY A HASH, NOT BY THE EMAIL ─────────────────────────
 * `/admin/customers/{key}`: the first sixteen hex of the address's SHA-256, so
 * a customer's email is not written into every server log a link to them
 * passes through.
 */
final class Customers
{
    /** The statuses whose money the shop has: paid, or paid and given back. */
    public const SPENDING = ['processing', 'completed', 'refunded'];

    /** The ways the list sorts, and what each is called. */
    public const SORTS = ['last' => 'Most recent', 'spent' => 'Most spent', 'orders' => 'Most orders', 'name' => 'Name'];

    /** What a customer's newest dealing was, as the list says it: "last rented 3 Dec 2026". */
    public const DID = ['order' => 'ordered', 'rental' => 'rented', 'booking' => 'booked'];

    /** A customer's key: their address, lower-cased, hashed, shortened. */
    public static function key(string $email): string
    {
        return substr(hash('sha256', mb_strtolower(trim($email))), 0, 16);
    }

    /**
     * The customers, one row each, newest order first unless sorted otherwise.
     *
     * @return list<array{key: string, email: string, name: string, phone: string, place: string,
     *                    orders: int, rentals: int, bookings: int, spent: int, first_at: string,
     *                    last_at: string, last_kind: string, opt_in: bool}>
     */
    public static function all(string $search = '', string $sort = 'last'): array
    {
        // A SEARCH FINDS THE CUSTOMER, not their matching orders alone: one
        // order, rental or booking with the name, address or telephone puts
        // them on the list, with everything they have.
        $having = '';
        $params = [':cur' => Money::currency()];
        if (trim($search) !== '') {
            $having           = 'SUM(d.email LIKE :q OR d.name LIKE :q2 OR d.phone LIKE :q3) > 0';
            $like             = '%' . addcslashes(trim($search), '%_\\') . '%';
            $params[':q']     = $like;
            $params[':q2']    = $like;
            $params[':q3']    = $like;
        }
        $order = match ($sort) {
            'spent'  => 'spent DESC, last_at DESC',
            'orders' => 'orders DESC, last_at DESC',
            'name'   => 'name = \'\', name ASC, email ASC',
            default  => 'last_at DESC',
        };

        $stmt = Database::getInstance()->prepare(self::summarySql('1 = 1', $having) . ' ORDER BY ' . $order);
        $stmt->execute($params);

        return array_map([self::class, 'row'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * One customer by their key, with their orders, rentals and bookings and
     * the addresses they have used; null when nothing has an address with
     * that key.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $key): ?array
    {
        $email = self::emailFor($key);
        if ($email === null) {
            return null;
        }
        $stmt = Database::getInstance()->prepare(self::summarySql('LOWER(d.email) = :email'));
        $stmt->execute([':cur' => Money::currency(), ':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $customer                  = self::row($row);
        $customer['list']          = self::orders($email);
        $customer['rental_list']   = self::rentals($email);
        $customer['booking_list']  = self::bookings($email);
        $customer['places']        = self::places($customer['list'], $customer['rental_list']);

        return $customer;
    }

    /**
     * Every order placed with this address, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function orders(string $email): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT o.*, COALESCE(r.refunded, 0) AS refunded,
                    (SELECT COALESCE(SUM(i.quantity), 0) FROM order_items i WHERE i.order_id = o.id) AS item_count
               FROM orders o
          LEFT JOIN (SELECT order_id, SUM(amount) AS refunded FROM order_refunds GROUP BY order_id) r ON r.order_id = o.id
              WHERE LOWER(o.email) = :email
           ORDER BY o.created_at DESC, o.id DESC'
        );
        $stmt->execute([':email' => mb_strtolower(trim($email))]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Every rental made with this address, newest first, each with its items
     * in words and whether it is still under way (`CustomerPrivacy::underWay()`).
     *
     * @return list<array<string, mixed>>
     */
    public static function rentals(string $email): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT r.*, (SELECT GROUP_CONCAT(CONCAT(l.title, IF(l.quantity > 1, CONCAT(' × ', l.quantity), '')) ORDER BY l.position SEPARATOR ', ')
                           FROM rental_lines l WHERE l.rental_id = r.id) AS items
               FROM rentals r
              WHERE LOWER(r.email) = :email
           ORDER BY r.created_at DESC, r.id DESC"
        );
        $stmt->execute([':email' => mb_strtolower(trim($email))]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['under_way'] = CustomerPrivacy::underWay($r);
        }
        unset($r);

        return $rows;
    }

    /**
     * Every booking made with this address, soonest last, each with what it
     * is for and its time, and whether it is still to come.
     *
     * @return list<array<string, mixed>>
     */
    public static function bookings(string $email): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT b.*, t.day, t.starts_at, t.minutes, p.title FROM bookings b
               JOIN booking_times t ON t.id = b.time_id JOIN posts p ON p.id = b.offering_id
              WHERE LOWER(b.email) = :email
           ORDER BY t.day DESC, t.starts_at DESC, b.id DESC'
        );
        $stmt->execute([':email' => mb_strtolower(trim($email))]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$b) {
            $b['to_come'] = CustomerPrivacy::toCome($b);
        }
        unset($b);

        return $rows;
    }

    /** The address a key names, from the addresses orders, rentals and bookings were made with. */
    public static function emailFor(string $key): ?string
    {
        if (!preg_match('/^[0-9a-f]{16}$/', $key)) {
            return null;
        }
        $stmt = Database::getInstance()->query(
            "SELECT LOWER(email) FROM orders WHERE email <> ''
              UNION SELECT LOWER(email) FROM rentals WHERE email <> ''
              UNION SELECT LOWER(email) FROM bookings WHERE email <> ''"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            if (self::key((string) $email) === $key) {
                return (string) $email;
            }
        }

        return null;
    }

    /**
     * Each distinct address an order went to or was billed at, and a rental's
     * street address and the address it was delivered to, newest first, as a
     * list of its lines. One written twice, the order's and its rental's
     * alike, is listed once, whatever its spacing.
     *
     * @param list<array<string, mixed>> $orders
     * @param list<array<string, mixed>> $rentals
     * @return list<list<string>>
     */
    private static function places(array $orders, array $rentals = []): array
    {
        $found = [];
        foreach ($orders as $o) {
            foreach (['shipping', 'billing'] as $kind) {
                $found[] = [(string) $o['created_at'], [
                    (string) $o[$kind . '_name'],
                    (string) $o[$kind . '_line1'],
                    (string) $o[$kind . '_line2'],
                    trim((string) $o[$kind . '_city'] . ' ' . (string) $o[$kind . '_region'] . '  ' . (string) $o[$kind . '_post']),
                    (string) $o[$kind . '_country'] !== '' ? Countries::name((string) $o[$kind . '_country']) : '',
                ]];
            }
        }
        foreach ($rentals as $r) {
            foreach (['address', 'delivery_address'] as $col) {
                $found[] = [(string) $r['created_at'], array_merge([(string) $r['name']], explode("\n", (string) ($r[$col] ?? '')))];
            }
        }
        usort($found, static fn (array $a, array $b): int => strcmp($b[0], $a[0]));

        $seen = [];
        foreach ($found as [, $lines]) {
            $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
            if (count($lines) > 1) {
                $seen[mb_strtolower((string) preg_replace('/\s+/u', ' ', implode('|', $lines)))] ??= $lines;
            }
        }

        return array_values($seen);
    }

    /**
     * The one query both the list and a customer's own page read: every
     * order, rental and booking as one row each (`d`), grouped by address.
     * Only an order has a place, a marketing answer and spending; a rental's
     * and a booking's are NULL, which GROUP_CONCAT passes over.
     */
    private static function summarySql(string $where, string $having = ''): string
    {
        // THE MOST RECENT ONE'S value of a column: the first of them all,
        // newest first. NULLIF so an empty one does not stand for the rest.
        $latest = static fn (string $col): string =>
            "SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(d.$col, '') ORDER BY d.at DESC, d.id DESC SEPARATOR '\\n'), '\\n', 1)";

        return "SELECT LOWER(d.email) AS email,
                       SUM(d.kind = 'order') AS orders,
                       SUM(d.kind = 'rental') AS rentals,
                       SUM(d.kind = 'booking') AS bookings,
                       SUM(d.spent) AS spent,
                       MIN(d.at) AS first_at,
                       MAX(d.at) AS last_at,
                       " . $latest('kind') . " AS last_kind,
                       COALESCE(" . $latest('name') . ", '') AS name,
                       COALESCE(" . $latest('phone') . ", '') AS phone,
                       COALESCE(" . $latest('city') . ", '') AS city,
                       COALESCE(" . $latest('region') . ", '') AS region,
                       COALESCE(" . $latest('country') . ", '') AS country,
                       SUBSTRING_INDEX(GROUP_CONCAT(d.opt_in ORDER BY d.at DESC, d.id DESC), ',', 1) AS opt_in
                  FROM (SELECT 'order' AS kind, o.id, o.email, o.created_at AS at, o.billing_name AS name, o.phone,
                               o.billing_city AS city, o.billing_region AS region, o.billing_country AS country,
                               o.marketing_opt_in AS opt_in,
                               CASE WHEN o.status IN ('" . implode("', '", self::SPENDING) . "') AND o.currency = :cur
                                    THEN o.total - COALESCE(r.refunded, 0) ELSE 0 END AS spent
                          FROM orders o
                     LEFT JOIN (SELECT order_id, SUM(amount) AS refunded FROM order_refunds GROUP BY order_id) r ON r.order_id = o.id
                     UNION ALL
                        SELECT 'rental', x.id, x.email, x.created_at, x.name, x.phone, NULL, NULL, NULL, NULL, 0 FROM rentals x
                     UNION ALL
                        SELECT 'booking', b.id, b.email, b.created_at, b.name, b.phone, NULL, NULL, NULL, NULL, 0 FROM bookings b) d
                 WHERE d.email <> '' AND $where
              GROUP BY LOWER(d.email)" . ($having !== '' ? " HAVING $having" : '');
    }

    /**
     * What a customer has, in words: "2 orders, 1 rental and 1 booking", or
     * as many of them as there are, each counted; a list's row puts ' · '
     * between them all.
     *
     * @param array{orders?: int, rentals?: int, bookings?: int} $n
     */
    public static function counted(array $n, string $and = ' and ', string $between = ', '): string
    {
        $parts = [];
        foreach (['orders' => ['order', 'orders'], 'rentals' => ['rental', 'rentals'], 'bookings' => ['booking', 'bookings']] as $key => [$one, $many]) {
            $count = (int) ($n[$key] ?? 0);
            if ($count > 0) {
                $parts[] = $count . ' ' . ($count === 1 ? $one : $many);
            }
        }
        $last = array_pop($parts);

        return $parts === [] ? (string) $last : implode($between, $parts) . $and . $last;
    }

    /** A summary row as the screens read it. */
    private static function row(array $r): array
    {
        $place = array_values(array_filter([(string) $r['city'], (string) $r['region'],
            (string) $r['country'] !== '' ? Countries::name((string) $r['country']) : '']));

        return [
            'key'      => self::key((string) $r['email']),
            'email'    => (string) $r['email'],
            'name'     => (string) $r['name'],
            'phone'    => (string) $r['phone'],
            'place'    => implode(', ', $place),
            'orders'    => (int) $r['orders'],
            'rentals'   => (int) $r['rentals'],
            'bookings'  => (int) $r['bookings'],
            'spent'     => (int) $r['spent'],
            'first_at'  => (string) $r['first_at'],
            'last_at'   => (string) $r['last_at'],
            'last_kind' => isset(self::DID[(string) $r['last_kind']]) ? (string) $r['last_kind'] : 'order',
            'opt_in'    => (string) $r['opt_in'] === '1',
        ];
    }
}
