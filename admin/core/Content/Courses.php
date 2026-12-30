<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Auth\Auth;
use Cms\Commerce\Product;
use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Helpers\Url;
use Cms\Helpers\Words;
use Cms\Members\Access;
use Cms\Members\Member;
use Cms\Models\Media;
use Cms\Models\Meta;
use Cms\Models\Post;
use Cms\Site\Language;
use Cms\Site\Words as Phrases;
use PDO;

/**
 * A COURSE, ITS MODULES AND ITS LESSONS — three content types with the Course,
 * Module and Lesson archetypes (`ContentType\ArchetypeDefaults`), each an
 * ordinary type the admin edits and deletes like any other: a module belongs
 * to a course and a lesson to a module (`parent_type`), each in the order the
 * course's curriculum gives it (`menu_order`, `Post::setOrder()`).
 *
 * ── A LESSON'S ADDRESS IS ITS COURSE'S ──────────────────────────────────────
 * `/{course type}/{course}/{lesson}`: a lesson type has no address of its own
 * (`Registry::hasPages()` is false for it), and `Url::entryPath()` asks
 * `path()` for one. Its slug is unique within its course, not across the site
 * (`posts.slug_scope`, migration 153): two courses may each have an
 * "Introduction".
 *
 * ── WHO OPENS A LESSON ──────────────────────────────────────────────────────
 * `canOpen()`: a lesson ticked Free preview opens to everyone, every lesson to
 * staff, who read it without being counted, and every lesson to a member the
 * course is open to (`Members\Access`). Anyone else at one is sent to the
 * course's page, told how to get in.
 *
 * ── WHAT A THEME IS GIVEN ───────────────────────────────────────────────────
 * `outline()`: each module with its lessons, each lesson's address, minutes,
 * free preview and whether this visitor may open it; the counts and minutes in
 * all; and the course's files. `neighbours()`: the lessons before and after
 * one, among those the visitor may open.
 */
final class Courses
{
    /** @var array<int, array<string, mixed>|null> course id by lesson id, for this request */
    private static array $courseOf = [];

    // ── The types ───────────────────────────────────────────────────────────

    public static function isCourseType(string $key): bool
    {
        return self::has($key, 'course');
    }

    public static function isModuleType(string $key): bool
    {
        return self::has($key, 'module');
    }

    public static function isLessonType(string $key): bool
    {
        return self::has($key, 'lesson');
    }

    /** The module type that belongs to this course type, or null. */
    public static function moduleTypeOf(string $courseKey): ?string
    {
        return self::childTypeWith($courseKey, 'module');
    }

    /** The lesson type that belongs to this module type, or null. */
    public static function lessonTypeOf(string $moduleKey): ?string
    {
        return self::childTypeWith($moduleKey, 'lesson');
    }

    /** The course type a lesson type's modules belong to, or null. */
    public static function courseTypeOfLesson(string $lessonKey): ?string
    {
        $module = Registry::parentOf($lessonKey);
        $course = $module !== null ? Registry::parentOf((string) $module['key']) : null;

        return $course !== null && self::isCourseType((string) $course['key']) ? (string) $course['key'] : null;
    }

    // ── A course's entries ──────────────────────────────────────────────────

    /**
     * The course a module or lesson entry belongs to, or null.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>|null
     */
    public static function courseOf(array $entry): ?array
    {
        $id = (int) ($entry['id'] ?? 0);
        if (array_key_exists($id, self::$courseOf)) {
            return self::$courseOf[$id];
        }
        $type = (string) ($entry['post_type'] ?? '');
        $course = null;
        if (self::isModuleType($type)) {
            $course = !empty($entry['parent_id']) ? Post::find((int) $entry['parent_id']) : null;
        } elseif (self::isLessonType($type)) {
            $module = !empty($entry['parent_id']) ? Post::find((int) $entry['parent_id']) : null;
            $course = $module !== null && !empty($module['parent_id']) ? Post::find((int) $module['parent_id']) : null;
        }
        if ($course !== null && (!self::isCourseType((string) $course['post_type']) || (string) $course['status'] === 'trash')) {
            $course = null;
        }

        return self::$courseOf[$id] = $course;
    }

    /**
     * The slug scope of an entry of `$typeKey` whose parent is `$parentId`: a
     * lesson's is its course's id, every other entry's 0 (migration 153).
     */
    public static function scopeFor(string $typeKey, ?int $parentId): int
    {
        if (!self::isLessonType($typeKey) || $parentId === null || $parentId <= 0) {
            return 0;
        }
        $module = Post::find($parentId);

        return $module !== null && !empty($module['parent_id']) ? (int) $module['parent_id'] : 0;
    }

    /**
     * A lesson's slug kept within the course its module belongs to now: after
     * its parent is saved or it is moved to another module. Unchanged when the
     * course is; else its scope follows the course, its slug made unique there
     * if another lesson of that course has it. Nothing for any other entry.
     */
    public static function rescope(int $id): void
    {
        $lesson = Post::find($id);
        if ($lesson === null || !self::isLessonType((string) $lesson['post_type'])) {
            return;
        }
        $scope = self::scopeFor((string) $lesson['post_type'], !empty($lesson['parent_id']) ? (int) $lesson['parent_id'] : null);
        if ($scope === (int) ($lesson['slug_scope'] ?? 0)) {
            return;
        }
        $slug = Post::slugExists((string) $lesson['slug'], $id, (string) $lesson['lang'], $scope)
            ? Post::generateSlug((string) $lesson['slug'], $id, (string) $lesson['lang'], $scope) : (string) $lesson['slug'];
        Post::update($id, ['slug' => $slug, 'slug_scope' => $scope]);
        unset(self::$courseOf[$id]);
    }

    /**
     * A course's modules, each with its lessons, in their order: every one,
     * for its staff screens; or `$live`, only those on the site.
     *
     * @return list<array{module: array<string, mixed>, lessons: list<array<string, mixed>>}>
     */
    public static function curriculum(array $course, bool $live = false): array
    {
        $moduleType = self::moduleTypeOf((string) $course['post_type']);
        if ($moduleType === null) {
            return [];
        }
        $lessonType = self::lessonTypeOf($moduleType);
        $out        = [];
        foreach (Post::childrenOfType((int) $course['id'], $moduleType) as $module) {
            if ($live && !Post::onSite($module)) {
                continue;
            }
            $lessons = $lessonType !== null ? Post::childrenOfType((int) $module['id'], $lessonType) : [];
            if ($live) {
                $lessons = array_values(array_filter($lessons, [Post::class, 'onSite']));
            }
            $out[] = ['module' => $module, 'lessons' => $lessons];
        }

        return $out;
    }

    /**
     * What a theme draws a course from: each module with its lessons, and for
     * each lesson its address, its minutes, whether it is a free preview,
     * whether this visitor may open it and whether this member has marked it
     * done; the lessons and minutes in all; the first lesson this visitor may
     * open; the course's files; and what its type calls a course, as written
     * and within a sentence (`label()`, `noun()`).
     *
     * @return array{modules: list<array<string, mixed>>, lessons: int, minutes: int, first: array<string, mixed>|null, files: list<array<string, mixed>>, label: string, noun: string}
     */
    public static function outline(array $course): array
    {
        $live    = !Auth::check();
        // WHAT THIS MEMBER HAS DONE, when the course is open to them (`Members\Progress`).
        $member  = (int) Member::currentId();
        $done    = $member > 0 && Access::has($member, self::accessId($course)) ? \Cms\Members\Progress::done($member, $course) : [];
        $ids     = [];
        $tree    = self::curriculum($course, $live);
        foreach ($tree as $part) {
            foreach ($part['lessons'] as $lesson) {
                $ids[] = (int) $lesson['id'];
            }
        }
        $meta    = $ids !== [] ? Meta::getAllFor($ids) : [];
        $modules = [];
        $count   = 0;
        $minutes = 0;
        $first   = null;
        foreach ($tree as $part) {
            $m       = $part['module'];
            $lessons = [];
            foreach ($part['lessons'] as $lesson) {
                $lm       = $meta[(int) $lesson['id']] ?? [];
                $mins     = max(0, (int) ($lm['lesson_duration'] ?? 0));
                $open     = self::canOpen($lesson, $course, $lm);
                $item     = [
                    'id'           => (int) $lesson['id'],
                    'title'        => (string) $lesson['title'],
                    'slug'         => (string) $lesson['slug'],
                    'url'          => self::url($lesson, $course),
                    'minutes'      => $mins,
                    'free_preview' => ($lm['lesson_free_preview'] ?? '') === '1',
                    'open'         => $open,
                    'done'         => isset($done[(int) $lesson['id']]),
                ];
                $lessons[] = $item;
                $count++;
                $minutes += $mins;
                if ($first === null && $open) {
                    $first = $item;
                }
            }
            $modules[] = [
                'id'      => (int) $m['id'],
                'title'   => (string) $m['title'],
                'summary' => (string) ($m['excerpt'] ?? ''),
                'image'   => !empty($m['featured_image_id']) ? (int) $m['featured_image_id'] : null,
                'lessons' => $lessons,
                'minutes' => array_sum(array_column($lessons, 'minutes')),
            ];
        }

        return [
            'modules' => $modules,
            'lessons' => $count,
            'minutes' => $minutes,
            'first'   => $first,
            'files'   => self::files((int) $course['id'], 'course_files'),
            'label'   => self::label((string) $course['post_type']),
            'noun'    => self::noun((string) $course['post_type']),
        ];
    }

    /**
     * The lessons before and after this one, in the course's order, among
     * those this visitor may open: a Next that sends someone to a locked
     * lesson is a door they cannot walk through.
     *
     * @return array{previous: array<string, mixed>|null, next: array<string, mixed>|null}
     */
    public static function neighbours(array $lesson, array $course): array
    {
        $flat = [];
        foreach (self::outline($course)['modules'] as $module) {
            foreach ($module['lessons'] as $item) {
                $flat[] = $item;
            }
        }
        $previous = null;
        $next     = null;
        foreach ($flat as $i => $item) {
            if ($item['id'] !== (int) $lesson['id']) {
                continue;
            }
            for ($j = $i - 1; $j >= 0; $j--) {
                if ($flat[$j]['open']) {
                    $previous = $flat[$j];
                    break;
                }
            }
            for ($j = $i + 1, $n = count($flat); $j < $n; $j++) {
                if ($flat[$j]['open']) {
                    $next = $flat[$j];
                    break;
                }
            }
            break;
        }

        return ['previous' => $previous, 'next' => $next];
    }

    // ── Who opens what ──────────────────────────────────────────────────────

    /**
     * May this visitor open the lesson? A free preview, anyone; any lesson,
     * staff, and a member the course is open to.
     *
     * @param array<string, string|null>|null $meta the lesson's, when already read
     */
    public static function canOpen(array $lesson, array $course, ?array $meta = null): bool
    {
        if (Auth::check()) {
            return true;
        }
        $free = $meta !== null ? ($meta['lesson_free_preview'] ?? '') : (string) (Meta::get((int) $lesson['id'], 'lesson_free_preview') ?? '');

        return $free === '1' || Access::has((int) Member::currentId(), self::accessId($course));
    }

    /**
     * The course an access record names: a translation's is its original's,
     * which is the one sold (`Content\Translation`).
     */
    public static function accessId(array $course): int
    {
        $original = (int) ($course['translation_of'] ?? 0);

        return $original > 0 ? $original : (int) $course['id'];
    }

    /**
     * Is the course free to take: not by arrangement, and either not sold at
     * all (its type is not a Product) or priced at nothing? A course whose
     * price is left empty is not finished being set up, as any product is
     * (`Commerce\Product::fromPost()`), and is neither sold nor free.
     */
    /**
     * What a course lacks to be published as finished, in words: lessons, a
     * price (one sold and not by arrangement, its price left empty), a
     * picture. Its editor asks before it is published without them.
     *
     * @param array<string, mixed> $course
     * @return list<string>
     */
    public static function missing(array $course): array
    {
        $out     = [];
        $lessons = array_sum(array_map(static fn (array $m): int => count($m['lessons']), self::curriculum($course)));
        if ($lessons === 0) {
            $out[] = 'no lessons';
        }
        // ITS PRICE AS TYPED, not `Product::fromPost()`, which sells nothing
        // not yet on the site, as this course is not.
        if (self::has((string) $course['post_type'], 'product') && !self::byArrangement((int) $course['id'])
            && \Cms\Commerce\Money::parse((string) (Meta::get((int) $course['id'], Product::PRICE) ?? '')) === null) {
            $out[] = 'no price';
        }
        if ((int) ($course['featured_image_id'] ?? 0) <= 0) {
            $out[] = 'no picture';
        }

        return $out;
    }

    public static function isFree(array $course): bool
    {
        if (self::byArrangement((int) $course['id'])) {
            return false;
        }
        if (!self::has((string) $course['post_type'], 'product')) {
            return true;
        }
        $product = Product::fromPost($course);

        return $product !== null && (int) $product['price'] === 0;
    }

    /**
     * Every course staff can give, in every course type, by title: the
     * originals (a translation's access is its original's), none in the trash.
     *
     * @return list<array{id: int, title: string, post_type: string, status: string}>
     */
    public static function all(): array
    {
        $types = self::courseTypes();
        if ($types === []) {
            return [];
        }
        $in   = implode(', ', array_fill(0, count($types), '?'));
        $stmt = Database::getInstance()->prepare(
            "SELECT id, title, post_type, status FROM posts
              WHERE post_type IN ($in) AND status <> 'trash' AND (translation_of IS NULL OR translation_of = 0)
              ORDER BY title, id"
        );
        $stmt->execute($types);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'title' => (string) $r['title'],
            'post_type' => (string) $r['post_type'], 'status' => (string) $r['status']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The courses whose Files, or whose lessons' Files, list a library file
     * (`course_files`, `lesson_files`, each row's `file` kept as a string by
     * the repeater), by the id an access record names: for a file for
     * members (`Members\Access::mayOpenFile()`).
     *
     * @return list<int>
     */
    public static function listing(int $fileId): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT p.* FROM post_meta m JOIN posts p ON p.id = m.post_id
              WHERE m.meta_key IN ('course_files', 'lesson_files') AND m.meta_value LIKE :pattern AND p.status <> 'trash'"
        );
        $stmt->execute([':pattern' => '%"file":"' . $fileId . '"%']);
        $courses = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $course = self::isCourseType((string) $row['post_type']) ? $row
                : (self::isLessonType((string) $row['post_type']) ? self::courseOf($row) : null);
            if ($course !== null) {
                $courses[] = self::accessId($course);
            }
        }

        return array_values(array_unique($courses));
    }

    /** @return list<string> every type with the Course archetype */
    public static function courseTypes(): array
    {
        return array_values(array_filter(array_map('strval', array_keys(Registry::all())), [self::class, 'isCourseType']));
    }

    // ── What a course is called ─────────────────────────────────────────────

    /**
     * A COURSE'S NAME FOR ITS KIND, where the CMS speaks to members: its
     * type's own Singular label, or its plural, as Structure → Content types
     * writes it ("Online workshop"). With no type, or one that is not a course
     * type, the site's one course type's; "Course" where it has several or none.
     */
    public static function label(?string $typeKey = null, bool $plural = false): string
    {
        if ($typeKey === null || !self::isCourseType($typeKey)) {
            $types   = self::courseTypes();
            $typeKey = count($types) === 1 ? $types[0] : null;
        }
        $type  = $typeKey !== null ? Registry::get($typeKey) : null;
        $label = $type !== null ? trim(Phrases::typeLabel($type, !$plural)) : '';

        return $label !== '' ? $label : Phrases::label($plural ? 'courses' : 'course');
    }

    /** The same within a sentence, lower-cased: "Buy the online workshop". */
    public static function noun(?string $typeKey = null, bool $plural = false): string
    {
        return mb_strtolower(self::label($typeKey, $plural));
    }

    /** The same with its article, as a sentence begins: "An online workshop". */
    public static function aNoun(?string $typeKey = null): string
    {
        $noun = self::noun($typeKey);
        // "A" and "an" are English's own: another language's sentence has the name alone.
        if (Language::visiting() && !str_starts_with(Language::current(), 'en')) {
            return mb_strtoupper(mb_substr($noun, 0, 1)) . mb_substr($noun, 1);
        }

        return ucfirst(Words::a($noun)) . ' ' . $noun;
    }

    /**
     * Why this entry may not go to the trash or be deleted, or null: a course
     * that has been sold, or given to anyone, is archived instead (set to
     * Private), so the books keep their line and those it was opened to keep
     * their record of it.
     */
    public static function removalRefused(array $post): ?string
    {
        if (!self::isCourseType((string) ($post['post_type'] ?? ''))) {
            return null;
        }
        if (self::sold((int) $post['id'])) {
            return '"' . (string) $post['title'] . '" has been sold, so it cannot go to the trash: set its Status to Private to take it off the site.';
        }
        if (Access::countFor((int) $post['id']) > 0) {
            return '"' . (string) $post['title'] . '" has been opened to members, so it cannot go to the trash: set its Status to Private to take it off the site.';
        }

        return null;
    }

    /**
     * A copy of a course takes its curriculum: each module and lesson, in its
     * order, with its fields and its status, its lessons' addresses as they
     * were, unique within the new course (`slug_scope`). The trash stays
     * behind.
     *
     * @param array<string, mixed> $course the original
     */
    public static function copyCurriculum(array $course, int $newCourseId, int $authorId): void
    {
        foreach (self::curriculum($course) as $part) {
            $moduleId = self::copyPart($part['module'], $newCourseId, $authorId, 0);
            foreach ($part['lessons'] as $lesson) {
                self::copyPart($lesson, $moduleId, $authorId, $newCourseId);
            }
        }
    }

    /** @param array<string, mixed> $entry */
    private static function copyPart(array $entry, int $parentId, int $authorId, int $scope): int
    {
        $id = Post::create([
            'post_type'         => (string) $entry['post_type'],
            'title'             => (string) $entry['title'],
            'slug'              => $scope > 0 && !Post::slugExists((string) $entry['slug'], null, (string) $entry['lang'], $scope)
                                     ? (string) $entry['slug'] : Post::generateSlug((string) $entry['title'], null, (string) $entry['lang'], $scope),
            'slug_scope'        => $scope,
            'lang'              => (string) $entry['lang'],
            'content'           => (string) ($entry['content'] ?? ''),
            'excerpt'           => $entry['excerpt'] ?? null,
            'status'            => (string) $entry['status'],
            'featured_image_id' => $entry['featured_image_id'] ?? null,
            'menu_order'        => (int) ($entry['menu_order'] ?? 0),
            'author_id'         => $authorId,
        ]);
        Post::setParent($id, $parentId);
        foreach (Meta::getAll((int) $entry['id']) as $key => $value) {
            Meta::set($id, (string) $key, $value);
        }

        return $id;
    }

    /** Is the course shown and never sold, its access given by staff alone? */
    public static function byArrangement(int $courseId): bool
    {
        return (string) (Meta::get($courseId, 'course_by_arrangement') ?? '') === '1';
    }

    /** Has the course been sold: is it on any order? */
    public static function sold(int $courseId): bool
    {
        $stmt = Database::getInstance()->prepare('SELECT 1 FROM order_items WHERE post_id = :id LIMIT 1');
        $stmt->execute([':id' => $courseId]);

        return $stmt->fetchColumn() !== false;
    }

    // ── Addresses ───────────────────────────────────────────────────────────

    /** A lesson's address, through its course; '' for one that belongs to no course. */
    public static function url(array $lesson, ?array $course = null): string
    {
        $course ??= self::courseOf($lesson);

        return $course === null ? '' : Url::entry(self::asEntry($lesson, $course));
    }

    /** A lesson's path, `/{course type}/{course}/{lesson}`, in its language; '' with no course. */
    public static function path(array $lesson, ?array $course = null): string
    {
        $course ??= self::courseOf($lesson);

        return $course === null ? '' : Url::entryPath(self::asEntry($lesson, $course));
    }

    /**
     * THE COURSE'S ADDRESS WITH THE LESSON'S SLUG AFTER ITS OWN, built by the
     * one builder of an entry's address, so the language prefix and the
     * trailing slash Settings → Permalinks asks for are as every address's.
     *
     * @return array<string, mixed>
     */
    private static function asEntry(array $lesson, array $course): array
    {
        return ['post_type' => (string) $course['post_type'], 'lang' => (string) ($course['lang'] ?? ''),
                'slug' => (string) $course['slug'] . '/' . (string) $lesson['slug']];
    }

    /**
     * The course of this type at `$courseSlug`, and its lesson at
     * `$lessonSlug`, or nulls. The lesson is found within the course alone.
     *
     * @return array{course: array<string, mixed>|null, lesson: array<string, mixed>|null}
     */
    public static function find(string $courseType, string $courseSlug, string $lessonSlug): array
    {
        $course = Post::findBySlug($courseSlug);
        if ($course === null || (string) $course['post_type'] !== $courseType) {
            return ['course' => null, 'lesson' => null];
        }
        $moduleType = self::moduleTypeOf($courseType);
        $lessonType = $moduleType !== null ? self::lessonTypeOf($moduleType) : null;
        if ($lessonType === null) {
            return ['course' => $course, 'lesson' => null];
        }
        $stmt = Database::getInstance()->prepare(
            "SELECT l.* FROM posts l JOIN posts m ON m.id = l.parent_id
              WHERE l.post_type = :lt AND l.slug = :slug AND l.slug_scope = :course AND m.parent_id = :course2
                AND l.status != 'trash' AND l.lang = :lang LIMIT 1"
        );
        $stmt->execute([':lt' => $lessonType, ':slug' => $lessonSlug, ':course' => (int) $course['id'],
                        ':course2' => (int) $course['id'], ':lang' => (string) $course['lang']]);
        $lesson = $stmt->fetch(PDO::FETCH_ASSOC);

        return ['course' => $course, 'lesson' => $lesson === false ? null : $lesson];
    }

    /**
     * A repeater of files on an entry (`course_files`, `lesson_files`): each
     * row's library file, with the name it is given.
     *
     * @return list<array<string, mixed>>
     */
    public static function files(int $postId, string $key): array
    {
        $rows = json_decode((string) (Meta::get($postId, $key) ?? ''), true);
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $file = is_array($row) ? Media::file($row['file'] ?? null) : null;
            if ($file === null) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $out[] = $file + ['id' => (int) $row['file'], 'title' => $title !== '' ? $title : (string) $file['name']];
        }

        return $out;
    }

    /** Forget what this request has read: for a caller that changed it. */
    public static function reset(): void
    {
        self::$courseOf = [];
    }

    private static function has(string $key, string $archetype): bool
    {
        $type = Registry::get($key);

        return $type !== null && in_array($archetype, (array) ($type['archetypes'] ?? []), true);
    }

    private static function childTypeWith(string $parentKey, string $archetype): ?string
    {
        foreach (Registry::all() as $key => $type) {
            if ((string) ($type['parent_type'] ?? '') === $parentKey && in_array($archetype, (array) ($type['archetypes'] ?? []), true)) {
                return (string) $key;
            }
        }

        return null;
    }
}
