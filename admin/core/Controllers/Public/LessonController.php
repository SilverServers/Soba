<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Auth\Auth;
use Cms\Content\Courses;
use Cms\Helpers\Template;
use Cms\Helpers\Theme;
use Cms\Helpers\Url;
use Cms\Http\Cache;
use Cms\Models\Meta;
use Cms\Models\Post;
use Cms\Security\Session;
use Cms\SEO\Head;

/**
 * /{course type}/{course}/{lesson} — ONE LESSON OF A COURSE (`Content\Courses`).
 *
 * Found within its course alone, so two courses may each have an
 * "Introduction". A lesson this visitor may not open (`Courses::canOpen()`)
 * sends them to the course's own page with a sentence saying why: never to a
 * sign-in form, since the course's page is where its way in is. Staff read
 * every lesson, the course's and the lesson's status notwithstanding, and are
 * told they are reading as staff.
 *
 * ── A THEME DRAWS IT ────────────────────────────────────────────────────────
 * `lesson-{course type}.php`, then `lesson.php`, inside `base.php`, found as
 * every body is; or a whole-page theme's `lesson` template, given the same:
 * `$course`, `$lesson`, `$outline` (`Courses::outline()`), `$previous` and
 * `$next` (among the lessons this visitor may open), `$video` (the embed as
 * pasted), `$minutes`, `$files`, `$courseUrl` and `$staffPreview`.
 */
class LessonController
{
    public function __construct(private string $courseType = '')
    {
    }

    public function show(array $vars = []): void
    {
        $found  = Courses::find($this->courseType, (string) ($vars['course'] ?? ''), (string) ($vars['lesson'] ?? ''));
        $course = $found['course'];
        $lesson = $found['lesson'];
        $staff  = Auth::check();

        // A COURSE OR LESSON NOT AT ITS ADDRESS is not found, but by staff; an
        // Unlisted one is read by whoever has its address (`Post::reachable()`).
        if ($course === null || $lesson === null || (!$staff && (!Post::reachable($course) || !Post::reachable($lesson)))) {
            Template::notFound($this->courseType);
            return;
        }
        $module = Post::find((int) $lesson['parent_id']);
        if (!$staff && ($module === null || !Post::reachable($module))) {
            Template::notFound($this->courseType);
            return;
        }

        $meta = Meta::getAll((int) $lesson['id']);
        // IN A STATIC COPY, the members gate rather than a redirect the copy
        // cannot follow: it leaves the lesson out, as a page for members.
        if (!Courses::canOpen($lesson, $course, $meta) && defined('CMS_EXPORT')) {
            \Cms\Members\Gate::draw(['title' => (string) $lesson['title'], 'members_course_id' => Courses::accessId($course)], Courses::url($lesson, $course));
            return;
        }
        if (!Courses::canOpen($lesson, $course, $meta)) {
            // HOW TO GET IN, said on the course's page: sign in or buy it, or
            // start it free, or ask, as the course is sold; the course called
            // what its type calls it ("the online workshop", `Courses::noun()`).
            $member = \Cms\Members\Member::currentId() !== null;
            $noun   = Courses::noun((string) $course['post_type']);
            $how    = Courses::byArrangement((int) $course['id']) ? ' Access to it is arranged with us: please get in touch.'
                : (Courses::isFree($course)
                    ? ($member ? ' The ' . $noun . ' is free: start it here.' : ' The ' . $noun . ' is free: sign in, or make an account, to start it.')
                    : ($member ? ' Buy the ' . $noun . ' to read it.' : ' Buy the ' . $noun . ' to read it, or sign in if it is yours.'));
            Session::ensure();
            $_SESSION['shop_notice'] = ['text' => '"' . $lesson['title'] . '" is for the ' . $noun . '\'s members.' . $how, 'tone' => 'success', 'basket' => false];
            header('Location: ' . Url::entry($course), true, 303);
            exit;
        }

        $free = ($meta['lesson_free_preview'] ?? '') === '1';
        // A FREE PREVIEW IS THE COURSE'S OWN WORD TO THE WORLD: kept and
        // found like any page. Any other lesson is one person's to read, and
        // never kept or indexed for anyone else.
        if (!$free || $staff) {
            Cache::noStore(true);
        }
        $courseUrl  = Url::entry($course);
        $outline    = Courses::outline($course);
        $neighbours = Courses::neighbours($lesson, $course);
        Head::set([
            'title'     => (string) $lesson['title'] . ' — ' . (string) $course['title'],
            'canonical' => Courses::url($lesson, $course),
            'robots'    => $free && !$staff ? 'index, follow' : 'noindex, nofollow',
        ]);

        $vars = [
            'course'       => $course,
            'lesson'       => $lesson,
            'module'       => $module,
            'outline'      => $outline,
            'previous'     => $neighbours['previous'],
            'next'         => $neighbours['next'],
            'video'        => (string) ($meta['lesson_video'] ?? ''),
            'minutes'      => max(0, (int) ($meta['lesson_duration'] ?? 0)),
            'files'        => Courses::files((int) $lesson['id'], 'lesson_files'),
            'courseUrl'    => $courseUrl,
            'freePreview'  => $free,
            'staffPreview' => $staff,
            // A MEMBER THE COURSE IS OPEN TO marks it done (`Members\Progress`);
            // staff and a reader of a free preview do not.
            'canMark'      => $canMark = !$staff && \Cms\Members\Access::has((int) \Cms\Members\Member::currentId(), Courses::accessId($course)),
            'done'         => $canMark && isset(\Cms\Members\Progress::done((int) \Cms\Members\Member::currentId(), $course)[(int) $lesson['id']]),
        ];
        $whole = Theme::template('lesson', $this->courseType);
        if ($whole !== null) {
            Theme::render($whole, $vars);
            return;
        }

        $pageTitle = (string) $lesson['title'];
        extract($vars, EXTR_SKIP);
        ob_start();
        require Template::locate('lesson-' . $this->courseType . '.php', 'lesson.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }
}
