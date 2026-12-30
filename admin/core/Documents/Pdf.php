<?php

declare(strict_types=1);

namespace Cms\Documents;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A PDF WRITTEN HERE, WITH NO LIBRARY, for the documents a customer signs: a
 * rental agreement, a waiver. Each is emailed to the customer and kept
 * privately as the record of what was agreed, so it has to open in any PDF
 * viewer, years from now, and say exactly what the customer saw.
 *
 * A document is written top to bottom: heading(), subheading(), paragraph(),
 * fields() for rows of a label and its value, image() for a picture such as
 * the customer's drawn signature, rule() for a line across the page, and then
 * output() for the file. Pages are US Letter with 54 pt margins and break by
 * themselves. Every page's footer carries the document's title and "Page n of
 * m", so a page that goes astray still says where it belongs and a missing one
 * shows.
 *
 * ── WHAT IT CAN PRINT ───────────────────────────────────────────────────────
 * Text is set in Helvetica and Helvetica-Bold, two of the standard fonts every
 * PDF viewer carries, so the file names them and holds no font. Lines are
 * wrapped by those fonts' own character widths (the two tables below), which
 * the file also states, so a viewer that draws them with a lookalike keeps
 * every line where it was set. These fonts reach the letters of Windows-1252:
 * English, French, Spanish, German and the other Western European languages,
 * with curly quotes, dashes, the euro sign, the ellipsis and the bullet.
 *
 * A character outside it, in another script or an emoji, prints as its Unicode
 * number in brackets, [U+2192] for an arrow, so nothing is lost and nothing
 * passes for something else: missing() names such characters before a document
 * is written, and lossy() says that one was. A value drawn as a picture where
 * its text was typed, a name in Chinese by the browser it was typed in, prints
 * as that picture (draws()), with its text behind it for a reader and for a
 * search. Printing another script itself needs a font embedded in the file,
 * and the only fonts the CMS ships are WOFF2, which PHP cannot unpack without
 * the Brotli extension. A
 * space or hyphen with a twin inside Windows-1252 prints as the twin (the
 * narrow no-break space French puts before a colon is a no-break space), and
 * characters that print as nothing, a soft hyphen or a zero-width space, are
 * left out.
 *
 * Nothing is added to the words. A word too long for a line, such as a long
 * address, is broken where it meets the margin, with no hyphen, and every line
 * is real text, so the document can be searched and quoted.
 *
 * ── PICTURES ────────────────────────────────────────────────────────────────
 * A picture is decoded with GD and kept at its own pixels, compressed, with
 * its transparency as a soft mask: a signature drawn on a transparent canvas
 * prints as the stroke alone. Soft masks are why the file is PDF 1.4.
 */
final class Pdf
{
    /** US Letter in points (72 to the inch), and the margin on every side. */
    private const PAGE_WIDTH  = 612.0;
    private const PAGE_HEIGHT = 792.0;
    private const MARGIN      = 54.0;

    /** The top of the text on every page, and the width of a line. */
    private const TOP  = self::PAGE_HEIGHT - self::MARGIN;
    private const LINE = self::PAGE_WIDTH - 2 * self::MARGIN;

    /** Type sizes and the line spacing that goes with each, in points. */
    private const BODY            = 10.5;
    private const BODY_LEADING    = 14.0;
    private const HEADING         = 16.0;
    private const HEADING_LEADING = 20.0;
    private const SUB             = 12.0;
    private const SUB_LEADING     = 15.0;
    private const CAPTION         = 9.0;
    private const CAPTION_LEADING = 12.0;
    private const FOOTER          = 8.0;

    /** Space after a paragraph, between two field rows and between a field's two columns. */
    private const PARAGRAPH_GAP = 6.0;
    private const ROW_GAP       = 3.0;
    private const COLUMN_GAP    = 14.0;

    /** Where the footer's line stands, inside the bottom margin. */
    private const FOOTER_BASELINE = 30.0;

    /**
     * The largest picture decoded, in pixels. A signature canvas is a few
     * hundred thousand; this stops a hostile upload from taking the server's
     * memory.
     */
    private const MAX_PIXELS = 4_000_000;

    /**
     * A drawn line of text (`draws()`): `signature.js` draws it 68 pixels tall,
     * at four pixels to the point, its letters standing on the 48th.
     */
    private const DRAWN_SCALE    = 0.25;
    private const DRAWN_BASELINE = 48;

    /** What stands for a typed value that could be neither printed nor drawn. */
    public const KEPT = 'Kept as typed with the signing record';

    /**
     * Helvetica's advance widths, in thousandths of the type size, for the
     * Windows-1252 bytes 32 to 255, from the font's published metrics. The six
     * bytes Windows-1252 leaves unused (127, 129, 141, 143, 144, 157) draw a
     * bullet in some viewers and are never written here; they hold its width.
     */
    private const HELVETICA = [32 =>
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 350,
        556, 350, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350,
        350, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 350, 500, 667,
        278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
    ];

    /** Helvetica-Bold's advance widths, the same way. */
    private const HELVETICA_BOLD = [32 =>
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 350,
        556, 350, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350,
        350, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 350, 500, 667,
        278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
        611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
    ];

    /**
     * The letters and signs Windows-1252 keeps between bytes 128 and 159, by
     * code point. Bytes 160 to 255 are the code points of the same number.
     */
    private const CP1252 = [
        0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86,
        0x2021 => 0x87, 0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C,
        0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95,
        0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B,
        0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F,
    ];

    /**
     * Spaces and hyphens outside Windows-1252, by the byte of their twin in it:
     * the no-break ones (figure space, narrow no-break space) as a no-break
     * space, the other widths of space as a space, and the hyphens and the
     * minus sign as a hyphen.
     */
    private const TWINS = [
        0x2000 => 0x20, 0x2001 => 0x20, 0x2002 => 0x20, 0x2003 => 0x20, 0x2004 => 0x20, 0x2005 => 0x20,
        0x2006 => 0x20, 0x2007 => 0xA0, 0x2008 => 0x20, 0x2009 => 0x20, 0x200A => 0x20, 0x202F => 0xA0,
        0x2010 => 0x2D, 0x2011 => 0x2D, 0x2212 => 0x2D,
    ];

    /**
     * Characters that print as nothing: soft hyphen, zero-width space and
     * joiners, the marks of a direction, word joiner, the two that choose a
     * sign's look (text or emoji), byte order mark.
     */
    private const INVISIBLE = [0x00AD => true, 0x200B => true, 0x200C => true, 0x200D => true, 0x200E => true, 0x200F => true, 0x2060 => true,
        0xFE0E => true, 0xFE0F => true, 0xFEFF => true];

    /** @var list<list<string>> each page's drawing, in order */
    private array $pages = [];

    /** @var list<array{width: int, height: int, rgb: string, alpha: ?string}> each picture's pixels, and its opacity when it has transparency */
    private array $images = [];

    /** @var array<int, list<int>> the pictures each page draws (numbered from 1), by page */
    private array $drawn = [];

    /** The top of the space left on the current page, in points from the bottom edge. */
    private float $y = self::TOP;

    private bool $lossy = false;

    /** @var array<string, string|null> values given as pictures, by their text; null for one with none (`draws()`) */
    private array $drawnValues = [];

    /** The title as the footer prints it. */
    private string $footerTitle;

    private DateTimeImmutable $created;

    /**
     * $title and $author go in the file's document information, and the title
     * in every footer as well. $creator is what made the file, shown in a
     * viewer's document properties: the site's own name (the Site title),
     * never the product's, since the file reaches a customer. $created is the
     * moment the document records, now when not given.
     */
    public function __construct(
        private readonly string $title = '',
        private readonly string $author = '',
        private readonly string $creator = '',
        ?DateTimeInterface $created = null,
    ) {
        $this->created     = $created !== null ? DateTimeImmutable::createFromInterface($created) : new DateTimeImmutable();
        $this->footerTitle = str_replace("\n", ' ', $this->encode($title));
    }

    /** Whether every character of a text can be printed. */
    public static function prints(string $text): bool
    {
        return self::missing($text) === [];
    }

    /**
     * The characters of a text that cannot be printed, each once, in the order
     * they come.
     *
     * @return list<string>
     */
    public static function missing(string $text): array
    {
        $missing = [];
        self::bytes($text, $missing);

        return array_map(static fn (int $cp): string => mb_chr($cp, 'UTF-8') ?: "\u{FFFD}", array_keys($missing));
    }

    /**
     * Values to print as pictures wherever they are a field's whole value or a
     * mark's initials: text => PNG bytes, a line of text as `signature.js`
     * draws one. Null for one there is no picture of: `KEPT` stands for it.
     *
     * @param array<string|int, string|null> $pictures
     */
    public function draws(array $pictures): self
    {
        foreach ($pictures as $text => $png) {
            if (!self::prints((string) $text)) {
                $this->drawnValues[trim((string) $text)] = $png;
            }
        }

        return $this;
    }

    /** A title, in bold at 16 pt, kept on a page with the first lines of what follows. */
    public function heading(string $text): self
    {
        return $this->headingLines($text, self::HEADING, self::HEADING_LEADING, 6.0, 8.0);
    }

    /** A part's title, in bold at 12 pt, kept on a page with the first lines of what follows. */
    public function subheading(string $text): self
    {
        return $this->headingLines($text, self::SUB, self::SUB_LEADING, 10.0, 4.0);
    }

    /**
     * Text at 10.5 pt, wrapped to the line. A blank line in it starts a new
     * paragraph; a single line break is kept as one.
     */
    public function paragraph(string $text): self
    {
        foreach (preg_split('/\n(?: *\n)+/', $this->encode($text)) ?: [] as $part) {
            $part = trim($part, "\n");
            if (trim($part) === '') {
                continue;
            }
            $this->lines($this->wrap($part, false, self::BODY, self::LINE), false, self::BODY, self::BODY_LEADING);
            $this->gap(self::PARAGRAPH_GAP);
        }

        return $this;
    }

    /**
     * Rows of a label in bold and its value beside it, each wrapped in its own
     * column: the record of a signing (the document's version, the rental
     * number, what it covers, the typed name, the date and time, the IP
     * address). The labels' column is as wide as the widest label, up to two
     * fifths of the line, and a longer label wraps inside it. A row that fits
     * on a page is kept on one.
     *
     * @param array<string|int, string|int|float|null> $pairs label => value
     */
    public function fields(array $pairs): self
    {
        $rows   = [];
        $widest = 0.0;
        foreach ($pairs as $label => $value) {
            $label  = $this->encode((string) $label);
            $typed  = trim((string) $value);
            $known  = array_key_exists($typed, $this->drawnValues);
            $png    = $this->drawnValues[$typed] ?? null;
            $rows[] = [$label, $png !== null ? '' : $this->encode($known ? self::KEPT : (string) $value), $png !== null ? $typed : null];
            foreach (explode("\n", $label) as $part) {
                $widest = max($widest, self::width($part, true, self::BODY));
            }
        }
        if ($rows === []) {
            return $this;
        }
        $labelWidth = min($widest, self::LINE * 0.4);
        $valueX     = self::MARGIN + $labelWidth + self::COLUMN_GAP;
        $valueWidth = self::LINE - $labelWidth - self::COLUMN_GAP;

        foreach ($rows as [$label, $value, $drawn]) {
            $left  = $this->wrap($label, true, self::BODY, $labelWidth);
            $right = $this->wrap($value, false, self::BODY, $valueWidth);
            $count = max(count($left), count($right));
            $this->room(min($count * self::BODY_LEADING, self::TOP - self::MARGIN));
            for ($i = 0; $i < $count; $i++) {
                $this->room(self::BODY_LEADING);
                $baseline = $this->baseline(self::BODY, self::BODY_LEADING);
                $this->draw(self::text($left[$i] ?? '', true, self::BODY, self::MARGIN, $baseline));
                if ($drawn !== null && $i === 0) {
                    // BESIDE ITS LABEL'S FIRST LINE, and after it for a reader.
                    $this->drawnText($drawn, $valueX, $baseline, $valueWidth);
                } else {
                    $this->draw(self::text($right[$i] ?? '', false, self::BODY, $valueX, $baseline));
                }
                $this->y -= self::BODY_LEADING;
            }
            $this->gap(self::ROW_GAP);
        }
        $this->gap(self::PARAGRAPH_GAP - self::ROW_GAP);

        return $this;
    }

    /**
     * A picture, such as the customer's signature drawn on a canvas, $widthPt
     * points wide (a line's width at most) and as tall as its own shape makes
     * it, at the left margin, with a caption under it. It moves to the next
     * page when it does not fit on this one, and is made smaller when it would
     * not fit on any. Any picture GD reads will do, PNG first among them, and
     * its transparency is kept.
     *
     * @throws InvalidArgumentException when the bytes are not a picture GD reads, or one too large to decode
     */
    public function image(string $pngBytes, float $widthPt, string $caption = ''): self
    {
        [$name, $w, $h] = $this->picture($pngBytes);

        $lines  = trim($caption) === '' ? [] : $this->wrap($this->encode($caption), false, self::CAPTION, self::LINE);
        $under  = $lines === [] ? 0.0 : 4.0 + count($lines) * self::CAPTION_LEADING;
        $width  = min(max($widthPt, 1.0), self::LINE);
        $height = $width * $h / $w;
        $most   = max(self::TOP - self::MARGIN - $under, 72.0);
        if ($height > $most) {
            $width  *= $most / $height;
            $height  = $most;
        }
        $this->room($height + $under);
        $this->draw('q ' . self::num($width) . ' 0 0 ' . self::num($height) . ' ' . self::num(self::MARGIN) . ' '
            . self::num($this->y - $height) . ' cm ' . $name . ' Do Q');
        $this->drawn[count($this->pages) - 1][] = count($this->images);
        $this->y -= $height;
        if ($lines !== []) {
            $this->y -= 4.0;
            $this->lines($lines, false, self::CAPTION, self::CAPTION_LEADING);
        }
        $this->gap(self::PARAGRAPH_GAP);

        return $this;
    }

    /**
     * A drawn line of text at ($x, $baseline) on the current page, no wider
     * than $most, with the text itself behind it: what a reader says and a
     * search finds.
     */
    private function drawnText(string $text, float $x, float $baseline, float $most, bool $centred = false): void
    {
        [$name, $w, $h] = $this->picture((string) $this->drawnValues[$text]);
        $scale = min(self::DRAWN_SCALE, $most / $w);
        $width = $w * $scale;
        $x    += $centred ? ($most - $width) / 2 : 0.0;
        $this->draw('/Span << /ActualText ' . self::textString($text) . ' >> BDC q ' . self::num($width) . ' 0 0 ' . self::num($h * $scale) . ' ' . self::num($x) . ' '
            . self::num($baseline - ($h - self::DRAWN_BASELINE) * $scale) . ' cm ' . $name . ' Do Q EMC');
        $this->drawn[count($this->pages) - 1][] = count($this->images);
    }

    /**
     * A picture's pixels taken into the file: the name it is drawn by, and its
     * size in pixels.
     *
     * @return array{0: string, 1: int, 2: int}
     * @throws InvalidArgumentException when the bytes are not a picture GD reads, or one too large to decode
     */
    private function picture(string $pngBytes): array
    {
        if ($pngBytes === '') {
            throw new InvalidArgumentException('The picture could not be read.');
        }
        $size = @getimagesizefromstring($pngBytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException('The picture could not be read.');
        }
        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException('The picture is too large: it may have ' . number_format(self::MAX_PIXELS) . ' pixels at most.');
        }
        $im = @imagecreatefromstring($pngBytes);
        if ($im === false) {
            throw new InvalidArgumentException('The picture could not be read.');
        }
        if (!imageistruecolor($im)) {
            imagepalettetotruecolor($im);
        }
        $w = imagesx($im);
        $h = imagesy($im);

        // GD holds transparency in 7 bits, 0 opaque to 127 clear; a soft mask
        // holds opacity in 8, 0 clear to 255 opaque.
        $opacity = [];
        for ($a = 0; $a <= 127; $a++) {
            $opacity[$a] = chr((int) round((127 - $a) * 255 / 127));
        }
        $rgb   = '';
        $alpha = '';
        $clear = false;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c      = imagecolorat($im, $x, $y);
                $a      = ($c >> 24) & 0x7F;
                $rgb   .= chr(($c >> 16) & 0xFF) . chr(($c >> 8) & 0xFF) . chr($c & 0xFF);
                $alpha .= $opacity[$a];
                $clear  = $clear || $a !== 0;
            }
        }
        unset($im);

        // A picture with no transparency in it needs no mask.
        $this->images[] = ['width' => $w, 'height' => $h, 'rgb' => $rgb, 'alpha' => $clear ? $alpha : null];

        return ['/Im' . count($this->images), $w, $h];
    }

    /** A thin line across the page. */
    public function rule(): self
    {
        $this->gap(self::PARAGRAPH_GAP);
        $this->room(self::PARAGRAPH_GAP);
        $y = self::num($this->y);
        $this->draw('q 0.5 w 0.55 G ' . self::num(self::MARGIN) . ' ' . $y . ' m ' . self::num(self::PAGE_WIDTH - self::MARGIN) . ' ' . $y . ' l S Q');
        $this->y -= self::PARAGRAPH_GAP;

        return $this;
    }

    /**
     * INITIALS WHERE THE WORDING ASKED FOR THEM (`Marks`): a ruled box at the
     * left margin with the initials in bold inside it, and the mark's words
     * beside it, wrapped to the rest of the line. Kept on one page.
     */
    public function initials(string $label, string $initials): self
    {
        $box   = 64.0;
        $typed = trim($initials);
        $drawn = ($this->drawnValues[$typed] ?? null) !== null;
        if (!$drawn && array_key_exists($typed, $this->drawnValues)) {
            // TOO NARROW A BOX FOR WHY: it is said with the mark's words.
            $label   .= ' (' . lcfirst(self::KEPT) . ')';
            $initials = '';
        }
        $words = $this->wrap($this->encode($label), false, self::BODY, self::LINE - $box - self::COLUMN_GAP);
        $tall  = max(22.0, count($words) * self::BODY_LEADING + 8.0);
        $this->gap(self::ROW_GAP);
        $this->room($tall);
        $top = $this->y;
        $this->draw('q 0.75 w 0.3 G ' . self::num(self::MARGIN) . ' ' . self::num($top - $tall) . ' ' . self::num($box) . ' ' . self::num($tall) . ' re S Q');
        $mark  = $drawn ? '' : $this->encode($initials);
        $this->y = $top - ($tall - self::BODY_LEADING) / 2;
        if ($drawn) {
            $this->drawnText($typed, self::MARGIN + 4.0, $this->baseline(self::BODY, self::BODY_LEADING), $box - 8.0, true);
        }
        $this->draw(self::text($mark, true, self::BODY, self::MARGIN + ($box - self::width($mark, true, self::BODY)) / 2, $this->baseline(self::BODY, self::BODY_LEADING)));
        $this->y = $top - ($tall - count($words) * self::BODY_LEADING) / 2;
        foreach ($words as $line) {
            $this->draw(self::text($line, false, self::BODY, self::MARGIN + $box + self::COLUMN_GAP, $this->baseline(self::BODY, self::BODY_LEADING)));
            $this->y -= self::BODY_LEADING;
        }
        $this->y = $top - $tall;
        $this->gap(self::PARAGRAPH_GAP);

        return $this;
    }

    /** Whether a character could not be printed and stands as its number, in the title or the text so far. */
    public function lossy(): bool
    {
        return $this->lossy;
    }

    /** The PDF file: PDF 1.4, with a cross-reference table, and a single blank page when nothing was written. */
    public function output(): string
    {
        $pages = $this->pages === [] ? [[]] : $this->pages;
        $total = count($pages);

        // 1 the catalog, 2 the page tree, 3 the document information, 4 and 5
        // the fonts, then each picture with its mask, then each page with its
        // drawing. A page's resources name only the pictures it draws.
        $objects  = [];
        $next     = 6;
        $pictures = [];
        foreach ($this->images as $i => $image) {
            $picture  = $next++;
            $mask     = $image['alpha'] !== null ? $next++ : null;
            $common   = '/Type /XObject /Subtype /Image /Width ' . $image['width'] . ' /Height ' . $image['height'] . ' /BitsPerComponent 8';
            $objects[$picture] = self::stream($image['rgb'], $common . ' /ColorSpace /DeviceRGB' . ($mask !== null ? ' /SMask ' . $mask . ' 0 R' : ''));
            if ($mask !== null) {
                $objects[$mask] = self::stream((string) $image['alpha'], $common . ' /ColorSpace /DeviceGray');
            }
            $pictures[$i + 1] = $picture;
        }
        $kids = [];
        foreach ($pages as $n => $drawing) {
            $page     = $next++;
            $content  = $next++;
            $kids[]   = $page . ' 0 R';
            $xobjects = '';
            foreach (array_unique($this->drawn[$n] ?? []) as $k) {
                $xobjects .= ' /Im' . $k . ' ' . $pictures[$k] . ' 0 R';
            }
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::num(self::PAGE_WIDTH) . ' ' . self::num(self::PAGE_HEIGHT)
                . '] /Resources << /Font << /F1 4 0 R /F2 5 0 R >>' . ($xobjects !== '' ? ' /XObject <<' . $xobjects . ' >>' : '')
                . ' >> /Contents ' . $content . ' 0 R >>';
            $objects[$content] = self::stream(implode("\n", array_merge($drawing, $this->footer($n + 1, $total))), '');
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R' . ($this->title !== '' ? ' /ViewerPreferences << /DisplayDocTitle true >>' : '') . ' >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        $info = '';
        foreach (['Title' => $this->title, 'Author' => $this->author, 'Creator' => $this->creator] as $key => $value) {
            if ($value !== '') {
                $info .= ' /' . $key . ' ' . self::textString($value);
            }
        }
        $offset     = $this->created->format('O');
        $objects[3] = '<<' . $info . ' /CreationDate (D:' . $this->created->format('YmdHis')
            . substr($offset, 0, 3) . "'" . substr($offset, 3, 2) . "') >>";
        $objects[4] = self::font('Helvetica', self::HELVETICA);
        $objects[5] = self::font('Helvetica-Bold', self::HELVETICA_BOLD);
        ksort($objects);

        // The second line is a comment of four bytes over 127, which tells a
        // program reading the file that it holds binary data.
        $pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[] = strlen($pdf);
            $pdf      .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = count($objects) + 1;
        // Every entry is 20 bytes, its end of line included.
        $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
        foreach ($offsets as $at) {
            $pdf .= sprintf("%010d 00000 n \n", $at);
        }
        $id   = md5($pdf);
        $pdf .= "trailer\n<< /Size " . $size . ' /Root 1 0 R /Info 3 0 R /ID [<' . $id . '> <' . $id . ">] >>\nstartxref\n" . $xref . "\n%%EOF\n";

        return $pdf;
    }

    private function headingLines(string $text, float $size, float $leading, float $before, float $after): self
    {
        $lines = $this->wrap($this->encode(str_replace(["\r\n", "\r", "\n"], ' ', $text)), true, $size, self::LINE);
        if (trim(implode('', $lines)) === '') {
            return $this;
        }
        $this->gap($before);
        // A title alone at the foot of a page goes over with what follows it.
        $this->room(count($lines) * $leading + $after + 2 * self::BODY_LEADING);
        $this->lines($lines, true, $size, $leading);
        $this->gap($after);

        return $this;
    }

    /**
     * Lines at the left margin, each on the page it fits on.
     *
     * @param list<string> $lines
     */
    private function lines(array $lines, bool $bold, float $size, float $leading): void
    {
        foreach ($lines as $line) {
            $this->room($leading);
            $this->draw(self::text($line, $bold, $size, self::MARGIN, $this->baseline($size, $leading)));
            $this->y -= $leading;
        }
    }

    /**
     * Where a line's letters stand: in the middle of its spacing. Helvetica's
     * letters rise 0.718 of the type size above that line and drop 0.207 below.
     */
    private function baseline(float $size, float $leading): float
    {
        return $this->y - ($leading - 0.925 * $size) / 2 - 0.718 * $size;
    }

    /** Starts a new page unless $height fits on this one. A page with nothing on it yet takes anything. */
    private function room(float $height): void
    {
        if ($this->pages === [] || ($this->y - $height < self::MARGIN - 0.001 && $this->y < self::TOP)) {
            $this->pages[] = [];
            $this->y       = self::TOP;
        }
    }

    /** Space, except at the top of a page. */
    private function gap(float $points): void
    {
        if ($this->pages !== [] && $this->y < self::TOP) {
            $this->y -= $points;
        }
    }

    private function draw(string $operators): void
    {
        if ($operators !== '') {
            $this->pages[count($this->pages) - 1][] = $operators;
        }
    }

    /**
     * The footer's drawing, in grey inside the bottom margin: the title at the
     * left, cut short with an ellipsis when it would reach the page number, and
     * "Page n of m" at the right.
     *
     * @return list<string>
     */
    private function footer(int $page, int $total): array
    {
        $number = 'Page ' . $page . ' of ' . $total;
        $width  = self::width($number, false, self::FOOTER);
        $room   = self::LINE - $width - 24.0;
        $title  = $this->footerTitle;
        if ($title !== '' && self::width($title, false, self::FOOTER) > $room) {
            while ($title !== '' && self::width($title . "\x85", false, self::FOOTER) > $room) {
                $title = substr($title, 0, -1);
            }
            $title = rtrim($title) . "\x85";
        }
        $out = [
            'q 0.35 g',
            self::text($title, false, self::FOOTER, self::MARGIN, self::FOOTER_BASELINE),
            self::text($number, false, self::FOOTER, self::PAGE_WIDTH - self::MARGIN - $width, self::FOOTER_BASELINE),
            'Q',
        ];

        return array_values(array_filter($out, static fn (string $op): bool => $op !== ''));
    }

    /**
     * Windows-1252 text in lines no wider than $width points. A line break in
     * the text is kept, runs of spaces count as one, and a word wider than a
     * line is broken where it meets the edge, with nothing added to it.
     *
     * @return list<string>
     */
    private function wrap(string $text, bool $bold, float $size, float $width): array
    {
        $table = $bold ? self::HELVETICA_BOLD : self::HELVETICA;
        $max   = $width * 1000 / $size + 0.001;
        $space = $table[32];
        $lines = [];
        foreach (explode("\n", $text) as $hard) {
            $line = '';
            $used = 0;
            foreach (explode(' ', $hard) as $word) {
                if ($word === '') {
                    continue;
                }
                $w = self::units($word, $bold);
                if ($line !== '' && $used + $space + $w <= $max) {
                    $line .= ' ' . $word;
                    $used += $space + $w;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                $line = '';
                $used = 0;
                if ($w <= $max) {
                    $line = $word;
                    $used = $w;
                    continue;
                }
                foreach (str_split($word) as $char) {
                    $cw = $table[ord($char)] ?? 0;
                    if ($line !== '' && $used + $cw > $max) {
                        $lines[] = $line;
                        $line    = '';
                        $used    = 0;
                    }
                    $line .= $char;
                    $used += $cw;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * UTF-8 as Windows-1252, the bytes the fonts print, with line breaks as
     * "\n" and a tab as a space. A character it does not have becomes its
     * number in brackets and marks the document lossy.
     */
    private function encode(string $text): string
    {
        $missing     = [];
        $bytes       = self::bytes($text, $missing);
        $this->lossy = $this->lossy || $missing !== [];

        return $bytes;
    }

    /**
     * `encode()`'s work, with the code points it has no letter for. Those in a
     * row share their brackets: [U+9673 U+5927].
     *
     * @param array<int, true> $missing filled in, by code point
     */
    private static function bytes(string $text, array &$missing): string
    {
        // Bytes that are not UTF-8 stand as U+FFFD, the sign for one that could not be read.
        $was = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        $text = mb_scrub($text, 'UTF-8');
        mb_substitute_character($was);
        // A letter typed as a base and an accent (é as e and ´) is joined into
        // the one letter Windows-1252 has, where the extension that can is there.
        if (class_exists(\Normalizer::class)) {
            $joined = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (is_string($joined)) {
                $text = $joined;
            }
        }
        $text  = str_replace(["\r\n", "\r"], "\n", $text);
        $out   = '';
        $row   = [];   // the numbers of those it has no letter for, in a row
        $close = static fn (array $row): string => $row !== [] ? '[' . implode(' ', $row) . ']' : '';
        foreach (unpack('N*', mb_convert_encoding($text, 'UTF-32BE', 'UTF-8')) ?: [] as $cp) {
            $byte = match (true) {
                $cp === 0x0A => "\n",
                $cp === 0x09 => ' ',
                $cp < 0x20, $cp >= 0x7F && $cp < 0xA0, isset(self::INVISIBLE[$cp]) => '',
                $cp <= 0xFF => chr($cp),
                isset(self::CP1252[$cp]) => chr(self::CP1252[$cp]),
                isset(self::TWINS[$cp])  => chr(self::TWINS[$cp]),
                default => null,
            };
            if ($byte === null) {
                $row[]        = sprintf('U+%04X', $cp);
                $missing[$cp] = true;
            } elseif ($byte !== '') {
                $out .= $close($row) . $byte;
                $row  = [];
            }
        }

        return $out . $close($row);
    }

    /** A Windows-1252 string's width in thousandths of the type size. */
    private static function units(string $text, bool $bold): int
    {
        $table = $bold ? self::HELVETICA_BOLD : self::HELVETICA;
        $sum   = 0;
        foreach (count_chars($text, 1) as $byte => $count) {
            $sum += ($table[$byte] ?? 0) * $count;
        }

        return $sum;
    }

    /** A Windows-1252 string's width in points. */
    private static function width(string $text, bool $bold, float $size): float
    {
        return self::units($text, $bold) * $size / 1000;
    }

    /** The drawing of one line of text, its baseline starting at ($x, $y). */
    private static function text(string $text, bool $bold, float $size, float $x, float $y): string
    {
        if ($text === '') {
            return '';
        }

        return 'BT /' . ($bold ? 'F2 ' : 'F1 ') . self::num($size) . ' Tf ' . self::num($x) . ' ' . self::num($y) . ' Td '
            . self::literal($text) . ' Tj ET';
    }

    /**
     * A standard font by name, with its Windows-1252 widths stated.
     *
     * @param array<int, int> $widths
     */
    private static function font(string $name, array $widths): string
    {
        return '<< /Type /Font /Subtype /Type1 /BaseFont /' . $name . ' /Encoding /WinAnsiEncoding /FirstChar 32 /LastChar 255 /Widths ['
            . implode(' ', $widths) . '] >>';
    }

    /**
     * A stream object: its dictionary, with the length of what it holds, then
     * the bytes, compressed for FlateDecode wherever PHP has zlib.
     */
    private static function stream(string $data, string $dictionary): string
    {
        $packed = function_exists('gzcompress') ? gzcompress($data) : false;
        if ($packed !== false) {
            $data        = $packed;
            $dictionary .= ' /Filter /FlateDecode';
        }

        return '<< ' . ltrim($dictionary . ' /Length ' . strlen($data)) . " >>\nstream\n" . $data . "\nendstream";
    }

    /** Bytes as a PDF string, with the characters that would end it or be read otherwise escaped. */
    private static function literal(string $bytes): string
    {
        return '(' . strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r', "\n" => '\\n']) . ')';
    }

    /** Text for the document information: as it is when plain ASCII, otherwise UTF-16 with its byte order mark, which holds any script. */
    private static function textString(string $utf8): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $utf8) === 1) {
            return self::literal($utf8);
        }

        return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding(mb_scrub($utf8, 'UTF-8'), 'UTF-16BE', 'UTF-8'))) . '>';
    }

    /** A number for the page's drawing: a point, up to three places, never a comma whatever the locale. */
    private static function num(float $n): string
    {
        $s = rtrim(rtrim(sprintf('%.3F', $n), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }
}
