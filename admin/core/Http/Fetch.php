<?php

declare(strict_types=1);

namespace Cms\Http;

use Cms\Models\Media;

/**
 * A FILE FROM ANOTHER SERVER, fetched with care: the WordPress import's
 * pictures and files (`Content\WordPressImport`), and a type's feed and the
 * pictures of its posts (`Content\FeedImport`).
 *
 * Only http(s), only a server on the public internet (a private address,
 * this server's own and the cloud's are refused, unless config.php's
 * `import_private_hosts` names the host), connected to the address that was
 * checked, a redirect checked again, and no more than the library takes
 * (`Media::maxFileSize()`).
 */
final class Fetch
{
    private const TIMEOUT   = 20;
    private const REDIRECTS = 3;

    /** @var (callable(string, string): ?string)|null in the network's place, when set (`useWire()`) */
    private static $wire = null;

    /** Put something in the network's place: given a URL and a file, it fills the file or says why not. */
    public static function useWire(?callable $wire): void
    {
        self::$wire = $wire;
    }

    /**
     * Fetch `$url` into `$to`: null when it is there, or why not, in words.
     * `$agent` is the User-Agent the other server's log sees, and `$landed`
     * the address the file came from, after any redirect.
     */
    public static function toFile(string $url, string $to, string $agent, ?string &$landed = null): ?string
    {
        $landed = $url;
        if (self::$wire !== null) {
            return (self::$wire)($url, $to);
        }
        for ($hop = 0; $hop <= self::REDIRECTS; $hop++) {
            $parts = parse_url($url);
            $host  = strtolower((string) ($parts['host'] ?? ''));
            $https = strtolower((string) ($parts['scheme'] ?? '')) === 'https';
            if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || $host === '') {
                return 'its address is not a web address';
            }
            $ip = self::address($host);
            if ($ip === null) {
                return 'its server could not be found, or is not on the public internet';
            }
            $port   = (int) ($parts['port'] ?? ($https ? 443 : 80));
            $target = ($https ? 'https' : 'http') . '://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port
                . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET', 'timeout' => self::TIMEOUT, 'follow_location' => 0, 'ignore_errors' => true,
                    'header' => 'Host: ' . $host . (isset($parts['port']) ? ':' . $port : '') . "\r\nUser-Agent: " . $agent . "\r\n",
                ],
                'ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $in = @fopen($target, 'rb', false, $ctx);
            if ($in === false) {
                $err = error_get_last();
                return 'its server did not answer' . ($err !== null ? ' (' . mb_substr((string) preg_replace('/^fopen\([^)]*\): /', '', (string) $err['message']), 0, 100) . ')' : '');
            }
            $meta   = stream_get_meta_data($in);
            $lines  = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
            $status = 0;
            $next   = null;
            foreach ($lines as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $s) === 1) {
                    $status = (int) $s[1];
                    $next   = null;
                } elseif (preg_match('/^Location:\s*(.+)$/i', (string) $line, $l) === 1) {
                    $next = trim($l[1]);
                }
            }
            if ($status >= 300 && $status < 400 && $next !== null) {
                fclose($in);
                $url    = self::resolve($url, $next);
                $landed = $url;
                continue;
            }
            if ($status !== 200) {
                fclose($in);
                return 'its server answered ' . ($status > 0 ? $status : 'nothing');
            }
            $out = fopen($to, 'wb');
            if ($out === false) {
                fclose($in);
                return 'it could not be written here';
            }
            $bytes = 0;
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    break;
                }
                $bytes += strlen($chunk);
                if ($bytes > Media::maxFileSize()) {
                    fclose($in);
                    fclose($out);
                    @unlink($to);
                    return 'it is larger than the library\'s ' . Media::sizeInWords(Media::maxFileSize());
                }
                fwrite($out, $chunk);
            }
            fclose($in);
            fclose($out);
            return null;
        }
        return 'it is redirected too many times';
    }

    /** `$location` made whole against the address `$base`: a redirect's, or a link's on a page. */
    public static function resolve(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($p['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($p['path'] ?? '/'));
        return $origin . $dir . $location;
    }

    /** The public address to connect to for a host, or null. */
    private static function address(string $host): ?string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (@gethostbynamel($host) ?: []);
        if ($ips === []) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                if (isset($r['ipv6'])) {
                    $ips[] = (string) $r['ipv6'];
                }
            }
        }
        if ($ips === []) {
            return null;
        }
        $private = in_array($host, (array) (self::config()['import_private_hosts'] ?? []), true);
        $flags   = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        foreach ($ips as $ip) {
            if (!$private && filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
                return null;   // one private answer is enough to refuse: a name is not trusted half-way
            }
        }
        return $ips[0];
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        static $config = null;
        if ($config === null) {
            $read   = defined('ROOT_PATH') ? \Cms\Site\ConfigFile::read(ROOT_PATH . '/config/config.php') : null;
            $config = is_array($read) ? $read : [];
        }
        return $config;
    }
}
