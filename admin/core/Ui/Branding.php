<?php

declare(strict_types=1);

namespace Cms\Ui;

use Cms\Media\EmailLogo;
use Cms\Models\Media;
use Cms\Models\Option;

/**
 * SETTINGS → BRANDING: the site's logo on the admin's top bar, on the pages at
 * the sign-in address and at the top of every email, the theme those sign-in
 * pages wear, and words of the site's own on them.
 *
 * The logo comes in two versions, one for light backgrounds and one for dark.
 * Each place shows the version that reads on its own background: the top bar
 * by its colour under the theme its viewer wears, a sign-in page by the
 * background of the sign-in theme. With one version set, it is used
 * everywhere; with none, each place shows the Site title alone.
 *
 * Kept as options, each read back checked, so no caller has to:
 *
 *   branding_logo_light    a media id: the logo for light backgrounds
 *   branding_logo_dark     a media id: the logo for dark backgrounds
 *   branding_signin_theme  a theme's key (`Ui\Theme`): the sign-in pages' look
 *   branding_signin_words  plain words, shown under the name on the sign-in,
 *                          lost password and passwordless pages
 */
final class Branding
{
    public const LOGO_LIGHT_KEY   = 'branding_logo_light';
    public const LOGO_DARK_KEY    = 'branding_logo_dark';
    public const SIGNIN_THEME_KEY = 'branding_signin_theme';
    public const SIGNIN_WORDS_KEY = 'branding_signin_words';

    /** The most characters the sign-in page's words keep. */
    public const WORDS_MOST = 1000;

    /** @var array{logo_light: int, logo_dark: int, signin_theme: string, signin_words: string}|null */
    private static ?array $settings = null;

    /** @return array{logo_light: int, logo_dark: int, signin_theme: string, signin_words: string} */
    public static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $defaults = [self::LOGO_LIGHT_KEY => '0', self::LOGO_DARK_KEY => '0', self::SIGNIN_THEME_KEY => '', self::SIGNIN_WORDS_KEY => ''];
        // A PAGE THAT CANNOT REACH THE DATABASE (the sign-in page of a site
        // whose database is down) still draws, with the default look.
        try {
            $raw = Option::getMany($defaults);
        } catch (\Throwable $e) {
            error_log('CMS branding: the default look, because ' . $e->getMessage());
            $raw = $defaults;
        }
        $theme = (string) $raw[self::SIGNIN_THEME_KEY];

        return self::$settings = [
            'logo_light'   => max(0, (int) $raw[self::LOGO_LIGHT_KEY]),
            'logo_dark'    => max(0, (int) $raw[self::LOGO_DARK_KEY]),
            'signin_theme' => Theme::offers($theme) ? $theme : Theme::defaultKey(),
            'signin_words' => self::words((string) $raw[self::SIGNIN_WORDS_KEY]),
        ];
    }

    /** Words as kept: one kind of line break, trimmed, at most `WORDS_MOST` characters. */
    public static function words(string $typed): string
    {
        return mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $typed)), 0, self::WORDS_MOST);
    }

    /** The theme the pages at the sign-in address wear. */
    public static function signInTheme(): string
    {
        return self::settings()['signin_theme'];
    }

    /**
     * The logo for a background, as an address, or '' when none is set: the
     * version for that background, else the other one. A theme with logos of
     * its own (Settings → Admin themes) uses them, else Branding's are used.
     */
    public static function logoFor(bool $dark, ?string $theme = null): string
    {
        $s = self::settings();
        $t = $theme !== null ? Theme::get($theme) : [];
        if ((int) ($t['logo'] ?? 0) > 0 || (int) ($t['logo_dark'] ?? 0) > 0) {
            $s = ['logo_light' => (int) ($t['logo'] ?? 0), 'logo_dark' => (int) ($t['logo_dark'] ?? 0)];
        }
        $first = $dark ? $s['logo_dark'] : $s['logo_light'];
        $other = $dark ? $s['logo_light'] : $s['logo_dark'];
        foreach ([$first, $other] as $id) {
            $url = $id > 0 ? self::url($id) : '';
            if ($url !== '') {
                return $url;
            }
        }
        return '';
    }

    /**
     * THE LOGO AT THE TOP OF AN EMAIL, on a bar of that colour: the picture
     * `logoFor()` chooses, as one every mail program shows (`Media\EmailLogo`),
     * with the size it is shown at. Null with no logo set, and when there is
     * no such picture of it, where the email prints the Site title instead.
     *
     * @return array{url: string, width: int, height: int}|null
     */
    public static function emailLogo(bool $dark): ?array
    {
        $id = self::chosen($dark);
        if ($id === 0) {
            return null;
        }
        $logo = EmailLogo::of((array) Media::find($id));

        return $logo === null ? null : ['url' => BASE_URL . $logo['address'], 'width' => $logo['width'], 'height' => $logo['height']];
    }

    /**
     * Whether a picture chosen as a logo can head an email: false for one no
     * mail program is sure to show and this server can make no PNG of. True
     * for no picture, and for one that cannot be a logo at all, which
     * `pictureProblem()` says.
     */
    public static function mails(int $id): bool
    {
        return $id === 0 || self::pictureProblem($id) !== null || EmailLogo::of((array) Media::find($id)) !== null;
    }

    /** The picture Branding has for a background, as a media id, or 0: the version for it, else the other. */
    private static function chosen(bool $dark): int
    {
        $s = self::settings();
        foreach ($dark ? [$s['logo_dark'], $s['logo_light']] : [$s['logo_light'], $s['logo_dark']] as $id) {
            if ($id > 0 && self::pictureProblem($id) === null) {
                return $id;
            }
        }

        return 0;
    }

    /** The top bar's logo under a theme, or '': none when the theme shows its name alone. */
    public static function barLogo(string $theme): string
    {
        if ((Theme::get($theme)['logo_place'] ?? '') === 'name') {
            return '';
        }
        return self::logoFor(Theme::isDark(Theme::paint($theme)['nav']), $theme);
    }

    /**
     * Whether a logo is more than twice as wide as it is tall, by its address
     * (`barLogo()`): one the narrowest phones have no room to show readably.
     * The library has a picture's size, and an SVG says its own.
     */
    public static function isWide(string $address): bool
    {
        $path = str_starts_with($address, BASE_URL) ? substr($address, strlen(BASE_URL)) : $address;
        $row  = ($id = Media::idAt($path)) !== null ? Media::find($id) : null;
        if ($row === null) {
            return false;
        }
        [$wide, $tall] = [(float) ($row['width'] ?? 0), (float) ($row['height'] ?? 0)];
        if ($tall <= 0 && ($row['mime_type'] ?? '') === 'image/svg+xml') {
            $head = (string) @file_get_contents(Media::getFilePath($row), false, null, 0, 4096);
            if (preg_match('/<svg\b[^>]*\bviewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $head, $m) === 1) {
                [$wide, $tall] = [(float) $m[1], (float) $m[2]];
            }
        }

        return $tall > 0 && $wide / $tall > 2;
    }

    /** Whether the top bar shows a theme's logo alone, without the Site title beside it. */
    public static function barLogoAlone(string $theme): bool
    {
        return (Theme::get($theme)['logo_place'] ?? '') === 'logo';
    }

    /**
     * The name at the top of each sign-in page: the logo in the version for
     * the sign-in theme's background, its words the Site title; else the Site
     * title itself. A link to the site's home page, as the logo in a site's
     * own header is.
     */
    public static function signInBrand(): string
    {
        $site  = (string) \Cms\SEO\Head::globalTokens()['site_name'];
        $theme = self::signInTheme();
        $place = (string) (Theme::get($theme)['signin_place'] ?? 'logo');
        $logo  = $place === 'name' ? '' : self::logoFor(Theme::isDark(Theme::paint($theme)['page']), $theme);
        $h     = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $home  = '<a class="auth__brand" href="' . $h(\Cms\Helpers\Url::home('')) . '" data-signin-home>';

        if ($logo === '') {
            return $home . $h($site) . '</a>';
        }
        return $home
            . ($place === 'logo-and-name'
                ? '<img class="auth__logo auth__logo--beside" src="' . $h($logo) . '" alt=""><span>' . $h($site) . '</span>'
                : '<img class="auth__logo" src="' . $h($logo) . '" alt="' . $h($site) . '">')
            . '</a>';
    }

    /**
     * THE SITE'S OWN WORDS under the name on the sign-in, lost password and
     * passwordless pages, or '' when none are set: escaped, a blank line
     * between paragraphs and a line break kept, and each web address and
     * email address in them a link.
     */
    public static function signInWords(): string
    {
        $words = self::settings()['signin_words'];
        if ($words === '') {
            return '';
        }
        $out = '';
        foreach (preg_split('/\n\s*\n/', $words) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $out .= '<p>' . nl2br(self::linked(trim($paragraph)), false) . '</p>';
            }
        }

        return '<div class="auth__words" data-signin-words>' . $out . '</div>';
    }

    /**
     * THE MENU PLACED IN SIGN-IN PAGES (Appearance → Menu locations), drawn
     * as any menu is, under the form; '' when none is placed. A page that
     * cannot reach the database still draws, without it.
     */
    public static function signInMenu(): string
    {
        try {
            $menu = \Cms\Helpers\MenuRenderer::render(\Cms\ContentType\MenuLocationRegistry::SIGN_IN);
        } catch (\Throwable $e) {
            error_log('CMS branding: the sign-in pages without their menu, because ' . $e->getMessage());
            return '';
        }

        return $menu === '' ? '' : '<div class="auth__menu" data-signin-menu>' . $menu . '</div>';
    }

    /** Escaped words, each web address and email address in them a link, a stop or bracket after one left outside it. */
    private static function linked(string $text): string
    {
        $h     = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $parts = preg_split('~(https?://[^\s<>"]+|[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,})~', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out   = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $out .= $h($part);
                continue;
            }
            $after = preg_match('~[.,;:!?)\]]+$~', $part, $m) ? $m[0] : '';
            $part  = substr($part, 0, strlen($part) - strlen($after));
            $href  = str_contains($part, '://') ? $part : 'mailto:' . $part;
            $out  .= '<a class="link" href="' . $h($href) . '">' . $h($part) . '</a>' . $h($after);
        }

        return $out;
    }

    /**
     * Why a file cannot be a logo, or null: it must be a picture in the
     * library that anyone may see, since the sign-in page shows it to a
     * visitor who is not signed in.
     */
    public static function pictureProblem(int $id): ?string
    {
        if ($id === 0) {
            return null;
        }
        $row = Media::find($id);
        if ($row === null) {
            return 'That file is no longer in the library.';
        }
        if (($row['visibility'] ?? 'public') !== 'public') {
            return 'That file is private, so a visitor could not see it. Make it public in the library first.';
        }
        if (!str_starts_with((string) ($row['mime_type'] ?? ''), 'image/')) {
            return 'That file is not a picture.';
        }
        return null;
    }

    /** Forget what was read: after a save, and in tests. */
    public static function reset(): void
    {
        self::$settings = null;
    }

    private static function url(int $id): string
    {
        if (self::pictureProblem($id) !== null) {
            return '';
        }
        try {
            return (string) Media::getUrl($id);
        } catch (\Throwable) {
            return '';
        }
    }
}
