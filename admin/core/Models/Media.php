<?php

declare(strict_types=1);

namespace Cms\Models;

use Cms\Database\Database;
use Cms\Media\Access;
use Cms\Media\Exif;
use Cms\Media\Optimizer;
use Cms\Site\Words;
use PDO;

class Media
{
    /**
     * HOW THE LIBRARY CAN BE ORDERED: the `sort` an address carries, and the
     * words the Sort by control shows for it. The first is the order when none
     * is asked for.
     */
    public const SORTS = [
        'added-desc'      => 'Date added, newest first',
        'added-asc'       => 'Date added, oldest first',
        'taken-desc'      => 'Date taken, newest first',
        'taken-asc'       => 'Date taken, oldest first',
        'name-asc'        => 'Name, A to Z',
        'name-desc'       => 'Name, Z to A',
        'size-desc'       => 'File size, largest first',
        'size-asc'        => 'File size, smallest first',
        'type'            => 'Type',
        'dimensions-desc' => 'Dimensions, largest first',
        'dimensions-asc'  => 'Dimensions, smallest first',
    ];

    public const DEFAULT_SORT = 'added-desc';

    /**
     * Each order as SQL. EVERY ONE ENDS ON THE ID, so the order is total: an
     * archive imported in one go shares its date added to the second, and
     * without a last key the database may order those rows differently for
     * page 2 than it did for page 1, showing a file twice and another never.
     *
     *   taken       the date taken where it is known, else the date added
     *   name        the name the tile shows: the title, or the stored name
     *               when the title is empty
     *   type        by type, and the newest first within one
     *   dimensions  by area; a file with none (a document, an SVG) comes last
     *               either way
     */
    private const ORDERS = [
        'added-desc'      => 'created_at DESC, id DESC',
        'added-asc'       => 'created_at ASC, id ASC',
        'taken-desc'      => 'COALESCE(taken_at, created_at) DESC, id DESC',
        'taken-asc'       => 'COALESCE(taken_at, created_at) ASC, id ASC',
        'name-asc'        => "CASE WHEN original_name = '' THEN filename ELSE original_name END ASC, id ASC",
        'name-desc'       => "CASE WHEN original_name = '' THEN filename ELSE original_name END DESC, id DESC",
        'size-desc'       => 'file_size DESC, id DESC',
        'size-asc'        => 'file_size ASC, id ASC',
        'type'            => 'mime_type ASC, created_at DESC, id DESC',
        'dimensions-desc' => '(width IS NULL OR height IS NULL) ASC, width * height DESC, id DESC',
        'dimensions-asc'  => '(width IS NULL OR height IS NULL) ASC, width * height ASC, id ASC',
    ];

    /**
     * Return a paginated, filtered list of attachments, in the order asked for
     * (`SORTS`; newest first when none is, or one this does not know). A file
     * that came in with something else is listed to whoever sees that (`Media\Access`).
     *
     * @param int         $page
     * @param int         $perPage
     * @param string|null $type       'image' | 'document' | null (all)
     * @param int|null    $folderId   null = all folders, 0 = root/uncategorized, >0 = specific folder
     * @param string|null $visibility 'public' | 'private' | null (all)
     * @param string|null $search     Search original_name
     * @param string      $sort       a key of `SORTS`
     * @param list<string>|null $mimes only these types (a file field's kinds, `kindsFor()`); null for any
     * @return array{ items: array<int, array<string, mixed>>, total: int }
     */
    public static function all(
        int $page = 1,
        int $perPage = 40,
        ?string $type = null,
        ?int $folderId = null,
        ?string $visibility = null,
        ?string $search = null,
        string $sort = self::DEFAULT_SORT,
        ?array $mimes = null
    ): array {
        $pdo    = Database::getInstance();
        $offset = ($page - 1) * $perPage;

        $where  = [Access::sql()];
        $params = [];

        // Type filter
        if ($type === 'image') {
            $where[] = "mime_type LIKE 'image/%'";
        } elseif ($type === 'document') {
            $where[] = "mime_type NOT LIKE 'image/%'";
        }
        if ($mimes !== null && $mimes !== []) {
            $marks = [];
            foreach (array_values($mimes) as $i => $mime) {
                $marks[]            = ':mime' . $i;
                $params[':mime' . $i] = (string) $mime;
            }
            $where[] = 'mime_type IN (' . implode(', ', $marks) . ')';
        }

        // Folder filter
        if ($folderId === 0) {
            $where[] = 'folder_id IS NULL';
        } elseif ($folderId !== null && $folderId > 0) {
            $where[]              = 'folder_id = :folder_id';
            $params[':folder_id'] = $folderId;
        }

        // Visibility filter
        if ($visibility !== null) {
            $where[]               = 'visibility = :visibility';
            $params[':visibility'] = $visibility;
        }

        // Search filter
        if ($search !== null) {
            $where[]           = 'original_name LIKE :search';
            $params[':search'] = '%' . $search . '%';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        // Count
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM attachments {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        // Fetch page. The ORDER BY is one of `ORDERS`, never anything asked for.
        $orderSql = self::ORDERS[$sort] ?? self::ORDERS[self::DEFAULT_SORT];
        $stmt = $pdo->prepare(
            "SELECT * FROM attachments {$whereSql} ORDER BY {$orderSql} LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit',  $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset,  PDO::PARAM_INT);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The whole library's counts, whatever is filtered: every file the account
     * may see, and the ones in no folder. The folder row's All and Unfiled.
     *
     * @return array{total: int, unfiled: int}
     */
    public static function tally(): array
    {
        $row = Database::getInstance()
            ->query('SELECT COUNT(*) AS total, COALESCE(SUM(folder_id IS NULL), 0) AS unfiled FROM attachments WHERE ' . Access::sql())
            ->fetch(PDO::FETCH_ASSOC);

        return ['total' => (int) ($row['total'] ?? 0), 'unfiled' => (int) ($row['unfiled'] ?? 0)];
    }

    /**
     * Find a single attachment by ID.
     *
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM attachments WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * A library file the signed-in account may see (`Media\Access::opens()`),
     * else null: what the media API reads every file it is asked for by.
     *
     * @return array<string, mixed>|null
     */
    public static function visible(int $id): ?array
    {
        $file = self::find($id);

        return $file !== null && Access::opens($file) ? $file : null;
    }

    /**
     * WHAT THE LIBRARY TAKES — images and office documents.
     *
     * Moved here from `Api\MediaController`, which held this list, the size
     * limit and the type sniff twice — once for the uploader, once for
     * Replace — so a third door (`importFile()`) would have been a third copy.
     * One list, one limit, one sniff: `admit()`.
     */
    public const ALLOWED_MIMES = [
        // Images
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/svg+xml',
        // Documents
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'text/csv',
        'text/plain',
        'application/zip',
    ];

    /** Ten megabytes, for every door, unless config.php's `upload_max_mb` says otherwise (`maxFileSize()`). */
    public const MAX_FILE_SIZE = 10 * 1024 * 1024;

    /** The most `upload_max_mb` may name: two gigabytes. */
    private const MOST_MB = 2048;

    /**
     * THE LARGEST FILE THE LIBRARY TAKES: config.php's `upload_max_mb`, in
     * megabytes, or ten. A file larger than PHP takes in one request arrives in
     * pieces (`Media\Pieces`), so this is the site's own choice, not the host's.
     */
    public static function maxFileSize(): int
    {
        $config = defined('ROOT_PATH') ? \Cms\Site\ConfigFile::read(ROOT_PATH . '/config/config.php') : null;
        $mb     = is_array($config) ? (int) ($config['upload_max_mb'] ?? 0) : 0;

        return $mb >= 1 ? min($mb, self::MOST_MB) * 1024 * 1024 : self::MAX_FILE_SIZE;
    }

    /**
     * Each kind the library takes, by the name a file field's File types box
     * may give it: jpg, png, pdf, docx and the rest (`kindsFor()`).
     *
     * @var array<string, string> mime => extension
     */
    public const KINDS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf', 'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/csv' => 'csv', 'text/plain' => 'txt', 'application/zip' => 'zip',
    ];

    /**
     * The kinds a File types box names, of those the library takes, as
     * `KINDS` has them: "PDF, .docx; heic" is pdf and docx. Empty when it
     * names none, which is every kind.
     *
     * @return array<string, string> mime => extension
     */
    public static function kindsFor(string $typed): array
    {
        preg_match_all('/[a-z0-9]+/', strtolower($typed), $words);
        $named = [];
        foreach ($words[0] as $word) {
            $named[$word === 'jpeg' ? 'jpg' : $word] = true;
        }

        return array_filter(self::KINDS, static fn (string $ext): bool => isset($named[$ext]));
    }

    /** A size as people read it: "820 KB", "1.4 GB". */
    public static function sizeInWords(int $bytes): string
    {
        if ($bytes < 1024) {
            return Words::label('size_b', ['n' => $bytes]);
        }
        $units = ['kb', 'mb', 'gb', 'tb'];
        $i     = -1;
        $n     = (float) $bytes;
        do {
            $n /= 1024;
            $i++;
        } while ($n >= 1024 && $i < count($units) - 1);

        return Words::label('size_' . $units[$i], ['n' => (string) round($n, $n < 10 ? 1 : 0)]);
    }

    /**
     * WHETHER A FILE MAY ENTER THE LIBRARY, and what it is — the uploader's,
     * Replace's and `importFile()`'s one rule.
     *
     * The type is SNIFFED from the bytes (`finfo`), never taken from a name or
     * a browser's say-so. A refusal is a `MediaRejected` whose message is a
     * sentence for the person who chose the file.
     *
     * @return array{mime_type: string, file_size: int, width: ?int, height: ?int}
     */
    public static function admit(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new MediaRejected('That file could not be read.');
        }
        $size = (int) filesize($path);
        if ($size > self::maxFileSize()) {
            throw new MediaRejected(\Cms\Media\Pieces::tooLarge());
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo !== false ? (string) finfo_file($finfo, $path) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        if (!in_array($mime, self::ALLOWED_MIMES, true)) {
            throw new MediaRejected('File type not allowed. Accepted: images (JPEG, PNG, GIF, WebP, SVG) '
                . 'and documents (PDF, DOC, XLS, PPT, CSV, TXT, ZIP).');
        }

        // Dimensions for an image — not an SVG, which `getimagesize()` cannot read.
        $width = $height = null;
        if (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') {
            $dims = @getimagesize($path);
            if ($dims !== false) {
                [$width, $height] = [(int) $dims[0], (int) $dims[1]];
            }
        }

        return ['mime_type' => $mime, 'file_size' => $size, 'width' => $width, 'height' => $height];
    }

    /**
     * THE NAME A FILE IS KEPT UNDER: its own, as an address can carry it —
     * accents folded, lower case, every run of anything but letters and
     * digits one dash ("Café Crème (2).JPG" is cafe-creme-2.jpg) — and an
     * extension of its own when given one (a picture kept as WebP).
     */
    public static function storedName(string $originalName, ?string $extension = null): string
    {
        $clean = static fn (string $s): string => trim((string) preg_replace('/[^a-z0-9]+/', '-',
            str_replace('ß', 'ss', \Cms\Helpers\Words::fold($s))), '-');
        $stem  = substr($clean(pathinfo($originalName, PATHINFO_FILENAME)), 0, 80);
        $stem  = rtrim($stem, '-');
        $ext   = $clean($extension ?? pathinfo($originalName, PATHINFO_EXTENSION));

        return ($stem !== '' ? $stem : 'upload') . ($ext !== '' ? '.' . $ext : '');
    }

    /**
     * A NAME IN `$dir` NO OTHER FILE HAS, claimed: `storedName()`'s, or with
     * -2, -3 … after its stem until it is free. Free means no file in the
     * folder and no row in the library has that stem with any extension, and
     * no file has a width copy of it (`Media\Sizes`: stem-768w.webp), since a
     * picture's copies are named from its stem; and a stem that ends like a
     * copy's (-768w) takes -2 first, so no copy of another picture is ever
     * written over it. The name is claimed by making the empty file, so two
     * uploads of one name at once never get the same one; the caller writes
     * into it, or deletes it.
     */
    public static function claimName(string $dir, string $originalName, ?string $extension = null): string
    {
        $name = self::storedName($originalName, $extension);
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $dot  = $ext !== '' ? '.' . $ext : '';
        $pdo  = Database::getInstance();
        $rows = $pdo->prepare("SELECT COUNT(*) FROM attachments WHERE (filename = :bare OR filename LIKE :dotted) AND site_path IS NULL");
        for ($n = preg_match('/-\d+w$/', $stem) === 1 ? 2 : 1; $n < 10000; $n++) {
            $try = $n === 1 ? $stem : $stem . '-' . $n;
            $rows->execute([':bare' => $try, ':dotted' => $try . '.%']);
            if (glob($dir . '/' . $try . '.*') !== [] || is_file($dir . '/' . $try) || glob($dir . '/' . $try . '-*w.webp') !== []
                || (int) $rows->fetchColumn() > 0) {
                continue;
            }
            $claim = @fopen($dir . '/' . $try . $dot, 'x');
            if ($claim !== false) {
                fclose($claim);
                return $try . $dot;
            }
        }
        throw new \RuntimeException('No free name for the file could be found.');
    }

    /**
     * THE LIBRARY'S PICTURE AT THIS ADDRESS, on this site or written with
     * another of its names (a development copy's): a file in uploads/ by its
     * name, or a file the site already had at its own path. Its id, or null.
     */
    public static function idAt(string $url): ?int
    {
        $path = rawurldecode((string) (parse_url(trim($url), PHP_URL_PATH) ?? ''));
        if ($path === '' || !str_starts_with($path, '/')) {
            return null;
        }
        $pdo  = Database::getInstance();
        $stmt = str_starts_with($path, '/uploads/') && substr_count($path, '/') === 2
            ? $pdo->prepare("SELECT id FROM attachments WHERE filename = :f AND site_path IS NULL AND visibility = 'public' LIMIT 1")
            : $pdo->prepare("SELECT id FROM attachments WHERE site_path = :f LIMIT 1");
        $stmt->execute([':f' => str_starts_with($path, '/uploads/') && substr_count($path, '/') === 2 ? substr($path, 9) : $path]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * GIVE A LIBRARY FILE ANOTHER NAME: the file and its width copies, its
     * row, every address the site keeps for it, and a redirect from the old
     * one (`Media\Rename`). Why it was refused, or null when done.
     */
    public static function rename(int $id, string $name): ?string
    {
        return \Cms\Media\Rename::to($id, $name);
    }

    /** Where a file of this visibility lives. Private and members' files are never served directly. */
    public static function dirFor(string $visibility): string
    {
        return PUBLIC_PATH . ($visibility !== 'public' ? '/uploads/private' : '/uploads');
    }

    /**
     * A FILE FROM THIS SERVER'S DISK, into the library — the same
     * row and the same file an upload makes, so nothing downstream can tell
     * them apart. The source is COPIED and left where it is: a migration's
     * `www/images/…` keeps answering at the address it always had.
     *
     * ITS DATES CAN COME WITH IT. A migration moving another site's files
     * carries that site's dates rather than dating every file today, which
     * would put an archive above everything added since:
     *
     *   created_at  when the file was added (the source site's upload date).
     *               Left out, it is now.
     *   taken_at    when the photo was taken. Left out, it is read from the
     *               file's EXIF (`Media\Exif`); given as null, it is not known.
     *
     * Each is anything `when()` reads: a `\DateTimeInterface`, a timestamp, or
     * a string such as `2019-07-04 21:30:00`, which is UTC, the form the column
     * holds, unless it names its own offset.
     *
     * @param array{original_name?: string, folder_id?: ?int, visibility?: string, alt_text?: ?string,
     *              created_at?: \DateTimeInterface|int|string|null, taken_at?: \DateTimeInterface|int|string|null} $opts
     * @throws MediaRejected               the file was refused
     * @throws \InvalidArgumentException   a date that is not one; nothing was stored
     * @throws \RuntimeException           it could not be saved
     */
    public static function importFile(string $path, array $opts = []): int
    {
        return self::store($path, (string) ($opts['original_name'] ?? basename($path)), $opts, false);
    }

    /** `register()`'s refusal of a file the library already names, which a caller may count as done. */
    public const ALREADY_REGISTERED = 'That file is already in the library.';

    /**
     * A FILE THE SITE ALREADY HAS, into the library where it is: a picture
     * kept under the web root since before the CMS (`/img/blog/x.jpg`), whose
     * address pages and search engines already know. The row names the file
     * in place (`site_path`). Nothing is copied, moved, renamed or re-encoded,
     * so the address stays the picture's address, and its narrower copies
     * beside it (`x-480.jpg`, `x-768.jpg` for `x.jpg`) are its widths
     * (`Media\Sizes::siblings()`). It is chosen, shown and described like any
     * other picture. Deleting it from the library forgets the row and leaves
     * the file, and it has no Replace and is never made private, either of
     * which would change the file or move it.
     *
     * Refused, with a sentence for whoever asked (`MediaRejected`): a path
     * that is not a file inside the web root; one in the library's own
     * uploads/ or in the CMS's own assets/ and admin/; a file the library
     * would not admit (`admit()`); and a file already in the library.
     *
     * @param string $path  the file, as its address from the web root
     *                      (`/img/blog/x.jpg`) or as a path on disk inside it
     * @param array{original_name?: string, folder_id?: ?int, alt_text?: ?string} $opts
     * @throws MediaRejected
     */
    public static function register(string $path, array $opts = []): int
    {
        $root = realpath(PUBLIC_PATH);
        $real = false;
        foreach ([PUBLIC_PATH . '/' . ltrim($path, '/'), $path] as $candidate) {
            $found = $root !== false && $path !== '' ? realpath($candidate) : false;
            if ($found !== false && is_file($found)) {
                $real = $found;
                break;
            }
        }
        if ($root === false || $real === false) {
            throw new MediaRejected('There is no such file under the site\'s web root.');
        }
        if (!str_starts_with($real, $root . '/')) {
            throw new MediaRejected('That file is outside the site\'s web root.');
        }
        $sitePath = substr($real, strlen($root));
        if (preg_match('#^/(uploads|assets|admin)/#', $sitePath) === 1) {
            throw new MediaRejected('That file is the CMS\'s own: the library keeps uploads/, and assets/ and admin/ belong to the CMS.');
        }
        $facts = self::admit($real);
        $known = Database::getInstance()->prepare('SELECT id FROM attachments WHERE site_path = :path LIMIT 1');
        $known->execute([':path' => $sitePath]);
        if ($known->fetchColumn() !== false) {
            throw new MediaRejected(self::ALREADY_REGISTERED);
        }

        return self::create([
            'filename'      => basename($real),
            'site_path'     => $sitePath,
            'original_name' => (string) ($opts['original_name'] ?? basename($real)),
            'mime_type'     => $facts['mime_type'],
            'file_size'     => $facts['file_size'],
            'width'         => $facts['width'],
            'height'        => $facts['height'],
            'folder_id'     => $opts['folder_id'] ?? null,
            'visibility'    => 'public',
            'alt_text'      => $opts['alt_text'] ?? null,
            'taken_at'      => Exif::taken($real, $facts['mime_type']),
            'sizes'         => \Cms\Media\Sizes::siblings($real, $facts['width']),
        ]);
    }

    /** Is this a file the site already had, named in the library where it is (`register()`)? */
    public static function isSiteFile(array $attachment): bool
    {
        return (string) ($attachment['site_path'] ?? '') !== '';
    }

    /**
     * Admit, place and record — every door's last step. `$uploaded` means an
     * HTTP upload's temporary file, which only `move_uploaded_file()` may
     * move; anything else is copied.
     *
     * `uploaded_by` is the account that sent it (migration 162), from the media
     * API; every other door leaves it unrecorded (`mayDelete()`). `waiting` is
     * the API's too: someone is waiting for the answer, so the widths are made
     * after it (`Media\Sizes::afterAnswer()`). An import's are made here, in
     * the time it gives itself.
     *
     * @param array{folder_id?: ?int, visibility?: string, alt_text?: ?string, uploaded_by?: ?int, waiting?: bool,
     *              created_at?: \DateTimeInterface|int|string|null, taken_at?: \DateTimeInterface|int|string|null} $opts
     */
    public static function store(string $path, string $originalName, array $opts = [], bool $uploaded = false): int
    {
        $facts      = self::admit($path);
        $visibility = in_array($opts['visibility'] ?? 'public', ['private', 'members'], true) ? (string) $opts['visibility'] : 'public';
        $dir        = self::dirFor($visibility);

        // ITS DATES, BEFORE ANYTHING IS PLACED: a date that is not one stops
        // here, with no file left behind. The date taken is read from the file
        // as it came, because the copy kept below has no EXIF left.
        $added = self::when($opts['created_at'] ?? null);
        $taken = array_key_exists('taken_at', $opts)
            ? self::when($opts['taken_at'])
            : Exif::taken($path, $facts['mime_type']);

        // A NEW IMAGE IS STORED AS WEBP (`Optimizer`): its own name, ending .webp.
        $webp = Optimizer::webp($path, $facts['mime_type']);
        if ($webp !== null) {
            $facts = ['mime_type' => 'image/webp', 'file_size' => strlen($webp['bytes']),
                      'width' => $webp['width'], 'height' => $webp['height']];
        }

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('The uploads folder could not be created.');
        }
        // ITS OWN NAME, made free in the folder (`claimName()`).
        $filename = self::claimName($dir, $originalName, $webp !== null ? 'webp' : null);
        $dest     = $dir . '/' . $filename;
        $saved = $webp !== null
            ? @file_put_contents($dest, $webp['bytes']) === strlen($webp['bytes'])
            : ($uploaded ? @move_uploaded_file($path, $dest) : @copy($path, $dest));
        if (!$saved) {
            @unlink($dest);
            throw new \RuntimeException('Failed to save the file.');
        }

        // A ROW OR NO FILE. A file with no row is invisible in the library and
        // never deleted by it.
        try {
            $id = self::create([
                'filename'      => $filename,
                'original_name' => $originalName,
                'mime_type'     => $facts['mime_type'],
                'file_size'     => $facts['file_size'],
                'width'         => $facts['width'],
                'height'        => $facts['height'],
                'folder_id'     => $opts['folder_id'] ?? null,
                'visibility'    => $visibility,
                'belongs_to'    => $opts['belongs_to'] ?? null,
                'alt_text'      => $opts['alt_text'] ?? null,
                'taken_at'      => $taken,
                'created_at'    => $added,
                'uploaded_by'   => $opts['uploaded_by'] ?? null,
            ]);
        } catch (\Throwable $e) {
            @unlink($dest);
            throw $e;
        }
        // Its smaller widths, for a browser to choose from (`Sizes`).
        if ($opts['waiting'] ?? false) {
            \Cms\Media\Sizes::afterAnswer($id);
        } else {
            \Cms\Media\Sizes::make(['id' => $id]);
        }

        return $id;
    }

    /**
     * A MOMENT TO STORE, from what an import or the command line says: a
     * `\DateTimeInterface`, a Unix timestamp, or a string in one of these
     * shapes:
     *
     *   2019-07-04 21:30:05            (or 21:30, or with a T for the space)
     *   2019-07-04                     midnight
     *   2019-07-04T14:30:05-07:00      with its own offset, or Z
     *
     * A string with no offset is UTC: the form `created_at` itself holds, so a
     * date read from another site's database, or printed by
     * `admin/bin/media-dates.php`, goes back in as it is. Nothing looser is read:
     * "next friday" and 31 February are not dates here. Returned in UTC, as
     * every stored moment is; null for null or ''.
     *
     * @throws \InvalidArgumentException  not a date, or one outside the years 1000 to 9999
     */
    public static function when(\DateTimeInterface|int|string|null $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        $at = null;
        if ($value instanceof \DateTimeInterface) {
            $at = \DateTimeImmutable::createFromInterface($value);
        } elseif (is_int($value)) {
            $at = new \DateTimeImmutable('@' . $value);
        } else {
            $text = trim($value);
            $own  = preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $text) === 1;
            $text = $own ? (string) preg_replace('/Z$/', '+00:00', $text) : $text;
            $shapes = $own
                ? ['Y-m-d\\TH:i:sP', 'Y-m-d H:i:sP', 'Y-m-d\\TH:iP', 'Y-m-d H:iP']
                : ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\\TH:i:s', 'Y-m-d\\TH:i', 'Y-m-d'];
            foreach ($shapes as $shape) {
                $try  = \DateTimeImmutable::createFromFormat('!' . $shape, $text, $own ? null : new \DateTimeZone('UTC'));
                $errs = \DateTimeImmutable::getLastErrors();
                // 31 February parses, rolled into March with a warning: a date
                // that had to be corrected is not the date given.
                if ($try !== false && ($errs === false || ($errs['warning_count'] === 0 && $errs['error_count'] === 0))) {
                    $at = $try;
                    break;
                }
            }
        }
        $utc  = $at?->setTimezone(new \DateTimeZone('UTC'));
        $year = $utc === null ? 0 : (int) $utc->format('Y');
        if ($utc === null || $year < 1000 || $year > 9999) {
            $shown = $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : (string) $value;
            throw new \InvalidArgumentException('Not a date: "' . $shown . '". Write it as 2019-07-04 or 2019-07-04 14:30.');
        }

        return $utc->format('Y-m-d H:i:s');
    }

    /**
     * Insert a new attachment record and return the new ID.
     *
     * `taken_at` and `created_at` are stored UTC moments (`when()`); with no
     * `created_at` the row is dated now, as the column's default dates it.
     * `belongs_to` names what brought a file in when it is not the library's
     * own: `Forms\Access::FILE` for one sent with a form, `Media\Access::RENTAL`
     * for one made for a rental or a booking.
     *
     * @param array<string, mixed> $data
     */
    public static function create(array $data): int
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO attachments
                (filename, site_path, original_name, mime_type, file_size, width, height, folder_id, visibility, belongs_to, alt_text,
                 taken_at, created_at, sizes, uploaded_by)
             VALUES
                (:filename, :site_path, :original_name, :mime_type, :file_size, :width, :height, :folder_id, :visibility, :belongs_to, :alt_text,
                 :taken_at, COALESCE(:created_at, CURRENT_TIMESTAMP), :sizes, :uploaded_by)'
        );
        $stmt->execute([
            ':uploaded_by'   => isset($data['uploaded_by']) && (int) $data['uploaded_by'] > 0 ? (int) $data['uploaded_by'] : null,
            ':filename'      => $data['filename'],
            ':site_path'     => $data['site_path'] ?? null,
            ':sizes'         => ($data['sizes'] ?? []) !== [] ? json_encode($data['sizes'], JSON_UNESCAPED_SLASHES) : null,
            ':original_name' => $data['original_name'],
            ':mime_type'     => $data['mime_type'],
            ':file_size'     => $data['file_size'],
            ':width'         => $data['width'] ?? null,
            ':height'        => $data['height'] ?? null,
            ':folder_id'     => $data['folder_id'] ?? null,
            ':visibility'    => $data['visibility'] ?? 'public',
            ':belongs_to'    => $data['belongs_to'] ?? null,
            ':alt_text'      => $data['alt_text'] ?? null,
            ':taken_at'      => $data['taken_at'] ?? null,
            ':created_at'    => $data['created_at'] ?? null,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Update attachment metadata.
     *
     * The two dates are stored UTC moments (`when()`): `taken_at` may be null
     * (not known), `created_at` may not.
     *
     * @param array<string, mixed> $data  Accepted keys: original_name, alt_text, folder_id, visibility,
     *                                    taken_at, created_at, focus_x, focus_y (`setFocus()`)
     */
    public static function update(int $id, array $data): bool
    {
        $pdo     = Database::getInstance();
        $fields  = [];
        $params  = [':id' => $id];
        $allowed = ['original_name', 'alt_text', 'folder_id', 'visibility', 'taken_at', 'created_at', 'focus_x', 'focus_y'];
        if (array_key_exists('created_at', $data) && $data['created_at'] === null) {
            unset($data['created_at']);
        }

        foreach ($allowed as $key) {
            if (array_key_exists($key, $data)) {
                $fields[]       = "{$key} = :{$key}";
                $params[":{$key}"] = $data[$key];
            }
        }

        if ($fields === []) {
            return true;
        }

        $stmt = $pdo->prepare(
            'UPDATE attachments SET ' . implode(', ', $fields) . ' WHERE id = :id'
        );
        return $stmt->execute($params);
    }

    /**
     * Replace the file for an attachment record.
     * The caller is responsible for creating a MediaVersion snapshot first
     * and for storing the new physical file on disk.
     *
     * @param array<string, mixed> $newFile  Keys: filename, original_name, mime_type, file_size, width, height
     */
    public static function replace(int $id, array $newFile): bool
    {
        // A file the site already had keeps its own address (`register()`): never replaced.
        $current = self::find($id);
        if ($current === null || self::isSiteFile($current)) {
            return false;
        }
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare(
            'UPDATE attachments
             SET filename = :filename, original_name = :original_name, mime_type = :mime_type,
                 file_size = :file_size, width = :width, height = :height
             WHERE id = :id'
        );
        return $stmt->execute([
            ':filename'      => $newFile['filename'],
            ':original_name' => $newFile['original_name'],
            ':mime_type'     => $newFile['mime_type'],
            ':file_size'     => $newFile['file_size'],
            ':width'         => $newFile['width'] ?? null,
            ':height'        => $newFile['height'] ?? null,
            ':id'            => $id,
        ]);
    }

    /**
     * The name of the account that uploaded a file, as the Users list shows
     * it, or '' when no one is recorded (`uploaded_by`, migration 162).
     *
     * @param array<string, mixed> $attachment
     */
    public static function uploaderName(array $attachment): string
    {
        static $names = [];
        $id = (int) ($attachment['uploaded_by'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        if (!array_key_exists($id, $names)) {
            $user       = User::find($id);
            $names[$id] = $user !== null ? User::displayName($user) : '';
        }

        return $names[$id];
    }

    /** What an account that may not delete a file is told (`mayDelete()`). */
    public const NOT_YOURS = 'Only an editor, or whoever uploaded it, can delete this file.';

    /**
     * MAY THE SIGNED-IN ACCOUNT DELETE THIS FILE? An editor or above, any
     * file; anyone else only a file they uploaded (`uploaded_by`, migration
     * 162), so a file with no one recorded, from before it was kept or from
     * an import, is an editor's. The media API's delete and the library's
     * Delete ask this one rule.
     *
     * @param array<string, mixed> $attachment
     */
    public static function mayDelete(array $attachment): bool
    {
        if (\Cms\Auth\Auth::hasRole('editor')) {
            return true;
        }
        $mine = (int) (\Cms\Auth\Auth::user()['id'] ?? 0);

        return $mine > 0 && (int) ($attachment['uploaded_by'] ?? 0) === $mine;
    }

    /**
     * Delete an attachment, its physical file, and all version files. A file
     * the site already had (`register()`) is only forgotten: its row goes, and
     * the file and its copies stay where the site keeps them.
     */
    public static function delete(int $id): bool
    {
        // Its widths may be being made still (`Sizes::afterAnswer()`).
        return \Cms\Media\Sizes::alone($id, self::deleteAlone(...));
    }

    private static function deleteAlone(int $id): bool
    {
        $attachment = self::find($id);
        if ($attachment === null) {
            return false;
        }

        // The PNG kept of a logo for emails goes with its picture.
        \Cms\Media\EmailLogo::forget($attachment);
        if (!self::isSiteFile($attachment)) {
            // Delete physical file, and its smaller widths
            \Cms\Media\Sizes::forget($attachment);
            $filePath = self::getFilePath($attachment);
            if (file_exists($filePath)) {
                unlink($filePath);
            }

            // Delete version files
            $versions = MediaVersion::allForAttachment($id);
            $dir      = self::getDirectory($attachment['visibility'] ?? 'public');
            foreach ($versions as $version) {
                $versionPath = $dir . $version['filename'];
                if (file_exists($versionPath)) {
                    unlink($versionPath);
                }
            }
        }

        // The picture places that showed it are left empty (`PicturePlace`), as
        // every gallery is by the cascade.
        PicturePlace::forget($id);

        // Delete DB record (version records cascade via FK)
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('DELETE FROM attachments WHERE id = :id');
        return $stmt->execute([':id' => $id]);
    }

    /**
     * Change visibility and physically move the file between directories. A
     * file made public gets its smaller widths after the answer.
     */
    public static function changeVisibility(int $id, string $newVisibility): bool
    {
        $moved = \Cms\Media\Sizes::alone($id, static fn (int $id): ?bool => self::moveTo($id, $newVisibility));
        if ($moved === true && $newVisibility === 'public') {
            \Cms\Media\Sizes::afterAnswer($id);
        }

        return $moved !== false;
    }

    /** `changeVisibility()`, with the file to itself: true when it moved, null when it was there already, false when it could not. */
    private static function moveTo(int $id, string $newVisibility): ?bool
    {
        $attachment = self::find($id);
        if ($attachment === null) {
            return false;
        }

        $oldVisibility = $attachment['visibility'] ?? 'public';
        if ($oldVisibility === $newVisibility) {
            return null;
        }
        // A file the site already had is public where it is, and moving it
        // would break its address (`register()`).
        if (self::isSiteFile($attachment)) {
            return false;
        }

        // A private file has no smaller widths at a public address, and no
        // PNG of it for emails; a file made public gets its widths below.
        \Cms\Media\Sizes::forget($attachment);
        \Cms\Media\EmailLogo::forget($attachment);
        $oldDir = self::getDirectory($oldVisibility);
        $newDir = self::getDirectory($newVisibility);

        // Ensure target directory exists
        if (!is_dir($newDir)) {
            mkdir($newDir, 0775, true);
        }

        // Move the current file
        $oldPath = $oldDir . $attachment['filename'];
        $newPath = $newDir . $attachment['filename'];
        if (file_exists($oldPath)) {
            if (!rename($oldPath, $newPath)) {
                return false;
            }
        }

        // Move version files too
        $versions = MediaVersion::allForAttachment($id);
        foreach ($versions as $version) {
            $vOld = $oldDir . $version['filename'];
            $vNew = $newDir . $version['filename'];
            // A version lives in `versions/` below its file's folder, which the
            // other side may not have yet: without it the older copy of a file
            // made private stayed at its public address.
            if (file_exists($vOld)) {
                if (!is_dir(dirname($vNew))) {
                    @mkdir(dirname($vNew), 0775, true);
                }
                rename($vOld, $vNew);
            }
        }

        // Update DB record
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('UPDATE attachments SET visibility = :vis WHERE id = :id');

        return $stmt->execute([':vis' => $newVisibility, ':id' => $id]);
    }

    /**
     * Resolve an attachment ID to a full public URL.
     * Returns an empty string if the ID is 0, null, or not found.
     * Private files are routed through the PHP file controller.
     */
    public static function getUrl(int|string|null $id): string
    {
        if (empty($id)) {
            return '';
        }
        $row = self::find((int) $id);
        if ($row === null) {
            return '';
        }
        return self::urlOf($row);
    }

    /** `getUrl()` for a row already read: its full address. */
    public static function urlOf(array $attachment): string
    {
        return BASE_URL . self::address($attachment);
    }

    /**
     * A row's address after the site's own: `/files/{id}` for a private or a
     * members' file, a file the site already had at its own (`/img/blog/x.jpg`,
     * each part encoded), else its place in uploads/.
     */
    public static function address(array $attachment): string
    {
        if (($attachment['visibility'] ?? 'public') !== 'public') {
            return '/files/' . $attachment['id'];
        }
        if (self::isSiteFile($attachment)) {
            return implode('/', array_map('rawurlencode', explode('/', (string) $attachment['site_path'])));
        }
        return '/uploads/' . $attachment['filename'];
    }

    /**
     * A PICTURE FOR A TEMPLATE THAT DRAWS ITS OWN `<img>`: its address, its
     * size, its alternative text, and each narrower width's address by width,
     * narrowest first:
     *
     *   ['url' => '/img/blog/x.jpg', 'width' => 1200, 'height' => 800, 'alt' => '…',
     *    'variants' => [480 => '/img/blog/x-480.jpg', 768 => '/img/blog/x-768.jpg'],
     *    'focus' => ['x' => 50, 'y' => 20], 'position' => '50% 20%', 'focused' => true]
     *
     * ITS FOCAL POINT (`focus()`), for a template that cuts the picture to a
     * frame of its own: `position` is ready to print as `object-position`, and
     * both are the centre for a picture with none set. `focused` says whether
     * one is set, so a theme whose frames cut at a spot of their own keeps that
     * spot for a picture with none, with no lookup of its own.
     *
     * For any picture in the library: a file the site already had, with its
     * own copies beside it, or an upload, with the widths `Media\Sizes` made.
     * Addresses are paths from the site's root (as `Helpers\Url::path()`
     * writes them), so a page served on any of the site's host names loads
     * them from itself. A private picture has its `/files/{id}` address and no
     * variants. Null for no such file, or one that is not an image.
     *
     * @return array{url: string, width: ?int, height: ?int, alt: string, variants: array<int, string>, focus: array{x: int, y: int}, position: string, focused: bool}|null
     */
    public static function image(int|string|null $id): ?array
    {
        $row = empty($id) ? null : self::find((int) $id);
        if ($row === null || !str_starts_with((string) ($row['mime_type'] ?? ''), 'image/')) {
            return null;
        }
        $root     = rtrim(defined('BASE_PATH') ? (string) BASE_PATH : '', '/');
        $variants = [];
        if (($row['visibility'] ?? 'public') === 'public') {
            foreach (\Cms\Media\Sizes::addresses($row) as $width => $address) {
                $variants[$width] = $root . $address;
            }
        }

        return [
            'url'      => $root . self::address($row),
            'width'    => $row['width'] !== null ? (int) $row['width'] : null,
            'height'   => $row['height'] !== null ? (int) $row['height'] : null,
            'alt'      => (string) ($row['alt_text'] ?? ''),
            'variants' => $variants,
            'focus'    => self::focus($row) ?? self::CENTRE,
            'position' => self::position($row),
            'focused'  => self::focus($row) !== null,
        ];
    }

    /** Where a picture with no focal point is cut about: its middle. */
    public const CENTRE = ['x' => 50, 'y' => 50];

    /** What a focal point that cannot be kept is told. */
    public const FOCUS_NEEDED = 'A focal point is two whole numbers from 0 to 100: how far across the picture, and how far down.';

    /**
     * A PICTURE'S FOCAL POINT (migration 169): the part of it that stays in
     * view when a frame cuts it to another shape, as two whole percentages,
     * across from its left edge and down from its top. Staff set it on the
     * picture in the media library. Null when none is set, and the picture is
     * then cut about its centre.
     *
     * @param  array<string, mixed> $attachment
     * @return array{x: int, y: int}|null
     */
    public static function focus(array $attachment): ?array
    {
        $x = $attachment['focus_x'] ?? null;
        $y = $attachment['focus_y'] ?? null;
        if ($x === null || $y === null) {
            return null;
        }

        return ['x' => max(0, min(100, (int) $x)), 'y' => max(0, min(100, (int) $y))];
    }

    /**
     * The point as `object-position` takes it, `50% 20%`: the centre for a
     * picture with none set.
     *
     * @param array<string, mixed> $attachment
     */
    public static function position(array $attachment): string
    {
        $focus = self::focus($attachment) ?? self::CENTRE;

        return $focus['x'] . '% ' . $focus['y'] . '%';
    }

    /**
     * FOR AN `<img>` THE CMS DRAWS IN A FRAME (a gallery's tile, a product's
     * thumbnail, the library's own tiles): its `style` attribute with the
     * point, a space before it, or nothing for a picture with none set, which
     * is drawn as it always was.
     *
     * @param array<string, mixed> $attachment
     */
    public static function positionStyle(array $attachment): string
    {
        return self::focus($attachment) === null ? '' : ' style="object-position: ' . self::position($attachment) . '"';
    }

    /**
     * A POINT AS IT ARRIVES, from the library's details or an import's file:
     * the two numbers, null for none (both empty), or false for anything
     * else, one given without the other included.
     *
     * @return array{x: int, y: int}|null|false
     */
    public static function focusFrom(mixed $x, mixed $y): array|null|false
    {
        $given = [];
        foreach ([$x, $y] as $one) {
            if ($one === null || $one === '') {
                $given[] = null;
            } elseif ((is_int($one) || (is_string($one) && preg_match('/^\d{1,3}\z/', $one) === 1)) && (int) $one >= 0 && (int) $one <= 100) {
                $given[] = (int) $one;
            } else {
                return false;
            }
        }
        if ($given[0] === null && $given[1] === null) {
            return null;
        }

        return $given[0] === null || $given[1] === null ? false : ['x' => $given[0], 'y' => $given[1]];
    }

    /**
     * Set a picture's focal point, or clear it (null). False for a file that
     * is not a picture, or not in the library.
     *
     * @param array{x: int, y: int}|null $focus as `focusFrom()` gives it
     */
    public static function setFocus(int $id, ?array $focus): bool
    {
        $row = self::find($id);
        if ($row === null || !str_starts_with((string) ($row['mime_type'] ?? ''), 'image/')) {
            return false;
        }

        return self::update($id, ['focus_x' => $focus['x'] ?? null, 'focus_y' => $focus['y'] ?? null]);
    }

    /**
     * FOR ANY FILE IN THE LIBRARY, what a theme prints of it: its address,
     * the name it was given, its size in bytes and in words, its type and its
     * extension. A file field keeps the id, so a file renamed in the library
     * (`Media\Rename`) is followed. Null for no such file.
     *
     * @return array{url: string, name: string, size: int, size_words: string, mime: string, extension: string}|null
     */
    public static function file(int|string|null $id): ?array
    {
        $row = empty($id) ? null : self::find((int) $id);
        if ($row === null) {
            return null;
        }
        $root = rtrim(defined('BASE_PATH') ? (string) BASE_PATH : '', '/');
        $name = trim((string) ($row['original_name'] ?? '')) !== '' ? (string) $row['original_name'] : (string) $row['filename'];

        return [
            'url'        => $root . self::address($row),
            'name'       => $name,
            'size'       => (int) $row['file_size'],
            'size_words' => self::sizeInWords((int) $row['file_size']),
            'mime'       => (string) $row['mime_type'],
            'extension'  => strtolower(pathinfo((string) $row['filename'], PATHINFO_EXTENSION)),
        ];
    }

    /**
     * A GALLERY FIELD'S PICTURES, for a theme that draws its own: each what
     * `image()` gives, with its `id` and its `caption`, in order. Its value as
     * kept (`[{"id": 12, "caption": "…"}]`); a picture no longer in the
     * library is left out.
     *
     * @return list<array{id: int, url: string, width: ?int, height: ?int, alt: string, variants: array<int, string>, focus: array{x: int, y: int}, position: string, focused: bool, caption: string}>
     */
    public static function gallery(mixed $value): array
    {
        $out = [];
        foreach (\Cms\ContentType\FieldRenderer::galleryItems(is_string($value) ? $value : '') as $item) {
            $image = self::image((int) $item['attachment_id']);
            if ($image !== null) {
                $out[] = ['id' => (int) $item['attachment_id']] + $image + ['caption' => (string) $item['caption']];
            }
        }

        return $out;
    }

    /**
     * Get the physical filesystem path for an attachment: a file the site
     * already had where it is (`register()`), else its place in uploads/.
     */
    public static function getFilePath(array $attachment): string
    {
        if (self::isSiteFile($attachment)) {
            return PUBLIC_PATH . $attachment['site_path'];
        }
        return self::getDirectory($attachment['visibility'] ?? 'public') . $attachment['filename'];
    }

    /**
     * Get the upload directory path for a given visibility.
     */
    private static function getDirectory(string $visibility): string
    {
        return $visibility !== 'public'
            ? PUBLIC_PATH . '/uploads/private/'
            : PUBLIC_PATH . '/uploads/';
    }

    /**
     * A PICTURE DESCRIBED BY ITS FILE, for another install to find in its own
     * library (`Content\Import`), where its id names some other file: its
     * name as uploaded, its file's name, the file's size and its contents'
     * SHA-256, the file reached as everything else reaches it
     * (`getFilePath()`), and its focal point when one is set (`focus()`),
     * for a picture found there to take when it has none. Null when there is
     * no such attachment.
     *
     * @return array{name: string, file: string, size: int, sha256: string, focus?: array{x: int, y: int}}|null
     */
    public static function describe(int $id): ?array
    {
        $media = $id > 0 ? self::find($id) : null;
        if ($media === null) {
            return null;
        }
        $path = self::getFilePath($media);

        $focus = self::focus($media);

        return [
            'name'   => (string) ($media['original_name'] ?? ''),
            'file'   => basename($path),
            'size'   => is_file($path) ? (int) filesize($path) : (int) ($media['file_size'] ?? 0),
            'sha256' => is_file($path) ? (string) hash_file('sha256', $path) : '',
        ] + ($focus !== null ? ['focus' => $focus] : []);
    }

    /**
     * THE PICTURE IN THIS LIBRARY THAT A DESCRIPTION NAMES (`describe()`): the
     * public image with the same contents, looked for among those of the same
     * size; or else the one public image whose name as uploaded, and then
     * whose file's name, is the same, when only one has it. Null when none
     * does, or when a name is shared and the contents match none.
     *
     * @param array{name?: string, file?: string, size?: int, sha256?: string} $image
     */
    public static function findDescribed(array $image): ?int
    {
        static $found = [];
        $name = trim((string) ($image['name'] ?? ''));
        $file = basename(trim((string) ($image['file'] ?? '')));
        $size = (int) ($image['size'] ?? 0);
        $sha  = strtolower(trim((string) ($image['sha256'] ?? '')));
        $key  = $name . "\0" . $file . "\0" . $size . "\0" . $sha;
        if (array_key_exists($key, $found)) {
            return $found[$key];
        }
        $pdo    = Database::getInstance();
        $public = "visibility = 'public' AND mime_type LIKE 'image/%'";
        $id     = null;
        if ($size > 0 && preg_match('/^[0-9a-f]{64}$/', $sha) === 1) {
            $same = $pdo->prepare("SELECT * FROM attachments WHERE {$public} AND file_size = ? ORDER BY id");
            $same->execute([$size]);
            foreach ($same->fetchAll(PDO::FETCH_ASSOC) as $media) {
                $path = self::getFilePath($media);
                if (is_file($path) && hash_equals($sha, (string) hash_file('sha256', $path))) {
                    $id = (int) $media['id'];
                    break;
                }
            }
        }
        foreach ([['original_name = ?', [$name], $name], ["(filename = ? OR filename LIKE CONCAT('%/', ?))", [$file, $file], $file]] as [$where, $args, $given]) {
            if ($id !== null || $given === '') {
                continue;
            }
            $named = $pdo->prepare("SELECT id FROM attachments WHERE {$public} AND {$where} LIMIT 2");
            $named->execute($args);
            $ids = $named->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) === 1) {
                $id = (int) $ids[0];
            }
        }

        return $found[$key] = $id;
    }
}
