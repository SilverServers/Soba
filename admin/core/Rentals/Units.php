<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\ContentType\FieldRenderer;
use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Models\Meta;
use Cms\Ui\Icons;
use Cms\Ui\View;
use PDO;

/**
 * AN ITEM'S UNITS: each with its own number and a serial number staff alone
 * see, kept in `rental_units` (migration 165), never in a field, so a serial
 * number reaches nothing the public side reads.
 *
 * ── RETIRED, NEVER REMOVED, ONCE RENTED ─────────────────────────────────────
 * A unit a rental has named is kept for that rental's history: taken out of
 * service for good it is retired (`retired_at`), and it can be put back. A
 * unit nothing has named yet can be removed. A unit out of service for a span
 * of days (a repair, `rental_outages`) is free on no day of it.
 *
 * ── ON THE ITEM'S OWN EDITOR ────────────────────────────────────────────────
 * The Units card (`card()`) is drawn as a repeater is, rows cloned from its
 * template by the entry form's script, and saved with the entry
 * (`saveFromEditor()`): a row with an id is that unit, one without is new.
 *
 * ── A TYPE THAT KEPT ITS UNITS IN A FIELD OF ITS OWN ────────────────────────
 * names it (`'rental_units' => ['field' => 'units', 'number' => 'unit',
 * 'serial' => 'serial']` in `Registry::register()`), and an item of it with no
 * units here yet takes that field's rows as its units the first time they are
 * read (`of()`), so the move to the archetype keeps every unit. Once only,
 * kept on the entry (`TAKEN`), as is any save of its Units card: units staff
 * remove are never taken back from the field.
 */
final class Units
{
    /** The most units one item has. */
    public const MOST = 500;

    /** On an entry whose units have been taken from its own field, or saved from its card. */
    public const TAKEN = '_rental_units_taken';

    /**
     * Its units, in order: in service first, then retired.
     *
     * @return list<array{id: int, number: string, serial: string, position: int, retired_at: ?string, rented: bool}>
     */
    public static function of(int $postId): array
    {
        self::takeFromField($postId);
        $stmt = Database::getInstance()->prepare(
            'SELECT u.id, u.number, u.serial, u.position, u.retired_at,
                    EXISTS (SELECT 1 FROM rental_line_units lu WHERE lu.unit_id = u.id) AS rented
             FROM rental_units u WHERE u.post_id = ? ORDER BY u.retired_at IS NOT NULL, u.position, u.id'
        );
        $stmt->execute([$postId]);

        return array_map(static fn (array $r): array => [
            'id'         => (int) $r['id'],
            'number'     => (string) $r['number'],
            'serial'     => (string) $r['serial'],
            'position'   => (int) $r['position'],
            'retired_at' => $r['retired_at'] !== null ? (string) $r['retired_at'] : null,
            'rented'     => (bool) $r['rented'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** How many of its units are in service (not retired). */
    public static function inService(int $postId): int
    {
        self::takeFromField($postId);
        $stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM rental_units WHERE post_id = ? AND retired_at IS NULL');
        $stmt->execute([$postId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * SAVE THE EDITOR'S CARD: `rental_units[n]` rows of id, number, serial and
     * in service. Each number is the item's once. A row left out that was
     * rented is kept and retired, never removed. Returns what is wrong, by
     * row, or [] when it was saved.
     *
     * @param array<string, mixed> $post the request's fields
     * @return list<string>
     */
    public static function saveFromEditor(int $postId, array $post): array
    {
        if (!array_key_exists('rental_units_card', $post)) {
            return [];   // the card was not drawn, so nothing about units was sent
        }
        $rows   = is_array($post['rental_units'] ?? null) ? array_values($post['rental_units']) : [];
        $errors = self::problems($rows);
        if ($errors !== []) {
            return $errors;
        }

        // THE CARD IS WHAT THE ITEM HAS NOW: nothing is taken from a field of
        // its own after this, the units it drew having been sent back.
        Meta::set($postId, self::TAKEN, '1');
        $pdo  = Database::getInstance();
        $have = [];
        foreach (self::of($postId) as $unit) {
            $have[$unit['id']] = $unit;
        }
        $kept = [];
        $pdo->beginTransaction();
        try {
            foreach ($rows as $position => $row) {
                $id      = (int) ($row['id'] ?? 0);
                $number  = trim((string) ($row['number'] ?? ''));
                $serial  = trim((string) ($row['serial'] ?? ''));
                $retired = ((string) ($row['in_service'] ?? '1')) !== '1';
                if ($id > 0 && isset($have[$id])) {
                    $pdo->prepare('UPDATE rental_units SET number = ?, serial = ?, position = ?,
                                   retired_at = CASE WHEN ? = 1 THEN COALESCE(retired_at, NOW()) ELSE NULL END WHERE id = ? AND post_id = ?')
                        ->execute([$number, $serial, $position, $retired ? 1 : 0, $id, $postId]);
                    $kept[] = $id;
                } else {
                    $pdo->prepare('INSERT INTO rental_units (post_id, number, serial, position, retired_at) VALUES (?, ?, ?, ?, ' . ($retired ? 'NOW()' : 'NULL') . ')')
                        ->execute([$postId, $number, $serial, $position]);
                    $kept[] = (int) $pdo->lastInsertId();
                }
            }
            // ONE LEFT OUT: removed when nothing named it, else retired and kept.
            foreach ($have as $id => $unit) {
                if (in_array($id, $kept, true)) {
                    continue;
                }
                if ($unit['rented']) {
                    $pdo->prepare('UPDATE rental_units SET retired_at = COALESCE(retired_at, NOW()) WHERE id = ?')->execute([$id]);
                } else {
                    $pdo->prepare('DELETE FROM rental_units WHERE id = ?')->execute([$id]);
                }
            }
            $pdo->commit();
        } catch (\PDOException $e) {
            $pdo->rollBack();
            error_log('Rentals: the units of entry ' . $postId . ' were not saved: ' . $e->getMessage());

            return ['The units were not saved. Nothing about them changed.'];
        }

        return [];
    }

    /**
     * What is wrong with the card's rows, in words: a row with no number, a
     * number twice, more than the most.
     *
     * @param list<mixed> $rows
     * @return list<string>
     */
    public static function problems(array $rows): array
    {
        $errors = [];
        $seen   = [];
        if (count($rows) > self::MOST) {
            return ['An item has at most ' . self::MOST . ' units.'];
        }
        foreach ($rows as $i => $row) {
            $number = is_array($row) ? trim((string) ($row['number'] ?? '')) : '';
            if ($number === '') {
                $errors[] = 'Unit ' . ($i + 1) . ' needs a number.';
            } elseif (mb_strlen($number) > 40) {
                $errors[] = 'Unit ' . ($i + 1) . '\'s number is longer than 40 characters.';
            } elseif (isset($seen[mb_strtolower($number)])) {
                $errors[] = 'Two units are numbered ' . $number . '.';
            }
            if (is_array($row) && mb_strlen(trim((string) ($row['serial'] ?? ''))) > 120) {
                $errors[] = 'Unit ' . ($i + 1) . '\'s serial number is longer than 120 characters.';
            }
            $seen[mb_strtolower($number)] = true;
        }

        return $errors;
    }

    /**
     * OUT OF SERVICE FOR A SPAN OF DAYS, both included: free on none of them.
     * Returns what is wrong, or null when it was kept.
     */
    public static function outOfService(int $unitId, string $from, string $to, string $reason, ?int $by): ?string
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end   = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($start === false || $start->format('Y-m-d') !== $from || $end === false || $end->format('Y-m-d') !== $to) {
            return 'Give the first and last day it is out of service.';
        }
        if ($end < $start) {
            return 'The last day is before the first.';
        }
        Database::getInstance()->prepare('INSERT INTO rental_outages (unit_id, starts_on, ends_on, reason, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$unitId, $from, $to, mb_substr(trim($reason), 0, 255), $by]);

        return null;
    }

    /** Put a unit back in service before a span it was out of service for ends: the span is removed. */
    public static function backInService(int $outageId): void
    {
        Database::getInstance()->prepare('DELETE FROM rental_outages WHERE id = ?')->execute([$outageId]);
    }

    /**
     * Its spans out of service that end today or later.
     *
     * @return list<array{id: int, starts_on: string, ends_on: string, reason: string}>
     */
    public static function outages(int $unitId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT id, starts_on, ends_on, reason FROM rental_outages WHERE unit_id = ? AND ends_on >= CURDATE() ORDER BY starts_on, id');
        $stmt->execute([$unitId]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'starts_on' => (string) $r['starts_on'],
            'ends_on' => (string) $r['ends_on'], 'reason' => (string) $r['reason']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * THE UNITS CARD on the item's editor: each unit's number, serial number
     * and whether it is in service, rows added and removed as a repeater's
     * are; a unit that has been rented has no Remove, only In service.
     *
     * @param array<string, mixed>|null $post the entry, null while it is new
     * @param list<array<string, mixed>>|null $rows typed rows to draw again after a refused save
     */
    public static function card(?array $post, ?array $rows = null): string
    {
        $units = $rows !== null ? array_values($rows) : ($post !== null ? self::of((int) $post['id']) : []);

        $html  = '<div class="form-card__section" data-rental-units>';
        $html .= '<h2 class="form-card__title">' . Icons::render('arrow-right-arrow-left', 'icon icon--sm') . 'Units</h2>';
        $html .= '<input type="hidden" name="rental_units_card" value="1">';
        $html .= '<p class="form-help form-help--lead">Each unit has its own number. Its serial number is seen by staff alone. '
               . 'A unit that has been rented is kept for its history: take it out of service instead.</p>';
        $html .= '<div class="repeater" data-repeater data-repeater-name="rental_units"><div class="repeater__rows" data-repeater-rows>';
        foreach ($units as $i => $unit) {
            $html .= self::row((string) $i, is_array($unit) ? $unit : []);
        }
        $html .= '</div>';
        $html .= '<div class="form-actions--bare"><button type="button" class="btn" data-repeater-add>'
               . Icons::render('plus', 'icon icon--sm') . 'Add a unit</button></div>';
        $html .= '<template data-repeater-template>' . self::row('__ROW__', []) . '</template>';

        return $html . '</div></div>';
    }

    /** @param array<string, mixed> $unit a unit as `of()` gives it, a row as typed, or [] for a new one */
    private static function row(string $index, array $unit): string
    {
        $name      = 'rental_units[' . $index . ']';
        $inService = array_key_exists('in_service', $unit) ? (string) $unit['in_service'] : (($unit['retired_at'] ?? null) === null ? '1' : '0');
        $rented    = !empty($unit['rented']);

        $html  = '<div class="repeater__row" data-repeater-row' . ($rented ? ' data-unit-rented' : '') . '>';
        $html .= '<div class="repeater__fields">';
        $html .= '<input type="hidden" name="' . View::escape($name . '[id]') . '" value="' . View::escape((string) ($unit['id'] ?? '')) . '">';
        $html .= FieldRenderer::renderNamed(['key' => 'number', 'label' => 'Number', 'type' => 'text', 'required' => true, 'width' => 'third'],
            $name . '[number]', (string) ($unit['number'] ?? ''));
        $html .= FieldRenderer::renderNamed(['key' => 'serial', 'label' => 'Serial number', 'type' => 'text', 'width' => 'third'],
            $name . '[serial]', (string) ($unit['serial'] ?? ''));
        $html .= FieldRenderer::renderNamed(['key' => 'in_service', 'label' => 'In service', 'type' => 'checkbox', 'width' => 'third'],
            $name . '[in_service]', $inService === '0' ? '0' : '1');
        $html .= '</div>';
        if (!$rented) {
            // Glyph-only, so a tooltip is legal here.
            $html .= '<button type="button" class="icon-btn" data-repeater-remove data-tip="Remove unit" aria-label="Remove unit">'
                   . Icons::render('x', 'icon') . '</button>';
        }

        return $html . '</div>';
    }

    /**
     * A TYPE THAT KEPT ITS UNITS IN A FIELD OF ITS OWN: the first time an item
     * of it with no units here is read, its field's rows are taken as its
     * units, each number once, in the field's order.
     */
    private static function takeFromField(int $postId): void
    {
        static $done = [];
        if (isset($done[$postId])) {
            return;
        }
        $done[$postId] = true;

        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('SELECT post_type FROM posts WHERE id = ?');
        $stmt->execute([$postId]);
        $type  = (string) $stmt->fetchColumn();
        $named = Registry::get($type)['rental_units'] ?? null;
        if (!is_array($named) || !is_string($named['field'] ?? null)) {
            return;
        }
        $meta = Meta::getAll($postId);
        if (!empty($meta[self::TAKEN])) {
            return;
        }
        Meta::set($postId, self::TAKEN, '1');
        $count = $pdo->prepare('SELECT COUNT(*) FROM rental_units WHERE post_id = ?');
        $count->execute([$postId]);
        if ((int) $count->fetchColumn() > 0) {
            return;
        }

        $rows = json_decode((string) ($meta[$named['field']] ?? ''), true);
        if (!is_array($rows)) {
            return;
        }
        $numberKey = is_string($named['number'] ?? null) ? $named['number'] : 'number';
        $serialKey = is_string($named['serial'] ?? null) ? $named['serial'] : 'serial';
        $insert    = $pdo->prepare('INSERT IGNORE INTO rental_units (post_id, number, serial, position) VALUES (?, ?, ?, ?)');
        foreach (array_values($rows) as $position => $row) {
            $number = is_array($row) ? mb_substr(trim(FieldRenderer::plain($row[$numberKey] ?? '')), 0, 40) : '';
            if ($number !== '' && $position < self::MOST) {
                $insert->execute([$postId, $number, mb_substr(trim(FieldRenderer::plain($row[$serialKey] ?? '')), 0, 120), $position]);
            }
        }
    }
}
