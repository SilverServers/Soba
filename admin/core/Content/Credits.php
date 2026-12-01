<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Database\Database;
use Cms\Models\User;
use PDO;

/**
 * WHO IS CREDITED ON A COURSE, AND THEIR SHARE OF ITS SALES (migration 161).
 *
 * A staff account credited on a course holds a share of its net sales in
 * basis points (1250 is 12.5%), paid less refunded and rounded down to the
 * cent (`Commerce\CreditSales`). A course credits as many people as it likes,
 * and their shares need not add to anything. Only an administrator sets them,
 * on the course's screen, so no one sets their own. A Course author sees and
 * edits only the courses they are credited on, with their modules and lessons
 * (`reaches()`, from `Auth::canChange()`), and anyone credited reads their own
 * figures on Sales by person. Soba reports the figures; it never moves money.
 *
 * Basis points, as money is cents: no float touches what someone is owed.
 */
final class Credits
{
    /** A whole course's sales, in basis points. */
    public const ALL = 10000;

    /** @var array<int, list<int>> each account's credited courses, read once a request */
    private static array $courses = [];

    /**
     * A course's credits, largest share first, each with its person.
     *
     * @return list<array{user_id: int, share_bp: int, name: string, email: string, role: string}>
     */
    public static function forCourse(int $courseId): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT c.user_id, c.share_bp, u.username, u.display_name, u.email, u.role
               FROM course_credits c JOIN users u ON u.id = c.user_id
              WHERE c.course_id = ? ORDER BY c.share_bp DESC, u.username');
        $stmt->execute([$courseId]);

        return array_map(static fn (array $r): array => [
            'user_id'  => (int) $r['user_id'],
            'share_bp' => (int) $r['share_bp'],
            'name'     => User::displayName($r),
            'email'    => (string) $r['email'],
            'role'     => (string) $r['role'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The courses an account is credited on, by id. @return list<int> */
    public static function coursesOf(int $userId): array
    {
        if (!isset(self::$courses[$userId])) {
            $stmt = Database::getInstance()->prepare('SELECT course_id FROM course_credits WHERE user_id = ? ORDER BY course_id');
            $stmt->execute([$userId]);
            self::$courses[$userId] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        return self::$courses[$userId];
    }

    /**
     * Whether an account is credited on an entry's course: the course itself,
     * or a module or lesson of it.
     *
     * @param array<string, mixed> $entry
     */
    public static function reaches(array $entry, int $userId): bool
    {
        $type   = (string) ($entry['post_type'] ?? '');
        $course = Courses::isCourseType($type) ? $entry : Courses::courseOf($entry);

        return $course !== null && in_array((int) $course['id'], self::coursesOf($userId), true);
    }

    /**
     * The accounts a course may credit, by name: every staff account not
     * suspended.
     *
     * @return array<int, string> id => name
     */
    public static function people(): array
    {
        $out = [];
        foreach (Database::getInstance()->query('SELECT id, username, display_name FROM users WHERE suspended_at IS NULL ORDER BY COALESCE(NULLIF(display_name, \'\'), username)')
                     ->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = User::displayName($r);
        }

        return $out;
    }

    /**
     * A course's credits as posted from its screen, read and checked: each
     * credited person's share, those ticked to remove left out, and the one
     * added; or what is wrong, in words.
     *
     * @param array<mixed> $posted `credit[{user}]`, `credit_remove[{user}]`, `credit_add_user`, `credit_add_share`
     * @return array{rows: array<int, int>, problems: list<string>}
     */
    public static function fromPost(array $posted, int $courseId): array
    {
        $people   = self::people();
        $rows     = [];
        $problems = [];
        $remove   = is_array($posted['credit_remove'] ?? null) ? array_map('intval', array_keys($posted['credit_remove'])) : [];
        foreach (is_array($posted['credit'] ?? null) ? $posted['credit'] : [] as $user => $share) {
            $user = (int) $user;
            if (in_array($user, $remove, true)) {
                continue;
            }
            $bp = is_string($share) ? self::fromInput($share) : null;
            if ($bp === null) {
                $problems[] = 'The share for ' . ($people[$user] ?? 'that person') . ' is not a percentage from 0 to 100, to two places at most.';
                continue;
            }
            $rows[$user] = $bp;
        }
        $add = (int) ($posted['credit_add_user'] ?? 0);
        if ($add > 0) {
            $bp = self::fromInput((string) ($posted['credit_add_share'] ?? ''));
            if (!isset($people[$add])) {
                $problems[] = 'The person to credit is not a staff account that can sign in.';
            } elseif (isset($rows[$add])) {
                $problems[] = $people[$add] . ' is credited on this course already.';
            } elseif ($bp === null) {
                $problems[] = 'The share for ' . $people[$add] . ' is not a percentage from 0 to 100, to two places at most.';
            } else {
                $rows[$add] = $bp;
            }
        }
        foreach (array_keys($rows) as $user) {
            if (!isset($people[$user]) && !in_array($user, array_column(self::forCourse($courseId), 'user_id'), true)) {
                $problems[] = 'Someone credited is not a staff account.';
                unset($rows[$user]);
            }
        }

        return ['rows' => $rows, 'problems' => $problems];
    }

    /**
     * A course's credits replaced by these, in one go.
     *
     * @param array<int, int> $rows user id => share in basis points
     */
    public static function set(int $courseId, array $rows): void
    {
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM course_credits WHERE course_id = ?')->execute([$courseId]);
            $add = $db->prepare('INSERT INTO course_credits (course_id, user_id, share_bp) VALUES (?, ?, ?)');
            foreach ($rows as $user => $bp) {
                $add->execute([$courseId, (int) $user, max(0, min(self::ALL, (int) $bp))]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        self::$courses = [];
    }

    /** A share as it reads: "12.5%" from 1250. */
    public static function label(int $bp): string
    {
        return self::percent($bp) . '%';
    }

    /** A share as its box holds it: "12.5" from 1250, digits alone, so no float rounds it. */
    public static function percent(int $bp): string
    {
        $bp   = max(0, $bp);
        $part = rtrim(str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($bp, 100) . ($part !== '' ? '.' . $part : '');
    }

    /** A share as it is typed ("12.5", "12,5", "12.5%"), in basis points; '' is 0; null when it is not 0 to 100. */
    public static function fromInput(string $raw): ?int
    {
        $raw = trim(str_replace(['%', ',', ' '], ['', '.', ''], $raw));
        if ($raw === '') {
            return 0;
        }
        if (preg_match('/^\d{1,3}(\.\d{1,2})?$/', $raw) !== 1) {
            return null;
        }
        [$whole, $part] = array_pad(explode('.', $raw), 2, '');
        $bp = (int) $whole * 100 + (int) str_pad($part, 2, '0');

        return $bp <= self::ALL ? $bp : null;
    }
}
