<?php

declare(strict_types=1);

namespace Cms\Tickets;

/**
 * AN EMAIL, TAKEN APART, for the mailbox reader: its headers (names in lower
 * case, values decoded, in order) and its parts, each with its own headers,
 * type, parameters and decoded body; its words as plain text; its files.
 */
final class Mime
{
    /**
     * @return array{headers: array<string, list<string>>, type: string, params: array<string, string>,
     *               disposition: string, dparams: array<string, string>, body: string, parts: list<array<string, mixed>>}
     */
    public static function parse(string $raw, int $depth = 0): array
    {
        $raw  = str_replace("\r\n", "\n", $raw);
        $at   = strpos($raw, "\n\n");
        $head = $at === false ? $raw : substr($raw, 0, $at);
        $body = $at === false ? '' : substr($raw, $at + 2);

        $headers = [];
        foreach (explode("\n", (string) preg_replace("/\n[ \t]+/", ' ', $head)) as $line) {
            if (($colon = strpos($line, ':')) === false) {
                continue;
            }
            $name    = strtolower(trim(substr($line, 0, $colon)));
            $value   = trim(substr($line, $colon + 1));
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            $headers[$name][] = $decoded !== false ? $decoded : $value;
        }
        [$type, $params]         = self::headerParams((string) ($headers['content-type'][0] ?? 'text/plain'));
        [$disposition, $dparams] = self::headerParams((string) ($headers['content-disposition'][0] ?? ''));
        $part = ['headers' => $headers, 'type' => $type !== '' ? $type : 'text/plain', 'params' => $params, 'disposition' => $disposition,
                 'dparams' => $dparams, 'body' => '', 'parts' => []];

        if (str_starts_with($part['type'], 'multipart/') && ($boundary = $params['boundary'] ?? '') !== '' && $depth < 10) {
            $chunks = preg_split('/^--' . preg_quote($boundary, '/') . '(?:--)?[ \t]*$/m', $body) ?: [];
            array_shift($chunks);   // the preamble
            foreach ($chunks as $chunk) {
                $chunk = (string) preg_replace('/^\n/', '', $chunk);
                if (trim($chunk) === '') {
                    continue;
                }
                $part['parts'][] = self::parse(rtrim($chunk, "\n") . "\n", $depth + 1);
            }
            return $part;
        }
        if ($part['type'] === 'message/rfc822') {
            $part['body'] = $body;   // a forwarded email: kept as a file, never read as the reply
            return $part;
        }

        $encoding = strtolower(trim((string) ($headers['content-transfer-encoding'][0] ?? '7bit')));
        $data = match ($encoding) {
            'base64'           => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
        if (str_starts_with($part['type'], 'text/') && $part['disposition'] !== 'attachment') {
            $charset = strtolower($params['charset'] ?? 'utf-8');
            if ($charset !== 'utf-8' && $charset !== 'us-ascii') {
                $converted = @mb_convert_encoding($data, 'UTF-8', in_array($charset, ['windows-1252', 'iso-8859-1'], true) ? 'Windows-1252' : $charset);
                $data = is_string($converted) ? $converted : $data;
            }
            $data = (string) mb_scrub($data, 'UTF-8');
        }
        $part['body'] = $data;
        return $part;
    }

    /**
     * "text/plain; charset=utf-8; name*=UTF-8''r%C3%A9sum%C3%A9.pdf" → ['text/plain', [charset, name]].
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public static function headerParams(string $value): array
    {
        $bits      = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) ?: [];
        $main      = strtolower(trim((string) array_shift($bits)));
        $params    = [];
        $continued = [];
        foreach ($bits as $bit) {
            if (!str_contains($bit, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $bit, 2));
            $k = strtolower($k);
            $v = trim($v, '"');
            if (preg_match('/^([a-z0-9_-]+)\*(\d+)?(\*)?$/', $k, $m) === 1) {
                // RFC 2231: name*=UTF-8''…, or name*0*=…; name*1*=…
                $encoded = (isset($m[3]) && $m[3] === '*') || !isset($m[2]) || $m[2] === '';
                if ($encoded && preg_match("/^([^']*)'[^']*'(.*)$/", $v, $e) === 1) {
                    $v = (string) @mb_convert_encoding(rawurldecode($e[2]), 'UTF-8', $e[1] !== '' ? $e[1] : 'UTF-8');
                } elseif ($encoded) {
                    $v = rawurldecode($v);
                }
                $continued[$m[1]][(int) ($m[2] ?? 0)] = $v;
                continue;
            }
            $params[$k] = $v;
        }
        foreach ($continued as $k => $pieces) {
            ksort($pieces);
            $params[$k] = implode('', $pieces);
        }
        return [$main, $params];
    }

    /** "Jane Smith <jane@example.com>" → ['name' => 'Jane Smith', 'email' => 'jane@example.com']. @return array{name: string, email: string} */
    public static function address(string $value): array
    {
        if (preg_match('/<([^<>@\s]+@[^<>\s]+)>/', $value, $m) === 1) {
            return ['name' => trim(trim(substr($value, 0, (int) strpos($value, '<'))), '"\' '), 'email' => strtolower($m[1])];
        }
        return ['name' => '', 'email' => strtolower(trim($value, " <>\t"))];
    }

    /** The leaves of the part tree, in order. @return list<array<string, mixed>> */
    public static function leaves(array $part): array
    {
        if ($part['parts'] === []) {
            return [$part];
        }
        $out = [];
        foreach ($part['parts'] as $p) {
            array_push($out, ...self::leaves($p));
        }
        return $out;
    }

    /** The message's words as plain text: its text/plain part, else its HTML made plain (the quote cut first). */
    public static function text(array $mail): string
    {
        $plain = null;
        $html  = null;
        foreach (self::leaves($mail) as $leaf) {
            if ($leaf['disposition'] === 'attachment') {
                continue;
            }
            if ($leaf['type'] === 'text/plain' && $plain === null) {
                $plain = $leaf['body'];
            } elseif ($leaf['type'] === 'text/html' && $html === null) {
                $html = $leaf['body'];
            }
        }
        if ($plain !== null && trim($plain) !== '') {
            return trim($plain);
        }
        return $html !== null ? self::htmlText($html) : '';
    }

    /** An HTML email as plain text, with the quoted email it answers cut away first. */
    public static function htmlText(string $html): string
    {
        // Where mail programs start the quote: Gmail, Apple Mail and Thunderbird, Outlook (desktop and web), Yahoo.
        foreach (['<div class="gmail_quote', '<blockquote', 'id="divRplyFwdMsg"', 'id="appendonsend"', '<div class="moz-cite-prefix',
                  'class="yahoo_quoted', 'id="mail-editor-reference-message-container"', '<hr id="stopSpelling"'] as $marker) {
            $at = stripos($html, $marker);
            if ($at !== false) {
                $start = strrpos(substr($html, 0, $at), '<');
                $html  = substr($html, 0, $start !== false && $marker[0] !== '<' ? $start : $at);
            }
        }
        $html = (string) preg_replace('~<(head|style|script|title)\b[^>]*>.*?</\1>~is', '', $html);
        $html = (string) preg_replace('~<br\s*/?>~i', "\n", $html);
        $html = (string) preg_replace('~</(p|div|li|tr|h[1-6]|blockquote|table)>~i', "\n", $html);
        $html = (string) preg_replace('~<li\b[^>]*>~i', '• ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = (string) preg_replace('/[ \t]+/', ' ', $text);
        $text = (string) preg_replace('/ *\n */', "\n", $text);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * The files an email carries: attachments, and inline pictures big enough
     * to be a screenshot (a signature's small logo with a Content-ID is left out).
     *
     * @return list<array{name: string, data: string}>
     */
    public static function files(array $mail): array
    {
        $files = [];
        foreach (self::leaves($mail) as $i => $leaf) {
            $name   = (string) ($leaf['dparams']['filename'] ?? $leaf['params']['name'] ?? '');
            $isText = in_array($leaf['type'], ['text/plain', 'text/html'], true);
            if ($leaf['disposition'] !== 'attachment' && ($name === '' || $isText)) {
                continue;
            }
            if ($leaf['disposition'] !== 'attachment' && isset($leaf['headers']['content-id']) && strlen($leaf['body']) < 20 * 1024) {
                continue;
            }
            if ($name === '') {
                $ext  = array_search($leaf['type'], Files::TYPES, true);
                $name = 'attachment-' . ($i + 1) . ($ext !== false ? '.' . $ext : ($leaf['type'] === 'message/rfc822' ? '.eml' : ''));
            }
            $files[] = ['name' => $name, 'data' => (string) $leaf['body']];
        }
        return $files;
    }
}
