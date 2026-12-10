<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Models\Option;

/**
 * WHOSE RECEIPT IT IS — the business's name, address and each tax it is
 * registered for with its number, as Settings → Shop keeps them, for the foot
 * of the receipt page and the customer's email.
 *
 * A business registered for a tax gives its registration number on a
 * receipt, one for each tax: British Columbia's GST and PST, Quebec's GST and
 * QST. A customer with a question about an order writes to an address, not to
 * a website's name. One reader, so the page and the email cannot print two
 * versions of it.
 */
final class Business
{
    /** The longest name a number goes by on a receipt: GST, PST, QST, GST/HST. */
    public const NAME_MAX = 20;

    /** And the longest number. */
    public const NUMBER_MAX = 60;

    /**
     * What a site's one number is called when it carries over: 0.8.3 kept one,
     * and printed it under this name.
     */
    private const CARRIED = 'GST/HST';

    /**
     * The lines to print, blank ones left out: the name, each line of the
     * address, and each number under its name, "GST 123456789 RT0001".
     *
     * @return list<string>
     */
    public static function lines(): array
    {
        $name    = trim((string) (Option::get('commerce_business_name') ?? ''));
        $address = preg_split('/\R/', trim((string) (Option::get('commerce_business_address') ?? ''))) ?: [];

        return array_values(array_filter(array_merge(
            [$name],
            array_map('trim', $address),
            array_map(static fn (array $n): string => trim($n['name'] . ' ' . $n['number']), self::numbers())
        ), static fn (string $line): bool => $line !== ''));
    }

    /**
     * EACH TAX REGISTRATION NUMBER, in the order the owner gave them: the name
     * it goes by and the number (`commerce_tax_numbers`). A site that kept one
     * number before the list (`commerce_tax_number`) and has not saved the
     * list since has that one, under the name it was printed with, so its
     * receipts read as they did without anyone opening the screen.
     *
     * @return list<array{name: string, number: string}>
     */
    public static function numbers(): array
    {
        $list = Option::get('commerce_tax_numbers');
        if ($list === null) {
            $one = trim((string) (Option::get('commerce_tax_number') ?? ''));

            return $one !== '' ? [['name' => self::CARRIED, 'number' => $one]] : [];
        }
        $rows = json_decode($list, true);

        return self::clean(is_array($rows) ? $rows : []);
    }

    /**
     * Rows as they are kept: each name and number trimmed to its length, and a
     * row with no number left out, so a blank row on the form prints nothing.
     *
     * @return list<array{name: string, number: string}>
     */
    public static function clean(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $number = is_array($row) ? trim((string) ($row['number'] ?? '')) : '';
            if ($number === '') {
                continue;
            }
            $out[] = [
                'name'   => mb_substr(trim((string) ($row['name'] ?? '')), 0, self::NAME_MAX),
                'number' => mb_substr($number, 0, self::NUMBER_MAX),
            ];
        }

        return $out;
    }
}
