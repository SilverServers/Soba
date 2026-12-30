<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Site\Words as Phrases;

/**
 * WHAT THIS SHOP CALLS THINGS: the basket's name, the button that starts a
 * sale and the first line of a receipt, by the short names a theme's own
 * templates ask for them with. They are three of the site's phrases
 * (`Site\Words`), changed with the rest on Settings → Site text.
 */
final class Words
{
    private const KEYS = ['basket' => 'basket', 'add' => 'basket_add', 'thanks' => 'order_thanks'];

    /** One of the three, in the language of the page being drawn; '' for any other. */
    public static function of(string $which): string
    {
        return isset(self::KEYS[$which]) ? Phrases::of(self::KEYS[$which]) : '';
    }

    /**
     * The basket's name in the middle of a sentence — "items in your basket".
     *
     * In lower case only when it is one plain word: "Bag" becomes "bag", and
     * "Shopping Bag", capitalised on purpose, stays as it was typed. In the
     * language of the page being drawn, or the site's own (false) or second
     * (true) when one is named.
     */
    public static function basketInline(?bool $second = null): string
    {
        $word = $second === null ? self::of('basket') : Phrases::word('basket', $second);

        return preg_match('/^\p{Lu}\p{Ll}+$/u', $word) === 1 ? mb_strtolower($word) : $word;
    }
}
