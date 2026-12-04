<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Database\Database;
use Cms\Documents\Documents;
use Cms\Helpers\Url;
use PDO;

/**
 * DOCUMENTS TO SIGN — a site's rental agreement and waivers (`Documents\
 * Documents`), each versioned by its wording, and what each applies to: every
 * rental, some items, or the items filed under some terms. A
 * customer signs the ones that apply in the checkout, or at the counter.
 *
 *   GET  /admin/rentals/documents               the list
 *   GET  /admin/rentals/documents/new           a new one
 *   POST /admin/rentals/documents               made, or refused saying why
 *   GET  /admin/rentals/documents/{id}/edit     one
 *   POST /admin/rentals/documents/{id}          saved; a changed wording a new version
 *   POST /admin/rentals/documents/{id}/delete   gone, unless someone signed it
 *
 * For a Shop manager and up. The front controller checks every POST's token.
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
        $pageTitle   = 'Documents';
        $currentPage = 'rentals/documents';
        require ROOT_PATH . '/admin/templates/documents/list.php';
    }

    public function create(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->edit(null, ['title' => '', 'wording' => '', 'applies_rentals' => '1', 'applies_items' => [], 'applies_terms' => []], []);
    }

    public function store(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $errors = Documents::problems($_POST);
        if ($errors !== []) {
            http_response_code(422);
            $this->edit(null, $_POST, $errors);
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
            'applies_items'    => $doc['applies']['items'],
            'applies_terms'    => $doc['applies']['terms'],
        ], []);
    }

    public function update(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $doc = Documents::find((int) ($vars['id'] ?? 0));
        if ($doc === null) {
            $this->notFound();
            return;
        }
        $errors = Documents::problems($_POST);
        if ($errors !== []) {
            http_response_code(422);
            $this->edit($doc, $_POST, $errors);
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
        Auth::requireRole(self::ROLE);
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
     * @param array<string, mixed>|null $doc
     * @param array<string, mixed>      $form
     * @param array<string, string>     $errors
     */
    private function edit(?array $doc, array $form, array $errors): void
    {
        // WHAT A DOCUMENT CAN APPLY TO: the entries of every type that is
        // rented, and the terms of their taxonomies.
        $items = [];
        $terms = [];
        $types = \Cms\Rentals\Item::types();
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
        $isNew       = $doc === null;
        $pageTitle   = $isNew ? 'New document' : (string) $doc['title'];
        $currentPage = 'rentals/documents';
        require ROOT_PATH . '/admin/templates/documents/edit.php';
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
