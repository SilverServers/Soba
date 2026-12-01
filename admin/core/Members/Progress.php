<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Content\Courses;
use Cms\Database\Database;
use PDO;

/**
 * A MEMBER'S PROGRESS THROUGH A COURSE (`lesson_progress`, migration 156):
 * the lessons they have marked done. Only a member a course is open to marks
 * its lessons (`Access::has()`); staff reading a lesson write nothing.
 *
 * ── THE NEXT LESSON IS THE FIRST NOT DONE ───────────────────────────────────
 * In the course's order, not the one after the last marked: a member who
 * does the third lesson first is still sent to the first. `summary()` counts
 * the lessons on the site now, so a lesson added later is one more to do.
 */
final class Progress
{
    /** Mark a lesson done (`$done`) or not done again, for a member. */
    public static function mark(int $memberId, int $lessonId, bool $done): void
    {
        $db = Database::getInstance();
        if ($done) {
            $db->prepare('INSERT IGNORE INTO lesson_progress (member_id, lesson_id, completed_at) VALUES (:m, :l, UTC_TIMESTAMP())')
               ->execute([':m' => $memberId, ':l' => $lessonId]);
            return;
        }
        $db->prepare('DELETE FROM lesson_progress WHERE member_id = :m AND lesson_id = :l')
           ->execute([':m' => $memberId, ':l' => $lessonId]);
    }

    /**
     * The lessons of a course a member has marked done, by id.
     *
     * @return array<int, true>
     */
    public static function done(int $memberId, array $course): array
    {
        if ($memberId <= 0) {
            return [];
        }
        $ids = [];
        foreach (Courses::curriculum($course, true) as $part) {
            foreach ($part['lessons'] as $lesson) {
                $ids[] = (int) $lesson['id'];
            }
        }
        if ($ids === []) {
            return [];
        }
        $in   = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Database::getInstance()->prepare("SELECT lesson_id FROM lesson_progress WHERE member_id = ? AND lesson_id IN ($in)");
        $stmt->execute([$memberId, ...$ids]);

        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * How far a member is through a course: lessons done of the lessons on
     * the site, and the first not done in the course's order (null when all
     * are). The same whoever asks, the member or staff.
     *
     * @return array{done: int, total: int, next: array{id: int, title: string, url: string}|null}
     */
    public static function summary(int $memberId, array $course): array
    {
        $done  = self::done($memberId, $course);
        $total = 0;
        $count = 0;
        $next  = null;
        foreach (Courses::curriculum($course, true) as $part) {
            foreach ($part['lessons'] as $lesson) {
                $total++;
                if (isset($done[(int) $lesson['id']])) {
                    $count++;
                } elseif ($next === null) {
                    $next = ['id' => (int) $lesson['id'], 'title' => (string) $lesson['title'], 'url' => Courses::url($lesson, $course)];
                }
            }
        }

        return ['done' => $count, 'total' => $total, 'next' => $next];
    }

    /**
     * Every member's progress through a course they have, for staff: by
     * member id, lessons done.
     *
     * @return array<int, int>
     */
    public static function countsFor(array $course): array
    {
        $ids = [];
        foreach (Courses::curriculum($course, true) as $part) {
            foreach ($part['lessons'] as $lesson) {
                $ids[] = (int) $lesson['id'];
            }
        }
        if ($ids === []) {
            return [];
        }
        $in   = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Database::getInstance()->prepare("SELECT member_id, COUNT(*) FROM lesson_progress WHERE lesson_id IN ($in) GROUP BY member_id");
        $stmt->execute($ids);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }
}
