<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Content\Courses;
use Cms\Helpers\Template;
use Cms\Helpers\Theme;
use Cms\Helpers\Url;
use Cms\Http\Cache;
use Cms\Models\Post;
use Cms\SEO\Head;

/**
 * THE MEMBERS GATE: what a page or an entry for members (status `members`,
 * migration 155) answers someone it is not open to (`Access::mayRead()`),
 * at its own address, as a password one answers with its form.
 *
 * It says who the page is for and how to get in: a visitor signs in, or
 * makes an account where anyone can, and comes back here, or goes to the
 * page's course to buy it; a member without the course is sent to it, to buy
 * it or start it free. Never indexed and never kept by a cache, and marked
 * `data-members-gate`, so a static copy leaves the page out, as it does a
 * password one.
 *
 * A whole-page theme draws its own from a `members` template; otherwise the
 * CMS's `members-gate.php`, inside `base.php`.
 */
final class Gate
{
    /**
     * @param array<string, mixed> $row       the page's or entry's row
     * @param string               $canonical its address
     * @param string|null          $typeKey   an entry's type, for a whole-page theme's own template
     */
    public static function draw(array $row, string $canonical, ?string $typeKey = null): void
    {
        $course = !empty($row['members_course_id']) ? Post::find((int) $row['members_course_id']) : null;
        if ($course !== null && !Post::reachable($course)) {
            $course = null;
        }
        $here = (string) (parse_url($canonical, PHP_URL_PATH) ?: '/');
        $vars = [
            'row'        => $row,
            'title'      => (string) $row['title'],
            'member'     => Member::current(),
            'signIn'     => Url::page('account/sign-in') . '?next=' . rawurlencode($here),
            'join'       => Member::open() ? Url::page('account/join') . '?next=' . rawurlencode($here) : null,
            'course'     => $course,
            'courseUrl'  => $course !== null ? Url::entry($course) : null,
            'courseFree' => $course !== null && Courses::isFree($course),
            'courseNoun' => $course !== null ? Courses::noun((string) $course['post_type']) : null,
            'canonical'  => $canonical,
            'robots'     => 'noindex, nofollow',
        ];

        Head::set(['title' => (string) $row['title'], 'robots' => 'noindex, nofollow', 'canonical' => $canonical]);
        Cache::noStore(true);

        $whole = Theme::template('members', $typeKey);
        if ($whole !== null) {
            Theme::render($whole, $vars);
            return;
        }

        $pageTitle = (string) $row['title'];
        extract($vars, EXTR_SKIP);
        ob_start();
        require Template::locate('members-gate.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }
}
