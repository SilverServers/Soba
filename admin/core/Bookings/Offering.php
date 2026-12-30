<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Models\Meta;
use PDO;

/**
 * WHAT IS BOOKED: an entry of a type with the Bookable archetype, a tour, a
 * class or a session. It is a product too (`ArchetypeDefaults::BRINGS`): its
 * price per person is the product's. Its own fields are how long it lasts
 * (`booking_minutes`) and the most people one group can be
 * (`booking_most_people`).
 *
 * ── ON THE SCHEDULE WHILE IT IS ON THE SITE ─────────────────────────────────
 * Published, Unlisted or for members, with its minutes, it has a time at
 * each of the schedule's times (`Schedule`). Anything else, its times nobody
 * has booked go, and the booked ones close.
 */
final class Offering
{
    public const ARCHETYPE = 'bookable';

    /** The statuses an offering is booked at. */
    public const LIVE = ['published', \Cms\Models\Post::UNLISTED, 'members'];

    /** @var list<array{id: int, title: string, post_type: string, status: string, minutes: int, most: int}>|null */
    private static ?array $all = null;

    /** @return list<string> every type with the Bookable archetype */
    public static function types(): array
    {
        return array_values(array_map('strval', array_keys(Registry::withArchetype(self::ARCHETYPE))));
    }

    public static function isType(string $typeKey): bool
    {
        return in_array($typeKey, self::types(), true);
    }

    /**
     * Every offering out of the trash, its own and never a translation's
     * copy, by title.
     *
     * @return list<array{id: int, title: string, post_type: string, status: string, minutes: int, most: int}>
     */
    public static function all(): array
    {
        // READ ONCE A REQUEST: the Book form asks after every time of up to
        // ninety days, and the offerings do not change while it draws.
        if (self::$all !== null) {
            return self::$all;
        }
        $types = self::types();
        if ($types === []) {
            return self::$all = [];
        }
        $in   = implode(', ', array_fill(0, count($types), '?'));
        $stmt = Database::getInstance()->prepare(
            "SELECT id, title, post_type, status FROM posts
              WHERE post_type IN ($in) AND status <> 'trash' AND (translation_of IS NULL OR translation_of = 0)
              ORDER BY title, id"
        );
        $stmt->execute($types);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $meta = Meta::getAllFor(array_column($rows, 'id'));

        return self::$all = array_map(static fn (array $r): array => self::shape($r, $meta[(int) $r['id']] ?? []), $rows);
    }

    /** The offerings read again, for whatever changed them in this request. */
    public static function forget(): void
    {
        self::$all = null;
    }

    /** @return array{id: int, title: string, post_type: string, status: string, minutes: int, most: int}|null */
    public static function find(int $id): ?array
    {
        foreach (self::all() as $offering) {
            if ($offering['id'] === $id) {
                return $offering;
            }
        }

        return null;
    }

    /**
     * The offerings the schedule makes times for: on the site, with minutes.
     *
     * @return list<array{id: int, title: string, post_type: string, status: string, minutes: int, most: int}>
     */
    public static function scheduled(): array
    {
        return array_values(array_filter(self::all(), [self::class, 'isScheduled']));
    }

    /**
     * Why this entry may not go to the trash or be deleted, or null: an
     * offering anyone has booked is taken off the site instead (set to
     * Private), so its bookings keep what they were of.
     *
     * @param array<string, mixed> $post
     */
    public static function removalRefused(array $post): ?string
    {
        if (!self::isType((string) ($post['post_type'] ?? ''))) {
            return null;
        }
        $stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM bookings WHERE offering_id = ?');
        $stmt->execute([(int) $post['id']]);

        return (int) $stmt->fetchColumn() > 0
            ? '"' . (string) $post['title'] . '" has been booked, so it cannot go to the trash: set its Status to Private to take it off the site.'
            : null;
    }

    /** @param array{status: string, minutes: int} $offering */
    public static function isScheduled(array $offering): bool
    {
        return in_array($offering['status'], self::LIVE, true) && $offering['minutes'] > 0;
    }

    /**
     * @param array<string, mixed>       $row
     * @param array<string, string|null> $meta
     * @return array{id: int, title: string, post_type: string, status: string, minutes: int, most: int, requests: bool, notice: int}
     */
    private static function shape(array $row, array $meta): array
    {
        $days = trim((string) ($meta['booking_request_days'] ?? ''));

        return [
            'id'        => (int) $row['id'],
            'title'     => (string) $row['title'],
            'post_type' => (string) $row['post_type'],
            'status'    => (string) $row['status'],
            'minutes'   => max(0, min(1440, (int) ($meta['booking_minutes'] ?? 0))),
            'most'      => max(0, (int) ($meta['booking_most_people'] ?? 0)),
            // BOOKED BY REQUEST, at least `notice` days ahead (`Bookings\Request`).
            'requests'  => $days !== '' && ctype_digit($days),
            'notice'    => ctype_digit($days) ? min(365, (int) $days) : 0,
        ];
    }
}
