<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Content\Courses;
use Cms\Database\Database;
use Cms\Helpers\Url;
use Cms\Mail\Mailer;
use Cms\Models\Order;
use Cms\Models\Post;
use PDO;

/**
 * WHO MAY OPEN WHICH COURSE (`course_access`, migration 154): one record per
 * member per course, saying how it came and when, which lessons, the account
 * area and the screens staff use all read.
 *
 * ── HOW IT COMES ────────────────────────────────────────────────────────────
 * Bought: a paid order's course line gives its member the course
 * (`fromOrder()`), however the order became paid: the checkout and its
 * gateway, staff moving it to a paid status, a manual order taken as paid, or
 * a guest's order claimed once the member proved its address. Free: a signed
 * -in member takes a course with no price in one click. Granted: staff give it
 * to one member, or to many at once.
 *
 * ── ONCE PER LINE ───────────────────────────────────────────────────────────
 * Each course line of an order gives once (`order_items.access_given_at`): the
 * stamp is taken first, and only by the request that takes it, so two paths
 * paying one order at the same moment give one record, and an order refunded
 * and reinstated gives nothing again. A refund takes nothing away: staff
 * revoke by hand, and restore what they revoked.
 */
final class Access
{
    /** How a record came, in the words staff read. */
    public const SOURCES = [
        'bought'  => 'Bought',
        'free'    => 'Taken free',
        'granted' => 'Given in the admin',
    ];

    /** @var array<string, bool> what `has()` found in this request, forgotten by every change */
    private static array $known = [];

    /** May this member open this course now? Asked once a lesson by an outline, so kept for the request. */
    public static function has(int $memberId, int $courseId): bool
    {
        if ($memberId <= 0 || $courseId <= 0) {
            return false;
        }
        $key = $memberId . ':' . $courseId;
        if (!isset(self::$known[$key])) {
            $stmt = Database::getInstance()->prepare(
                'SELECT 1 FROM course_access WHERE member_id = :m AND course_id = :c AND revoked_at IS NULL LIMIT 1'
            );
            $stmt->execute([':m' => $memberId, ':c' => $courseId]);
            self::$known[$key] = $stmt->fetchColumn() !== false;
        }

        return self::$known[$key];
    }

    /**
     * May this visitor read a page or an entry for members (status `members`,
     * migration 155)? Staff; any member signed in; or, with a course named
     * (`members_course_id`), a member that course is open to. A course since
     * deleted opens it to staff alone. Anything not for members: yes.
     *
     * @param array<string, mixed> $row a row of `posts` or `pages`
     */
    public static function mayRead(array $row): bool
    {
        if ((string) ($row['status'] ?? '') !== 'members' || \Cms\Auth\Auth::check()) {
            return true;
        }
        $member = Member::currentId();
        if ($member === null) {
            return false;
        }
        $course = (int) ($row['members_course_id'] ?? 0);

        return $course <= 0 || self::has($member, $course);
    }

    /**
     * The course a page or an entry for members is for, from its form's
     * `members_course`: one staff can give (`Courses::all()`), or null for any
     * member signed in. Null for every other status, so leaving Members
     * forgets it.
     *
     * @param array<string, mixed> $form
     */
    public static function formCourse(array $form, string $status): ?int
    {
        $id = is_scalar($form['members_course'] ?? null) ? (int) $form['members_course'] : 0;
        if ($status !== 'members' || $id <= 0) {
            return null;
        }
        foreach (Courses::all() as $course) {
            if ($course['id'] === $id) {
                return $id;
            }
        }

        return null;
    }

    /**
     * May this visitor open a library file? A public one, anyone; a private
     * one, whoever is signed in to the admin, and one that came in with a form
     * or a rental only whoever sees those (`Media\Access`); one for members
     * (migration 155), anyone signed in to the admin and a member signed in: when any
     * course lists it in its Files or a lesson's (`Courses::listing()`), a
     * member one of those courses is open to.
     *
     * @param array<string, mixed> $file a row of `attachments`
     */
    public static function mayOpenFile(array $file): bool
    {
        $visibility = (string) ($file['visibility'] ?? 'public');
        if ($visibility === 'public') {
            return true;
        }
        if (\Cms\Auth\Auth::check()) {
            return \Cms\Media\Access::opens($file);
        }
        $member = Member::currentId();
        if ($visibility !== 'members' || $member === null) {
            return false;
        }
        $courses = Courses::listing((int) $file['id']);
        foreach ($courses as $course) {
            if (self::has($member, $course)) {
                return true;
            }
        }

        return $courses === [];
    }

    /** @return array<string, mixed>|null the record, open or revoked */
    public static function record(int $memberId, int $courseId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM course_access WHERE member_id = :m AND course_id = :c LIMIT 1'
        );
        $stmt->execute([':m' => $memberId, ':c' => $courseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * A member's records, newest first, each with its course's title, type and
     * status; `$open` only those they may open now.
     *
     * @return list<array<string, mixed>>
     */
    public static function forMember(int $memberId, bool $open = false): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT a.*, p.title, p.slug, p.post_type, p.status AS course_status, p.lang
               FROM course_access a JOIN posts p ON p.id = a.course_id
              WHERE a.member_id = :m' . ($open ? ' AND a.revoked_at IS NULL' : '') . '
              ORDER BY a.given_at DESC, a.id DESC'
        );
        $stmt->execute([':m' => $memberId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** How many records a course has, open or revoked. */
    public static function countFor(int $courseId): int
    {
        $stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM course_access WHERE course_id = :c');
        $stmt->execute([':c' => $courseId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Give a member a course: a new record ('given'), a revoked one opened
     * again as this source says ('restored'), or nothing for one already open
     * ('already'). `$by` is who did it, blank for the site itself.
     */
    public static function give(int $memberId, int $courseId, string $source, ?int $orderId = null, string $by = ''): string
    {
        if (!isset(self::SOURCES[$source])) {
            throw new \InvalidArgumentException('Unknown source of access: ' . $source);
        }
        self::$known = [];
        $db = Database::getInstance();
        // ONE RECORD PER MEMBER PER COURSE, by the unique key: two requests
        // giving the same course at once make one row, and the second is told
        // it was already there.
        $stmt = $db->prepare(
            'INSERT IGNORE INTO course_access (member_id, course_id, source, order_id, given_by, given_at)
             VALUES (:m, :c, :s, :o, :b, UTC_TIMESTAMP())'
        );
        $stmt->execute([':m' => $memberId, ':c' => $courseId, ':s' => $source, ':o' => $orderId, ':b' => $by]);
        if ($stmt->rowCount() === 1) {
            return 'given';
        }
        $open = $db->prepare(
            "UPDATE course_access SET revoked_at = NULL, revoked_by = '', source = :s, order_id = :o, given_by = :b, given_at = UTC_TIMESTAMP()
              WHERE member_id = :m AND course_id = :c AND revoked_at IS NOT NULL"
        );
        $open->execute([':m' => $memberId, ':c' => $courseId, ':s' => $source, ':o' => $orderId, ':b' => $by]);

        return $open->rowCount() === 1 ? 'restored' : 'already';
    }

    /** Taken away by staff: the record kept, with when and by whom. False if it was not open. */
    public static function revoke(int $memberId, int $courseId, string $by): bool
    {
        self::$known = [];
        $stmt = Database::getInstance()->prepare(
            'UPDATE course_access SET revoked_at = UTC_TIMESTAMP(), revoked_by = :b
              WHERE member_id = :m AND course_id = :c AND revoked_at IS NULL'
        );
        $stmt->execute([':m' => $memberId, ':c' => $courseId, ':b' => $by]);

        return $stmt->rowCount() === 1;
    }

    /** What staff revoked, open again as it came. False if it was not revoked. */
    public static function restore(int $memberId, int $courseId): bool
    {
        self::$known = [];
        $stmt = Database::getInstance()->prepare(
            "UPDATE course_access SET revoked_at = NULL, revoked_by = ''
              WHERE member_id = :m AND course_id = :c AND revoked_at IS NOT NULL"
        );
        $stmt->execute([':m' => $memberId, ':c' => $courseId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * A paid order's course lines give its member their courses, each line
     * once. Nothing for an order not paid or with no member yet: its lines
     * wait, and give when it is paid or claimed. The order notes what it gave.
     *
     * @return list<string> the titles of the courses it opened
     */
    public static function fromOrder(int $orderId, string $by = ''): array
    {
        $order = Order::find($orderId);
        if ($order === null || !in_array((string) $order['status'], Order::PAID, true) || empty($order['member_id'])) {
            return [];
        }
        $db    = Database::getInstance();
        $claim = $db->prepare('UPDATE order_items SET access_given_at = UTC_TIMESTAMP() WHERE id = :id AND access_given_at IS NULL');
        $given = [];
        foreach (Order::items($orderId) as $item) {
            $post = !empty($item['post_id']) ? Post::find((int) $item['post_id']) : null;
            if ($post === null || !Courses::isCourseType((string) $post['post_type']) || $item['access_given_at'] !== null) {
                continue;
            }
            $claim->execute([':id' => (int) $item['id']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            if (self::give((int) $order['member_id'], (int) $post['id'], 'bought', $orderId, $by) !== 'already') {
                $given[] = (string) $post['title'];
            }
        }
        if ($given !== []) {
            Order::addNote($orderId, 'Access given to ' . implode(', ', $given) . '.', false, $by !== '' ? $by : 'Shop');
        }

        return $given;
    }

    /**
     * Every paid order of the member's whose course lines have not given yet:
     * for orders just made theirs (`Member::claimOrders()`). Returns how many
     * courses were opened.
     */
    public static function fromOrdersOf(int $memberId): int
    {
        $types = Courses::courseTypes();
        if ($types === []) {
            return 0;
        }
        $in   = implode(', ', array_fill(0, count($types), '?'));
        $stmt = Database::getInstance()->prepare(
            "SELECT DISTINCT o.id FROM orders o
               JOIN order_items i ON i.order_id = o.id AND i.access_given_at IS NULL
               JOIN posts p ON p.id = i.post_id AND p.post_type IN ($in)
              WHERE o.member_id = ? AND o.status IN ('" . implode("', '", Order::PAID) . "')"
        );
        $stmt->execute([...$types, $memberId]);
        $opened = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $opened += count(self::fromOrder((int) $id));
        }

        return $opened;
    }

    /** The email telling a member a course is open to them, with its address. */
    public static function tell(int $memberId, int $courseId): bool
    {
        $member = Member::find($memberId);
        $course = Post::find($courseId);
        if ($member === null || $course === null) {
            return false;
        }
        $mail = self::compose($member, $course);

        return Mailer::send([(string) $member['email']], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading']]);
    }

    /**
     * The email telling a member a course is open, worded as Settings →
     * Email → Emails has it (`Mail\Emails`), with the course's address.
     *
     * @param array<string, mixed> $member
     * @param array<string, mixed> $course
     * @return array{subject: string, heading: string, text: string}
     */
    public static function compose(array $member, array $course): array
    {
        $name   = trim((string) ($member['name'] ?? ''));
        $filled = \Cms\Mail\Emails::fill('course-open', ['site' => Links::site(), 'name' => $name,
            'first name' => \Cms\Mail\Emails::firstName($name), 'course' => (string) $course['title']]);

        return ['subject' => $filled['subject'], 'heading' => $filled['heading'],
            'text' => \Cms\Mail\Emails::text($filled, Url::entry($course), Links::signature())];
    }
}
