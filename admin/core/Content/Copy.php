<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Commerce\Product;
use Cms\Commerce\Stock;
use Cms\Commerce\Variation;
use Cms\ContentType\CopyRules;
use Cms\ContentType\Patterns;
use Cms\ContentType\TaxonomyRegistry;
use Cms\Models\Meta;
use Cms\Models\Page;
use Cms\Models\Post;
use Cms\Models\Term;

/**
 * A NEW ENTRY STARTED FROM ANOTHER: Copy, on a type's list. It opens the
 * new entry's screen with the original's in every box, as the type wants a
 * copy (`ContentType\CopyRules`), and nothing is saved until Create. So its
 * name and its address are made from what is then in the boxes, a date
 * changed first among them, and a copy half changed is never on the site.
 * Copy on the pages' list and on the forms' does the same (`page()`,
 * `form()`), and their screens have a box for everything one takes.
 *
 * What the screen shows is saved as any new entry's is. What it has no box
 * for goes along once the entry is made (`rest()`): values kept under a key
 * that is none of the type's fields, those of a panel the role is not shown,
 * a parent its type names none for, and a course's modules and lessons.
 *
 * A PRODUCT'S COPY HAS NO CODES AND NO STOCK. A code names one thing, so each
 * is blank, to be typed; and the copy is another thing on the shelf, so what
 * is counted starts at none.
 */
final class Copy
{
    /**
     * The entry a copy's screen starts from, as a row of `posts` is.
     *
     * ITS NAME: the original's and the type's words after it, or none where
     * the original's was made by the type's pattern (`ContentType\Patterns`),
     * so the copy's is made the same way, from its own fields. Its address
     * is made from the name, free as it stands, unless the type makes that
     * from the fields too.
     *
     * @param array<string, mixed> $post the original
     * @return array<string, mixed>
     */
    public static function row(array $post): array
    {
        $type   = (string) $post['post_type'];
        $rules  = CopyRules::for($type);
        $status = $rules['status'] === 'same' ? (string) $post['status'] : 'private';
        $title  = self::titledByPattern($post) ? '' : CopyRules::title((string) $post['title'], $rules['suffix']);
        $scope  = (int) ($post['slug_scope'] ?? 0);

        return [
            'title'             => $title,
            'slug'              => $title === '' || Patterns::slugPattern($type) !== '' ? ''
                : Post::generateSlug($title, null, (string) $post['lang'], $scope),
            // A copy of a translation is one more entry in its language.
            'lang'              => (string) $post['lang'],
            'content'           => (string) ($post['content'] ?? ''),
            'excerpt'           => (string) ($post['excerpt'] ?? ''),
            'status'            => $status,
            'password_hash'     => $status === 'password' ? ($post['password_hash'] ?? null) : null,
            'members_course_id' => $status === 'members' ? ($post['members_course_id'] ?? null) : null,
            'featured_image_id' => (int) ($post['featured_image_id'] ?? 0),
            'menu_order'        => (int) ($post['menu_order'] ?? 0),
            // A CHILD STAYS WITH ITS PARENT: a club's event copied is the
            // same club's next event.
            'parent_id'         => (int) ($post['parent_id'] ?? 0),
        ];
    }

    /**
     * The page a copy's screen starts from, as a row of `pages` is: the
     * original's words, picture, place and search text, Private and with no
     * password, its address made from its title. A copy of a translation is
     * one more page in its language.
     *
     * @param array<string, mixed> $page the original
     * @return array<string, mixed>
     */
    public static function page(array $page): array
    {
        $title = CopyRules::title((string) $page['title'], CopyRules::SUFFIX);

        return [
            'title'  => $title,
            'slug'   => Page::generateSlug($title, null, (string) $page['lang']),
            'status' => 'private',
        ] + array_intersect_key($page, array_flip(['parent_id', 'lang', 'content', 'excerpt', 'menu_order', 'featured_image_id', 'seo_title', 'meta_description']));
    }

    /**
     * The form a copy's screen starts from: every field, condition and
     * setting. Not its submissions, and not its place on the site: a place
     * shows one form, and a copy takes it only when somebody chooses that.
     *
     * @param array<string, mixed> $form the original, as `Form::find()` has it
     * @return array{title: string, fields: array<mixed>, settings: array<mixed>}
     */
    public static function form(array $form): array
    {
        return [
            // Within its column's 200 characters.
            'title'    => CopyRules::title(mb_substr((string) $form['title'], 0, 199 - mb_strlen(CopyRules::SUFFIX)), CopyRules::SUFFIX),
            'fields'   => is_array($form['fields']) ? $form['fields'] : [],
            'settings' => is_array($form['settings']) ? $form['settings'] : [],
        ];
    }

    /**
     * Its values by key, without those its type never copies.
     *
     * @param array<string, mixed> $post the original
     * @return array<string, mixed>
     */
    public static function fields(array $post): array
    {
        $skip = CopyRules::for((string) $post['post_type'])['skip'];
        $meta = array_filter(Meta::getAll((int) $post['id']),
            static fn (int|string $key): bool => !CopyRules::skips($skip, (string) $key), ARRAY_FILTER_USE_KEY);
        if (isset($meta[Product::SKU])) {
            $meta[Product::SKU] = '';
        }
        if (isset($meta[Stock::QTY])) {
            $meta[Stock::QTY] = '0';
        }
        if (Stock::isManaged($meta)) {
            $meta[Product::STOCK] = self::availability((string) ($meta[Product::STOCK] ?? ''));
        }

        return $meta;
    }

    /**
     * A product's options, each with no row of its own yet, no code and
     * nothing counted.
     *
     * @return list<array<string, mixed>>
     */
    public static function options(int $postId): array
    {
        return array_map(static fn (array $v): array => [
            'id'           => 0,
            'sku'          => '',
            'stock_qty'    => 0,
            'stock_status' => !empty($v['manage_stock']) ? self::availability((string) $v['stock_status']) : $v['stock_status'],
        ] + $v, Variation::forProduct($postId));
    }

    /**
     * Its terms, as the editor's panels take them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function terms(array $post): array
    {
        $out = [];
        foreach (array_keys(TaxonomyRegistry::getForContentType((string) $post['post_type'])) as $taxKey) {
            $out[(string) $taxKey] = Term::getPostTerms((int) $post['id'], (string) $taxKey);
        }

        return $out;
    }

    /**
     * What goes along with no box on the screen, once the copy is made and
     * before its boxes are saved over it: its other values, what it belongs
     * to, and a course's modules and lessons, each with its fields and its
     * status.
     *
     * @param array<string, mixed> $post the original
     */
    public static function rest(array $post, int $newId, int $authorId): void
    {
        foreach (self::fields($post) as $key => $value) {
            Meta::set($newId, (string) $key, $value);
        }
        if (!empty($post['parent_id'])) {
            Post::setParent($newId, (int) $post['parent_id']);
        }
        if (Courses::isCourseType((string) $post['post_type'])) {
            Courses::copyCurriculum($post, $newId, $authorId);
        }
    }

    /**
     * What Create makes beside the entry itself, in words, or '': a course's
     * modules and lessons, which its new entry's screen cannot show yet.
     *
     * @param array<string, mixed> $post the original
     */
    public static function along(array $post): string
    {
        $modules = Courses::isCourseType((string) $post['post_type']) ? Courses::curriculum($post) : [];
        if ($modules === []) {
            return '';
        }
        $lessons = array_sum(array_map(static fn (array $part): int => count($part['lessons']), $modules));

        return 'Its ' . count($modules) . (count($modules) === 1 ? ' module' : ' modules')
            . ($lessons === 0 ? '' : ' and ' . $lessons . ($lessons === 1 ? ' lesson' : ' lessons'))
            . (count($modules) + $lessons === 1 ? ' is' : ' are') . ' copied with it then.';
    }

    /** Is the original's name the one its type's pattern makes of it? */
    private static function titledByPattern(array $post): bool
    {
        $type    = (string) $post['post_type'];
        $pattern = Patterns::titlePattern($type);

        return $pattern !== '' && (string) $post['title'] === Patterns::fill($pattern, $type, Meta::getAll((int) $post['id']),
            array_map(static fn (array $rows): array => array_map(static fn (array $t): int => (int) $t['id'], $rows), self::terms($post)), (int) $post['id']);
    }

    /**
     * What is counted sells as far as its count goes, so one that ran out is
     * not carried over as Out of stock: the count typed for the copy would
     * leave it unsold.
     */
    private static function availability(string $was): string
    {
        return $was === Product::ON_BACKORDER ? $was : Product::IN_STOCK;
    }
}
