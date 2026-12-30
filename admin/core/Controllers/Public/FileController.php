<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Auth\Auth;
use Cms\Http\Cache;
use Cms\Models\Media;
use Cms\Site\Words;

/**
 * FileController — serves files by attachment ID.
 *
 * Public files are normally served directly by Apache. This controller is the
 * only access path for private files and requires authentication.
 */
class FileController
{
    /**
     * GET /files/{id}
     */
    public function serve(array $vars = []): void
    {
        $id         = (int) ($vars['id'] ?? 0);
        $attachment  = Media::find($id);

        if ($attachment === null) {
            http_response_code(404);
            echo Words::say('file_gone');
            exit;
        }

        $visibility = $attachment['visibility'] ?? 'public';

        // PRIVATE: staff. FOR MEMBERS: staff, and members it is open to
        // (`Members\Access::mayOpenFile()`).
        if (!\Cms\Members\Access::mayOpenFile($attachment)) {
            http_response_code(403);
            echo Words::say('file_private');
            exit;
        }

        $filePath = Media::getFilePath($attachment);

        if (!file_exists($filePath)) {
            http_response_code(404);
            echo Words::say('file_gone');
            exit;
        }

        // Send appropriate headers
        header('Content-Type: ' . $attachment['mime_type']);
        header('Content-Length: ' . filesize($filePath));
        header('Content-Disposition: inline; filename="' . addslashes($attachment['original_name']) . '"');

        if ($visibility !== 'public') {
            Cache::noStore(private: true);
        } else {
            Cache::publicFor(86400);
        }

        readfile($filePath);
        exit;
    }
}
