<?php

declare(strict_types=1);

namespace Cms\Security;

/**
 * A SMALL CBOR READER (RFC 8949) for what a passkey's authenticator sends
 * (`WebAuthn`): the attestation object made when a passkey is added, and the
 * public key inside it. Nothing here writes CBOR, and nothing else reads it.
 *
 * It reads one item at a byte offset and moves the offset past it, because a
 * passkey's key sits in the middle of the authenticator's data with more
 * after it, and the only way to know where it ends is to read it.
 *
 *   0  unsigned integer        int
 *   1  negative integer        int (-1 - n)
 *   2  byte string             string
 *   3  text string             string (valid UTF-8, or refused)
 *   4  array                   list
 *   5  map                     array, keyed by int or string
 *   7  false, true, null       bool, null
 *
 * Refused, with a `\InvalidArgumentException`: an indefinite length (an
 * authenticator writes definite lengths, CTAP2's canonical form), a tag, a
 * float, a length running past the end, a key that is not an int or a text
 * string, a key given twice, and nesting deeper than `MAX_DEPTH`. What it
 * reads is sent by a browser, so nothing it is given can make it allocate
 * more than the bytes in hand.
 */
final class Cbor
{
    public const MAX_DEPTH = 16;

    /**
     * The one item at `$offset`, with `$offset` moved past it.
     *
     * @throws \InvalidArgumentException
     */
    public static function decode(string $bytes, int &$offset = 0, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('CBOR nested too deep');
        }
        $initial = self::take($bytes, $offset, 1);
        $major   = ord($initial) >> 5;
        $info    = ord($initial) & 0x1f;

        if ($major === 7) {
            return match ($info) {
                20      => false,
                21      => true,
                22      => null,
                default => throw new \InvalidArgumentException('CBOR simple value or float not read here'),
            };
        }
        if ($major === 6) {
            throw new \InvalidArgumentException('CBOR tag not read here');
        }

        $n = self::length($bytes, $offset, $info);

        switch ($major) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
                return self::take($bytes, $offset, $n);
            case 3:
                $text = self::take($bytes, $offset, $n);
                if (!mb_check_encoding($text, 'UTF-8')) {
                    throw new \InvalidArgumentException('CBOR text is not UTF-8');
                }
                return $text;
            case 4:
                // Each item is a byte at least, and reading one past the end
                // is refused: a count no bytes back is refused at the first
                // item missing.
                $list = [];
                for ($i = 0; $i < $n; $i++) {
                    $list[] = self::decode($bytes, $offset, $depth + 1);
                }
                return $list;
            default: // 5
                $map = [];
                for ($i = 0; $i < $n; $i++) {
                    $key = self::decode($bytes, $offset, $depth + 1);
                    if (!is_int($key) && !is_string($key)) {
                        throw new \InvalidArgumentException('CBOR map key is not an integer or text');
                    }
                    if (array_key_exists($key, $map)) {
                        throw new \InvalidArgumentException('CBOR map key given twice');
                    }
                    $map[$key] = self::decode($bytes, $offset, $depth + 1);
                }
                return $map;
        }
    }

    /** The argument after the initial byte: the value itself below 24, else 1, 2, 4 or 8 bytes after it. */
    private static function length(string $bytes, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $size = match ($info) {
            24      => 1,
            25      => 2,
            26      => 4,
            27      => 8,
            default => throw new \InvalidArgumentException('CBOR indefinite or reserved length'),
        };
        $value = 0;
        foreach (str_split(self::take($bytes, $offset, $size)) as $byte) {
            if ($value > (PHP_INT_MAX >> 8)) {
                throw new \InvalidArgumentException('CBOR number too large');
            }
            $value = ($value << 8) | ord($byte);
        }

        return $value;
    }

    /** `$n` bytes from `$offset`, which moves past them. */
    private static function take(string $bytes, int &$offset, int $n): string
    {
        self::room($bytes, $offset, $n);
        $out     = substr($bytes, $offset, $n);
        $offset += $n;

        return $out;
    }

    private static function room(string $bytes, int $offset, int $n): void
    {
        if ($n < 0 || $offset < 0 || $n > strlen($bytes) - $offset) {
            throw new \InvalidArgumentException('CBOR runs past its end');
        }
    }
}
