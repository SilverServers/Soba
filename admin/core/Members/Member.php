<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Commerce\CustomerPrivacy;
use Cms\Database\Database;
use Cms\Models\Option;
use PDO;

/**
 * A MEMBER: a visitor with an account on the public site (migration 152), to
 * buy, to learn and to come back. Never staff: `Auth` reads `users`, and
 * nothing here does.
 *
 * ── WHO MAY MAKE ONE ────────────────────────────────────────────────────────
 * Settings → General → Membership, "Anyone can make an account" (`open()`),
 * off on every site until its owner ticks it, as a site that never asked for
 * a public sign-up page gets none. Off, a member staff added still signs in.
 *
 * ── AN ADDRESS IS PROVED BEFORE IT IS TRUSTED ───────────────────────────────
 * Anyone can type any address into the join form, so an address is only the
 * member's once a link sent to it has been followed (`email_confirmed_at`):
 * the welcome's, a password reset's, or a past buyer's sign-in link. Only
 * then are the orders placed with it, before they joined, theirs to see
 * (`claimOrders()`). An order placed while signed in is theirs at once.
 *
 * ── WHAT A ROW CARRIES OUT OF HERE ──────────────────────────────────────────
 * Never the password's hash: `has_password` says whether one is set, which is
 * all a screen needs (a member staff added has none until they choose one).
 */
final class Member
{
    /** Settings → General → Membership: '1' when anyone can make an account. */
    public const OPEN_KEY = 'members_open';

    /** As `members.email` and `members.name` hold. */
    public const EMAIL_MAX = 190;
    public const NAME_MAX  = 190;

    /** The columns a row carries out of this class. */
    private const COLUMNS = 'id, email, name, status, email_confirmed_at, last_sign_in_at, created_at, updated_at,
                             (password_hash <> \'\') AS has_password';

    /** Can anyone make an account? */
    public static function open(): bool
    {
        return (string) Option::get(self::OPEN_KEY, '0') === '1';
    }

    /**
     * Does this site have members: anyone can make an account, or staff have
     * added one? The account page and the header ask, so a site with neither
     * draws what it always drew.
     */
    public static function inUse(): bool
    {
        return self::open() || self::count() > 0;
    }

    /** The member signed in on this request, or null (`Session`). */
    public static function current(): ?array
    {
        return Session::member();
    }

    public static function currentId(): ?int
    {
        $m = Session::member();

        return $m === null ? null : (int) $m['id'];
    }

    /** An address as it is kept: trimmed, in small letters. */
    public static function normal(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** Why an address cannot be a member's, or null. */
    public static function emailProblem(string $email): ?string
    {
        $email = self::normal($email);
        if ($email === '') {
            return 'Please type your email address.';
        }
        if (mb_strlen($email) > self::EMAIL_MAX || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'That does not look like an email address.';
        }

        return null;
    }

    /** Why a name cannot be kept, or null. */
    public static function nameProblem(string $name): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return 'Please type your name.';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return 'Please keep your name under ' . self::NAME_MAX . ' characters.';
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM members WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::typed($row);
    }

    /** @return array<string, mixed>|null */
    public static function findByEmail(string $email): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM members WHERE email = :e');
        $stmt->execute([':e' => self::normal($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::typed($row);
    }

    /**
     * A new member. `$password` '' leaves them without one, for a member staff
     * add, who chooses theirs from the link they are sent. The caller has
     * checked the name, the address and the password.
     */
    public static function create(string $name, string $email, string $password, bool $confirmed = false): int
    {
        $db = Database::getInstance();
        $db->prepare(
            'INSERT INTO members (email, name, password_hash, email_confirmed_at)
             VALUES (:e, :n, :h, ' . ($confirmed ? 'UTC_TIMESTAMP()' : 'NULL') . ')'
        )->execute([
            ':e' => self::normal($email),
            ':n' => trim($name),
            ':h' => $password === '' ? '' : \Cms\Auth\Password::hash($password),
        ]);
        $id = (int) $db->lastInsertId();
        if ($confirmed) {
            self::claimOrders($id);
        }

        return $id;
    }

    public static function setName(int $id, string $name): void
    {
        Database::getInstance()->prepare('UPDATE members SET name = :n WHERE id = :id')
            ->execute([':n' => trim($name), ':id' => $id]);
    }

    /** A new address, unproved until its own link is followed. */
    public static function setEmail(int $id, string $email): void
    {
        Database::getInstance()->prepare('UPDATE members SET email = :e, email_confirmed_at = NULL WHERE id = :id')
            ->execute([':e' => self::normal($email), ':id' => $id]);
    }

    public static function setPassword(int $id, string $password): void
    {
        Database::getInstance()->prepare('UPDATE members SET password_hash = :h WHERE id = :id')
            ->execute([':h' => \Cms\Auth\Password::hash($password), ':id' => $id]);
    }

    /**
     * The address proved by a link sent to it, if it is still the member's,
     * and the orders placed with it, before they joined, now theirs.
     */
    public static function confirm(int $id, string $email): bool
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE members SET email_confirmed_at = COALESCE(email_confirmed_at, UTC_TIMESTAMP())
              WHERE id = :id AND email = :e'
        );
        $stmt->execute([':id' => $id, ':e' => self::normal($email)]);
        $member = self::find($id);
        if ($member === null || $member['email'] !== self::normal($email)) {
            return false;
        }
        self::claimOrders($id);

        return true;
    }

    /**
     * Orders placed with the member's proved address and no member yet, made
     * theirs, and the courses in those paid opened to them (`Access`).
     * Nothing for an address not yet proved. Returns how many orders.
     */
    public static function claimOrders(int $id): int
    {
        $member = self::find($id);
        if ($member === null || $member['email_confirmed_at'] === null) {
            return 0;
        }
        $stmt = Database::getInstance()->prepare(
            'UPDATE orders SET member_id = :id WHERE member_id IS NULL AND LOWER(email) = :e'
        );
        $stmt->execute([':id' => $id, ':e' => (string) $member['email']]);
        Access::fromOrdersOf($id);

        return $stmt->rowCount();
    }

    /**
     * Their orders, newest first, as `Commerce\Customers::orders()` gives a
     * customer's: with what was refunded and how many items.
     *
     * @return list<array<string, mixed>>
     */
    public static function orders(int $id): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT o.*, COALESCE(r.refunded, 0) AS refunded,
                    (SELECT COALESCE(SUM(i.quantity), 0) FROM order_items i WHERE i.order_id = o.id) AS item_count
               FROM orders o
          LEFT JOIN (SELECT order_id, SUM(amount) AS refunded FROM order_refunds GROUP BY order_id) r ON r.order_id = o.id
              WHERE o.member_id = :id
           ORDER BY o.created_at DESC, o.id DESC'
        );
        $stmt->execute([':id' => $id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The addresses their newest order was billed and sent to, as the checkout
     * names its fields: where their next checkout starts.
     *
     * @return array<string, string>
     */
    public static function lastAddresses(int $id): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM orders WHERE member_id = :id ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $o = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($o === false) {
            return [];
        }
        $out = ['phone' => (string) $o['phone']];
        foreach (['billing', 'shipping'] as $kind) {
            foreach (['name', 'line1', 'line2', 'city', 'region', 'post', 'country'] as $part) {
                $out[$kind . '_' . $part] = (string) $o[$kind . '_' . $part];
            }
        }

        return $out;
    }

    /** Suspended: signed out everywhere, and refused at the sign-in until restored. */
    public static function suspend(int $id): void
    {
        Database::getInstance()->prepare("UPDATE members SET status = 'suspended' WHERE id = :id")->execute([':id' => $id]);
        Session::endAll($id);
    }

    public static function restore(int $id): void
    {
        Database::getInstance()->prepare("UPDATE members SET status = 'active' WHERE id = :id")->execute([':id' => $id]);
    }

    /**
     * The account gone, and its orders, rentals and bookings kept for the
     * books with the personal details taken off them, as staff erase a
     * customer's (`CustomerPrivacy::eraseOrders()`, `eraseRentals()`,
     * `eraseBookings()`). A rental or a booking not yet over keeps them, and
     * its history tells staff to erase them once it is. Its sessions, links
     * and attempts go with the row (migration 152's foreign keys).
     *
     * @return array{orders: int, rentals: int, bookings: int, rentals_kept: int, bookings_kept: int}
     *         what was erased and kept, as `CustomerPrivacy::erase()` gives it
     */
    public static function delete(int $id, string $by): array
    {
        $member = self::find($id);
        if ($member === null) {
            return ['orders' => 0, 'rentals' => 0, 'bookings' => 0, 'rentals_kept' => 0, 'bookings_kept' => 0];
        }
        $email  = (string) $member['email'];
        $db     = Database::getInstance();
        $theirs = static function (string $table) use ($db, $id): array {
            $stmt = $db->prepare('SELECT id FROM ' . ($table === 'bookings' ? 'bookings' : 'rentals') . ' WHERE member_id = :id');
            $stmt->execute([':id' => $id]);

            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        };
        $why      = 'Their account was deleted while this was not yet over, so their details are kept: erase them on Shop → Customers once it is.';
        $orders   = CustomerPrivacy::eraseOrders(array_map(static fn (array $o): int => (int) $o['id'], self::orders($id)), $email, $by);
        $rentals  = CustomerPrivacy::eraseRentals($theirs('rentals'), $email, null, $why);
        $bookings = CustomerPrivacy::eraseBookings($theirs('bookings'), $email, $by, $why);
        $db->prepare('UPDATE orders SET member_id = NULL WHERE member_id = :id')->execute([':id' => $id]);
        // `rentals.member_id` has no foreign key to clear it, as the bookings' has.
        $db->prepare('UPDATE rentals SET member_id = NULL WHERE member_id = :id')->execute([':id' => $id]);
        $db->prepare('DELETE FROM member_lockouts WHERE email = :e')->execute([':e' => $email]);
        $db->prepare('DELETE FROM members WHERE id = :id')->execute([':id' => $id]);

        return ['orders' => $orders, 'rentals' => $rentals['erased'], 'bookings' => $bookings['erased'],
                'rentals_kept' => $rentals['kept'], 'bookings_kept' => $bookings['kept']];
    }

    /**
     * Their rentals and bookings, counted, and how many of each are not yet
     * over, as the erase reads them (`CustomerPrivacy::warning()`).
     *
     * @return array{rentals: int, bookings: int, rentals_kept: int, bookings_kept: int}
     */
    public static function theirs(int $id): array
    {
        $db      = Database::getInstance();
        $rentals = $db->prepare('SELECT * FROM rentals WHERE member_id = :id');
        $rentals->execute([':id' => $id]);
        $rentals = $rentals->fetchAll(PDO::FETCH_ASSOC);
        $booked  = $db->prepare('SELECT b.*, t.day FROM bookings b JOIN booking_times t ON t.id = b.time_id WHERE b.member_id = :id');
        $booked->execute([':id' => $id]);
        $booked  = $booked->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rentals'       => count($rentals),
            'bookings'      => count($booked),
            'rentals_kept'  => count(array_filter($rentals, [CustomerPrivacy::class, 'underWay'])),
            'bookings_kept' => count(array_filter($booked, [CustomerPrivacy::class, 'toCome'])),
        ];
    }

    public static function count(): int
    {
        return (int) Database::getInstance()->query('SELECT COUNT(*) FROM members')->fetchColumn();
    }

    /** Statuses the staff list filters by, with their names. */
    public const STATUSES = ['active' => 'Active', 'suspended' => 'Suspended'];

    /**
     * Every member, newest first, for the staff list: searched by name or
     * address, and by status.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(string $search = '', string $status = ''): array
    {
        $where = [];
        $bind  = [];
        if ($search !== '') {
            $where[]       = '(m.name LIKE :s1 OR m.email LIKE :s2)';
            $like          = '%' . addcslashes($search, '%_\\') . '%';
            $bind[':s1']   = $like;
            $bind[':s2']   = $like;
        }
        if (isset(self::STATUSES[$status])) {
            $where[]        = 'm.status = :st';
            $bind[':st']    = $status;
        }
        $stmt = Database::getInstance()->prepare(
            'SELECT m.id, m.email, m.name, m.status, m.email_confirmed_at, m.last_sign_in_at, m.created_at,
                    (m.password_hash <> \'\') AS has_password,
                    (SELECT COUNT(*) FROM orders o WHERE o.member_id = m.id) AS order_count
               FROM members m'
            . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY m.created_at DESC, m.id DESC'
        );
        $stmt->execute($bind);

        return array_map([self::class, 'typed'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string, mixed> $row */
    private static function typed(array $row): array
    {
        $row['id']           = (int) $row['id'];
        $row['has_password'] = (bool) $row['has_password'];
        if (isset($row['order_count'])) {
            $row['order_count'] = (int) $row['order_count'];
        }

        return $row;
    }
}
