<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\ContentType\Registry;
use Cms\Helpers\Url;
use Cms\Models\Meta;
use Cms\Models\Media;

/**
 * THE BASKET'S RENTAL LINES: each an item, how many of it, and a span, kept
 * in the session beside the shop's own lines (`KEY`) and read by
 * `Commerce\Cart::items()` as lines of its own, so one basket and one
 * checkout hold both.
 *
 * ── A LINE IS ONE ITEM FOR ONE SPAN ─────────────────────────────────────────
 * keyed `r{item}:{pickup}:{return}`, so the same item for two spans is two
 * lines and the same item and span added again is one line, more of it. Its
 * fee is the span's (`Pricing`, by the site's rule) for each unit, and its
 * deposit the item's for each unit; both are worked out again each time the
 * basket is read, and so is what is free: a line no longer free in full is
 * cut to what is, or dropped, saying which (`lines()`).
 */
final class Basket
{
    public const KEY = 'commerce_cart_rentals';

    /** The most of one item a line takes. */
    public const MOST = 50;

    public static function key(int $postId, string $pickup, string $return): string
    {
        return 'r' . $postId . ':' . $pickup . ':' . $return;
    }

    /** @return array{0: int, 1: string, 2: string}|null item, pickup, return; null when it is not a rental line's key */
    public static function parse(string $key): ?array
    {
        return preg_match('/^r(\d+):(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})$/', $key, $m) === 1 ? [(int) $m[1], $m[2], $m[3]] : null;
    }

    /** @return array<string, int> line key => how many */
    public static function stored(): array
    {
        $kept = $_SESSION[self::KEY] ?? [];

        return is_array($kept) ? array_filter(array_map('intval', $kept), static fn (int $n): bool => $n > 0) : [];
    }

    /** @param array<string, int> $lines */
    private static function store(array $lines): void
    {
        if ($lines === []) {
            unset($_SESSION[self::KEY]);
        } else {
            $_SESSION[self::KEY] = $lines;
        }
    }

    /**
     * PUT AN ITEM IN THE BASKET FOR A SPAN, or say why not. Added to a line of
     * the same item and span, the two are one line, and together they must be
     * free.
     */
    public static function add(int $postId, string $pickup, string $return, int $quantity): ?string
    {
        $item = Item::find($postId);
        if ($quantity < 1) {
            return 'Rent at least one.';
        }
        $key   = self::key($postId, $pickup, $return);
        $lines = self::stored();
        $want  = min(self::MOST, ($lines[$key] ?? 0) + $quantity);
        $why   = Availability::refused($item, $pickup, $return, $want);
        if ($why !== null) {
            return $why;
        }
        $lines[$key] = $want;
        self::store($lines);

        return null;
    }

    /** How many of a line, 0 taking it out; checked when the basket is next read. */
    public static function setQuantity(string $key, int $quantity): void
    {
        $lines = self::stored();
        if (!isset($lines[$key])) {
            return;
        }
        if ($quantity <= 0) {
            unset($lines[$key]);
        } else {
            $lines[$key] = min(self::MOST, $quantity);
        }
        self::store($lines);
    }

    public static function remove(string $key): void
    {
        self::setQuantity($key, 0);
    }

    public static function empty(): void
    {
        unset($_SESSION[self::KEY]);
    }

    /**
     * THE SPAN EVERY LINE SHARES, the usual rental, or null when the lines
     * differ or there are none: a theme shows the renter's dates once.
     *
     * @return array{pickup: string, return: string}|null
     */
    public static function span(): ?array
    {
        $spans = [];
        foreach (array_keys(self::stored()) as $key) {
            $parsed = self::parse($key);
            if ($parsed !== null) {
                $spans[$parsed[1] . ':' . $parsed[2]] = ['pickup' => $parsed[1], 'return' => $parsed[2]];
            }
        }

        return count($spans) === 1 ? array_values($spans)[0] : null;
    }

    /**
     * CHANGE THE BASKET'S DATES: every line to the new span. A line whose item
     * is not free then in full stays as it was, and is named.
     *
     * @return list<string> what could not move, in words
     */
    public static function changeDates(string $pickup, string $return): array
    {
        $why = Availability::spanRefused($pickup, $return);
        if ($why !== null) {
            return [$why];
        }
        $kept   = [];
        $missed = [];
        foreach (self::stored() as $key => $quantity) {
            $parsed = self::parse($key);
            if ($parsed === null) {
                continue;
            }
            $moved = self::key($parsed[0], $pickup, $return);
            $want  = ($kept[$moved] ?? 0) + $quantity;
            $item  = Item::find($parsed[0]);
            $no    = Availability::refused($item, $pickup, $return, $want);
            if ($no === null) {
                $kept[$moved] = $want;
            } else {
                $kept[$key] = $quantity;
                $missed[]   = $no;
            }
        }
        self::store($kept);

        return $missed;
    }

    /**
     * WHAT A SPAN COMES TO for an item and how many of it: the days, the fee
     * and how it was made, the deposit, and how many units are free, by the
     * same rule the basket and the checkout use. Never which units.
     *
     * @param array{id: int, rates: array{day: ?int, week: ?int, month: ?int}, deposit: int} $item
     * @return array{days: int, unit_fee: int, fee: int, parts: list<array{unit: string, count: int, rate: int, amount: int}>,
     *               made: string, deposit: int, free: int,
     *               fees: list<array{label: string, amount: int, taxed: bool}>}|null null when the item cannot be priced;
     *               `fees` the site's fees on a rental of it alone (`Fees`)
     */
    public static function quote(array $item, string $pickup, string $return, int $quantity): ?array
    {
        $days  = Pricing::days($pickup, $return, Settings::closedFree() ? Availability::closedDays() : []);
        $price = Pricing::quote($days, $item['rates'], Settings::rule());
        if ($price === null) {
            return null;
        }

        return [
            'days'     => $days,
            'unit_fee' => $price['fee'],
            'fee'      => $price['fee'] * max(1, $quantity),
            'parts'    => $price['parts'],
            'made'     => Pricing::describe($price['parts']),
            'deposit'  => $item['deposit'] * max(1, $quantity),
            'free'     => Availability::free($item['id'], $pickup, $return),
            'fees'     => Fees::forLines([['post_id' => (int) $item['id'], 'fee' => $price['fee'] * max(1, $quantity)]]),
        ];
    }

    /**
     * AN ITEM'S QUOTE, AS JSON ANSWERS IT (`GET /cart/rent/quote`): for an item,
     * a span and how many, the days, the fee and how it was made, each part
     * with its rate, the deposit and how many units are free, in minor units
     * and as the shop writes them, by the same rule the basket uses; how many
     * units the item has and never which. `ok` false with `error` saying why
     * when the span cannot be rented, the quote still given when the days
     * themselves are sound.
     *
     * @param array<string, mixed>|null $item `Item::find()`
     * @return array<string, mixed>
     */
    public static function answer(?array $item, string $pickup, string $return, int $quantity): array
    {
        if ($item === null || !in_array($item['status'], ['published', \Cms\Models\Post::UNLISTED], true)) {
            return ['ok' => false, 'error' => 'That item is not on the site.', 'text' => null];
        }
        $quantity = max(1, min(self::MOST, $quantity));
        $why      = Availability::refused($item, $pickup, $return, $quantity);
        $out      = ['ok' => $why === null, 'item' => $item['id'], 'pickup' => $pickup, 'return' => $return,
                     'quantity' => $quantity, 'units' => $item['units'], 'booking' => $item['booking']];
        $quote = Availability::spanRefused($pickup, $return) === null ? self::quote($item, $pickup, $return, $quantity) : null;
        if ($quote !== null) {
            $out += [
                'days'         => $quote['days'],
                'fee'          => $quote['fee'],
                'fee_text'     => Money::format($quote['fee']),
                'unit_fee'     => $quote['unit_fee'],
                'made'         => $quote['made'],
                'parts'        => array_map(static fn (array $p): array => $p + ['rate_text' => Money::format($p['rate']), 'amount_text' => Money::format($p['amount'])], $quote['parts']),
                'deposit'      => $quote['deposit'],
                'deposit_text' => Money::format($quote['deposit']),
                'free'         => $quote['free'],
                'fees'         => array_map(static fn (array $f): array => ['name' => $f['label'], 'amount' => $f['amount'], 'amount_text' => Money::format($f['amount'])], $quote['fees']),
            ];
        }
        $out['error'] = $why;
        $out['text']  = $why === null && $quote !== null ? self::quoteWords($quote, $quantity) : null;

        return $out;
    }

    /**
     * A quote in words, as the item's own form shows it: "3 days: $135.00,
     * 3 days at $45.00. Plus Environmental fee $2.70. Deposit $250.00. 2 free
     * for these days."
     *
     * @param array<string, mixed> $quote `quote()`
     */
    public static function quoteWords(array $quote, int $quantity): string
    {
        $made = self::partsWords($quote['parts']);

        return $quote['days'] . ' day' . ($quote['days'] === 1 ? '' : 's') . ($quantity > 1 ? ', ' . $quantity . ' of them' : '') . ': '
            . Money::format($quote['fee']) . ', ' . $made . ($quantity > 1 ? ' each' : '') . '.'
            . implode('', array_map(static fn (array $f): string => ' Plus ' . $f['label'] . ' ' . Money::format($f['amount']) . '.', $quote['fees'] ?? []))
            . ($quote['deposit'] > 0 ? ' Deposit ' . Money::format($quote['deposit']) . '.' : '')
            . ' ' . $quote['free'] . ' free for these days.';
    }

    /**
     * THE BASKET'S RENTAL LINES, read now: each as `Commerce\Cart::items()`
     * gives a line, with its `rental` beside. A line whose item is gone, not
     * on the site or no longer priced is dropped; one no longer free in full
     * is cut to what is free, or dropped when none is; each said in
     * `$notices`, and the basket kept as read.
     *
     * @param list<string> $notices
     * @return list<array<string, mixed>>
     */
    public static function lines(array &$notices): array
    {
        $out  = [];
        $kept = [];
        foreach (self::stored() as $key => $quantity) {
            $parsed = self::parse($key);
            if ($parsed === null) {
                continue;
            }
            [$postId, $pickup, $return] = $parsed;
            $item = Item::find($postId);
            if ($item === null || !in_array($item['status'], ['published', \Cms\Models\Post::UNLISTED], true)) {
                $notices[] = 'An item in your basket is no longer on the site, so it was taken out.';
                continue;
            }
            $span = Availability::spanRefused($pickup, $return);
            if ($span !== null) {
                $notices[] = $item['title'] . ' was taken out of your basket: ' . lcfirst(rtrim($span, '.')) . '.';
                continue;
            }
            $free = Availability::free($postId, $pickup, $return);
            if ($free === 0) {
                $notices[] = $item['title'] . ' was booked for your dates while it was in your basket, so it was taken out.';
                continue;
            }
            if ($free < $quantity) {
                $notices[] = 'Only ' . $free . ' of ' . $item['title'] . ' ' . ($free === 1 ? 'is' : 'are') . ' free for your dates now, so your basket was updated.';
                $quantity  = $free;
            }
            $quote = self::quote($item, $pickup, $return, $quantity);
            if ($quote === null) {
                $notices[] = $item['title'] . ' cannot be rented online now, so it was taken out.';
                continue;
            }
            $kept[$key] = $quantity;
            $out[]      = self::line($key, $item, $pickup, $return, $quantity, $quote);
        }
        self::store($kept);

        return $out;
    }

    /**
     * One line as the basket, the checkout and the order read it.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $quote
     * @return array<string, mixed>
     */
    public static function line(string $key, array $item, string $pickup, string $return, int $quantity, array $quote): array
    {
        $post  = ['id' => $item['id'], 'slug' => $item['slug'], 'post_type' => $item['type'], 'lang' => ''];
        $meta  = Meta::getAll($item['id']);
        $image = null;
        $stmt  = \Cms\Database\Database::getInstance()->prepare('SELECT featured_image_id, lang FROM posts WHERE id = ?');
        $stmt->execute([$item['id']]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        if (!empty($row['featured_image_id'])) {
            $image = Media::getUrl((int) $row['featured_image_id']);
        }
        $post['lang'] = (string) ($row['lang'] ?? '');

        return [
            'key'        => $key,
            // EVERY KEY A SHOP PRODUCT HAS (`Commerce\Product::fromPost()`), so what
            // reads a line's product reads a rental's: its price the span's fee
            // for one unit, never on sale, never posted, its units its stock.
            'product'    => [
                'id'            => $item['id'],
                'title'         => $item['title'],
                'slug'          => $item['slug'],
                'post_type'     => $item['type'],
                'sku'           => trim(\Cms\ContentType\FieldRenderer::plain($meta['product_sku'] ?? '')),
                'price'         => $quote['unit_fee'],
                'regular_price' => $quote['unit_fee'],
                'on_sale'       => false,
                'stock'         => 'instock',
                'stock_left'    => null,
                'delivered'     => false,
                'variations'    => [],
                'sale_open'     => false,
                'gallery'       => [],
                'arranged'      => [],
                'purchasable'   => true,
                'url'           => Url::entry($post, (string) Registry::publicSlug($item['type'])),
                'image'         => $image,
            ],
            'variation'  => null,
            'time'       => null,
            'rental'     => [
                'pickup'   => $pickup,
                'return'   => $return,
                'days'     => $quote['days'],
                'parts'    => $quote['parts'],
                'made'     => $quote['made'],
                'made_words' => self::partsWords($quote['parts']),
                'deposit'  => $quote['deposit'],
                'booking'  => $item['booking'],
                'unit_fee' => $quote['unit_fee'],
                'free'     => $quote['free'],
                'words'    => self::spanWords($pickup, $return),
            ],
            'unit_price' => $quote['unit_fee'],
            'quantity'   => $quantity,
            'line_total' => $quote['fee'],
        ];
    }

    /**
     * WHETHER THE BASKET CHECKS OUT AS A RESERVATION REQUEST: a line reserved
     * and paid in person, or cards cannot be taken.
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     */
    public static function asRequest(array $items): bool
    {
        $rentals = array_filter($items, static fn (array $l): bool => isset($l['rental']));
        if ($rentals === []) {
            return false;
        }
        if (!\Cms\Commerce\Stripe::ready()) {
            return true;
        }
        foreach ($rentals as $line) {
            if ($line['rental']['booking'] === 'reserve') {
                return true;
            }
        }

        return false;
    }

    /**
     * THE BASKET'S RENTALS, AS A THEME WORDS THEM (`shop/cart.php`,
     * `shop/checkout.php` and a theme's own), or null when it has none:
     *
     *   request         it checks out as a reservation request: nothing is paid
     *                   online, staff confirm it, and its total is an estimate
     *   span            the days every line shares (pickup, return, words, days),
     *                   or null when the lines differ
     *   deposits        their total, in minor units, and `deposits_text`
     *   deposit_how     when they are taken: in_person, hold (held on the card at
     *                   pickup) or charge (charged at pickup, refunded at check-in)
     *   deposit_words   that, in a sentence
     *   held_minutes    how long a paid-online basket's units are held while it is
     *                   paid on Stripe's page; 0 for a request
     *   delivery        whether a renter can ask for delivery, and
     *                   `delivery_terms`, the site's words on its fee
     *   terms           the cancellation and refund terms agreed at the checkout, or ''
     *   documents       those to sign: id, title, version, wording, `parts` (the
     *                   wording with each mark for initials apart, `Documents\Marks`),
     *                   and `covers`, the titles of the lines each is signed for
     *   asks            what Settings → Rentals asks besides: street, time, jobsite, each a bool
     *   pickup          the first day picked up, and `hours`, the hours its time keeps
     *                   to (`Availability::hoursOn()`), null for any time, with
     *                   `hours_words` saying them
     *   questions       the rental's own questions (`Questions`), once each
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     * @return array<string, mixed>|null
     */
    public static function summary(array $items): ?array
    {
        $lines = array_values(array_filter($items, static fn (array $l): bool => isset($l['rental'])));
        if ($lines === []) {
            return null;
        }
        $request  = self::asRequest($items);
        $pickup   = min(array_map(static fn (array $l): string => (string) $l['rental']['pickup'], $lines));
        $return   = max(array_map(static fn (array $l): string => (string) $l['rental']['return'], $lines));
        $deposits = self::deposits($items);
        $how      = $deposits > 0 ? Rental::depositHow(!$request, $pickup, $return) : 'in_person';
        $shared   = self::span();
        $titles   = [];
        foreach ($lines as $l) {
            $titles[(int) $l['product']['id']] = (string) $l['product']['title'];
        }
        $documents = array_map(static fn (array $d): array => [
            'id'      => (int) $d['id'],
            'title'   => (string) $d['title'],
            'version' => (string) $d['version'],
            'wording' => (string) $d['wording'],
            // The wording in its parts, a theme drawing each mark for
            // initials as a field: `{text}` or `{mark, label}`.
            'parts'   => \Cms\Documents\Marks::parts((string) $d['wording']),
            'covers'  => array_values(array_map(static fn (int $id): string => $titles[$id] ?? '', $d['covers'])),
        ], Checkout::documents($items));

        return [
            'request'        => $request,
            'span'           => $shared === null ? null : $shared + [
                'words' => self::spanWords($shared['pickup'], $shared['return']),
                'days'  => (int) $lines[0]['rental']['days'],
            ],
            'deposits'       => $deposits,
            'deposits_text'  => Money::format($deposits),
            'deposit_how'    => $how,
            'deposit_words'  => $deposits <= 0 ? '' : match ($how) {
                'hold'   => 'Held on your card at pickup, approved from your phone: nothing is charged, and it is released when everything is back in good order.',
                'charge' => 'Charged to your card at pickup, from your phone, and refunded when everything is back in good order.',
                default  => 'Taken in person at pickup, and given back when everything is back in good order.',
            },
            'held_minutes'   => $request ? 0 : Settings::holdMinutes(),
            'delivery'       => Settings::deliveryOffered(),
            'delivery_terms' => trim(Settings::get('delivery_terms')),
            'terms'          => trim(Settings::get('terms')),
            'documents'      => $documents,
            'asks'           => ['street' => Settings::asksStreet(), 'time' => Settings::asksTime(), 'jobsite' => Settings::asksJobsite()],
            'pickup'         => $pickup,
            'hours'          => $hours = Availability::hoursOn($pickup),
            'hours_words'    => $hours === null ? '' : 'We are open from ' . Availability::timeName($hours['opens']) . ' to '
                . Availability::timeName($hours['closes']) . ' on ' . (new \DateTimeImmutable($pickup))->format('l') . 's.',
            'questions'      => Checkout::questions($items),
        ];
    }

    /**
     * The deposits of the basket's rental lines, added up and capped as the
     * rental will be (`Rental::depositTotal()`).
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     */
    public static function deposits(array $items): int
    {
        $sum = 0;
        foreach ($items as $line) {
            if (isset($line['rental'])) {
                $sum += (int) $line['rental']['deposit'];
            }
        }

        return Rental::depositTotal($sum);
    }

    /**
     * The lines `Rental::holdFor()` takes, from the basket's rental lines.
     *
     * @param list<array<string, mixed>> $items `Cart::items()`
     * @return list<array<string, mixed>>
     */
    public static function forHold(array $items): array
    {
        $out = [];
        foreach ($items as $line) {
            if (!isset($line['rental'])) {
                continue;
            }
            $out[] = [
                'post_id'  => (int) $line['product']['id'],
                'title'    => (string) $line['product']['title'],
                'quantity' => (int) $line['quantity'],
                'pickup'   => (string) $line['rental']['pickup'],
                'return'   => (string) $line['rental']['return'],
                'days'     => (int) $line['rental']['days'],
                'unit_fee' => (int) $line['rental']['unit_fee'],
                'fee'      => (int) $line['line_total'],
                'parts'    => $line['rental']['parts'],
                'deposit'  => (int) $line['rental']['deposit'],
                'booking'  => (string) $line['rental']['booking'],
            ];
        }

        return $out;
    }

    /** A refused add's days and number, and why, for the item's form to draw again. */
    private const KEPT = 'rental_form_kept';

    /** @param array<string, mixed> $kept what the form sent and the error */
    public static function keep(int $postId, array $kept): void
    {
        \Cms\Security\Session::ensure();
        $_SESSION[self::KEPT] = ['item' => $postId] + $kept;
    }

    /** @return array<string, mixed> what a refused form had, if it was this item's; read once */
    public static function kept(int $postId): array
    {
        $kept = $_SESSION[self::KEPT] ?? null;
        unset($_SESSION[self::KEPT]);

        return is_array($kept) && (int) ($kept['item'] ?? 0) === $postId ? $kept : [];
    }

    /**
     * How a span's fee was made, each part with its rate: "1 week at $180.00
     * and 2 days at $45.00".
     *
     * @param list<array{unit: string, count: int, rate: int}> $parts
     */
    public static function partsWords(array $parts): string
    {
        $words = array_map(static fn (array $p): string => $p['count'] . ' ' . $p['unit'] . ((int) $p['count'] === 1 ? '' : 's') . ' at ' . Money::format((int) $p['rate']), $parts);

        return count($words) > 1 ? implode(', ', array_slice($words, 0, -1)) . ' and ' . end($words) : (string) ($words[0] ?? '');
    }

    /** A day in words: "Mon, Jan 4", with its year when it is not this one. */
    public static function dayWords(string $day): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $at === false ? $day : $at->format('D, M j' . ($at->format('Y') !== date('Y') ? ', Y' : ''));
    }

    /** A span in words: "Mon, Jan 4 to Thu, Jan 7". */
    public static function spanWords(string $pickup, string $return): string
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $pickup);
        $to   = \DateTimeImmutable::createFromFormat('!Y-m-d', $return);
        if ($from === false || $to === false) {
            return $pickup . ' to ' . $return;
        }
        $year = $from->format('Y') !== $to->format('Y') || $from->format('Y') !== date('Y');

        return $from->format('D, M j' . ($year ? ', Y' : '')) . ($pickup === $return ? ', back the same day' : ' to ' . $to->format('D, M j' . ($year ? ', Y' : '')));
    }

    /** Minor units as the renter reads them. */
    public static function money(int $minor): string
    {
        return Money::format($minor);
    }
}
