<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\ContentType\FieldRenderer;
use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Forms\Guard;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Models\Meta;
use Cms\Security\Csrf;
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
 * unit nothing has named yet can be removed.
 *
 * ── OUT OF SERVICE FOR A SPAN OF DAYS ───────────────────────────────────────
 * A unit in the shop for a repair (`rental_outages`) is free on no day of its
 * span and back after the last. Staff give the first day, the last and the
 * reason on the item's Units card or from the unit's row on Rentals →
 * Calendar; a span over the days of a rental already confirmed or out names
 * that rental before it is kept (`promised()`). Back in service ends a span
 * early: the days that have passed are kept, the rest are free again.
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
     * A unit with its item's title, or null when there is none or its item is
     * in the trash.
     *
     * @return array{id: int, number: string, post_id: int, post_type: string, title: string, retired: bool}|null
     */
    public static function find(int $unitId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT u.id, u.number, u.post_id, u.retired_at, p.title, p.post_type FROM rental_units u JOIN posts p ON p.id = u.post_id
             WHERE u.id = ? AND p.status <> 'trash'"
        );
        $stmt->execute([$unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'number' => (string) $row['number'], 'post_id' => (int) $row['post_id'],
            'post_type' => (string) $row['post_type'], 'title' => (string) $row['title'], 'retired' => $row['retired_at'] !== null];
    }

    /**
     * OUT OF SERVICE FOR A SPAN OF DAYS, both included: free on none of them.
     * Refused with no reason, for a retired unit, when the last day has
     * passed, and over days the unit is already out for. Returns what is
     * wrong, or null when it was kept.
     */
    public static function outOfService(int $unitId, string $from, string $to, string $reason, ?int $by): ?string
    {
        $why = self::refusal($unitId, $from, $to, $reason);
        if ($why !== null) {
            return $why;
        }
        Database::getInstance()->prepare('INSERT INTO rental_outages (unit_id, starts_on, ends_on, reason, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$unitId, $from, $to, mb_substr(trim($reason), 0, 255), $by]);

        return null;
    }

    /** Why a span would not be kept, or null when it would be. */
    public static function refusal(int $unitId, string $from, string $to, string $reason): ?string
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end   = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($start === false || $start->format('Y-m-d') !== $from || $end === false || $end->format('Y-m-d') !== $to) {
            return 'Give the first and last day it is out of service.';
        }
        if ($end < $start) {
            return 'The last day is before the first.';
        }
        if ($to < Dates::today()) {
            return 'The last day has passed.';
        }
        $reason = trim($reason);
        if ($reason === '') {
            return 'Say why it is out of service.';
        }
        $unit = self::find($unitId);
        if ($unit === null) {
            return 'That unit is not one of the site\'s.';
        }
        if ($unit['retired']) {
            return $unit['title'] . ' ' . $unit['number'] . ' is not in service: tick In service on its item first.';
        }
        foreach (self::outages($unitId) as $span) {
            if ($span['starts_on'] <= $to && $span['ends_on'] >= $from) {
                return 'It is already out of service ' . self::spanWords($span['starts_on'], $span['ends_on']) . '.';
            }
        }

        return null;
    }

    /**
     * THE RENTALS A SPAN WOULD LEAVE WITHOUT THEIR UNIT: those confirmed or
     * out that name the unit on a day of it, each with its renter and days.
     *
     * @return list<array{id: int, name: string, status: string, pickup_on: string, return_on: string}>
     */
    public static function promised(int $unitId, string $from, string $to): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT r.id, r.name, r.status, MIN(l.pickup_on) AS pickup_on, MAX(l.return_on) AS return_on
             FROM rental_line_units lu JOIN rental_lines l ON l.id = lu.line_id JOIN rentals r ON r.id = l.rental_id
             WHERE lu.unit_id = ? AND lu.back_at IS NULL AND r.status IN ('confirmed', 'out') AND l.pickup_on <= ? AND l.return_on >= ?
             GROUP BY r.id, r.name, r.status ORDER BY pickup_on, r.id"
        );
        $stmt->execute([$unitId, $to, $from]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'status' => (string) $r['status'],
            'pickup_on' => (string) $r['pickup_on'], 'return_on' => (string) $r['return_on']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * What staff send back to keep a span past the rentals it was named with:
     * good for that unit, those days and those rentals alone.
     *
     * @param list<int> $rentalIds
     */
    public static function anywayToken(int $unitId, string $from, string $to, array $rentalIds): string
    {
        sort($rentalIds);

        return Guard::mac('out-anyway|' . $unitId . '|' . $from . '|' . $to . '|' . implode(',', $rentalIds));
    }

    /**
     * BACK IN SERVICE before a span ends: it ends yesterday, the days that
     * have passed kept, and one that had not begun is removed. Returns the
     * span as it was, or null when there is none or it has ended.
     *
     * @return array{id: int, unit_id: int, starts_on: string, ends_on: string, reason: string}|null
     */
    public static function backInService(int $outageId): ?array
    {
        $span  = self::outage($outageId);
        $today = Dates::today();
        if ($span === null || $span['ends_on'] < $today) {
            return null;
        }
        if ($span['starts_on'] >= $today) {
            Database::getInstance()->prepare('DELETE FROM rental_outages WHERE id = ?')->execute([$outageId]);
        } else {
            Database::getInstance()->prepare('UPDATE rental_outages SET ends_on = ? WHERE id = ?')->execute([Availability::plusDays($today, -1), $outageId]);
        }

        return $span;
    }

    /** @return array{id: int, unit_id: int, starts_on: string, ends_on: string, reason: string}|null one span, by its id */
    public static function outage(int $outageId): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT id, unit_id, starts_on, ends_on, reason FROM rental_outages WHERE id = ?');
        $stmt->execute([$outageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'unit_id' => (int) $row['unit_id'], 'starts_on' => (string) $row['starts_on'],
            'ends_on' => (string) $row['ends_on'], 'reason' => (string) $row['reason']];
    }

    /**
     * Its spans out of service that have not ended: each ends today or later.
     *
     * @return list<array{id: int, starts_on: string, ends_on: string, reason: string}>
     */
    public static function outages(int $unitId): array
    {
        $stmt = Database::getInstance()->prepare('SELECT id, starts_on, ends_on, reason FROM rental_outages WHERE unit_id = ? AND ends_on >= ? ORDER BY starts_on, id');
        $stmt->execute([$unitId, Dates::today()]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'starts_on' => (string) $r['starts_on'],
            'ends_on' => (string) $r['ends_on'], 'reason' => (string) $r['reason']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** A span in words: "on Tue, Dec 8", or "from Tue, Dec 8 to Thu, Dec 10". */
    public static function spanWords(string $from, string $to): string
    {
        return $from === $to ? 'on ' . Basket::dayWords($from) : 'from ' . Basket::dayWords($from) . ' to ' . Basket::dayWords($to);
    }

    /** Where a unit's days out of service are given and listed (`Controllers\Admin\RentalUnitController`). */
    public static function serviceUrl(int $unitId, string $back = ''): string
    {
        return Url::admin('rentals/units/' . $unitId . '/service') . ($back !== '' ? '?back=' . rawurlencode($back) : '');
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
        $html .= '<p class="form-help form-help--lead">Each unit has its own number. Its serial number is shown in the admin alone. '
               . 'A unit that has been rented is kept for its history: take it out of service instead.</p>';
        $html .= '<div class="repeater" data-repeater data-repeater-name="rental_units"><div class="repeater__rows" data-repeater-rows>';
        foreach ($units as $i => $unit) {
            $html .= self::row((string) $i, is_array($unit) ? $unit : []);
        }
        $html .= '</div>';
        $html .= '<div class="form-actions--bare"><button type="button" class="btn" data-repeater-add>'
               . Icons::render('plus', 'icon icon--sm') . 'Add a unit</button></div>';
        $html .= '<template data-repeater-template>' . self::row('__ROW__', []) . '</template>';

        return $html . '</div></div>' . ($post !== null ? self::serviceSection((int) $post['id']) : '');
    }

    /**
     * OUT OF SERVICE FOR SOME DAYS, under the Units card: each span that has
     * not ended with Back in service, then a unit, its first and last day and
     * the reason for one more. Its fields and buttons belong to forms of their own,
     * drawn outside the entry's (`serviceForms()`), so none of this is saved
     * with the entry or counted among its unsaved changes.
     */
    private static function serviceSection(int $postId): string
    {
        $units = array_values(array_filter(self::of($postId), static fn (array $u): bool => $u['retired_at'] === null));
        if ($units === [] || !Settings::lets('service')) {
            return '';
        }
        $esc   = static fn (string $s): string => View::escape($s);
        $title = '<h2 class="form-card__title">' . Icons::render('power-off', 'icon icon--sm') . 'Out of service</h2>';
        $rows  = '';
        foreach ($units as $unit) {
            foreach (self::outages((int) $unit['id']) as $span) {
                $rows .= self::spanRow($unit['number'], $span);
            }
        }
        // THE HEADING GOES WITH THE FIRST THING UNDER IT: the spans that have
        // not ended, or with none, the fields that add one.
        $html = $rows === '' ? '' : '<div class="form-card__section" data-unit-spans>' . $title
              . '<div class="list list--bleed entry-list schedule-list" data-unit-outages>' . $rows . '</div></div>';
        $html .= '<div class="form-card__section" data-unit-service data-saves-itself>' . ($rows === '' ? $title : '');
        $html .= '<p class="form-help form-help--lead">A unit in the shop for some days is free on none of them, and back after the last.</p>';
        $html .= '<div class="form-grid form-grid--12">';
        $html .= '<div class="field field--third"><label class="label" for="f-unit-out-unit">Unit</label>'
               . '<select class="select" id="f-unit-out-unit" name="unit" form="unit-out" required>';
        foreach ($units as $unit) {
            $html .= '<option value="' . (int) $unit['id'] . '">' . $esc($unit['number']) . '</option>';
        }
        $html .= '</select></div>';
        $html .= '<div class="field field--third"><label class="label" for="f-unit-out-first">First day</label>'
               . '<input class="input" type="date" id="f-unit-out-first" name="first" form="unit-out" required></div>';
        $html .= '<div class="field field--third"><label class="label" for="f-unit-out-last">Last day</label>'
               . '<input class="input" type="date" id="f-unit-out-last" name="last" form="unit-out" required></div>';
        $html .= '<div class="field"><label class="label" for="f-unit-out-reason">Reason</label>'
               . '<input class="input" type="text" id="f-unit-out-reason" name="reason" maxlength="255" form="unit-out" required></div>';
        $html .= '</div>';
        $html .= '<div class="form-actions--bare"><button type="submit" class="btn" form="unit-out" data-unit-out-go>Put out of service</button></div>';

        return $html . '</div>';
    }

    /**
     * One span that has not ended, as a row: the unit, its days, the reason,
     * and Back in service, which submits the span's own form (`backForm()`).
     *
     * @param array{id: int, starts_on: string, ends_on: string, reason: string} $span
     */
    public static function spanRow(string $number, array $span): string
    {
        return '<div class="list__row" data-unit-outage="' . (int) $span['id'] . '"><div class="entry-list__main">'
             . '<span class="list__row-title">' . View::escape($number) . ', out of service ' . View::escape(self::spanWords($span['starts_on'], $span['ends_on'])) . '</span>'
             . '<div class="list__row-sub">' . View::escape($span['reason']) . '</div></div>'
             . '<div class="list__row-actions"><button type="submit" class="btn btn--sm" form="unit-back-' . (int) $span['id'] . '" data-unit-back>Back in service</button></div></div>';
    }

    /** The form Back in service submits for one span, drawn outside any other form. */
    public static function backForm(int $outageId, string $back): string
    {
        return '<form id="unit-back-' . $outageId . '" method="post" action="' . View::escape(Url::admin('rentals/outages/' . $outageId . '/back')) . '" hidden>'
             . Csrf::field() . '<input type="hidden" name="back" value="' . View::escape($back) . '"></form>';
    }

    /**
     * THE FORMS THE UNITS CARD'S OUT-OF-SERVICE PART SUBMITS, drawn outside
     * the entry's own form: HTML has no nested forms, and a button names the
     * form it submits (`form=`).
     */
    public static function serviceForms(int $postId): string
    {
        $units = array_values(array_filter(self::of($postId), static fn (array $u): bool => $u['retired_at'] === null));
        if ($units === [] || !Settings::lets('service')) {
            return '';
        }
        $back = 'item';
        $html = '<form id="unit-out" method="post" action="' . View::escape(Url::admin('rentals/units/service')) . '" hidden>'
              . Csrf::field() . '<input type="hidden" name="back" value="' . $back . '"></form>';
        foreach ($units as $unit) {
            foreach (self::outages((int) $unit['id']) as $span) {
                $html .= self::backForm((int) $span['id'], $back);
            }
        }

        return $html;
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
