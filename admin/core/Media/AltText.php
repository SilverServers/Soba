<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Helpers\Shortcode;
use Cms\Html\Sanitizer;
use Cms\Models\Gallery;
use Cms\Models\Media;
use Cms\Models\Option;

/**
 * ALT TEXT REQUIRED, AS A SETTING: Settings → General → Media, "Every picture
 * needs alt text" (`KEY`). Off, as an install starts, nothing here refuses
 * anything: alt text is asked for as it always was, and a blank one is kept
 * for a picture that is only decoration.
 *
 * On, a picture with no alt text is refused, in words, wherever a person adds
 * one or places one:
 *
 *  - uploaded to the library by the media API (`uploadProblem()`), or its alt
 *    text saved blank there;
 *  - placed by a save: in the text of an entry or a page (an `<img>` with no
 *    alt, or a `[gallery]` whose pictures have none, `htmlProblems()`), as its
 *    featured image, in a picture, gallery or rich-text field wherever a field
 *    group puts one (`FieldRenderer::validateField()`), as a product option's
 *    picture, in a gallery, or in a picture place (`pictureProblem()`,
 *    `picturesProblem()`).
 *
 * A picture is a library file whose type is `image/…`, and its alt text the
 * library's `alt_text`, or an `<img>`'s own `alt`, with more in it than
 * spaces. A picture shown with other words is left alone: a logo is read as
 * the Site title, and a sharing image is not on the page. A file a visitor
 * sends with a form, and what an import brings, arrive as they are, and a
 * save that places one is refused until it has its words.
 *
 * The admin asks before it is refused: `partials/head.php` says the setting
 * is on (`alt-required`), and the editor, the media picker and every upload
 * ask for the words first (`CMS.describe()`, upload.js).
 */
final class AltText
{
    /** The option: '1' when every picture needs its alt text. */
    public const KEY = 'media_alt_required';

    /** The refusal of a picture that arrives in the library with none. */
    public const NEEDED = 'This picture needs its alt text: the site asks for it on every picture.';

    public static function required(): bool
    {
        return Option::get(self::KEY, '0') === '1';
    }

    /** A library file's name as the library shows it: its title, else its file's name. */
    public static function nameOf(array $file): string
    {
        $title = trim((string) ($file['original_name'] ?? ''));

        return $title !== '' ? $title : (string) ($file['filename'] ?? '');
    }

    /** Is this library row a picture with no alt text? */
    public static function lacks(?array $file): bool
    {
        return $file !== null
            && str_starts_with((string) ($file['mime_type'] ?? ''), 'image/')
            && trim((string) ($file['alt_text'] ?? '')) === '';
    }

    /**
     * The library's pictures among these ids with no alt text, by name, each
     * once and in order. Empty while the setting is off.
     *
     * @param  list<int|string> $ids
     * @return list<string>
     */
    public static function undescribed(array $ids): array
    {
        if (!self::required()) {
            return [];
        }
        $out = [];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            $file = $id > 0 ? Media::find($id) : null;
            if (self::lacks($file)) {
                $out[] = self::nameOf((array) $file);
            }
        }

        return $out;
    }

    /**
     * A FILE ARRIVING IN THE LIBRARY, by the media API: refused when it is a
     * picture, by its bytes, and no alt text came with it. Null when it may
     * come in, and always while the setting is off.
     */
    public static function uploadProblem(string $path, mixed $alt): ?string
    {
        if (!self::required() || (is_string($alt) && trim($alt) !== '')) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo !== false && is_file($path) ? (string) finfo_file($finfo, $path) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }

        return str_starts_with($mime, 'image/') ? self::NEEDED : null;
    }

    /**
     * WHAT A PIECE OF THE SITE'S HTML SHOWS WITHOUT WORDS, read as it will be
     * kept (`Sanitizer::clean()`): each `<img>` whose alt is missing or only
     * spaces, by its file's name, and each `[gallery]` whose pictures have
     * none, by the gallery's title, with theirs. Nothing while the setting is off.
     *
     * @return array{pictures: list<string>, galleries: array<string, list<string>>}
     */
    public static function inHtml(string $html): array
    {
        $found = ['pictures' => [], 'galleries' => []];
        if (!self::required() || trim($html) === '') {
            return $found;
        }
        $clean = Sanitizer::clean($html);

        if (stripos($clean, '<img') !== false) {
            $doc      = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $doc->loadHTML('<?xml encoding="UTF-8"?><div>' . $clean . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            foreach ($doc->getElementsByTagName('img') as $img) {
                if (trim($img->getAttribute('alt')) === '') {
                    $found['pictures'][] = self::nameAt($img->getAttribute('src'));
                }
            }
        }

        if (preg_match_all(Shortcode::GALLERY, $clean, $tags) > 0) {
            foreach (array_values(array_unique(array_map('intval', $tags[1]))) as $galleryId) {
                $gallery = Gallery::find($galleryId);
                if ($gallery === null) {
                    continue;
                }
                $names = [];
                foreach (Gallery::getItems($galleryId) as $item) {
                    if (self::lacks($item)) {
                        $names[] = self::nameOf($item);
                    }
                }
                if ($names !== []) {
                    $found['galleries'][(string) $gallery['title']] = $names;
                }
            }
        }

        return $found;
    }

    /**
     * IN WORDS, what a piece of HTML shows without alt text: `$where` names
     * it ("the text", or a rich-text field's label). One sentence for its
     * pictures, and one for each gallery in it with pictures that have none.
     *
     * @return list<string>
     */
    public static function htmlProblems(string $html, string $where): array
    {
        $found = self::inHtml($html);
        $out   = [];
        $count = count($found['pictures']);
        if ($count === 1) {
            $out[] = 'A picture in ' . $where . ' has no alt text: ' . $found['pictures'][0] . '. Click it, press Edit and fill in Description.';
        } elseif ($count > 1) {
            $out[] = $count . ' pictures in ' . $where . ' have no alt text: ' . self::listed($found['pictures']) . '. Click each, press Edit and fill in Description.';
        }
        foreach ($found['galleries'] as $title => $names) {
            $out[] = 'The gallery “' . $title . '”, in ' . $where . ', has ' . (count($names) === 1 ? 'a picture' : 'pictures')
                . ' with no alt text: ' . self::listed($names) . '. Write it under Files and media → Library.';
        }

        return $out;
    }

    /**
     * IN WORDS, one picture placed by its id with no alt text: `$what` names
     * the place ("The featured image", a field's label). Null when it has
     * some, when it is no picture, and while the setting is off.
     */
    public static function pictureProblem(int $id, string $what): ?string
    {
        $names = $id > 0 ? self::undescribed([$id]) : [];

        return $names === [] ? null
            : $what . ', ' . $names[0] . ', has no alt text. Press Replace and choose it again: you will be asked for it.';
    }

    /**
     * IN WORDS, several pictures placed by their ids, a gallery's: `$what`
     * names the place, or is '' on the gallery's own screen. Null when every
     * one has its alt text, and while the setting is off.
     *
     * @param list<int|string> $ids
     */
    public static function picturesProblem(array $ids, string $what): ?string
    {
        $names = self::undescribed($ids);
        if ($names === []) {
            return null;
        }
        $said = count($names) === 1
            ? $names[0] . ' has no alt text.'
            : self::listed($names) . ' have no alt text.';

        return ($what !== '' ? $what . ': ' : '') . $said . ' Write it under Files and media → Library.';
    }

    /** "a.jpg", "a.jpg and b.jpg", "a.jpg, b.jpg and c.jpg". */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
    }

    /** The name of the picture at an `<img>`'s address: the library's, else its file's. */
    private static function nameAt(string $src): string
    {
        $id   = $src !== '' ? Media::idAt($src) : null;
        $file = $id !== null ? Media::find($id) : null;
        if ($file !== null) {
            return self::nameOf($file);
        }
        $base = basename(rawurldecode((string) (parse_url($src, PHP_URL_PATH) ?? '')));

        return $base !== '' ? $base : 'a picture with no address';
    }
}
