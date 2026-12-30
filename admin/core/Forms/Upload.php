<?php

declare(strict_types=1);

namespace Cms\Forms;

use Cms\Models\Media;
use Cms\Site\Words;

/**
 * WHAT A STRANGER IS ALLOWED TO PUT ON YOUR SERVER.
 *
 * The admin's uploader (`Controllers\Api\MediaController`) is used by somebody
 * who signed in. This one is used by anybody who can see the form, and the
 * posture is deliberately tighter in five ways. Each is a decision, not a
 * default, so each is written down.
 *
 *   NO SVG. The admin list allows it; this one does not. An SVG is a script
 *   document — `<svg onload>` is a working XSS vector — and the difference
 *   between the two lists is exactly the difference between "a colleague
 *   uploaded a logo" and "a stranger uploaded a file".
 *
 *   NO ARCHIVES. A zip is a container whose contents nothing here inspects,
 *   and an anonymous upload is the wrong place to accept one.
 *
 *   PRIVATE BY DEFAULT. A file goes to the private store, reachable through
 *   `/files/{id}` rather than sitting at a guessable public URL. Somebody
 *   attaching a CV to a job form has not agreed to publish it, and a public
 *   uploads directory is a directory anybody can walk.
 *
 *   SMALLER, AND THE FIELD CAN SHRINK IT FURTHER. 5 MB by default against the
 *   admin's 10, and the field's own Maximum size setting only ever lowers it —
 *   a per-field box that could RAISE the ceiling would be a control that
 *   overrides a security limit, which is not what that box is for.
 *
 *   A PHOTO KEEPS NOTHING ABOUT ITS SENDER. Its metadata (where it was taken,
 *   when, the phone) is removed as it is stored (`Media\Optimizer::scrub()`),
 *   and it is turned upright, in the format it came in.
 *
 * ── THE TYPE COMES FROM THE BYTES ───────────────────────────────────────────
 * `finfo`, never `$_FILES['type']`, which is a header the client writes and can
 * say anything. The extension is then re-derived from the detected type rather
 * than taken from the name, so `payload.php` uploaded as a PNG is stored as a
 * `.png` and cannot be executed by asking for it.
 */
final class Upload
{
    /**
     * What an anonymous visitor may send.
     *
     * @var array<string, string> mime => the extension it is stored under
     */
    public const ALLOWED = [
        'image/jpeg'    => 'jpg',
        'image/png'     => 'png',
        'image/gif'     => 'gif',
        'image/webp'    => 'webp',
        'application/pdf' => 'pdf',
        'text/plain'    => 'txt',
        'text/csv'      => 'csv',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];

    /** The ceiling a field's own setting can lower but never raise. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** What each kind is called to a visitor: Word is two extensions, one name. */
    private const NAMES = [
        'jpg' => 'JPG', 'png' => 'PNG', 'gif' => 'GIF', 'webp' => 'WebP', 'pdf' => 'PDF',
        'csv' => 'CSV', 'doc' => 'Word', 'docx' => 'Word',
    ];

    /**
     * `accept` for one field's file input — a courtesy to the visitor, never
     * a check: what `allowedFor()` lets through, by type.
     */
    public static function acceptAttribute(array $field = []): string
    {
        return implode(',', array_keys(self::allowedFor($field)));
    }

    /**
     * WHAT ONE FIELD TAKES. Its own File types box names some of the kinds
     * above ("jpg, png, webp" for a field asking for photos); empty, it takes
     * them all. It only ever narrows the list: a kind not above is never
     * taken, whatever the box says.
     *
     * @return array<string, string> mime => extension, as `ALLOWED`
     */
    public static function allowedFor(array $field): array
    {
        $own = self::extensions((string) ($field['accept'] ?? ''));

        return $own === [] ? self::ALLOWED
            : array_filter(self::ALLOWED, static fn (string $ext): bool => in_array($ext, $own, true));
    }

    /**
     * The kinds typed in a File types box that a form takes, in `ALLOWED`'s
     * order: "PNG, .jpeg; heic" is ['jpg', 'png']. JPEG is JPG.
     *
     * @return list<string>
     */
    public static function extensions(string $typed): array
    {
        preg_match_all('/[a-z0-9]+/', strtolower($typed), $words);
        $named = [];
        foreach ($words[0] as $word) {
            $named[$word === 'jpeg' ? 'jpg' : $word] = true;
        }

        return array_values(array_filter(self::ALLOWED, static fn (string $ext): bool => isset($named[$ext])));
    }

    /**
     * The kinds one field takes, as a visitor reads them ("JPG, PNG or
     * WebP"); '' when it takes every kind, which needs no saying.
     */
    public static function namesFor(array $field): string
    {
        if (self::extensions((string) ($field['accept'] ?? '')) === []) {
            return '';
        }
        $names = array_values(array_unique(array_map(
            static fn (string $ext): string => $ext === 'txt' ? Words::of('form_file_text') : (self::NAMES[$ext] ?? strtoupper($ext)),
            self::allowedFor($field)
        )));
        $last = array_pop($names);

        return $names === [] ? (string) $last : Words::of('list_or', ['list' => implode(', ', $names), 'last' => $last]);
    }

    /** The limit in force for one field: its own, clamped to ours and to what PHP takes here. */
    public static function limitFor(array $field): int
    {
        $most = min(self::MAX_BYTES, self::phpMost());
        $mb   = (float) ($field['max'] ?? 0);

        return $mb <= 0 ? $most : (int) min($most, $mb * 1024 * 1024);
    }

    /**
     * The most one file can be on this server, by PHP's own two settings
     * (`upload_max_filesize` and `post_max_size`): often 2 or 8 MB on shared
     * hosting, whatever the CMS would take. Neither set is no limit.
     */
    public static function phpMost(): int
    {
        return min(array_map(static function (string $setting): int {
            $size = trim((string) ini_get($setting));
            $n    = (int) $size;

            return $n <= 0 ? PHP_INT_MAX : $n * match (strtolower(substr($size, -1))) {
                'g'     => 1073741824,
                'm'     => 1048576,
                'k'     => 1024,
                default => 1,
            };
        }, ['upload_max_filesize', 'post_max_size']));
    }

    /** Why a file over this field's limit is refused, for the visitor. */
    public static function tooLarge(array $field): string
    {
        return Words::of('form_file_over', ['size' => (string) round(self::limitFor($field) / 1024 / 1024, 1)]);
    }

    /** Why a file of a kind this field does not take is refused, for the visitor. */
    public static function notTaken(array $field): string
    {
        $names = self::namesFor($field);

        return $names === '' ? Words::of('form_file_kind')
            : Words::of('form_file_takes', ['kinds' => $names]);
    }

    /**
     * Store one uploaded file, or return null with a reason: `admit()` and
     * `store()` at once.
     *
     * @param  array<string, mixed> $file   one entry of `$_FILES`
     * @param  array<string, mixed> $field  the field definition, for its limit
     * @param  string|null          $error  set to a visitor-facing message
     * @return int|null                     the attachment id
     */
    public static function accept(array $file, array $field, ?string &$error = null): ?int
    {
        $admitted = self::admit($file, $field, $error);

        return $admitted === null ? null : self::store($admitted, $error);
    }

    /**
     * IS THIS UPLOAD ONE THE FIELD TAKES? Checked, not kept: a real upload,
     * within the field's limit, of a kind it takes. What `store()` needs to
     * keep it once the whole post has been accepted, or null with a reason
     * (and null without one when nothing was sent).
     *
     * NOTHING IS WRITTEN UNTIL THEN. A post refused for another answer, or
     * turned away as spam, leaves no file and no library row: PHP deletes an
     * upload nobody moved when the request ends.
     *
     * @param  array<string, mixed> $file   one entry of `$_FILES`
     * @param  array<string, mixed> $field  the field definition, for its limit
     * @param  string|null          $error  set to a visitor-facing message
     * @return array{tmp: string, name: string, mime: string}|null
     */
    public static function admit(array $file, array $field, ?string &$error = null): ?array
    {
        $error = null;

        $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($code === UPLOAD_ERR_NO_FILE) {
            return null;   // nothing sent; the caller decides whether that is an error
        }
        if ($code !== UPLOAD_ERR_OK) {
            // The PHP-side ceilings produce their own codes, and a visitor
            // staring at a form needs to be told which limit they hit rather
            // than "upload failed".
            $error = $code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE
                ? Words::of('form_file_large')
                : Words::of('form_file_failed');
            return null;
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        // NOT `file_exists`. `is_uploaded_file` is what distinguishes a real
        // upload from a path the request talked PHP into naming — the whole
        // point of the function.
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            $error = Words::of('form_file_failed');
            return null;
        }

        if ((int) ($file['size'] ?? 0) > self::limitFor($field)) {
            $error = self::tooLarge($field);
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo !== false ? (string) finfo_file($finfo, $tmp) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        if (!isset(self::allowedFor($field)[$mime])) {
            $error = self::notTaken($field);
            return null;
        }

        $name = trim((string) ($file['name'] ?? ''));

        return ['tmp' => $tmp, 'name' => $name !== '' ? $name : 'upload.' . self::ALLOWED[$mime], 'mime' => $mime];
    }

    /**
     * Keep an upload `admit()` took: moved into the private store, a photo
     * stripped of what it says about its sender, and a row in the media
     * library. The attachment id, or null with a reason.
     *
     * @param array{tmp: string, name: string, mime: string} $admitted
     */
    public static function store(array $admitted, ?string &$error = null): ?int
    {
        $error = null;
        $tmp   = $admitted['tmp'];
        $mime  = $admitted['mime'];

        // THE NAME IS REBUILT, NOT CLEANED. Sanitising the visitor's filename
        // means reasoning about every way a name can be hostile; deriving one
        // means there is nothing to reason about. The extension comes from the
        // DETECTED type, so a PHP file posted as a PNG is stored as a PNG.
        $ext      = self::ALLOWED[$mime];
        $stored   = bin2hex(random_bytes(16)) . '.' . $ext;
        $original = $admitted['name'];

        // PRIVATE. `Media::getUrl()` routes a private attachment through
        // `/files/{id}`, which is a controller and can refuse; the public
        // uploads directory is a directory anybody can walk.
        $dir = PUBLIC_PATH . '/uploads/private';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $error = Words::of('form_file_kept');
            return null;
        }
        if (!move_uploaded_file($tmp, $dir . '/' . $stored)) {
            $error = Words::of('form_file_kept');
            return null;
        }
        // A PHOTO LOSES WHAT IT SAYS ABOUT ITS SENDER: where it was taken,
        // when, the phone. Kept upright and in its own format; one that
        // cannot be read is not kept.
        if (!\Cms\Media\Optimizer::scrub($dir . '/' . $stored, $mime)) {
            @unlink($dir . '/' . $stored);
            $error = Words::of('form_picture_read');
            return null;
        }

        $width = $height = null;
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesize($dir . '/' . $stored);
            if (is_array($size)) {
                $width  = (int) $size[0];
                $height = (int) $size[1];
            }
        }

        return Media::create([
            'filename'      => $stored,
            'original_name' => $original,
            'mime_type'     => $mime,
            'file_size'     => (int) filesize($dir . '/' . $stored),
            'width'         => $width,
            'height'        => $height,
            'folder_id'     => null,
            'visibility'    => 'private',
            'belongs_to'    => Access::FILE,
            // The alt text a visitor did not write. Naming the form it arrived
            // from is more use in the library than an empty string.
            'alt_text'      => 'Uploaded through a form',
        ]);
    }
}
