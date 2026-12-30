<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Commerce\Money;
use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Models\Meta;
use Cms\Site\Words;

/**
 * AN ITEM RENTED BY THE DAY: an entry of a type with the Rentable archetype,
 * read as the rentals read it.
 *
 * Its rates, deposit and how it is booked are its fields, read through the
 * keys its type keeps them under (`Registry::fieldKey()`), so a type that
 * kept them in fields of its own is read from those. Its units are rows of
 * their own (`Rentals\Units`). Money is in minor units, as in the shop.
 */
final class Item
{
    public const ARCHETYPE = 'rentable';

    /** The archetype's own keys for what an item says, by what it is. */
    public const KEYS = [
        'day'     => 'rental_rate_day',
        'week'    => 'rental_rate_week',
        'month'   => 'rental_rate_month',
        'deposit' => 'rental_deposit',
        'booking' => 'rental_booking',
        'hours'   => 'rental_reads_hours',
        'fuel'    => 'rental_reads_fuel',
        'included' => 'rental_hours_included',
        'hour'     => 'rental_rate_hour',
        'late'     => 'rental_rate_late',
    ];

    /** How an item is booked, by its stored value. */
    public const BOOKING = ['online' => 'Booked and paid online', 'reserve' => 'Reserved online, paid in person'];

    /** @return list<string> the keys of the types whose entries are rented by the day */
    public static function types(): array
    {
        return array_map('strval', array_keys(Registry::withArchetype(self::ARCHETYPE)));
    }

    public static function isType(string $typeKey): bool
    {
        return in_array(self::ARCHETYPE, (array) (Registry::get($typeKey)['archetypes'] ?? []), true);
    }

    /**
     * The item an entry is: null when its type is not rented by the day.
     *
     * @param array<string, mixed>      $post a `posts` row
     * @param array<string, mixed>|null $meta its fields, read when not given
     * @return array{id: int, type: string, title: string, slug: string, status: string,
     *               rates: array{day: ?int, week: ?int, month: ?int}, deposit: int,
     *               booking: string, units: int, reads: array{hours: bool, fuel: bool},
     *               extra: array{included: ?float, hour: ?int, late: ?int}}|null
     */
    public static function fromPost(array $post, ?array $meta = null): ?array
    {
        $type = (string) ($post['post_type'] ?? '');
        if (!self::isType($type)) {
            return null;
        }
        $id     = (int) ($post['id'] ?? 0);
        $meta ??= Meta::getAll($id);
        $read   = static fn (string $what): string => trim((string) ($meta[Registry::fieldKey($type, self::KEYS[$what])] ?? ''));
        $money  = static fn (string $what): ?int => ($typed = $read($what)) === '' ? null : Money::parse($typed);
        $booking = $read('booking');

        return [
            'id'      => $id,
            'type'    => $type,
            'title'   => (string) ($post['title'] ?? ''),
            'slug'    => (string) ($post['slug'] ?? ''),
            'status'  => (string) ($post['status'] ?? ''),
            'rates'   => ['day' => $money('day'), 'week' => $money('week'), 'month' => $money('month')],
            'deposit' => max(0, (int) ($money('deposit') ?? 0)),
            'booking' => isset(self::BOOKING[$booking]) ? $booking : 'online',
            'units'   => Units::inService($id),
            'reads'   => ['hours' => $read('hours') === '1', 'fuel' => $read('fuel') === '1'],
            // WHAT IS CHARGED AT RETURN beyond the days (`Rentals\Charges`): the
            // hours a day includes (null, no limit), each hour over and each
            // day late (null, the day rate).
            'extra'   => ['included' => Agreement::hours($read('included')), 'hour' => $money('hour'), 'late' => $money('late')],
        ];
    }

    /** The item with this id, when it is an entry of a rentable type. */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM posts WHERE id = ?');
        $stmt->execute([$id]);
        $post = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($post) ? self::fromPost($post) : null;
    }

    /**
     * Its rates, as the words a renter reads: "$45.00 a day, $180.00 a week,
     * $540.00 a month". Empty with no day rate.
     *
     * @param array{rates: array{day: ?int, week: ?int, month: ?int}} $item
     */
    public static function ratesInWords(array $item): string
    {
        $words = [];
        foreach (['day', 'week', 'month'] as $unit) {
            if ($item['rates'][$unit] !== null) {
                $words[] = Words::label('rent_rate_words_' . $unit, ['rate' => Money::format($item['rates'][$unit])]);
            }
        }

        return $item['rates']['day'] === null ? '' : implode(', ', $words);
    }

    /**
     * ITS SEARCH DESCRIPTION WHERE STAFF WROTE NONE, made from its name and
     * rates, so a new listing has one and a changed rate never leaves a stale
     * one: "Mini excavator for rent: $120.00 a day, $480.00 a week." Empty
     * with no day rate.
     *
     * @param array{title: string, rates: array{day: ?int, week: ?int, month: ?int}} $item
     */
    public static function description(array $item): string
    {
        $rates = self::ratesInWords($item);

        return $rates === '' ? '' : Words::label('rent_described', ['title' => trim($item['title']), 'rates' => $rates]);
    }

    /**
     * ITS RATES AS OFFERS, for its page's structured data: one for each rate
     * it has, each a price for a number of days (1, 7 and 28), the item
     * leased out, in stock while a unit is in service. None with no day rate.
     *
     * @param array{rates: array{day: ?int, week: ?int, month: ?int}, units: int} $item
     * @return list<array<string, mixed>>
     */
    public static function offers(array $item, string $url = ''): array
    {
        if ($item['rates']['day'] === null) {
            return [];
        }
        $currency = Money::currency();
        $offers   = [];
        foreach (['day' => 1, 'week' => Pricing::WEEK_DAYS, 'month' => Pricing::MONTH_DAYS] as $unit => $days) {
            $rate = $item['rates'][$unit];
            if ($rate === null) {
                continue;
            }
            $offer = [
                '@type'              => 'Offer',
                'name'               => ucfirst($unit) . ' rate',
                'price'              => Money::edit($rate),
                'priceCurrency'      => $currency,
                'priceSpecification' => [
                    '@type'             => 'UnitPriceSpecification',
                    'price'             => Money::edit($rate),
                    'priceCurrency'     => $currency,
                    'referenceQuantity' => ['@type' => 'QuantitativeValue', 'value' => $days, 'unitCode' => 'DAY'],
                ],
                'businessFunction'   => 'http://purl.org/goodrelations/v1#LeaseOut',
                'availability'       => $item['units'] > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            ];
            if ($url !== '') {
                $offer['url'] = $url;
            }
            $offers[] = $offer;
        }

        return $offers;
    }

    /**
     * WHY IT CANNOT BE TRASHED, or null: an item that has been rented keeps
     * its page, its units and its rentals' history, as an offering that has
     * been booked does; Private takes it off the site.
     *
     * @param array<string, mixed> $post
     */
    public static function removalRefused(array $post): ?string
    {
        if (!self::isType((string) ($post['post_type'] ?? ''))) {
            return null;
        }
        $stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM rental_lines WHERE post_id = ?');
        $stmt->execute([(int) ($post['id'] ?? 0)]);

        return (int) $stmt->fetchColumn() > 0
            ? '"' . (string) ($post['title'] ?? '') . '" has been rented, so it cannot go to the trash: set its Status to Private to take it off the site.'
            : null;
    }
}
