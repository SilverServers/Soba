<?php

declare(strict_types=1);

namespace Cms\Forms;

use Cms\Auth\Auth;
use Cms\ContentType\StaffView;
use Cms\Models\Option;

/**
 * WHO READS WHAT THE FORMS BRING IN, AND WHO CHANGES THE FORMS: the least role
 * for each, chosen for the whole site on Security → People and access, an
 * editor's until it is.
 *
 * READING is every submission kept, spam included: the lists, a submission's
 * own screen and what its buttons do, the exports, the dashboard's notice, and
 * the files sent with it, wherever the media library lists, picks or opens one
 * (`Media\Access`). CHANGING is adding, editing, copying and deleting
 * a form.
 *
 * WHOEVER CHANGES A FORM CAN READ WHAT IT BRINGS IN: its settings say where
 * its submissions are emailed. So the role that changes forms is never below
 * the one that reads submissions (`problem()`), and `roleChanges()` asks for
 * both, whatever is stored.
 *
 * Every screen, sidebar row, link and address asks here, so a choice made once
 * holds in all of them. The support tickets a form opens are their own pool,
 * with their own door (`Tickets\Tickets`), and a Course author has no forms
 * (`Auth\CourseAuthorDoor`).
 */
final class Access
{
    public const READ_KEY   = 'forms_read_role';
    public const CHANGE_KEY = 'forms_change_role';

    /** The least role for each until the site chooses. */
    public const DEFAULT_ROLE = 'editor';

    /** `attachments.belongs_to` of a file sent with a form (migration 188). */
    public const FILE = 'form';

    /** @return array<string, string> the roles to choose from, as the Content Types and Taxonomies screens word them */
    public static function choices(): array
    {
        return array_intersect_key(StaffView::ROLE_CHOICES, Auth::ROLE_LEVELS);
    }

    /**
     * The least role that reads submissions, and the least that changes forms.
     * A stored one there is no such role for is an administrator's: a choice
     * that cannot be read opens nothing.
     *
     * @return array{read: string, change: string}
     */
    public static function settings(): array
    {
        $role = static function (string $key): string {
            $stored = (string) Option::get($key, self::DEFAULT_ROLE);

            return isset(self::choices()[$stored]) ? $stored : 'admin';
        };

        return ['read' => $role(self::READ_KEY), 'change' => $role(self::CHANGE_KEY)];
    }

    /** Why these two cannot be the site's choice, or null when they can. */
    public static function problem(string $read, string $change): ?string
    {
        if (!isset(self::choices()[$read], self::choices()[$change])) {
            return 'Choose who reads submissions and who changes forms.';
        }

        return Auth::roleAllows($change, $read)
            ? null
            : 'A lower role than the one that reads submissions can\'t change forms: a form\'s settings say where its submissions are emailed.';
    }

    /** Does an account of this role read submissions? */
    public static function roleReads(?string $role): bool
    {
        return Auth::roleAllows($role, self::settings()['read']);
    }

    /** Does an account of this role change forms? */
    public static function roleChanges(?string $role): bool
    {
        return self::roleReads($role) && Auth::roleAllows($role, self::settings()['change']);
    }

    /**
     * Does the signed-in account read submissions? A script run on the server,
     * where nobody is signed in, reads everything.
     */
    public static function reads(): bool
    {
        return Auth::check() ? self::roleReads(Auth::role()) : PHP_SAPI === 'cli';
    }

    /** Does the signed-in account change forms? */
    public static function changes(): bool
    {
        return self::roleChanges(Auth::role());
    }

    /** Require an account that reads submissions, as `Auth::requireRole()` requires a role. */
    public static function requireReads(): void
    {
        Auth::requireRole(self::settings()['read']);
    }

    /** Require an account that changes forms. */
    public static function requireChanges(): void
    {
        self::requireReads();
        Auth::requireRole(self::settings()['change']);
    }
}
