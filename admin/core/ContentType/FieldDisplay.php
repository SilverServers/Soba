<?php

declare(strict_types=1);

namespace Cms\ContentType;

use Cms\Helpers\Url;
use Cms\Html\Sanitizer;
use Cms\Models\Media;
use Cms\Models\Post;
use Cms\Models\Term;

/**
 * A FIELD'S VALUE AS A VISITOR READS IT.
 *
 * `FieldRenderer` turns a field into the control an owner types into; this
 * turns the stored value back into something a page can print. Without it, a
 * template prints only the archetype fields it knows by name — an event's
 * date, a listing's phone number, a product's price — and every field an
 * owner adds in Field Groups is saved, shown on the edit screen, and never
 * seen by a visitor.
 *
 * One method per stored shape, and '' for a value that is empty: a template
 * prints nothing at all rather than a label over a blank.
 *
 * ── WHAT IS STORED IS WHAT WAS TYPED ────────────────────────────────────────
 * A plain-text value is stored as typed and escaped here, once. Values saved
 * before that — stored escaped, sometimes several times over — are read
 * through `FieldRenderer::plain()` first, so they print as typed too.
 */
final class FieldDisplay
{
    /** @param array<string, mixed> $field  a field as the Registry hands it */
    public static function html(array $field, mixed $value): string
    {
        $stored = is_string($value) ? trim($value) : $value;
        if ($stored === null || $stored === '' || $stored === '[]') {
            return '';
        }

        return match ((string) ($field['type'] ?? 'text')) {
            'rich_text'    => Sanitizer::clean((string) $stored),
            'textarea'     => nl2br(self::text((string) $stored), false),
            'number'       => self::number($field, (string) $stored),
            'phone'        => self::phone((string) $stored),
            'email'        => self::email((string) $stored),
            'link'         => self::link((string) $stored),
            'date'         => self::when((string) $stored, false),
            'datetime'     => self::when((string) $stored, true),
            'select'       => self::text((string) (($field['options'] ?? [])[$stored] ?? $stored)),
            // A TICK SAYS YES OR NOTHING. "No" under a label reads as a claim
            // the owner never made; an unticked box is the field not applying.
            'checkbox'     => $stored === '1' ? 'Yes' : '',
            'image'        => self::image((int) $stored),
            'file'         => self::file((int) $stored),
            'gallery'      => self::gallery($field, (string) $stored),
            'repeater'     => self::repeater($field, (string) $stored),
            'relationship' => self::entries((string) $stored),
            'taxonomy'     => self::terms((string) $stored),
            default        => self::textOrLink((string) $stored),
        };
    }

    /**
     * A NUMBER AS ITS FIELD SHOWS IT: its prefix before it and its suffix
     * after it, at its decimal places, in a list's column and on a page alike.
     * A price the shop reads (`Commerce\Product::pricePlaces()`) that names no
     * prefix or places of its own is money, as the shop prints it: $495.00.
     * One that is not a number prints as stored.
     *
     * @param array<string, mixed> $field
     */
    public static function number(array $field, string $stored): string
    {
        if (!is_numeric($stored)) {
            return self::text($stored);
        }
        $prefix = trim((string) ($field['prefix'] ?? ''));
        $suffix = trim((string) ($field['suffix'] ?? ''));
        $places = isset($field['decimals']) && is_numeric($field['decimals']) ? max(0, min(6, (int) $field['decimals'])) : null;
        $money  = \Cms\Commerce\Product::pricePlaces($field);
        if ($money !== null && $prefix === '' && $places === null) {
            $minor  = \Cms\Commerce\Money::parse($stored);
            $shown  = $minor !== null ? \Cms\Commerce\Money::format($minor) : $stored;
        } else {
            $places ??= $money;
            $shown  = $places === null ? $stored : number_format((float) $stored, $places, '.', ',');
            // A WORD BEFORE IT IS SPACED FROM IT (USD 5), a sign is not ($5).
            $shown  = $prefix === '' ? $shown : $prefix . (preg_match('/\p{L}$/u', $prefix) === 1 ? ' ' : '') . $shown;
        }
        // AND A WORD AFTER IT (12 kg), where a sign is not (50%).
        $shown .= $suffix === '' ? '' : (preg_match('/^\p{L}/u', $suffix) === 1 ? ' ' : '') . $suffix;

        return self::text($shown);
    }

    /**
     * A PHONE FIELD'S NUMBER AS A PHONE DIALS IT, '+12505550142', by the rule
     * Business details use (`Site\Business::dialable()`), from the business's
     * own country; '' when it cannot be dialled as written. A template that
     * draws its own link asks this, as `html()` does.
     */
    public static function dialable(string $typed): string
    {
        return \Cms\Site\Business::dialable(FieldRenderer::plain($typed), self::dialCountry());
    }

    /** The country a phone field's number is dialled from: Business details', else the shop's. */
    public static function dialCountry(): string
    {
        return (string) (\Cms\Site\Business::get()['place']['country'] ?? '');
    }

    /** A number as typed, as a link to call it; as text when it cannot be dialled as written. */
    private static function phone(string $stored): string
    {
        $tel = self::dialable($stored);

        return $tel !== '' ? '<a href="tel:' . htmlspecialchars($tel, ENT_QUOTES, 'UTF-8') . '">' . self::text($stored) . '</a>' : self::text($stored);
    }

    /** An address as a link to write to; as text when it is not one. */
    private static function email(string $stored): string
    {
        $plain = trim(FieldRenderer::plain($stored));
        if (filter_var($plain, FILTER_VALIDATE_EMAIL) === false) {
            return self::text($stored);
        }
        $e = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');

        return '<a href="mailto:' . $e . '">' . $e . '</a>';
    }

    /**
     * WHERE A LINK FIELD'S ADDRESS GOES: an http(s) address as it is, a path
     * on this site from the site's own address (`Url::public()`), or null
     * for anything else (`SEO\Redirects::isAllowedTarget()`). The editor's
     * Open and a page's link both ask this.
     */
    public static function href(string $address): ?string
    {
        if ($address === '' || !\Cms\SEO\Redirects::isAllowedTarget($address)) {
            return null;
        }

        return str_starts_with($address, '/') ? Url::public($address) : $address;
    }

    /** A link field's address as a link to it; as text when it is not one. */
    private static function link(string $stored): string
    {
        $plain = trim(FieldRenderer::plain($stored));
        $href  = self::href($plain);
        if ($href === null) {
            return self::text($stored);
        }

        return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($plain, ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /** A library file, as a link with its name, and its size beside it; nothing for none (`Media::file()`). */
    private static function file(int $id): string
    {
        $file = \Cms\Models\Media::file($id);
        if ($file === null) {
            return '';
        }

        return '<a href="' . htmlspecialchars($file['url'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($file['name'], ENT_QUOTES, 'UTF-8') . '</a>'
            . ' (' . htmlspecialchars($file['size_words'], ENT_QUOTES, 'UTF-8') . ')';
    }

    /**
     * A gallery field's pictures, drawn as a gallery is (`Shortcode::galleryHtml()`),
     * each with its caption, in its definition's layout and columns; nothing for none.
     *
     * @param array<string, mixed> $field
     */
    private static function gallery(array $field, string $stored): string
    {
        $items = FieldRenderer::galleryItems($stored);
        if ($items === []) {
            return '';
        }

        return \Cms\Helpers\Shortcode::galleryHtml($items, [
            'layout'   => ($field['layout'] ?? '') === 'masonry' ? 'masonry' : 'grid',
            'columns'  => max(2, min(6, (int) ($field['columns'] ?? 3) ?: 3)),
            'lightbox' => !empty($field['lightbox']),
        ], 'field-' . (string) ($field['key'] ?? ''));
    }

    /** The value as typed, escaped for the page once. */
    private static function text(string $stored): string
    {
        return htmlspecialchars(FieldRenderer::plain($stored), ENT_QUOTES, 'UTF-8');
    }

    /**
     * A DATE AS THE OWNER MEANT IT, in the owner's formats (Settings →
     * General), as every date on the site is printed.
     *
     * As typed (`Dates::asTyped()`), not as a stored moment (`Dates::short()`,
     * which reads UTC and moves it into the site's zone: right for a publish
     * time, wrong here). A field holds the owner's own local date, and moving
     * it would print 30 September for a 1 October event in Vancouver. What is
     * not a date is printed as it was typed.
     */
    private static function when(string $stored, bool $withTime): string
    {
        $plain = FieldRenderer::plain($stored);
        $day   = \Cms\Helpers\Dates::asTyped($plain, \Cms\Helpers\Dates::dateFormat());
        if ($day === '') {
            return self::text($stored);
        }

        return htmlspecialchars($withTime
            ? $day . ' · ' . \Cms\Helpers\Dates::asTyped($plain, \Cms\Helpers\Dates::timeFormat())
            : $day, ENT_QUOTES, 'UTF-8');
    }

    /** A web or mail address is a link; anything else is text. */
    private static function textOrLink(string $stored): string
    {
        $plain = FieldRenderer::plain($stored);
        if (preg_match('#^https?://\S+$#i', $plain) === 1) {
            return '<a href="' . htmlspecialchars($plain, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars((string) (parse_url($plain, PHP_URL_HOST) ?: $plain), ENT_QUOTES, 'UTF-8') . '</a>';
        }
        if (filter_var($plain, FILTER_VALIDATE_EMAIL) !== false) {
            $e = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
            return '<a href="mailto:' . $e . '">' . $e . '</a>';
        }

        return self::text($stored);
    }

    private static function image(int $id): string
    {
        $row = $id > 0 ? Media::find($id) : null;
        if ($row === null) {
            return '';
        }
        $w = (int) ($row['width'] ?? 0);
        $h = (int) ($row['height'] ?? 0);

        $set = \Cms\Media\Sizes::srcset($row);

        return '<img src="' . htmlspecialchars(Media::getUrl($id), ENT_QUOTES, 'UTF-8') . '"'
            . ($set !== '' ? ' srcset="' . htmlspecialchars($set, ENT_QUOTES, 'UTF-8') . '" sizes="(min-width: 860px) 860px, 100vw"' : '')
            . ' alt="' . htmlspecialchars((string) ($row['alt_text'] ?? ''), ENT_QUOTES, 'UTF-8') . '"'
            . ($w > 0 && $h > 0 ? ' width="' . $w . '" height="' . $h . '"' : '')
            . ' loading="lazy">';
    }

    /** Rows of sub-fields — a list, each row its sub-fields' values in order. */
    private static function repeater(array $field, string $stored): string
    {
        // JSON FIRST, then each value: decoding the JSON string itself would
        // turn a value's `&quot;` into a quote that ends the JSON string.
        $rows = json_decode($stored, true);
        if (!is_array($rows)) {
            return '';
        }
        $items = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ((array) ($field['sub_fields'] ?? []) as $sub) {
                $cell = self::html($sub, is_array($row) ? ($row[$sub['key']] ?? '') : '');
                if ($cell !== '') {
                    $cells[] = $cell;
                }
            }
            if ($cells !== []) {
                $items[] = '<li>' . implode(' — ', $cells) . '</li>';
            }
        }

        return $items === [] ? '' : '<ul>' . implode('', $items) . '</ul>';
    }

    /**
     * Linked entries, by title — only the ones a visitor can open: an Unlisted
     * one too, since linking it here was the writer's own choice, as a link
     * in its text would be (`Post::reachable()`).
     */
    private static function entries(string $stored): string
    {
        $links = [];
        foreach ((array) json_decode($stored, true) as $id) {
            $post = Post::find((int) $id);
            if ($post === null || !Post::reachable($post)) {
                continue;
            }
            $tp   = (string) Registry::publicSlug((string) $post['post_type']);
            $t    = htmlspecialchars((string) $post['title'], ENT_QUOTES, 'UTF-8');
            $links[] = $tp !== ''
                ? '<a href="' . htmlspecialchars(Url::entryLink($post, $tp), ENT_QUOTES, 'UTF-8') . '">' . $t . '</a>'   // the original, for one published elsewhere
                : $t;
        }

        return implode(', ', $links);
    }

    /** Terms, by name — linked to their archive where the taxonomy has one. */
    private static function terms(string $stored): string
    {
        $names = [];
        foreach ((array) json_decode($stored, true) as $id) {
            $term = Term::find((int) $id);
            if ($term === null) {
                continue;
            }
            $tax = TaxonomyRegistry::get((string) $term['taxonomy_key']);
            $tp  = (string) ($tax['public_slug'] ?? '');
            $n   = htmlspecialchars((string) $term['name'], ENT_QUOTES, 'UTF-8');
            $names[] = $tp !== ''
                ? '<a href="' . htmlspecialchars(Url::term($term, $tp), ENT_QUOTES, 'UTF-8') . '">' . $n . '</a>'
                : $n;
        }

        return implode(', ', $names);
    }
}
