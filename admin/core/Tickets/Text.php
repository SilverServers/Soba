<?php

declare(strict_types=1);

namespace Cms\Tickets;

use Cms\Site\Words;

/**
 * A TICKET'S WORDS: a line kept to its column, a message kept as it was typed,
 * and a message drawn as HTML on the admin's screens and the customer's page.
 */
final class Text
{
    /** Characters in one message, at most. */
    public const MESSAGE_MAX = 20000;

    /** One line of text, at most $max characters: no control characters, trimmed. */
    public static function clip(string $s, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, $max);
    }

    /** A message as kept: its line breaks, no other control characters, no trailing space, at most three blank lines in a row. */
    public static function clean(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', '', $s);
        $s = (string) preg_replace('/[ \t]+$/m', '', $s);
        $s = (string) preg_replace("/\n{4,}/", "\n\n\n", $s);
        return mb_substr(trim($s, "\n"), 0, self::MESSAGE_MAX);
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A message as HTML: escaped, its paragraphs and line breaks kept, a web address a link. */
    public static function html(string $s): string
    {
        $out = [];
        foreach (preg_split("/\n{2,}/", trim($s)) ?: [] as $para) {
            $html = (string) preg_replace_callback('~\bhttps?://[^\s<>"\']+~i', static function (array $m): string {
                $url   = rtrim($m[0], '.,;:!?)');
                $trail = substr($m[0], strlen($url));
                return '<a href="' . $url . '" rel="nofollow noopener noreferrer" target="_blank">' . $url . '</a>' . $trail;
            }, self::e($para));
            $out[] = '<p>' . nl2br($html, false) . '</p>';
        }
        return implode("\n", $out);
    }

    /** "2.4 MB", "310 KB", "88 bytes". */
    public static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 2 => Words::label('size_mb', ['n' => number_format($bytes / 1024 ** 2, 1)]),
            $bytes >= 1024      => Words::label('size_kb', ['n' => number_format($bytes / 1024)]),
            default             => Words::label('size_bytes', ['n' => $bytes]),
        };
    }

    public static function validEmail(string $email): bool
    {
        return $email !== '' && strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
