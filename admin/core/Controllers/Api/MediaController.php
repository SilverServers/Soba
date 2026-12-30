<?php

declare(strict_types=1);

namespace Cms\Controllers\Api;

use Cms\Auth\Auth;
use Cms\Helpers\Dates;
use Cms\Media\Optimizer;
use Cms\Media\Sizes;
use Cms\Models\Media;
use Cms\Models\MediaRejected;
use Cms\Models\MediaFolder;
use Cms\Models\MediaVersion;
use Cms\Http\Cache;

class MediaController
{


    // ----------------------------------------------------------------
    // GET /api/v1/media
    // ----------------------------------------------------------------

    public function list(array $vars = []): void
    {
        Auth::requireAuth();

        $page       = max(1, (int) ($_GET['page'] ?? 1));
        $type       = in_array($_GET['type'] ?? '', ['image', 'document'], true)
                    ? $_GET['type'] : null;
        // An empty folder_id is any folder, as on the library screen; 0 is unfiled.
        $folderId   = is_string($_GET['folder_id'] ?? null) && ctype_digit($_GET['folder_id'])
                    ? (int) $_GET['folder_id'] : null;
        $visibility = in_array($_GET['visibility'] ?? '', ['public', 'private'], true)
                    ? $_GET['visibility'] : null;
        $search     = is_string($_GET['search'] ?? null) && trim($_GET['search']) !== ''
                    ? trim($_GET['search']) : null;
        // The library screen's orders (`Media::SORTS`); anything else is newest first.
        $sort       = is_string($_GET['sort'] ?? null) && isset(Media::SORTS[$_GET['sort']])
                    ? $_GET['sort'] : Media::DEFAULT_SORT;
        // A FILE FIELD'S KINDS ("pdf, docx"), as its File types box names them
        // (`Media::kindsFor()`): only files of those kinds. None named is any.
        $kinds      = is_string($_GET['accept'] ?? null) ? Media::kindsFor($_GET['accept']) : [];

        $result = Media::all($page, 40, $type, $folderId, $visibility, $search, $sort, $kinds !== [] ? array_keys($kinds) : null);

        $items = array_map(
            fn(array $a): array => $this->attachmentPayload($a),
            $result['items']
        );

        $this->json(['success' => true, 'data' => [
            'items'       => $items,
            'total'       => $result['total'],
            'page'        => $page,
            'total_pages' => (int) ceil($result['total'] / 40),
        ]]);
    }

    // ----------------------------------------------------------------
    // POST /api/v1/media/upload/piece
    // ----------------------------------------------------------------

    /**
     * ONE PIECE OF A FILE TOO LARGE FOR ONE REQUEST (`Media\Pieces`): kept in
     * order, and the last makes it whole and puts it in the library, as an
     * upload is, with the same folder, visibility and alt text, or, with
     * `replace` naming a library file, in that file's place, as Replace does.
     * The answer to a piece before the last is `{"done": false}`; to the
     * last, the file's.
     */
    public function uploadPiece(array $vars = []): void
    {
        Auth::requireAuth();

        $file = $_FILES['piece'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            $this->json(['success' => false, 'error' => 'That piece did not arrive. Send the file again.'], 400);
            return;
        }
        $visibility = in_array($_POST['visibility'] ?? 'public', ['private', 'members'], true) && Auth::hasRole('editor') ? (string) $_POST['visibility'] : 'public';
        $folderId   = isset($_POST['folder_id']) && is_numeric($_POST['folder_id']) ? (int) $_POST['folder_id'] : null;
        $replacing  = isset($_POST['replace']) && ctype_digit((string) $_POST['replace']) ? $this->replaceable((int) $_POST['replace']) : null;
        $whole      = $replacing !== null
            ? function (string $path, string $name) use ($replacing): int {
                $this->replaceWith($replacing, $path, $name, false);
                return (int) $replacing['id'];
            }
            : static function (string $path, string $name) use ($folderId, $visibility): int {
                // A PICTURE WITH NO ALT TEXT, while the site asks for it on
                // every one (`Media\AltText`): refused once it is whole, as a
                // file of a kind the library does not take is.
                $missing = \Cms\Media\AltText::uploadProblem($path, $_POST['alt_text'] ?? null);
                if ($missing !== null) {
                    throw new MediaRejected($missing);
                }

                return Media::store($path, $name, [
                    'folder_id'   => $folderId,
                    'visibility'  => $visibility,
                    'alt_text'    => isset($_POST['alt_text']) ? trim((string) $_POST['alt_text']) : null,
                    'uploaded_by' => (int) (Auth::user()['id'] ?? 0),
                    'waiting'     => true,
                ]);
            };

        try {
            $id = \Cms\Media\Pieces::keep((int) (Auth::user()['id'] ?? 0), [
                'upload' => (string) ($_POST['upload'] ?? ''),
                'index'  => (int) ($_POST['index'] ?? -1),
                'count'  => (int) ($_POST['count'] ?? 0),
                'name'   => mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 255),
                'size'   => (int) ($_POST['size'] ?? 0),
            ], (string) $file['tmp_name'], $whole);
        } catch (MediaRejected $e) {
            $this->json(['success' => false, 'error' => $e->getMessage()], 400);
            return;
        } catch (\RuntimeException $e) {
            error_log('CMS media piece: ' . $e->getMessage());
            $this->json(['success' => false, 'error' => 'Failed to save the uploaded file.'], 500);
            return;
        }
        if ($id === null) {
            $this->json(['success' => true, 'data' => ['done' => false]]);
            return;
        }
        $attachment = Media::find($id);
        $this->json(['success' => true, 'data' => ['done' => true] + ($attachment !== null ? $this->attachmentPayload($attachment) : ['id' => $id])]);
    }

    // ----------------------------------------------------------------
    // POST /api/v1/media/upload
    // ----------------------------------------------------------------

    public function upload(array $vars = []): void
    {
        Auth::requireAuth();

        if (empty($_FILES['file']) || $_FILES['file']['error'] === UPLOAD_ERR_NO_FILE) {
            $this->json(['success' => false, 'error' => 'No file provided.'], 400);
            return;
        }

        $file  = $_FILES['file'];
        $error = $file['error'];

        if ($error !== UPLOAD_ERR_OK) {
            $this->json(['success' => false, 'error' => $this->uploadErrorMessage($error)], 400);
            return;
        }

        // Determine visibility and folder. The FILE's rules — size, type,
        // stored name, where it lives — are `Media::store()`'s, the same for
        // every door into the library.
        $folderId   = isset($_POST['folder_id']) && is_numeric($_POST['folder_id'])
                    ? (int) $_POST['folder_id'] : null;
        $visibility = in_array($_POST['visibility'] ?? '', ['public', 'private', 'members'], true)
                    ? $_POST['visibility'] : 'public';
        $altText    = isset($_POST['alt_text']) ? trim($_POST['alt_text']) : null;

        // Only editor+ can upload as private, or for members
        if ($visibility !== 'public' && !Auth::hasRole('editor')) {
            $visibility = 'public';
        }

        // A PICTURE WITH NO ALT TEXT, while the site asks for it on every one
        // (`Media\AltText`): refused before it is kept.
        $missing = \Cms\Media\AltText::uploadProblem((string) $file['tmp_name'], $_POST['alt_text'] ?? null);
        if ($missing !== null) {
            $this->json(['success' => false, 'error' => $missing], 400);
            return;
        }

        try {
            $id = Media::store((string) $file['tmp_name'], (string) $file['name'], [
                'folder_id'   => $folderId,
                'visibility'  => $visibility,
                'alt_text'    => $altText,
                'uploaded_by' => (int) (Auth::user()['id'] ?? 0),
                'waiting'     => true,
            ], true);
        } catch (MediaRejected $e) {
            $this->json(['success' => false, 'error' => $e->getMessage()], 400);
            return;
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'error' => 'Failed to save the uploaded file.'], 500);
            return;
        }

        $attachment = Media::find($id);
        $this->json(['success' => true, 'data' => $this->attachmentPayload($attachment)]);
    }

    // ----------------------------------------------------------------
    // POST /api/v1/media/{id}/update
    // ----------------------------------------------------------------

    public function update(array $vars = []): void
    {
        Auth::requireAuth();

        $id         = (int) ($vars['id'] ?? 0);
        $attachment = Media::visible($id);

        if ($attachment === null) {
            $this->json(['success' => false, 'error' => 'Attachment not found.'], 404);
            return;
        }

        $data = [];

        // A PICTURE'S ALT TEXT SAVED BLANK, while the site asks for it on
        // every one (`Media\AltText`): refused before anything is saved.
        if (array_key_exists('alt_text', $_POST) && \Cms\Media\AltText::required()
            && str_starts_with((string) ($attachment['mime_type'] ?? ''), 'image/')
            && (!is_string($_POST['alt_text']) || trim($_POST['alt_text']) === '')) {
            $this->json(['success' => false, 'error' => \Cms\Media\AltText::NEEDED], 400);
            return;
        }

        // ── ITS FOCAL POINT (migration 169), as the details post it: two whole
        // percentages, or both empty for none. A picture's only, and one that
        // cannot be kept is refused before anything is saved.
        if (array_key_exists('focus_x', $_POST) || array_key_exists('focus_y', $_POST)) {
            if (!str_starts_with((string) ($attachment['mime_type'] ?? ''), 'image/')) {
                $this->json(['success' => false, 'error' => 'Only a picture has a focal point.'], 400);
                return;
            }
            $focus = Media::focusFrom($_POST['focus_x'] ?? null, $_POST['focus_y'] ?? null);
            if ($focus === false) {
                $this->json(['success' => false, 'error' => Media::FOCUS_NEEDED], 400);
                return;
            }
            $data['focus_x'] = $focus['x'] ?? null;
            $data['focus_y'] = $focus['y'] ?? null;
        }

        // ── THE FILE'S NAME (editor+ only): the file renamed, and every
        // address the site keeps for it (`Media::rename()`). Done first, and a
        // name refused saves nothing else.
        if (array_key_exists('file_name', $_POST)) {
            if (!Auth::hasRole('editor')) {
                $this->json(['success' => false, 'error' => 'Insufficient permissions.'], 403);
                return;
            }
            $why = Media::rename($id, (string) $_POST['file_name']);
            if ($why !== null) {
                $this->json(['success' => false, 'error' => $why], 400);
                return;
            }
        }

        // Title (stored as original_name)
        if (isset($_POST['title'])) {
            $data['original_name'] = trim($_POST['title']);
        }

        // Alt text
        if (isset($_POST['alt_text'])) {
            $data['alt_text'] = trim($_POST['alt_text']);
        }

        // Folder (editor+ only)
        if (array_key_exists('folder_id', $_POST)) {
            if (!Auth::hasRole('editor')) {
                $this->json(['success' => false, 'error' => 'Insufficient permissions.'], 403);
                return;
            }
            $data['folder_id'] = ($_POST['folder_id'] === '' || $_POST['folder_id'] === null)
                ? null : (int) $_POST['folder_id'];
        }

        // ── THE DATES (editor+ only), as the details' boxes post them: the
        // site's wall-clock time (`Dates::fromInput()`), stored in UTC. A box
        // left as it was changes nothing: a box holds minutes, and re-saving
        // it would cut the seconds off every file whose title was edited,
        // reordering files added in the same minute. Date added cannot be
        // emptied; an empty Date taken is "not known".
        foreach (['created_at' => 'Date added', 'taken_at' => 'Date taken'] as $key => $label) {
            if (!array_key_exists($key, $_POST)) {
                continue;
            }
            if (!Auth::hasRole('editor')) {
                $this->json(['success' => false, 'error' => 'Insufficient permissions.'], 403);
                return;
            }
            $typed = trim((string) $_POST[$key]);
            if ($typed === Dates::toInput(isset($attachment[$key]) ? (string) $attachment[$key] : null)) {
                continue;
            }
            $utc = Dates::fromInput($typed);
            if ($utc === false || ($utc === null && $key === 'created_at')) {
                $this->json(['success' => false, 'error' => $label . ' needs a date and a time.'], 400);
                return;
            }
            $data[$key] = $utc;
        }

        // Visibility (editor+ only) — uses changeVisibility for physical file move
        if (isset($_POST['visibility'])) {
            if (!Auth::hasRole('editor')) {
                $this->json(['success' => false, 'error' => 'Insufficient permissions.'], 403);
                return;
            }
            $newVisibility = $_POST['visibility'];
            if (in_array($newVisibility, ['public', 'private', 'members'], true)) {
                // A file the site already had is public at its own address
                // (`Media::register()`): refused before anything is saved.
                if ($newVisibility !== 'public' && Media::isSiteFile($attachment)) {
                    $this->json(['success' => false, 'error' => 'This is the site\'s own file, public at its own address: it cannot be made private.'], 400);
                    return;
                }
                Media::changeVisibility($id, $newVisibility);
            }
        }

        if (!empty($data)) {
            Media::update($id, $data);
        }

        $updated = Media::find($id);
        $this->json(['success' => true, 'data' => $this->attachmentPayload($updated)]);
    }

    // ----------------------------------------------------------------
    // POST /api/v1/media/{id}/replace
    // ----------------------------------------------------------------

    public function replace(array $vars = []): void
    {
        Auth::requireAuth();

        $attachment = $this->replaceable((int) ($vars['id'] ?? 0));

        if (empty($_FILES['file']) || $_FILES['file']['error'] === UPLOAD_ERR_NO_FILE) {
            $this->json(['success' => false, 'error' => 'No file provided.'], 400);
            return;
        }

        $file  = $_FILES['file'];
        $error = $file['error'];

        if ($error !== UPLOAD_ERR_OK) {
            $this->json(['success' => false, 'error' => $this->uploadErrorMessage($error)], 400);
            return;
        }

        try {
            $this->replaceWith($attachment, (string) $file['tmp_name'], (string) $file['name'], true);
        } catch (MediaRejected $e) {
            $this->json(['success' => false, 'error' => $e->getMessage()], 400);
            return;
        } catch (\PDOException $e) {
            // The database's, never shown: the error handler's, as it always was.
            throw $e;
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'error' => $e->getMessage()], 500);
            return;
        }

        $updated = Media::find((int) $attachment['id']);
        $this->json(['success' => true, 'data' => $this->attachmentPayload((array) $updated)]);
    }

    /**
     * The library file a replacement may take the place of: answered with a
     * 404, or a 400 for a file the site already had, and stopped, when it may not.
     *
     * @return array<string, mixed>
     */
    private function replaceable(int $id): array
    {
        $attachment = Media::visible($id);
        if ($attachment === null) {
            $this->json(['success' => false, 'error' => 'Attachment not found.'], 404);
        }
        // A file the site already had keeps its own file and address (`Media::register()`).
        if (Media::isSiteFile($attachment)) {
            $this->json(['success' => false, 'error' => 'This is the site\'s own file, kept at its own address: it cannot be replaced here.'], 400);
        }

        return $attachment;
    }

    /**
     * A FILE IN A LIBRARY FILE'S PLACE: Replace's, whether the file came in
     * one request (`$uploaded`, an HTTP upload's temporary file, which only
     * `move_uploaded_file()` may move) or in pieces (copied).
     *
     * @param array<string, mixed> $attachment
     * @throws MediaRejected     a refusal, in a sentence for the person who chose the file
     * @throws \RuntimeException a failure, likewise
     */
    private function replaceWith(array $attachment, string $path, string $originalName, bool $uploaded): void
    {
        $id = (int) $attachment['id'];

        // THE UPLOADER'S RULES, not a second copy of them (`Media::admit()`).
        $facts    = Media::admit($path);
        $mimeType = $facts['mime_type'];

        // ── THE ADDRESS MUST NOT CHANGE. THAT IS THE WHOLE FEATURE. ─────────
        // Minting a fresh `uniqid()` filename and pointing the row at it would
        // silently change the file's public URL, and every page, entry and
        // gallery already embedding the old address would 404 — while the
        // panel displays the new URL and looks correct.
        //
        // So: the stored filename is REUSED, and the outgoing bytes are copied
        // aside to a version filename first.

        // ── AND THE EXTENSION HAS TO MATCH, or the promise is a lie in a
        // different way: Apache types a public file from its extension, so a
        // PNG served from a `.jpg` name goes out as `image/jpeg`. Refusing is
        // honest; silently renaming would change the address after all.
        // A replacement for an image stored as WebP is stored as WebP too
        // (`Optimizer`), under the same .webp name. An older JPEG or PNG keeps
        // its type, and so its address.
        $oldExt = strtolower((string) pathinfo((string) $attachment['filename'], PATHINFO_EXTENSION));
        $webp   = $oldExt === 'webp' ? Optimizer::webp($path, $mimeType) : null;
        $newExt = $webp !== null ? 'webp' : strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        if ($oldExt !== '' && $newExt !== $oldExt) {
            throw new MediaRejected('A replacement has to be the same file type (.' . $oldExt . '), '
                . 'because the address stays the same. Upload it as a new file instead.');
        }

        if ($webp !== null) {
            $mimeType = 'image/webp';
            $facts    = ['file_size' => strlen($webp['bytes']), 'width' => $webp['width'], 'height' => $webp['height']];
        }

        // WITH THE FILE TO ITSELF, and its row read again: the widths of the
        // picture going may be being made still (`Sizes::afterAnswer()`), and
        // they go with it. Those of the new one are made after the answer.
        Sizes::alone($id, function (int $id) use ($path, $originalName, $uploaded, $webp, $mimeType, $facts, $oldExt): void {
            $attachment = Media::find($id);
            if ($attachment === null) {
                throw new \RuntimeException('That file is no longer in the library.');
            }
            $storedFilename = (string) $attachment['filename'];
            $uploadsDir     = Media::dirFor((string) ($attachment['visibility'] ?? 'public'));
            $destPath       = $uploadsDir . '/' . $storedFilename;

            // COPY THE OUTGOING BYTES ASIDE BEFORE OVERWRITING. The bytes are
            // overwritten in place, so a version row naming the live filename would
            // point at the NEW file and the old one would simply be gone.
            $versionFilename = pathinfo($storedFilename, PATHINFO_FILENAME)
                . '.v' . (MediaVersion::countFor($id) + 1)
                . ($oldExt === '' ? '' : '.' . $oldExt);
            $versionsDir = $uploadsDir . '/versions';
            if (!is_dir($versionsDir)) {
                @mkdir($versionsDir, 0755, true);
            }
            if (is_file($destPath) && !@copy($destPath, $versionsDir . '/' . $versionFilename)) {
                throw new \RuntimeException('Could not archive the current file.');
            }

            MediaVersion::create([
                'attachment_id' => $id,
                'filename'      => 'versions/' . $versionFilename,
                'original_name' => $attachment['original_name'],
                'file_size'     => (int) $attachment['file_size'],
                'mime_type'     => $attachment['mime_type'],
                'width'         => $attachment['width'],
                'height'        => $attachment['height'],
            ]);

            $saved = $webp !== null
                ? @file_put_contents($destPath, $webp['bytes']) === strlen($webp['bytes'])
                : ($uploaded ? move_uploaded_file($path, $destPath) : @copy($path, $destPath));
            if (!$saved) {
                throw new \RuntimeException('Failed to save the uploaded file.');
            }

            // Measured by `admit()` above — the same bytes, before they moved.
            Media::replace($id, [
                'filename'      => $storedFilename,
                'original_name' => $originalName,
                'mime_type'     => $mimeType,
                'file_size'     => $facts['file_size'],
                'width'         => $facts['width'],
                'height'        => $facts['height'],
            ]);
            Sizes::forget($attachment);
        });
        Sizes::afterAnswer($id);
    }

    // ----------------------------------------------------------------
    // GET /api/v1/media/{id}/versions
    // ----------------------------------------------------------------

    public function versions(array $vars = []): void
    {
        Auth::requireAuth();

        $id       = (int) ($vars['id'] ?? 0);
        $versions = Media::visible($id) !== null ? MediaVersion::allForAttachment($id) : [];

        $this->json(['success' => true, 'data' => $versions]);
    }

    // ----------------------------------------------------------------
    // POST /api/v1/media/{id}/delete
    // ----------------------------------------------------------------

    public function destroy(array $vars = []): void
    {
        Auth::requireAuth();

        $id         = (int) ($vars['id'] ?? 0);
        $attachment = Media::visible($id);

        if ($attachment === null) {
            $this->json(['success' => false, 'error' => 'Attachment not found.'], 404);
            return;
        }

        // AN AUTHOR DELETES ONLY WHAT THEY UPLOADED (`Media::mayDelete()`).
        if (!Media::mayDelete($attachment)) {
            $this->json(['success' => false, 'error' => Media::NOT_YOURS], 403);
            return;
        }

        // WHERE IT IS USED IS SAID BEFORE IT GOES (`Media\Usage`): a file in
        // use is deleted only once the request says it was told (`used=1`, as
        // the library's Delete sends after its question names the places).
        // A file the site already had is only forgotten, and its places keep it.
        $places = Media::isSiteFile($attachment) ? [] : \Cms\Media\Usage::of($id);
        if ($places !== [] && (string) ($_POST['used'] ?? '') !== '1') {
            $this->json(['success' => false, 'error' => \Cms\Media\Usage::losing($places) . ' if it is deleted.',
                         'places' => $places], 409);
            return;
        }

        Media::delete($id);
        $this->json(['success' => true, 'data' => null]);
    }

    // ----------------------------------------------------------------
    // GET /api/v1/media/{id}/usage
    // ----------------------------------------------------------------

    /**
     * WHERE A FILE IS USED (`Media\Usage`), for the library's details: each
     * place, named and linked where the account may open it, the sentence
     * the Delete question says, and whether this account may delete it.
     */
    public function usage(array $vars = []): void
    {
        Auth::requireAuth();

        $attachment = Media::visible((int) ($vars['id'] ?? 0));
        if ($attachment === null) {
            $this->json(['success' => false, 'error' => 'Attachment not found.'], 404);
            return;
        }
        $places = \Cms\Media\Usage::of((int) $attachment['id']);
        $this->json(['success' => true, 'data' => [
            'places'     => $places,
            'said'       => \Cms\Media\Usage::said($places),
            'losing'     => \Cms\Media\Usage::losing($places),
            'can_delete' => Media::mayDelete($attachment),
        ]]);
    }

    // ----------------------------------------------------------------
    // Folder endpoints
    // ----------------------------------------------------------------

    public function listFolders(array $vars = []): void
    {
        Auth::requireAuth();
        $this->json(['success' => true, 'data' => MediaFolder::all()]);
    }

    public function createFolder(array $vars = []): void
    {
        Auth::requireRole('editor');

        // The admin's name rules, refusals and all (`MediaFolder::refusal()`).
        $name    = trim((string) ($_POST['name'] ?? ''));
        $refusal = MediaFolder::refusal($name);
        if ($refusal !== null) {
            $this->json(['success' => false, 'error' => $refusal], 400);
            return;
        }

        $id     = MediaFolder::create($name);
        $folder = MediaFolder::find($id);
        $this->json(['success' => true, 'data' => $folder]);
    }

    public function updateFolder(array $vars = []): void
    {
        Auth::requireRole('editor');

        $id   = (int) ($vars['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));

        if (MediaFolder::find($id) === null) {
            $this->json(['success' => false, 'error' => 'Folder not found.'], 404);
            return;
        }
        $refusal = MediaFolder::refusal($name, $id);
        if ($refusal !== null) {
            $this->json(['success' => false, 'error' => $refusal], 400);
            return;
        }

        MediaFolder::update($id, $name);
        $this->json(['success' => true, 'data' => MediaFolder::find($id)]);
    }

    public function deleteFolder(array $vars = []): void
    {
        Auth::requireRole('editor');

        $id = (int) ($vars['id'] ?? 0);
        MediaFolder::delete($id);
        $this->json(['success' => true, 'data' => null]);
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function attachmentPayload(array $attachment): array
    {
        $visibility = $attachment['visibility'] ?? 'public';

        return [
            'id'            => (int) $attachment['id'],
            'url'           => Media::urlOf($attachment),
            // Its smaller copies, for a tile to be drawn from; '' for none.
            'srcset'        => $this->isImage((string) $attachment['mime_type']) ? Sizes::srcset($attachment) : '',
            // A file the site already had: its own address (`Media::register()`), else null.
            'site_path'     => Media::isSiteFile($attachment) ? (string) $attachment['site_path'] : null,
            'filename'      => $attachment['filename'],
            'original_name' => $attachment['original_name'],
            'mime_type'     => $attachment['mime_type'],
            'file_size'     => (int) $attachment['file_size'],
            // "2.4 MB", as `Media::file()` and a file field say it.
            'size_words'    => Media::sizeInWords((int) $attachment['file_size']),
            'width'         => $attachment['width'] !== null ? (int) $attachment['width'] : null,
            'height'        => $attachment['height'] !== null ? (int) $attachment['height'] : null,
            'alt_text'      => $attachment['alt_text'] ?? '',
            // ITS FOCAL POINT (`Media::focus()`), null for none set, and the
            // point as `object-position` takes it, the centre for none.
            'focus'         => Media::focus($attachment),
            'position'      => Media::position($attachment),
            'folder_id'     => isset($attachment['folder_id']) ? (int) $attachment['folder_id'] : null,
            'visibility'    => $visibility,
            'is_image'      => $this->isImage($attachment['mime_type']),
            'created_at'    => $attachment['created_at'],
            'taken_at'      => $attachment['taken_at'] ?? null,
            // WHO SENT IT (migration 162), '' for no one recorded, and whether
            // this account may delete it (`Media::mayDelete()`).
            'uploaded_by'   => Media::uploaderName($attachment),
            'can_delete'    => Media::mayDelete($attachment),
        ];
    }

    private function isImage(string $mimeType): bool
    {
        return str_starts_with($mimeType, 'image/');
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File is too large.',
            UPLOAD_ERR_PARTIAL                        => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_TMP_DIR                     => 'No temporary directory available.',
            UPLOAD_ERR_CANT_WRITE                     => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION                      => 'Upload blocked by server extension.',
            default                                   => 'Unknown upload error.',
        };
    }

    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        Cache::noStore();
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        exit;
    }
}
