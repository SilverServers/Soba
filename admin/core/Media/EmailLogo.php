<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Models\Media;

/**
 * A LOGO AS A PICTURE EVERY MAIL PROGRAM SHOWS. A mail program is not a
 * browser: some show no WebP and most show no SVG, and the library keeps a
 * new picture as WebP wherever the server can write one (`Optimizer`). So a
 * logo that heads an email (`Mail\Layout`) goes out as a PNG made of it,
 * never as the library's own file unless that file is one they all show.
 *
 * The PNG is the logo at the size an email shows it, 40px high and 240px wide
 * at most, twice over for a sharp screen, and never larger than the picture
 * itself. It is kept in a folder of its own inside uploads/, where no upload
 * is ever stored, so no file a person uploads can take a made PNG's place,
 * under a name that says which picture, which state of its file and the size
 * it is shown at:
 *
 *   uploads/email-logo/<id>-<state>-<width>x<height>.png
 *
 * `<state>` comes from the file's name, size and time, so a Replace, a
 * rename or a restored version asks for a new PNG, made the first time it is
 * wanted, and the one before it is deleted then. `forget()` deletes it with
 * the picture, or when the picture is made private or is no longer a logo,
 * and the folder with its last PNG.
 *
 * WITHOUT IMAGICK nothing can be made: a JPEG, a PNG or a GIF goes out as it
 * is, which every mail program shows, and a WebP or an SVG gives none.
 *
 * AN SVG IS DRAWN ONLY BY LIBRSVG, and only when it names nothing outside
 * itself (`selfContained()`). ImageMagick's own SVG renderer, which draws
 * where librsvg is absent, opens a file an SVG names by its path; librsvg,
 * handed the SVG as bytes, opens none.
 */
final class EmailLogo
{
    /** The size an email shows its logo at, at most. */
    public const HEIGHT = 40;
    public const WIDTH  = 240;

    /** Where the PNGs are kept, after the site's own address. */
    private const ADDRESS = '/uploads/email-logo';

    /** What every mail program shows. */
    private const SHOWN_BY_ALL = ['image/png', 'image/jpeg', 'image/gif'];

    /** Past this many pixels a picture is not read to make a logo of: more than any picture the library keeps as WebP has. */
    private const MOST_PIXELS = 48_000_000;

    /** Past this many bytes an SVG is not read. */
    private const MOST_SVG_BYTES = 1_048_576;

    /** @var array<string, array{address: string, width: int, height: int}|null> what was found this request, by picture and state */
    private static array $found = [];

    /**
     * The picture an email shows for a public image of the library: its
     * address after the site's own and the size it is shown at, or null when
     * there is none every mail program shows.
     *
     * @param array<string, mixed> $attachment `Media::find()`'s row
     * @return array{address: string, width: int, height: int}|null
     */
    public static function of(array $attachment): ?array
    {
        $id   = (int) ($attachment['id'] ?? 0);
        $mime = (string) ($attachment['mime_type'] ?? '');
        if ($id <= 0 || ($attachment['visibility'] ?? 'public') !== 'public' || !str_starts_with($mime, 'image/')) {
            return null;
        }
        // A script that sends mail may not have said where the public folder
        // is: it is beside admin/ unless something says otherwise.
        if (!defined('PUBLIC_PATH')) {
            if (!defined('ROOT_PATH')) {
                return null;
            }
            define('PUBLIC_PATH', dirname(ROOT_PATH) . '/www');
        }
        $path = Media::getFilePath($attachment);
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            return null;
        }
        $state = substr(sha1((string) $attachment['filename'] . '|' . $size . '|' . (int) @filemtime($path)), 0, 12);
        $key   = $id . '-' . $state;
        if (array_key_exists($key, self::$found)) {
            return self::$found[$key];
        }

        foreach (glob(self::dir() . '/' . $id . '-' . $state . '-*.png') ?: [] as $kept) {
            if (preg_match('/-(\d+)x(\d+)\.png$/', $kept, $m) === 1 && (int) @filesize($kept) > 0) {
                return self::$found[$key] = ['address' => self::ADDRESS . '/' . basename($kept), 'width' => (int) $m[1], 'height' => (int) $m[2]];
            }
        }

        // Another state's PNG is of a file that is no longer this picture's.
        self::forget($attachment);
        $made = self::make($path, $mime);
        if ($made !== null) {
            // Written beside its place and moved into it whole, so a write
            // that stops half way leaves no file an email would be given.
            // A PUBLIC PICTURE, WHOEVER MADE IT: a scheduled run may write
            // with a mask that leaves the web server unable to read, so the
            // folder and the PNG are given the modes a public file has.
            $file = $id . '-' . $state . '-' . $made['width'] . 'x' . $made['height'] . '.png';
            $part = self::dir() . '/' . $file . '.' . bin2hex(random_bytes(4)) . '.part';
            if (!is_dir(self::dir()) && @mkdir(self::dir(), 0755, true)) {
                @chmod(self::dir(), 0755);
            }
            if (is_dir(self::dir())
                && @file_put_contents($part, $made['bytes']) === strlen($made['bytes'])
                && @chmod($part, 0644)
                && @rename($part, self::dir() . '/' . $file)) {
                return self::$found[$key] = ['address' => self::ADDRESS . '/' . $file, 'width' => $made['width'], 'height' => $made['height']];
            }
            @unlink($part);
            error_log('CMS mail: the logo\'s PNG could not be written to uploads/email-logo/.');
        }

        // No PNG: the file itself, where it is one every mail program shows.
        $w = (int) ($attachment['width'] ?? 0);
        $h = (int) ($attachment['height'] ?? 0);
        if (in_array($mime, self::SHOWN_BY_ALL, true) && $w > 0 && $h > 0) {
            [$dw, $dh] = self::shown($w, $h, false);

            return self::$found[$key] = ['address' => Media::address($attachment), 'width' => $dw, 'height' => $dh];
        }

        return self::$found[$key] = null;
    }

    /**
     * Delete the PNG kept for a picture, whatever state of its file it was
     * made from.
     *
     * @param array<string, mixed> $attachment
     */
    public static function forget(array $attachment): void
    {
        $id = (int) ($attachment['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        foreach (glob(self::dir() . '/' . $id . '-*') ?: [] as $file) {
            if (preg_match('/^' . $id . '-[0-9a-f]{12}-\d+x\d+\.png(?:\.[0-9a-f]{8}\.part)?$/', basename($file)) === 1) {
                @unlink($file);
            }
        }
        // The folder goes with its last PNG: this removes it only when empty.
        @rmdir(self::dir());
        foreach (array_keys(self::$found) as $key) {
            if (str_starts_with($key, $id . '-')) {
                unset(self::$found[$key]);
            }
        }
    }

    /**
     * The size a picture is shown at in an email: inside 240 by 40, its shape
     * kept. A drawing is made larger to fill that; a photograph or a scan is
     * never shown larger than it is.
     *
     * @return array{0: int, 1: int}
     */
    public static function shown(int $width, int $height, bool $drawing): array
    {
        $scale = min(self::WIDTH / $width, self::HEIGHT / $height);
        if (!$drawing) {
            $scale = min(1.0, $scale);
        }

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /**
     * WHETHER AN SVG NAMES NOTHING OUTSIDE ITSELF, so drawing it opens no
     * other file and no address. It is UTF-8; it declares no entity and no
     * document type but the standard one, which is taken out (`$svg` comes
     * back without it); it has no character written as a number, which could
     * spell any of the rest unseen; every link in it is to one of its own
     * parts (`#name`) or a picture written into it (`data:image/png`, JPEG or
     * GIF); and it has no stylesheet of its own to fetch, script, or page set
     * inside it.
     */
    public static function selfContained(string &$svg): bool
    {
        if (strlen($svg) > self::MOST_SVG_BYTES || !mb_check_encoding($svg, 'UTF-8') || str_contains($svg, "\0")) {
            return false;
        }
        if (preg_match('/<\?xml[^>]*\bencoding\s*=\s*["\']([^"\']*)["\']/i', $svg, $m) === 1
            && !in_array(strtolower($m[1]), ['utf-8', 'us-ascii'], true)) {
            return false;
        }
        $bare = preg_replace('/<!DOCTYPE\s+svg(?:\s+PUBLIC\s+"[^"\[\]<>]*"\s+"[^"\[\]<>]*")?\s*>/i', '', $svg, 1);
        if (!is_string($bare)) {
            return false;
        }
        if (preg_match('/<!(?:DOCTYPE|ENTITY|ELEMENT|ATTLIST|NOTATION)|<\?xml-stylesheet|<\s*(?:script|foreignObject|iframe|embed|object)\b|\bxi:|XInclude|@import|\\\\|&#/i', $bare) === 1) {
            return false;
        }
        if (preg_match_all('/&([^;\s]*);?/', $bare, $refs) > 0 && array_diff($refs[1], ['amp', 'lt', 'gt', 'quot', 'apos']) !== []) {
            return false;
        }
        if (preg_match('/\bsrc\s*=/i', $bare) === 1) {
            return false;
        }
        preg_match_all('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $bare, $links, PREG_SET_ORDER);
        if (count($links) !== preg_match_all('/\bhref\s*=/i', $bare)) {
            return false;
        }
        foreach ($links as $link) {
            $to = trim(($link[1] ?? '') !== '' ? $link[1] : ($link[2] ?? ''));
            if (preg_match('/^#[\w.:-]+$/', $to) !== 1 && preg_match('#^data:image/(?:png|jpeg|gif);base64,[A-Za-z0-9+/=\s]+$#', $to) !== 1) {
                return false;
            }
        }
        preg_match_all('/url\s*\(\s*["\']?\s*([^)"\']*)/i', $bare, $urls);
        foreach ($urls[1] as $to) {
            if (preg_match('/^#[\w.:-]+$/', trim($to)) !== 1) {
                return false;
            }
        }
        $svg = $bare;

        return true;
    }

    /**
     * The PNG of the picture at `$path`, with the size it is shown at, or
     * null when this server cannot make one.
     *
     * @return array{bytes: string, width: int, height: int}|null
     */
    private static function make(string $path, string $mime): ?array
    {
        if (!extension_loaded('imagick') || \Imagick::queryFormats('PNG') === []) {
            return null;
        }
        $bytes = (string) @file_get_contents($path);
        if ($bytes === '') {
            return null;
        }
        try {
            return $mime === 'image/svg+xml' ? self::drawn($bytes) : self::scaled($bytes);
        } catch (\Throwable $e) {
            error_log('CMS mail: no PNG of the logo for emails — ' . $e->getMessage());

            return null;
        }
    }

    /**
     * A photograph or a scan, scaled down.
     *
     * @return array{bytes: string, width: int, height: int}|null
     */
    private static function scaled(string $bytes): ?array
    {
        $im = new \Imagick();
        $im->pingImageBlob($bytes);
        $pixels = $im->getImageWidth() * $im->getImageHeight();
        $im->clear();
        if ($pixels <= 0 || $pixels > self::MOST_PIXELS) {
            return null;
        }
        $im = new \Imagick();
        $im->readImageBlob($bytes);
        if ($im->getNumberImages() > 1) {   // an animation: its first picture
            $im->setIteratorIndex(0);
            $first = $im->getImage();
            $im->clear();
            $im = $first;
        }
        if ($im->getImageColorspace() === \Imagick::COLORSPACE_CMYK) {
            $im->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
        }
        $w = $im->getImageWidth();
        $h = $im->getImageHeight();
        [$dw, $dh] = self::shown($w, $h, false);

        return self::png($im, min($w, $dw * 2), min($h, $dh * 2), $dw, $dh);
    }

    /**
     * An SVG, drawn at twice the size it is shown at.
     *
     * @return array{bytes: string, width: int, height: int}|null
     */
    private static function drawn(string $bytes): ?array
    {
        if (\Imagick::queryFormats('RSVG') === [] || !self::selfContained($bytes)) {
            return null;
        }
        $clear = new \ImagickPixel('transparent');
        $im    = new \Imagick();
        $im->setBackgroundColor($clear);
        $im->setFormat('svg');
        $im->pingImageBlob($bytes);
        $w = $im->getImageWidth();
        $h = $im->getImageHeight();
        $im->clear();
        if ($w <= 0 || $h <= 0 || $w * $h > self::MOST_PIXELS) {
            return null;
        }
        [$dw, $dh] = self::shown($w, $h, true);
        // Drawn at 96 dots to the inch it is its own size: more of them makes it that much larger.
        $dots = max(12.0, min(2400.0, 96 * ($dw * 2) / $w));
        $im   = new \Imagick();
        $im->setBackgroundColor($clear);
        $im->setResolution($dots, $dots);
        $im->setFormat('svg');
        $im->readImageBlob($bytes);

        return self::png($im, $dw * 2, $dh * 2, $dw, $dh);
    }

    /** @return array{bytes: string, width: int, height: int}|null */
    private static function png(\Imagick $im, int $w, int $h, int $shownW, int $shownH): ?array
    {
        if ($im->getImageWidth() !== $w || $im->getImageHeight() !== $h) {
            $im->resizeImage(max(1, $w), max(1, $h), \Imagick::FILTER_LANCZOS, 1);
        }
        $im->stripImage();
        // Both: a picture read as an SVG is written as one again unless the
        // format it was read in is changed with the picture's own.
        $im->setFormat('png');
        $im->setImageFormat('png');
        $out = $im->getImageBlob();
        $im->clear();

        return is_string($out) && str_starts_with($out, "\x89PNG\r\n\x1a\n") ? ['bytes' => $out, 'width' => $shownW, 'height' => $shownH] : null;
    }

    private static function dir(): string
    {
        return PUBLIC_PATH . self::ADDRESS;
    }
}
