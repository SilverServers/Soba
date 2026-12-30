<?php

declare(strict_types=1);

namespace Cms\Documents;

use Cms\Database\Database;
use PDO;

/**
 * A SITE'S DOCUMENTS TO SIGN: a rental agreement, waivers (migration 166).
 *
 * ── EACH VERSIONED BY ITS WORDING ───────────────────────────────────────────
 * A document's version is the day its title or wording last changed and six
 * characters of their hash, and each version's wording is kept for good, so
 * a copy signed last month still says what was signed then. The checkout
 * sends the versions it showed, and a signature for one that changed while the
 * page was open is refused: nobody signs wording they never saw. A line of the
 * wording can ask for the signer's initials there (`Marks`), and a mark is
 * wording like any other.
 *
 * ── WHAT A DOCUMENT APPLIES TO (`applies`) ──────────────────────────────────
 * Every rental, every booking, some items or offerings, or those filed under
 * some terms: `{"rentals": true, "bookings": false, "items": [12], "terms": [4]}`.
 * A rental's documents are those that apply to it or to any of its lines'
 * items; a booking's, those for every booking or for its offering.
 */
final class Documents
{
    /** The longest a document's wording may be, in characters. */
    public const LONGEST = 100000;

    /**
     * Every document, in order.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $rows = Database::getInstance()->query('SELECT * FROM documents ORDER BY position, id')->fetchAll(PDO::FETCH_ASSOC);

        return array_map([self::class, 'shape'], $rows);
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM documents WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::shape($row) : null;
    }

    /**
     * What is wrong with a document as typed, by field, or [].
     *
     * @param array<string, mixed> $in
     * @return array<string, string>
     */
    public static function problems(array $in): array
    {
        $errors = [];
        $title  = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            $errors['title'] = 'Give the document a title.';
        } elseif (mb_strlen($title) > 190) {
            $errors['title'] = 'The title is longer than 190 characters.';
        }
        $wording = trim((string) ($in['wording'] ?? ''));
        if ($wording === '') {
            $errors['wording'] = 'A document needs its wording.';
        } elseif (mb_strlen($wording) > self::LONGEST) {
            $errors['wording'] = 'The wording is longer than ' . number_format(self::LONGEST) . ' characters.';
        } elseif (($mark = Marks::problem($wording)) !== null) {
            $errors['wording'] = $mark;
        }
        $applies = self::appliesFrom($in);
        if (!$applies['rentals'] && !$applies['bookings'] && $applies['items'] === [] && $applies['terms'] === []) {
            $errors['applies'] = 'Choose what the document is signed for.';
        }

        return $errors;
    }

    /**
     * SAVE A DOCUMENT, new (`$id` null) or changed. A changed title or
     * wording is a new version, its wording kept beside the old ones. Returns
     * its id.
     *
     * @param array<string, mixed> $in title, wording, applies_rentals, applies_bookings, applies_items[], applies_terms[]
     */
    public static function save(?int $id, array $in): int
    {
        $title   = trim((string) $in['title']);
        $wording = trim(str_replace("\r\n", "\n", (string) $in['wording']));
        $applies = json_encode(self::appliesFrom($in), JSON_THROW_ON_ERROR);
        $pdo     = Database::getInstance();
        $before  = $id !== null ? self::find($id) : null;
        $version = $before !== null && $before['title'] === $title && $before['wording'] === $wording
            ? (string) $before['version']
            : (new \DateTimeImmutable('now', \Cms\Helpers\Dates::zone()))->format('Y-m-d') . '-' . substr(sha1($title . "\n" . $wording), 0, 6);

        if ($before === null) {
            $position = (int) $pdo->query('SELECT COALESCE(MAX(position), 0) + 1 FROM documents')->fetchColumn();
            $pdo->prepare('INSERT INTO documents (title, wording, version, applies, position) VALUES (?, ?, ?, ?, ?)')
                ->execute([$title, $wording, $version, $applies, $position]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE documents SET title = ?, wording = ?, version = ?, applies = ? WHERE id = ?')
                ->execute([$title, $wording, $version, $applies, $id]);
        }
        $pdo->prepare('INSERT IGNORE INTO document_versions (document_id, version, title, wording) VALUES (?, ?, ?, ?)')
            ->execute([$id, $version, $title, $wording]);

        return (int) $id;
    }

    /**
     * WHY IT CANNOT BE DELETED, or null: a document someone signed is kept, so
     * every signed copy keeps its record.
     */
    public static function deleteRefused(int $id): ?string
    {
        $stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM document_signatures WHERE document_id = ?');
        $stmt->execute([$id]);
        $signed = (int) $stmt->fetchColumn();

        return $signed > 0 ? 'It has been signed ' . $signed . ' time' . ($signed === 1 ? '' : 's') . ', so it is kept with those signed copies.' : null;
    }

    public static function delete(int $id): void
    {
        Database::getInstance()->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
    }

    /** The wording a version said, as kept. @return array{title: string, wording: string}|null */
    public static function version(int $id, string $version): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT title, wording FROM document_versions WHERE document_id = ? AND version = ?');
        $stmt->execute([$id, $version]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['title' => (string) $row['title'], 'wording' => (string) $row['wording']] : null;
    }

    /**
     * THE DOCUMENTS THAT APPLY to a booking of an offering: every booking's,
     * and those for the offering or any term it is filed under.
     *
     * @return list<array<string, mixed>>
     */
    public static function forBooking(int $offeringId): array
    {
        $terms = self::termsOf([$offeringId])[$offeringId] ?? [];

        return array_values(array_filter(self::all(), static fn (array $d): bool => $d['applies']['bookings']
            || in_array($offeringId, $d['applies']['items'], true) || array_intersect($terms, $d['applies']['terms']) !== []));
    }

    /**
     * THE DOCUMENTS THAT APPLY to rentals of these items, in order: every
     * rental's, and those for any of the items or any term they are filed
     * under. Each with the item ids it covers among them (all of them for an
     * every-rental document).
     *
     * @param list<int> $itemIds
     * @return list<array<string, mixed>> each document with `covers`: list<int>
     */
    public static function forRentalItems(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        if ($itemIds === []) {
            return [];
        }
        $termsOf = self::termsOf($itemIds);
        $out     = [];
        foreach (self::all() as $doc) {
            $covers = [];
            foreach ($itemIds as $itemId) {
                if ($doc['applies']['rentals'] || in_array($itemId, $doc['applies']['items'], true)
                    || array_intersect($termsOf[$itemId] ?? [], $doc['applies']['terms']) !== []) {
                    $covers[] = $itemId;
                }
            }
            if ($covers !== []) {
                $out[] = $doc + ['covers' => $covers];
            }
        }

        return $out;
    }

    /**
     * A RENTAL'S DOCUMENTS STILL UNSIGNED: those that apply to its items whose
     * current version it has no signature for, in order. One signed for days it
     * was moved from (`Rentals\Move`) is unsigned again.
     *
     * @return list<array<string, mixed>>
     */
    public static function unsignedFor(int $rentalId): array
    {
        $docs = self::ofRental($rentalId);
        $have = Database::getInstance()->prepare('SELECT 1 FROM document_signatures WHERE rental_id = ? AND document_id = ? AND version = ? AND superseded_at IS NULL LIMIT 1');
        $out  = [];
        foreach ($docs as $doc) {
            $have->execute([$rentalId, $doc['id'], $doc['version']]);
            if ($have->fetchColumn() === false) {
                $out[] = $doc;
            }
        }

        return $out;
    }

    /**
     * A RENTAL'S DOCUMENTS TO SIGN AGAIN, for the days it was moved to: the
     * unsigned ones it has a signature for from before the move, which its own
     * page offers. One never signed is signed at the counter.
     *
     * @return list<array<string, mixed>>
     */
    public static function againFor(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT DISTINCT document_id FROM document_signatures WHERE rental_id = ? AND superseded_at IS NOT NULL');
        $stmt->execute([$rentalId]);
        $before = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return $before === [] ? [] : array_values(array_filter(self::unsignedFor($rentalId), static fn (array $d): bool => in_array((int) $d['id'], $before, true)));
    }

    /**
     * The documents signed for a rental as it stands that still apply to its
     * items, in order: those a move to other days asks for again.
     *
     * @return list<array<string, mixed>>
     */
    public static function signedNow(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT DISTINCT document_id FROM document_signatures WHERE rental_id = ? AND superseded_at IS NULL');
        $stmt->execute([$rentalId]);
        $signed = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return $signed === [] ? [] : array_values(array_filter(self::ofRental($rentalId), static fn (array $d): bool => in_array((int) $d['id'], $signed, true)));
    }

    /** Every document that applies to a rental's items, in order. @return list<array<string, mixed>> */
    private static function ofRental(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT DISTINCT post_id FROM rental_lines WHERE rental_id = ?');
        $stmt->execute([$rentalId]);

        return self::forRentalItems(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @param array<string, mixed> $in
     * @return array{rentals: bool, bookings: bool, items: list<int>, terms: list<int>}
     */
    public static function appliesFrom(array $in): array
    {
        $ids = static fn ($list): array => array_values(array_unique(array_filter(array_map('intval', is_array($list) ? $list : []))));

        return [
            'rentals'  => !empty($in['applies_rentals']),
            'bookings' => !empty($in['applies_bookings']),
            'items'    => $ids($in['applies_items'] ?? []),
            'terms'    => $ids($in['applies_terms'] ?? []),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shape(array $row): array
    {
        $applies = json_decode((string) ($row['applies'] ?? ''), true);
        $applies = is_array($applies) ? $applies : [];
        $row['id']      = (int) $row['id'];
        $row['applies'] = [
            'rentals'  => !empty($applies['rentals']),
            'bookings' => !empty($applies['bookings']),
            'items'    => array_values(array_map('intval', (array) ($applies['items'] ?? []))),
            'terms'    => array_values(array_map('intval', (array) ($applies['terms'] ?? []))),
        ];

        return $row;
    }

    /**
     * The terms each item is filed under, by item id, and each one's parents:
     * a document for Machines covers an item filed under Excavators, beneath it.
     *
     * @param list<int> $itemIds
     * @return array<int, list<int>>
     */
    private static function termsOf(array $itemIds): array
    {
        $pdo   = Database::getInstance();
        $marks = implode(',', array_fill(0, count($itemIds), '?'));
        $stmt  = $pdo->prepare("SELECT post_id, term_id FROM post_term_relationships WHERE post_id IN ($marks)");
        $stmt->execute($itemIds);
        $out    = [];
        $parent = $pdo->prepare('SELECT parent_id FROM terms WHERE id = ?');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $term = (int) $r['term_id'];
            for ($depth = 0; $term > 0 && $depth < 12; $depth++) {
                $out[(int) $r['post_id']][] = $term;
                $parent->execute([$term]);
                $term = (int) $parent->fetchColumn();
            }
        }

        return array_map(static fn (array $t): array => array_values(array_unique($t)), $out);
    }
}
