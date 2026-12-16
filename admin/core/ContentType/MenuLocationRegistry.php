<?php

declare(strict_types=1);

namespace Cms\ContentType;

/**
 * MenuLocationRegistry — stores registered menu locations.
 *
 * Developers call MenuLocationRegistry::register() in config/menus.php.
 * The admin menu builder reads from here to populate the location dropdown.
 * The public MenuRenderer uses findByLocation() to output menus.
 *
 * SIGN-IN PAGES is the CMS's own location, there on every site whatever its
 * `config/menus.php` registers: a menu placed in it is drawn under the form
 * of the sign-in, lost password and passwordless pages (`Ui\Branding`).
 *
 * A SITE WITH A SECOND LANGUAGE (`Site\Language`) has each location twice:
 * the location itself, and its twin for the second language (`primary--fr`,
 * "Primary Navigation (French)"), with a menu and settings of its own. A page
 * drawn in the second language shows the twin's menu (`inLanguage()`). Sign-in
 * pages has none: those pages are drawn in no language of the site's.
 */
class MenuLocationRegistry
{
    /** Between a location and the second language's prefix, in its twin's slug. */
    public const TWIN = '--';

    /** The CMS's own location, on the sign-in pages. */
    public const SIGN_IN = 'sign_in';

    /** @var array<string, array{label: string}> */
    private static array $locations = [];

    public static function register(string $slug, string $label): void
    {
        self::$locations[$slug] = ['label' => $label];
    }

    /**
     * Every location, each followed by its twin for the second language when
     * the site has one.
     *
     * @return array<string, array{label: string}>
     */
    public static function all(): array
    {
        $locations = self::$locations + [self::SIGN_IN => ['label' => 'Sign-in pages']];
        $second    = \Cms\Site\Language::prefix();
        if ($second === '') {
            return $locations;
        }
        $name = \Cms\Site\Language::nameOf($second);
        $all  = [];
        foreach ($locations as $slug => $location) {
            $all[$slug] = $location;
            if ($slug !== self::SIGN_IN) {
                $all[self::inLanguage((string) $slug, $second)] = ['label' => $location['label'] . ' (' . $name . ')'];
            }
        }

        return $all;
    }

    /**
     * THE LOCATION A PAGE IN `$lang` SHOWS FOR `$slug`: the location itself
     * in the site's own language (''), its twin in the second (`primary--fr`).
     */
    public static function inLanguage(string $slug, string $lang): string
    {
        return $lang === '' ? $slug : $slug . self::TWIN . $lang;
    }

    public static function get(string $slug): ?array
    {
        return self::all()[$slug] ?? null;
    }
}
