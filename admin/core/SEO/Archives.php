<?php

declare(strict_types=1);

namespace Cms\SEO;

use Cms\ContentType\Registry;
use Cms\Helpers\Url;
use Cms\Models\Option;

/**
 * A TYPE'S ARCHIVE IN SEARCH RESULTS: its own title, description and sharing
 * image for the first page of `/{public_slug}/`, set on Settings → SEO →
 * Archives, or by `archive_title`, `archive_description` and `archive_image`
 * in `Registry::register()`, which that screen can change. A
 * type with none keeps the Archives title pattern and no description, and
 * shares the site's image. A later page keeps the pattern, which says which
 * page it is (`{page_num}`), and so does the archive in the second language.
 *
 * The title is a pattern too, so `{site_name}` and the rest work in it, with
 * the archive's own variables (`Head::variables()`'s 'archive'). The image is
 * a library picture's id, or the address a registration gives.
 *
 * Kept as options, one for each part of each type (`seo_archive_title.news`);
 * a part the screen leaves as the registration has it keeps no row, so a
 * change in the registration still shows, and an empty row is the screen
 * clearing what a registration gave.
 */
final class Archives
{
    /** The parts of a type's archive in search results, each its own option. */
    public const PARTS = ['title', 'description', 'image'];

    /** A part's option for one type. */
    public static function option(string $part, string $type): string
    {
        return 'seo_archive_' . $part . '.' . $type;
    }

    /** What a registration gives a part (`archive_{part}`), or ''. */
    public static function registered(string $part, string $type): string
    {
        return trim((string) ((Registry::get($type) ?? [])['archive_' . $part] ?? ''));
    }

    /**
     * A type's archive words: each part the screen's, else its registration's.
     *
     * @return array{title: string, description: string, image: string}
     */
    public static function of(string $type): array
    {
        $out = [];
        foreach (self::PARTS as $part) {
            $stored     = Option::get(self::option($part, $type));
            $out[$part] = $stored !== null ? trim($stored) : self::registered($part, $type);
        }

        return $out;
    }

    /**
     * Every type with an archive, as the Archives tab lists them: its label,
     * the archive's address, and its mark in the sidebar (`menu_icon`).
     *
     * @return array<string, array{label: string, address: string, icon: string}>
     */
    public static function types(): array
    {
        $out = [];
        foreach (Registry::all() as $key => $type) {
            $slug = Registry::publicSlug((string) $key);
            if ($slug !== null && Registry::hasArchive((string) $key)) {
                $out[(string) $key] = ['label' => (string) ($type['label'] ?? $key), 'address' => Url::archive($slug),
                                       'icon' => (string) ($type['menu_icon'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * One type's parts as the screen posted them: one the same as its
     * registration's keeps no row, and any other is kept, empty included.
     *
     * @param array{title?: string, description?: string, image?: string} $values
     */
    public static function save(string $type, array $values): void
    {
        foreach (self::PARTS as $part) {
            $value = trim((string) ($values[$part] ?? ''));
            if ($value === self::registered($part, $type)) {
                Option::delete(self::option($part, $type));
            } else {
                Option::set(self::option($part, $type), $value);
            }
        }
    }
}
