<?php

declare(strict_types=1);

namespace Cms\Site;

use Cms\Models\Option;

/**
 * FONTS SERVED BY ADOBE FONTS: a web project's ID, typed on Settings → Fonts,
 * and the project's stylesheet on the site's public pages. Adobe lets its
 * families be used on a website only as Adobe serves them, from
 * `use.typekit.net`, so they are never copied to the site.
 *
 * WITH NONE TYPED, NOTHING: no Adobe address on any page.
 *
 * WHERE IT PRINTS. `SEO\Head::render()` prints `head()` on every page it
 * draws the head of, framed or whole-page. A site that keeps its own router
 * calls it in its own header, as it calls `Google::head()`:
 *
 *     <head> … <?= \Cms\Site\AdobeFonts::head() ?> </head>
 *
 * Once a request, whoever calls it and however often, and never in the
 * admin, under its address or on the sign-in page (`Google::isPublic()`).
 * In every environment, unlike Google's tags: the fonts are how the site
 * looks, and a copy of it looks the same, once the web project lists its
 * domain.
 *
 * ONLY THE ID. The box takes the ID Adobe gives a web project, or the
 * address of its stylesheet, `https://use.typekit.net/<id>.css`, and keeps
 * the ID; there is no box for code, and the address printed is made here
 * from the ID. The project's families are named in the site's theme, in its
 * own CSS, as the project names them.
 */
final class AdobeFonts
{
    /** The option the ID is kept in. */
    public const KEY = 'adobe_fonts_kit';

    /** Where Adobe serves a web project's stylesheet and its fonts. */
    private const HOST = 'https://use.typekit.net';

    /** Whether this request has printed its head already. */
    private static bool $headDone = false;

    /**
     * A web project's ID, as Adobe writes it (lowercase letters and digits),
     * from the ID or its stylesheet's address; null for anything else.
     */
    public static function kitId(string $typed): ?string
    {
        $id = strtolower(trim($typed));
        if (preg_match('~^https://use\.typekit\.net/([a-z0-9]+)\.css$~D', $id, $m) === 1) {
            $id = $m[1];
        }

        return preg_match('/^[a-z0-9]{5,12}$/D', $id) === 1 ? $id : null;
    }

    /** The ID entered, or '' for none. */
    public static function kit(): string
    {
        return self::kitId((string) (Option::get(self::KEY, '') ?? '')) ?? '';
    }

    /** The web project's stylesheet, at Adobe. */
    public static function stylesheet(string $kit): string
    {
        return self::HOST . '/' . $kit . '.css';
    }

    /**
     * The head's lines: a preconnect to Adobe and the project's stylesheet,
     * once a request on a public page, and '' with no ID.
     */
    public static function head(): string
    {
        if (self::$headDone || !Google::isPublic()) {
            return '';
        }
        self::$headDone = true;

        $kit = self::kit();
        if ($kit === '') {
            return '';
        }
        $at = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return '<link rel="preconnect" href="' . $at(self::HOST) . '" crossorigin>' . "\n"
            . '<link rel="stylesheet" href="' . $at(self::stylesheet($kit)) . '">' . "\n";
    }
}
