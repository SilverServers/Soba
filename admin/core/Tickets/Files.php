<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Database\Database;
use Cms\Site\Words;

/**
 * A TICKET'S ATTACHMENTS, SERVED BY THE WEB SERVER, NEVER THROUGH PHP: a file
 * downloading holds no PHP worker, of which a shared host has few.
 *
 * Each file sits in a folder of its own under `www/uploads/tickets/`, named by
 * 32 random hex digits, which only the ticket's screens, its customer's page
 * and its emails hand out: the folder is the secret part of the address. The
 * folder's own `.htaccess` lists nothing and runs nothing, and anything a
 * browser could run arrives as a sandboxed download.
 *
 * A page uploads a file as soon as it is picked (one request each, under what
 * PHP takes in a request); the message it was picked for takes it when it is
 * sent (`bind()`). One nobody sent within a day goes (`sweep()`).
 */
final class Files
{
    /** Files on one message, at most. */
    public const MOST = 5;

    /** What a file may be, by its extension, and the type it is kept and served as. */
    public const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'heic' => 'image/heic', 'heif' => 'image/heif', 'avif' => 'image/avif', 'bmp' => 'image/bmp',
        'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'log' => 'text/plain', 'csv' => 'text/csv', 'rtf' => 'application/rtf',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'zip' => 'application/zip', 'eml' => 'message/rfc822', 'msg' => 'application/vnd.ms-outlook',
        'mp4' => 'video/mp4', 'mov' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav',
    ];

    /** Pictures a page shows in place. */
    private const PICTURES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    public const FOLDER_RE = '/^[a-f0-9]{32}$/';

    /** Room in a request for the rest of it beside the file. */
    private const MARGIN = 64 * 1024;

    /** The folder the files sit in, under the web root. */
    public static function dir(): string
    {
        return PUBLIC_PATH . '/uploads/tickets';
    }

    /** The address of a file under the web root, from the host's root: `/uploads/tickets/<folder>/<name>`. */
    public static function path(array $f): string
    {
        return '/uploads/tickets/' . $f['folder'] . '/' . rawurlencode((string) $f['stored']);
    }

    /** Its address on the site's own address (the admin's screens). */
    public static function url(array $f): string
    {
        return rtrim(defined('BASE_PATH') ? (string) BASE_PATH : '', '/') . self::path($f);
    }

    /**
     * The biggest file taken: what one request to PHP carries, less room for
     * the rest of it, and never more than the media library takes.
     */
    public static function limit(): int
    {
        return max(1024 * 1024, min(\Cms\Forms\Upload::phpMost() - self::MARGIN, \Cms\Models\Media::maxFileSize()));
    }

    /** The `accept` a file picker carries. */
    public static function accept(): string
    {
        return '.' . implode(',.', array_keys(self::TYPES));
    }

    public static function ext(string $name): string
    {
        return strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    }

    public static function isPicture(array $f): bool
    {
        return in_array(self::ext((string) $f['stored']), self::PICTURES, true);
    }

    /** The name people see: no path, no control characters, at most 200 characters. */
    public static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));
        return mb_substr($name !== '' ? $name : 'file', 0, 200);
    }

    /** The name on disk and in its address: letters, digits and dashes, and its one allowed extension. */
    public static function storedName(string $original): string
    {
        $ext   = self::ext($original);
        $base  = (string) pathinfo($original, PATHINFO_FILENAME);
        $ascii = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base) : false;
        $base  = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $ascii !== false ? $ascii : $base));
        $base  = trim(substr($base, 0, 80), '-');
        return ($base !== '' ? $base : 'file') . '.' . $ext;
    }

    /** Why a file cannot be taken, in the words shown beside it, or null when it can. */
    public static function refusal(string $name, int $bytes): ?string
    {
        if (!isset(self::TYPES[self::ext($name)])) {
            return Words::label('ticket_file_kind');
        }
        if ($bytes <= 0) {
            return Words::label('ticket_file_empty');
        }
        if ($bytes > self::limit()) {
            return Words::label('ticket_file_over', ['size' => Text::size(self::limit())]);
        }
        return null;
    }

    /**
     * Keeps one file in a folder of its own and records it, not yet on any
     * message unless one is given. Returns its row.
     *
     * @throws \InvalidArgumentException a file that cannot be taken, in words to show
     */
    public static function store(string $bytes, string $name, ?int $ticketId = null, ?int $messageId = null): array
    {
        $name = self::displayName($name);
        if (($why = self::refusal($name, strlen($bytes))) !== null) {
            throw new \InvalidArgumentException($why);
        }
        $folder = bin2hex(random_bytes(16));
        $dir    = self::dir() . '/' . $folder;
        $stored = self::storedName($name);
        if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0755, true) && !is_dir(self::dir())) {
            throw new \RuntimeException('could not make ' . self::dir());
        }
        if (!@mkdir($dir, 0755) || file_put_contents($dir . '/' . $stored, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('could not write ' . $folder);
        }
        @chmod($dir . '/' . $stored, 0644);
        $pdo = Database::getInstance();
        $pdo->prepare('INSERT INTO ticket_files (ticket_id, message_id, name, mime, bytes, folder, `stored`, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ticketId, $messageId, $name, self::TYPES[self::ext($name)], strlen($bytes), $folder, $stored, gmdate('Y-m-d H:i:s')]);
        $q = $pdo->prepare('SELECT * FROM ticket_files WHERE id = ?');
        $q->execute([(int) $pdo->lastInsertId()]);
        return (array) $q->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return list<string> the upload folders a form posted (`files[]`) */
    public static function posted(array $post): array
    {
        $files = $post['files'] ?? [];
        return array_values(array_filter(is_array($files) ? $files : [],
            static fn ($f): bool => is_string($f) && preg_match(self::FOLDER_RE, $f) === 1));
    }

    /** Takes uploads still waiting (on no message yet) onto a message: at most `MOST`. */
    public static function bind(array $folders, int $ticketId, int $messageId): void
    {
        $folders = array_slice(array_values(array_unique(array_filter($folders,
            static fn ($f): bool => is_string($f) && preg_match(self::FOLDER_RE, $f) === 1))), 0, self::MOST);
        $bind = Database::getInstance()->prepare('UPDATE ticket_files SET ticket_id = ?, message_id = ?
                                                  WHERE folder = ? AND message_id IS NULL AND (ticket_id IS NULL OR ticket_id = ?)');
        foreach ($folders as $folder) {
            $bind->execute([$ticketId, $messageId, $folder, $ticketId]);
        }
    }

    /** @return list<array<string, mixed>> a message's files */
    public static function ofMessage(int $messageId): array
    {
        $q = Database::getInstance()->prepare('SELECT * FROM ticket_files WHERE message_id = ? ORDER BY id');
        $q->execute([$messageId]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Uploads nobody sent within a day: their files and rows go. */
    public static function sweep(): void
    {
        $pdo = Database::getInstance();
        $q   = $pdo->prepare('SELECT id, folder FROM ticket_files WHERE message_id IS NULL AND created_at < ?');
        $q->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
        $del = $pdo->prepare('DELETE FROM ticket_files WHERE id = ?');
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $f) {
            self::removeFolder((string) $f['folder']);
            $del->execute([$f['id']]);
        }
    }

    public static function removeFolder(string $folder): void
    {
        if (preg_match(self::FOLDER_RE, $folder) !== 1) {
            return;
        }
        $dir = self::dir() . '/' . $folder;
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
