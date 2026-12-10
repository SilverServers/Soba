<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Cart;
use Cms\Commerce\Money;
use Cms\Commerce\TaxRates;
use Cms\Database\Database;
use Cms\Models\Option;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Models\Term;
use PDO;

/**
 * A RENTAL'S FEES: charges beyond its days' rates, set under Settings →
 * Rentals, each named by the site.
 *
 * A fee is a percentage of the rental fee (an environmental fee of 2% is
 * common in the trade) or a fixed amount once a rental, on every rental or
 * on the rentals of one item or of the items in one category, and taxed with
 * the goods or not, as the site sets. Each is its own line, after delivery,
 * wherever a rental's total is: the item's quote, the basket, the checkout,
 * the order (`order_fees`, `Commerce\Totals`), its emails and refunds, the
 * rental's agreement, and a rental staff add, by the same rule.
 *
 * A percentage is of the fees of the lines it is on, together, rounded half
 * up once; a fixed fee is charged once on a rental that has a line it is on.
 * None is charged on a rental with no line it is on.
 *
 * And what may be charged when a rental comes back (`returns()`): the site's
 * fixed fees at return, a cleaning fee and its amount, offered at check-in
 * (`Charges`).
 */
final class Fees
{
    /** Settings → Rentals' fees, each {name, kind, amount, on, taxed}. */
    public const OPTION = 'rental_fees';

    /** Settings → Rentals' fees at return, each {name, amount}. */
    public const RETURNS = 'rental_return_fees';

    /** What a fee is worked out from. */
    public const KINDS = [
        'pct'   => '% of the rental fee',
        'fixed' => 'Once a rental',
    ];

    /** @var list<array{name: string, kind: string, amount: int, on: string, taxed: bool}>|null */
    private static ?array $read = null;

    /** @var list<array{name: string, amount: int}>|null */
    private static ?array $returns = null;

    /**
     * The site's fees, as kept.
     *
     * @return list<array{name: string, kind: string, amount: int, on: string, taxed: bool}>
     */
    public static function all(): array
    {
        if (self::$read === null) {
            $kept = json_decode((string) Option::get(self::OPTION, ''), true);
            self::$read = [];
            foreach (is_array($kept) ? $kept : [] as $row) {
                if (!is_array($row) || trim((string) ($row['name'] ?? '')) === '' || !isset(self::KINDS[(string) ($row['kind'] ?? '')])) {
                    continue;
                }
                self::$read[] = [
                    'name'   => trim((string) $row['name']),
                    'kind'   => (string) $row['kind'],
                    'amount' => max(0, (int) ($row['amount'] ?? 0)),
                    'on'     => (string) ($row['on'] ?? 'all'),
                    'taxed'  => !empty($row['taxed']),
                ];
            }
        }

        return self::$read;
    }

    /**
     * The site's fees at return, as kept.
     *
     * @return list<array{name: string, amount: int}>
     */
    public static function returns(): array
    {
        if (self::$returns === null) {
            $kept = json_decode((string) Option::get(self::RETURNS, ''), true);
            self::$returns = [];
            foreach (is_array($kept) ? $kept : [] as $row) {
                if (is_array($row) && trim((string) ($row['name'] ?? '')) !== '' && (int) ($row['amount'] ?? 0) > 0) {
                    self::$returns[] = ['name' => trim((string) $row['name']), 'amount' => (int) $row['amount']];
                }
            }
        }

        return self::$returns;
    }

    /** Forget what was read, after Settings → Rentals is saved. */
    public static function forget(): void
    {
        self::$read    = null;
        self::$returns = null;
    }

    /**
     * THE FEES ON THESE LINES, each its own line of the total.
     *
     * @param list<array{post_id: int, fee: int}> $lines each rental line's item and fee
     * @return list<array{label: string, amount: int, taxed: bool}>
     */
    public static function forLines(array $lines, ?array $fees = null): array
    {
        $fees = $fees ?? self::all();
        if ($fees === [] || $lines === []) {
            return [];
        }
        $terms = self::termsOf(array_map(static fn (array $l): int => (int) $l['post_id'], $lines), $fees);
        $out   = [];
        foreach ($fees as $fee) {
            $base = 0;
            $on   = false;
            foreach ($lines as $line) {
                if (self::reaches($fee['on'], (int) $line['post_id'], $terms[(int) $line['post_id']] ?? [])) {
                    $on    = true;
                    $base += max(0, (int) $line['fee']);
                }
            }
            if (!$on) {
                continue;
            }
            $amount = $fee['kind'] === 'pct'
                ? intdiv($base * $fee['amount'] * 2 + TaxRates::WHOLE, TaxRates::WHOLE * 2)
                : $fee['amount'];
            if ($amount > 0) {
                $out[] = ['label' => $fee['name'], 'amount' => $amount, 'taxed' => $fee['taxed']];
            }
        }

        return $out;
    }

    /**
     * The basket's fees, from its rental lines as they stand.
     *
     * @return list<array{label: string, amount: int, taxed: bool}>
     */
    public static function forCart(): array
    {
        if (self::all() === []) {
            return [];
        }

        return self::forLines(self::linesOf(Cart::items()));
    }

    /**
     * Each rental line of `Cart::items()` as `forLines()` reads one.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{post_id: int, fee: int}>
     */
    public static function linesOf(array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            if (is_array($item['rental'] ?? null)) {
                $lines[] = ['post_id' => (int) ($item['product']['id'] ?? 0), 'fee' => (int) ($item['line_total'] ?? 0)];
            }
        }

        return $lines;
    }

    /** All of a list of fees, in minor units. */
    public static function total(array $fees): int
    {
        return (int) array_sum(array_map(static fn (array $f): int => (int) ($f['amount'] ?? 0), $fees));
    }

    /**
     * A rental's own fees, as kept when it was held (`rentals.fees`).
     *
     * @return list<array{label: string, amount: int, taxed: bool}>
     */
    public static function ofRental(array $rental): array
    {
        $kept = json_decode((string) ($rental['fees'] ?? ''), true);
        $out  = [];
        foreach (is_array($kept) ? $kept : [] as $fee) {
            if (is_array($fee) && (int) ($fee['amount'] ?? 0) > 0) {
                $out[] = ['label' => (string) ($fee['label'] ?? ''), 'amount' => (int) $fee['amount'], 'taxed' => !empty($fee['taxed'])];
            }
        }

        return $out;
    }

    /** A rental's fees as `rentals.fees` keeps them, or null for none. */
    public static function forStore(array $fees): ?string
    {
        return $fees === [] ? null : json_encode(array_values($fees), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** A fee as the site set it, in words: "2% of the rental fee", "$25.00 once a rental". */
    public static function words(array $fee): string
    {
        return $fee['kind'] === 'pct'
            ? TaxRates::percent((int) $fee['amount']) . '% of the rental fee'
            : Money::format((int) $fee['amount']) . ' once a rental';
    }

    /**
     * WHAT A FEE MAY BE ON, for Settings → Rentals' list: every rental, the
     * items of each category of a rentable type, or one item.
     *
     * @return array<string, array<string, string>> group label => value => label
     */
    public static function choices(): array
    {
        $types = Item::types();
        $out   = ['' => ['all' => 'Every rental']];
        if ($types === []) {
            return $out;
        }
        $taxonomies = [];
        foreach ($types as $type) {
            $taxonomies += TaxonomyRegistry::getForContentType($type);
        }
        foreach ($taxonomies as $key => $tax) {
            foreach (Term::allForTaxonomy((string) $key) as $term) {
                $out['Items in ' . (string) ($tax['label'] ?? $key)]['term:' . (int) $term['id']] = (string) $term['name'];
            }
        }
        $in   = implode(',', array_fill(0, count($types), '?'));
        $stmt = Database::getInstance()->prepare("SELECT id, title FROM posts WHERE post_type IN ({$in}) AND status <> 'trash' ORDER BY title, id");
        $stmt->execute($types);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $post) {
            $out['One item']['item:' . (int) $post['id']] = (string) $post['title'];
        }

        return $out;
    }

    /** Whether a fee on `$on` reaches a line of this item, in these terms. */
    private static function reaches(string $on, int $postId, array $termIds): bool
    {
        if ($on === 'all') {
            return true;
        }
        if (str_starts_with($on, 'item:')) {
            return (int) substr($on, 5) === $postId;
        }

        return str_starts_with($on, 'term:') && in_array((int) substr($on, 5), $termIds, true);
    }

    /**
     * Each item's terms, and the terms above each, for the fees on a
     * category: an item in Mini excavators, under Excavators, is in both.
     *
     * @param list<int> $postIds
     * @return array<int, list<int>>
     */
    private static function termsOf(array $postIds, array $fees): array
    {
        $wanted = array_filter($fees, static fn (array $f): bool => str_starts_with($f['on'], 'term:'));
        if ($wanted === [] || $postIds === []) {
            return [];
        }
        $db   = Database::getInstance();
        $in   = implode(',', array_fill(0, count($postIds), '?'));
        $stmt = $db->prepare("SELECT r.post_id, r.term_id FROM post_term_relationships r WHERE r.post_id IN ({$in})");
        $stmt->execute(array_values(array_unique($postIds)));
        $parent = $db->prepare('SELECT parent_id FROM terms WHERE id = ?');
        $out    = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id   = (int) $row['term_id'];
            $seen = [];
            while ($id > 0 && !isset($seen[$id])) {
                $seen[$id] = true;
                $out[(int) $row['post_id']][] = $id;
                $parent->execute([$id]);
                $id = (int) ($parent->fetchColumn() ?: 0);
            }
        }

        return $out;
    }
}
