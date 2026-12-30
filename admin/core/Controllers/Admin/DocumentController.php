<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Database\Database;
use Cms\Documents\Documents;
use Cms\Documents\Pdf;
use Cms\Helpers\Url;
use Cms\Rentals\Settings;
use PDO;

/**
 * DOCUMENTS TO SIGN — a site's rental agreement and waivers (`Documents\
 * Documents`), each versioned by its wording, and what each applies to: every
 * rental, every booking, some items or offerings, or those filed under some
 * terms. A
 * customer signs the ones that apply in the checkout, or at the counter.
 *
 *   GET  /admin/rentals/documents               the list
 *   GET  /admin/rentals/documents/new           a new one
 *   POST /admin/rentals/documents               made, or refused saying why
 *   GET  /admin/rentals/documents/{id}/edit     one
 *   POST /admin/rentals/documents/{id}          saved; a changed wording a new version
 *   POST /admin/rentals/documents/{id}/delete   gone, unless someone signed it
 *
 * A signed copy prints the letters of Western European languages. A title or
 * wording with any other character is asked about before it is saved.
 *
 * A Shop manager and up read them. Adding, changing and deleting one is an
 * administrator's, unless Settings → Rentals lets a Shop manager
 * (`Rentals\Settings::MANAGER`, `documents`). The front controller checks
 * every POST's token.
 */
class DocumentController
{
    public const ROLE = 'shop_manager';

    private const SAID = 'documents_said';

    public function index(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $documents = Documents::all();
        $signed    = [];
        foreach (Database::getInstance()->query('SELECT document_id, COUNT(*) AS n FROM document_signatures GROUP BY document_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $signed[(int) $r['document_id']] = (int) $r['n'];
        }
        $said = $this->takeSaid();
        $may  = Settings::lets('documents');
        $pageTitle   = 'Documents';
        $currentPage = 'rentals/documents';
        require ROOT_PATH . '/admin/templates/documents/list.php';
    }

    public function create(array $vars = []): void
    {
        $this->requireChange();
        $this->edit(null, ['title' => '', 'wording' => '', 'applies_rentals' => \Cms\Rentals\Item::types() !== [] ? '1' : '', 'applies_bookings' => '', 'applies_items' => [], 'applies_terms' => []], []);
    }

    public function store(array $vars = []): void
    {
        $this->requireChange();
        $errors  = Documents::problems($_POST);
        $missing = $errors === [] ? self::unasked(null, $_POST) : [];
        if ($errors !== [] || $missing !== []) {
            http_response_code(422);
            $this->edit(null, $_POST, $errors, $missing);
            return;
        }
        $id = Documents::save(null, $_POST);
        $this->say('Document saved.');
        $this->go('rentals/documents/' . $id . '/edit');
    }

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $doc = Documents::find((int) ($vars['id'] ?? 0));
        if ($doc === null) {
            $this->notFound();
            return;
        }
        $this->edit($doc, [
            'title'            => $doc['title'],
            'wording'          => $doc['wording'],
            'applies_rentals'  => $doc['applies']['rentals'] ? '1' : '',
            'applies_bookings' => $doc['applies']['bookings'] ? '1' : '',
            'applies_items'    => $doc['applies']['items'],
            'applies_terms'    => $doc['applies']['terms'],
        ], []);
    }

    public function update(array $vars = []): void
    {
        $this->requireChange();
        $doc = Documents::find((int) ($vars['id'] ?? 0));
        if ($doc === null) {
            $this->notFound();
            return;
        }
        $errors  = Documents::problems($_POST);
        $missing = $errors === [] ? self::unasked($doc, $_POST) : [];
        if ($errors !== [] || $missing !== []) {
            http_response_code(422);
            $this->edit($doc, $_POST, $errors, $missing);
            return;
        }
        Documents::save((int) $doc['id'], $_POST);
        $after = Documents::find((int) $doc['id']);
        $this->say($after !== null && $after['version'] !== $doc['version']
            ? 'Document saved as version ' . $after['version'] . '. What is signed from now on is this wording; copies signed before keep theirs.'
            : 'Document saved.');
        $this->go('rentals/documents/' . (int) $doc['id'] . '/edit');
    }

    public function delete(array $vars = []): void
    {
        $this->requireChange();
        $id  = (int) ($vars['id'] ?? 0);
        $doc = Documents::find($id);
        if ($doc === null) {
            $this->notFound();
            return;
        }
        $why = Documents::deleteRefused($id);
        if ($why !== null) {
            $this->say('"' . $doc['title'] . '" was not deleted. ' . $why, true);
        } else {
            Documents::delete($id);
            $this->say('"' . $doc['title'] . '" deleted.');
        }
        $this->go('rentals/documents');
    }

    /**
     * THE CHARACTERS A SIGNED COPY HAS NO LETTERS FOR in a new title or
     * wording, asked about before it is saved. Empty when there are none,
     * when neither changed, and once "Save anyway" has named these very ones.
     *
     * @param array<string, mixed>|null $doc
     * @param array<string, mixed>      $in
     * @return list<string>
     */
    private static function unasked(?array $doc, array $in): array
    {
        $title   = trim((string) $in['title']);
        $wording = trim(str_replace("\r\n", "\n", (string) $in['wording']));
        if ($doc !== null && $doc['title'] === $title && $doc['wording'] === $wording) {
            return [];
        }
        $missing = Pdf::missing($title . "\n" . $wording);

        return is_string($in['anyway'] ?? null) && $in['anyway'] === implode('', $missing) ? [] : $missing;
    }

    /**
     * Some characters and how a signed copy prints each: "→ as [U+2192], ✓ as
     * [U+2713]", the first eight of them.
     *
     * @param list<string> $characters
     */
    public static function asPrinted(array $characters): string
    {
        $said = array_map(static fn (string $c): string => $c . ' as ' . sprintf('[U+%04X]', mb_ord($c, 'UTF-8')), array_slice($characters, 0, 8));
        $more = count($characters) - count($said);

        return implode(', ', $said) . ($more > 0 ? ' and ' . $more . ' more the same way' : '');
    }

    /**
     * @param array<string, mixed>|null $doc
     * @param array<string, mixed>      $form
     * @param array<string, string>     $errors
     * @param list<string>              $missing characters to ask about before it is saved (`unasked()`)
     */
    private function edit(?array $doc, array $form, array $errors, array $missing = []): void
    {
        // WHAT A DOCUMENT CAN APPLY TO: the entries of every type that is
        // rented or booked, and the terms of their taxonomies.
        $items = [];
        $terms = [];
        $types = array_values(array_unique(array_merge(\Cms\Rentals\Item::types(), \Cms\Bookings\Offering::types())));
        if ($types !== []) {
            $marks = implode(',', array_fill(0, count($types), '?'));
            $stmt  = Database::getInstance()->prepare("SELECT id, title FROM posts WHERE post_type IN ($marks) AND status NOT IN ('trash') ORDER BY title, id");
            $stmt->execute($types);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $items[(int) $r['id']] = (string) $r['title'];
            }
            foreach (TaxonomyRegistry::all() as $key => $tax) {
                if (array_intersect((array) ($tax['content_types'] ?? $tax['post_types'] ?? []), $types) === []) {
                    continue;
                }
                $t = Database::getInstance()->prepare('SELECT id, name FROM terms WHERE taxonomy_key = ? ORDER BY sort_order, name');
                $t->execute([(string) $key]);
                foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $terms[(int) $r['id']] = (string) $r['name'] . ' (' . (string) ($tax['label_single'] ?? $tax['label'] ?? $key) . ')';
                }
            }
        }
        $said        = $this->takeSaid();
        $may         = Settings::lets('documents');
        $isNew       = $doc === null;
        // THOSE SAVED ANYWAY are still said, under the wording.
        $unprinted   = $missing === [] ? Pdf::missing((string) ($form['title'] ?? '') . "\n" . (string) ($form['wording'] ?? '')) : [];
        $pageTitle   = $isNew ? 'New document' : (string) $doc['title'];
        $currentPage = 'rentals/documents';
        require ROOT_PATH . '/admin/templates/documents/edit.php';
    }

    /** Whoever may read the documents but not change them is sent back to the list with why. */
    private function requireChange(): void
    {
        Auth::requireRole(self::ROLE);
        if (!Settings::lets('documents')) {
            $this->say(self::notYours(), true);
            $this->go('rentals/documents');
        }
    }

    /** Why there is nothing to change on the screen, for a role that only reads. */
    public static function notYours(): string
    {
        return (\Cms\Rentals\Item::types() !== [] ? Settings::MANAGER['documents'] . ' is an administrator\'s step here (Settings → Rentals).'
            : 'Change the documents customers sign is an administrator\'s step here (Settings → Bookings).');
    }

    private function notFound(): void
    {
        http_response_code(404);
        require ROOT_PATH . '/admin/templates/404.php';
    }

    private function say(string $text, bool $refused = false): void
    {
        $_SESSION[self::SAID] = ['text' => $text, 'refused' => $refused];
    }

    /** @return array{text: string, refused: bool}|null */
    private function takeSaid(): ?array
    {
        $said = $_SESSION[self::SAID] ?? null;
        unset($_SESSION[self::SAID]);

        return is_array($said) ? $said : null;
    }

    private function go(string $path): void
    {
        header('Location: ' . Url::admin($path), true, 303);
        exit;
    }
}
