<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\SEO\Head;
use Cms\Ui\Branding;
use Cms\Ui\Theme;

/**
 * EVERY EMAIL IN THE SITE'S OWN LAYOUT (`Mailer::send()`): the message as it
 * was written, as HTML a mail program draws, with the text itself beside it
 * as the plain-text part, for a program that shows that instead.
 *
 * The top is the site's, as Settings → Branding has it: the bar in the
 * sign-in pages' theme's colour, and on it the logo in the version for that
 * colour, as a picture every mail program shows (`Branding::emailLogo()`), or
 * the Site title. The logo's own words are the Site title in the bar's ink,
 * so a reader with pictures off reads it on the bar all the same. The message under it is the text: its blank
 * lines part paragraphs, a line break stays one, an address is a link, and a
 * paragraph indented four spaces (a sign-in code) is set large, as the text
 * sets it apart, and one ruled off with dashes (a receipt's lines and totals)
 * is a table, each figure in its column; a first line in capitals over the
 * lines under it (BILLING ADDRESS) is their heading, set bold. The foot is
 * the Site title, linking the site. Tables and
 * styles on each element, because that is what mail programs draw alike.
 *
 * DESIGN-LINT: RAW-HEX-OK — an email's body is painted with inline colours:
 * mail programs do not read the custom properties the admin's tokens are.
 */
final class Layout
{
    private const FONT  = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
    private const CARD  = '#ffffff';
    private const INK   = '#1f2328';
    private const MUTED = '#5f6670';
    private const RULE  = '#d0d7de';

    /** The plain-text part: the text, under its heading when it has one. */
    public static function text(string $text, string $heading = ''): string
    {
        return trim($heading) !== '' ? trim($heading) . "\n\n" . $text : $text;
    }

    /** A plain-text message as HTML in the site's layout, under its heading when it has one. */
    public static function html(string $subject, string $text, string $heading = ''): string
    {
        $site   = (string) (Head::globalTokens()['site_name'] ?? '');
        $home   = defined('BASE_URL') ? (string) BASE_URL : '';
        $paint  = Theme::paint(Branding::signInTheme());
        $bar    = self::colour((string) $paint['nav'], self::INK);
        $page   = self::colour((string) $paint['page'], '#f3f4f6');
        $onBar  = Theme::isDark($bar) ? '#ffffff' : self::INK;
        $name   = 'font-family:' . self::FONT . ';font-size:18px;font-weight:600;color:' . $onBar . ';';
        $logo   = Branding::emailLogo(Theme::isDark($bar));
        // ITS SIZE IS WRITTEN ON IT TWICE: the attributes are what Outlook for
        // Windows reads, which takes no size from a style, and the PNG is
        // twice the size it is shown at.
        $top    = $logo !== null
            ? '<img src="' . self::e($logo['url']) . '" width="' . $logo['width'] . '" height="' . $logo['height'] . '" alt="' . self::e($site) . '" style="display:block;width:'
                . $logo['width'] . 'px;height:auto;max-width:100%;border:0;' . $name . '">'
            : '<span style="' . $name . '">' . self::e($site) . '</span>';
        $foot   = $home !== ''
            ? '<a href="' . self::e($home) . '" style="color:' . self::MUTED . ';">' . self::e($site !== '' ? $site : $home) . '</a>'
            : self::e($site);

        return '<!doctype html>' . "\n"
            . '<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="color-scheme" content="light"><title>' . self::e($subject) . '</title></head>' . "\n"
            . '<body style="margin:0;padding:0;background:' . $page . ';">' . "\n"
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $page . ';"><tr><td align="center" style="padding:24px 12px;">' . "\n"
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;border-collapse:collapse;">' . "\n"
            . '<tr><td style="background:' . $bar . ';padding:18px 28px;" data-mail-top>' . $top . '</td></tr>' . "\n"
            . '<tr><td style="background:' . self::CARD . ';padding:28px;font-family:' . self::FONT . ';font-size:16px;line-height:1.55;color:' . self::INK . ';" data-mail-body>'
            . (trim($heading) !== ''
                ? '<h1 style="margin:0 0 20px;font-family:' . self::FONT . ';font-size:24px;line-height:1.3;font-weight:600;color:' . self::INK . ';" data-mail-heading>' . self::e(trim($heading)) . '</h1>'
                : '')
            . self::body($text) . '</td></tr>' . "\n"
            . '<tr><td style="padding:16px 28px;font-family:' . self::FONT . ';font-size:12px;line-height:1.5;color:' . self::MUTED . ';" data-mail-foot>' . $foot . '</td></tr>' . "\n"
            . '</table></td></tr></table>' . "\n"
            . '</body></html>' . "\n";
    }

    /**
     * The text's paragraphs as HTML: parted by blank lines, a line break kept,
     * an address linked, a paragraph indented four spaces set large, and one
     * ruled off with dashes (a receipt's lines and totals) a table.
     */
    public static function body(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text, "\n"));
        $out  = '';
        foreach (preg_split('/\n[ \t]*\n+/', $text) ?: [] as $para) {
            if (trim($para) === '') {
                continue;
            }
            $lines = explode("\n", $para);
            $code  = array_filter($lines, static fn (string $l): bool => !str_starts_with($l, '    ')) === [];
            if ($code) {
                $out .= '<p style="margin:0 0 16px;font-family:Menlo, Consolas, monospace;font-size:24px;font-weight:600;letter-spacing:2px;">'
                    . implode('<br>', array_map(static fn (string $l): string => self::linked(trim($l)), $lines)) . '</p>';
                continue;
            }
            if (array_filter($lines, self::isRule(...)) !== []) {
                $out .= self::table($lines);
                continue;
            }
            $html = array_map(static fn (string $l): string => self::linked(rtrim($l)), $lines);
            if (count($lines) > 1 && self::isHeading($lines[0])) {
                $html[0] = '<strong style="font-weight:600;">' . $html[0] . '</strong>';
            }
            $out .= '<p style="margin:0 0 16px;">' . implode('<br>', $html) . '</p>';
        }

        return $out;
    }

    /** A line in capitals, two letters or more and none small: the heading over the lines under it (BILLING ADDRESS). */
    private static function isHeading(string $line): bool
    {
        return preg_match_all('/\p{Lu}/u', $line) >= 2 && preg_match('/\p{Ll}/u', $line) === 0;
    }

    /** A line that is a rule and nothing else: eight dashes or more. */
    private static function isRule(string $line): bool
    {
        return preg_match('/^[ \t]*-{8,}[ \t]*$/', $line) === 1;
    }

    /**
     * A paragraph the text rules off, as a table, so its columns survive a
     * proportional font: each rule a line across it, each line whose figure
     * the text sets apart with two spaces or more a label and the figure at
     * the right, and every other line across both.
     *
     * @param list<string> $lines
     */
    private static function table(array $lines): string
    {
        $rows  = [];
        $ruled = false;
        foreach ($lines as $line) {
            if (self::isRule($line)) {
                $ruled = true;
                continue;
            }
            $line = rtrim($line);
            if (trim($line) === '') {
                continue;
            }
            $cells  = preg_match('/^(\S.*\S|\S) {2,}(\S+(?: \S+)*)$/u', $line, $m) === 1 ? [$m[1], $m[2]] : [trim($line)];
            $rows[] = ['cells' => $cells, 'top' => $ruled, 'bottom' => false];
            $ruled  = false;
        }
        if ($rows === []) {
            return '<div style="border-top:1px solid ' . self::RULE . ';margin:0 0 16px;"></div>';
        }
        if ($ruled) {
            $rows[count($rows) - 1]['bottom'] = true;
        }

        // ROOM BESIDE A RULE; the lines between two sit close, as a block's lines do.
        $out  = '';
        $last = count($rows) - 1;
        foreach ($rows as $i => $row) {
            $above = $row['top'] ? 8 : 3;
            $below = $row['bottom'] || ($i < $last && $rows[$i + 1]['top']) ? 8 : 3;
            $td    = 'padding:' . $above . 'px 0 ' . $below . 'px;font-family:' . self::FONT . ';font-size:16px;line-height:1.45;color:' . self::INK . ';vertical-align:top;'
                . ($row['top'] ? 'border-top:1px solid ' . self::RULE . ';' : '')
                . ($row['bottom'] ? 'border-bottom:1px solid ' . self::RULE . ';' : '');
            $out .= count($row['cells']) === 2
                ? '<tr><td style="' . $td . '">' . self::linked($row['cells'][0]) . '</td>'
                    . '<td style="' . $td . 'padding-left:16px;text-align:right;white-space:nowrap;">' . self::linked($row['cells'][1]) . '</td></tr>'
                : '<tr><td colspan="2" style="' . $td . '">' . self::linked($row['cells'][0]) . '</td></tr>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 16px;" data-mail-table>'
            . $out . '</table>';
    }

    /** A line escaped, each address in it a link, a full stop after one left outside it. */
    private static function linked(string $line): string
    {
        $parts = preg_split('~(https?://[^\s<>"]+)~', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        $out   = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $out .= self::e($part);
                continue;
            }
            $url   = rtrim($part, '.,;:!?)');
            $after = substr($part, strlen($url));
            $out  .= '<a href="' . self::e($url) . '" style="color:' . self::INK . ';text-decoration:underline;word-break:break-all;">' . self::e($url) . '</a>' . self::e($after);
        }

        return $out;
    }

    /** A colour as a theme gives it, or the fallback when it is not one. */
    private static function colour(string $hex, string $fallback): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1 ? $hex : $fallback;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
