<?php

declare(strict_types=1);

namespace Cms\Forms;

use Cms\Site\Words;

/**
 * WHAT A FORM SAYS WHEN IT HAS NO WORDS OF ITS OWN: the site's phrase
 * (Settings → Site text), in the language of the page the form is on.
 *
 * A form is made with those phrases in its boxes, so one it still has, as the
 * site's own language or the English that ships writes it, is the site's
 * phrase too: a form left as it was made speaks both of a site's languages.
 */
final class Messages
{
    /** @param array<string, mixed> $settings the form's own */
    public static function said(array $settings, string $key, string $phrase): string
    {
        $own = trim((string) ($settings[$key] ?? ''));

        return $own === '' || $own === Words::word($phrase, false) || $own === Words::about($phrase)[0]
            ? Words::of($phrase) : $own;
    }
}
