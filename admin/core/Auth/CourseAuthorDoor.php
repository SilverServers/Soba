<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Content\Courses;
use Cms\Controllers\Admin\ContentTypeController;

/**
 * A COURSE AUTHOR'S DOOR (`Auth::ROLE_LEVELS`), kept before any screen or API
 * runs (www/index.php): a Course author reaches only what is theirs. Signing
 * in and out, two-step and their own account; the dashboard; the courses they
 * are credited on, with their modules and lessons, to edit, share as a draft,
 * and arrange (`Auth::canChange()` asks `Content\Credits` of each); the
 * library inside an editor, to pick or add a picture; a revision of theirs put
 * back; and their own sales. Not a course's copy, trash or translation, and
 * no new course, which only an administrator credits.
 *
 * Anything else turns them away as `Auth::requireRole()` does, whatever that
 * screen's own door would let a signed-in account do: a screen added later is
 * closed to them until it is opened here. A site's public pages are open, as
 * they are to anyone.
 */
final class CourseAuthorDoor
{
    /** Each controller's actions a course author may reach, '*' every one. */
    private const OPEN = [
        \Cms\Controllers\Admin\AuthController::class      => '*',
        \Cms\Controllers\Admin\TwoStepController::class   => '*',
        \Cms\Controllers\Admin\DashboardController::class => ['index', 'hideWelcome'],
        \Cms\Controllers\Admin\UserController::class      => ['showEdit', 'handleUpdate', 'endSession', 'endAllSessions'],
        \Cms\Controllers\Admin\RevisionController::class  => ['handleRestore'],
        \Cms\Controllers\Admin\MarkdownController::class  => ['convert'],
        \Cms\Controllers\Admin\SalesController::class     => ['index', 'export'],
        \Cms\Controllers\Api\SessionController::class     => '*',
        \Cms\Controllers\Api\MediaController::class       => ['list', 'listFolders', 'upload', 'uploadPiece'],
        \Cms\Controllers\Api\TaxonomyController::class    => ['listTerms', 'getPostTerms', 'setPostTerms'],
    ];

    /** A course's own: the list of theirs, its editor, its share link. */
    private const COURSE = ['index', 'showEdit', 'handleUpdate', 'handleShare', 'handleStopShare'];

    /** A module's or a lesson's, as its course's curriculum edits them. */
    private const PART = ['showEdit', 'handleUpdate', 'handleShare', 'handleStopShare',
        'handleRowCreate', 'handleRowSave', 'handleRowTrash', 'handleOrder', 'handleMove'];

    /** Whether a Course author may reach this action. */
    public static function admits(string $class, string $method, ?string $typeKey): bool
    {
        $class = ltrim($class, '\\');
        if (str_starts_with($class, 'Cms\\Controllers\\Public\\')) {
            return true;
        }
        if ($class === ContentTypeController::class) {
            return match (true) {
                $typeKey !== null && Courses::isCourseType($typeKey) => in_array($method, self::COURSE, true),
                $typeKey !== null && (Courses::isModuleType($typeKey) || Courses::isLessonType($typeKey)) => in_array($method, self::PART, true),
                default => false,
            };
        }
        $open = self::OPEN[$class] ?? null;

        return $open === '*' || (is_array($open) && in_array($method, $open, true));
    }

    /** Turned away as `Auth::requireRole()` turns away: an API answered 403, a screen sent to the dashboard. */
    public static function turnAway(): never
    {
        if (Auth::isApiRequest()) {
            Auth::denyApi(403, 'Your role does not allow this.');
        }
        header('Location: ' . ADMIN_URL);
        exit;
    }
}
