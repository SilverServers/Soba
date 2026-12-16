<?php

declare(strict_types=1);

namespace Cms\Security;

/**
 * WHAT A PASSKEY SENDS, CHECKED (Web Authentication, Level 2): the browser's
 * own `navigator.credentials` asks the device, and this checks the answer with
 * PHP's OpenSSL, which two-step sign-in already needs. No library, nothing
 * fetched. `Passkeys` keeps them; this holds no state.
 *
 * ── WHOSE ADDRESS ───────────────────────────────────────────────────────────
 * A passkey belongs to a site's name (its "relying party ID"): the host of
 * config.php's base_url, never the Host a request names. The browser makes and
 * uses one only for a page at that name, and signs which page asked (the
 * origin) into what it sends, so a page at any other address, however it
 * looks, gets nothing this site will take. Browsers allow passkeys only on
 * https, or on a name under localhost, and never on an IP address:
 * `available()` says so, and the admin draws no passkey control where it is false.
 *
 * ── ADDED: THE ATTESTATION OBJECT ───────────────────────────────────────────
 * `verifyCreation()`. Asked for with attestation "none": the statement in it,
 * a maker's certificate, is not read, since nothing here trusts or refuses a
 * device by its maker. The authenticator's data is: this site's name, a person
 * present and verified (a fingerprint, a face, a screen lock or a PIN — "two
 * steps in one"), and the new credential's id and public key.
 *
 * ── SIGNED IN: THE ASSERTION ────────────────────────────────────────────────
 * `verifyAssertion()`: the same name, the same person present and verified,
 * the signature over the authenticator's data and a hash of what the browser
 * said, and its counter, which only goes up.
 *
 * ── THE KEY ─────────────────────────────────────────────────────────────────
 * A COSE key (RFC 9053), turned into the SubjectPublicKeyInfo PEM that
 * `openssl_verify()` takes: ES256 (ECDSA on P-256 with SHA-256), which every
 * passkey offers, and RS256 (RSA PKCS#1 v1.5 with SHA-256, 2048 bits or more),
 * which some Windows devices use. Nothing else is asked for or taken.
 */
final class WebAuthn
{
    public const ES256 = -7;
    public const RS256 = -257;

    /** What `pubKeyCredParams` offers, in the order of preference. */
    public const ALGORITHMS = [self::ES256, self::RS256];

    private const FLAG_UP = 0x01;   // a person was present
    private const FLAG_UV = 0x04;   // and verified
    private const FLAG_AT = 0x40;   // a new credential follows
    private const FLAG_ED = 0x80;   // extensions follow

    /** The site's origin, as a browser writes it: scheme, host, and a port only where it is not the scheme's own. */
    public static function origin(): string
    {
        return self::originAt(self::baseUrl());
    }

    /** The origin of a site at `$url`. */
    public static function originAt(string $url): string
    {
        $parts  = self::address($url);
        $scheme = $parts['scheme'];
        $port   = $parts['port'];

        return $scheme . '://' . $parts['host']
            . ($port !== null && $port !== ($scheme === 'https' ? 443 : 80) ? ':' . $port : '');
    }

    /** The name a passkey belongs to: base_url's host. */
    public static function rpId(): string
    {
        return self::address(self::baseUrl())['host'];
    }

    /**
     * Can a browser make a passkey for this site at all? On https, or on a name
     * under localhost, and not at an IP address, which browsers refuse as a
     * passkey's name.
     */
    public static function available(): bool
    {
        return self::availableAt(self::baseUrl());
    }

    /** Could a site at `$url` hold passkeys? */
    public static function availableAt(string $url): bool
    {
        $parts = self::address($url);
        $host  = $parts['host'];
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return $parts['scheme'] === 'https' || $host === 'localhost' || str_ends_with($host, '.localhost');
    }

    public static function b64u(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** base64url without padding, as the browser's script sends it; null for anything else. */
    public static function fromB64u(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1 || strlen($text) % 4 === 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }

    /**
     * A passkey being added. Returns its credential id, public key (PEM), the
     * key's algorithm and its counter.
     *
     * @return array{id: string, pem: string, alg: int, count: int}
     * @throws PasskeyRefused
     */
    public static function verifyCreation(string $clientDataJson, string $attestationObject, string $challenge): array
    {
        self::clientData($clientDataJson, 'webauthn.create', $challenge);

        try {
            $offset = 0;
            $object = Cbor::decode($attestationObject, $offset);
        } catch (\InvalidArgumentException) {
            throw new PasskeyRefused('unreadable');
        }
        if (!is_array($object) || !is_string($object['fmt'] ?? null) || !is_array($object['attStmt'] ?? null)
            || !is_string($object['authData'] ?? null) || $offset !== strlen($attestationObject)) {
            throw new PasskeyRefused('unreadable');
        }

        $data = self::authenticatorData($object['authData']);
        if ($data['credential'] === null) {
            throw new PasskeyRefused('no new passkey in it');
        }
        [$pem, $alg] = self::publicKey($data['credential']['key']);

        return ['id' => $data['credential']['id'], 'pem' => $pem, 'alg' => $alg, 'count' => $data['count']];
    }

    /**
     * A sign-in with a passkey this site keeps. Returns the counter to keep.
     *
     * @throws PasskeyRefused
     */
    public static function verifyAssertion(
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $challenge,
        string $pem,
        int $storedCount,
    ): int {
        self::clientData($clientDataJson, 'webauthn.get', $challenge);

        $data = self::authenticatorData($authenticatorData);
        if ($data['credential'] !== null) {
            throw new PasskeyRefused('unreadable');
        }

        // What the device signed: its data, then a hash of what the browser
        // said — the challenge and the page that asked.
        $signed = openssl_verify($authenticatorData . hash('sha256', $clientDataJson, true), $signature, $pem, OPENSSL_ALGO_SHA256);
        if ($signed !== 1) {
            throw new PasskeyRefused('signature does not check');
        }

        // A counter that did not go up is a copy of the device, or the same
        // answer sent twice. A device that keeps no counter sends 0 every
        // time, and is taken while what is kept is 0 too.
        $count = $data['count'];
        if (($count !== 0 || $storedCount !== 0) && $count <= $storedCount) {
            throw new PasskeyRefused('counter went back');
        }

        return $count;
    }

    /**
     * What the browser said it was doing, for which page, and with which
     * challenge: each must be this ceremony's, at this site's origin.
     *
     * @throws PasskeyRefused
     */
    private static function clientData(string $json, string $type, string $challenge): void
    {
        $data = json_decode($json, true, 8);
        if (!is_array($data) || !is_string($data['type'] ?? null) || !is_string($data['challenge'] ?? null)
            || !is_string($data['origin'] ?? null)) {
            throw new PasskeyRefused('unreadable');
        }
        if ($data['type'] !== $type) {
            throw new PasskeyRefused('not a ' . ($type === 'webauthn.get' ? 'sign-in' : 'new passkey'));
        }
        if ($challenge === '' || !hash_equals(self::b64u($challenge), $data['challenge'])) {
            throw new PasskeyRefused('old or wrong challenge');
        }
        if ($data['origin'] !== self::origin()) {
            throw new PasskeyRefused('asked by another address');
        }
        // A frame of another site's page asking on this one's behalf.
        if (($data['crossOrigin'] ?? false) === true) {
            throw new PasskeyRefused('asked from inside another site');
        }
    }

    /**
     * The authenticator's data: the hash of the site's name it was made for,
     * its flags, its counter and, when a passkey is added, the new credential.
     *
     * @return array{count: int, credential: array{id: string, key: array<int|string, mixed>}|null}
     * @throws PasskeyRefused
     */
    private static function authenticatorData(string $bytes): array
    {
        if (strlen($bytes) < 37) {
            throw new PasskeyRefused('unreadable');
        }
        if (!hash_equals(hash('sha256', self::rpId(), true), substr($bytes, 0, 32))) {
            throw new PasskeyRefused('made for another site');
        }
        $flags = ord($bytes[32]);
        if (($flags & self::FLAG_UP) === 0) {
            throw new PasskeyRefused('no one present');
        }
        if (($flags & self::FLAG_UV) === 0) {
            throw new PasskeyRefused('not verified');
        }
        $count = (int) unpack('N', substr($bytes, 33, 4))[1];

        $offset     = 37;
        $credential = null;
        try {
            if (($flags & self::FLAG_AT) !== 0) {
                if (strlen($bytes) < $offset + 18) {
                    throw new PasskeyRefused('unreadable');
                }
                $offset += 16;   // the device's model (AAGUID): not read, as the statement is not
                $length  = (int) unpack('n', substr($bytes, $offset, 2))[1];
                $offset += 2;
                if ($length < 1 || $length > 1023 || strlen($bytes) < $offset + $length) {
                    throw new PasskeyRefused('unreadable');
                }
                $id      = substr($bytes, $offset, $length);
                $offset += $length;
                $key     = Cbor::decode($bytes, $offset);
                if (!is_array($key)) {
                    throw new PasskeyRefused('unreadable');
                }
                $credential = ['id' => $id, 'key' => $key];
            }
            if (($flags & self::FLAG_ED) !== 0) {
                Cbor::decode($bytes, $offset);
            }
        } catch (\InvalidArgumentException) {
            throw new PasskeyRefused('unreadable');
        }
        if ($offset !== strlen($bytes)) {
            throw new PasskeyRefused('unreadable');
        }

        return ['count' => $count, 'credential' => $credential];
    }

    /**
     * A COSE key as a PEM `openssl_verify()` takes, and its algorithm.
     *
     * @param array<int|string, mixed> $cose
     * @return array{0: string, 1: int}
     * @throws PasskeyRefused
     */
    private static function publicKey(array $cose): array
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;

        if ($alg === self::ES256 && $kty === 2) {
            // EC2 on P-256 (crv 1): x and y as an uncompressed point. Either
            // of them a byte short or long, the point is not one OpenSSL reads.
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (($cose[-1] ?? null) !== 1 || !is_string($x) || !is_string($y)) {
                throw new PasskeyRefused('key not taken');
            }
            // SEQUENCE { SEQUENCE { id-ecPublicKey, prime256v1 }, BIT STRING 04 || x || y }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
        } elseif ($alg === self::RS256 && $kty === 3) {
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (!is_string($n) || !is_string($e) || $n === '' || $e === '') {
                throw new PasskeyRefused('key not taken');
            }
            // SEQUENCE { SEQUENCE { rsaEncryption, NULL }, BIT STRING { SEQUENCE { n, e } } }
            $der = self::der(0x30,
                self::der(0x30, hex2bin('06092a864886f70d0101010500'))
                . self::der(0x03, "\x00" . self::der(0x30, self::derInteger($n) . self::derInteger($e))));
        } else {
            throw new PasskeyRefused('key not taken');
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        // OpenSSL reads it, or it is no key: a point off the curve is refused here.
        $key     = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false) {
            throw new PasskeyRefused('key not taken');
        }
        $fits = $alg === self::ES256
            ? ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? '') === 'prime256v1'
            : ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA && (int) ($details['bits'] ?? 0) >= 2048;
        if (!$fits) {
            throw new PasskeyRefused('key not taken');
        }

        return [$pem, $alg];
    }

    /** A DER element: its tag, its length, its body. */
    private static function der(int $tag, string $body): string
    {
        $length = strlen($body);
        $said   = $length < 0x80 ? chr($length) : ($length < 0x100 ? "\x81" . chr($length) : "\x82" . pack('n', $length));

        return chr($tag) . $said . $body;
    }

    /** A positive DER INTEGER from big-endian bytes. */
    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }

    private static function baseUrl(): string
    {
        return defined('BASE_URL') ? (string) BASE_URL : '';
    }

    /**
     * A site address's scheme, host (lower case) and port.
     *
     * @return array{scheme: string, host: string, port: int|null}
     */
    private static function address(string $url): array
    {
        return [
            'scheme' => strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? '')),
            'host'   => strtolower((string) (parse_url($url, PHP_URL_HOST) ?? '')),
            'port'   => ($port = parse_url($url, PHP_URL_PORT)) !== null && $port !== false ? (int) $port : null,
        ];
    }
}
