<?php

declare(strict_types=1);

namespace Cms\Mail;

/**
 * MAIL THROUGH MICROSOFT 365, for a site whose domain's mail is there: each
 * message is handed to Microsoft Graph, which sends it from one mailbox as
 * that mailbox's own mail. No SMTP, and no mailbox's password.
 *
 * CHOSEN IN config.php ONLY, with the app that signs in:
 *
 *     'mail_transport' => 'microsoft',
 *     'microsoft' => ['tenant_id' => …, 'client_id' => …, 'client_secret' => …,
 *                     'mailbox' => 'office@example.com'],
 *
 * The secret is never in the database, the admin, a log or the repository; the
 * site's config.php is the one place it is. Whatever the block leaves out is
 * named (`problem()`), and nothing is sent until it is there, rather than
 * going another way unsaid.
 *
 * ── TWO REQUESTS ────────────────────────────────────────────────────────────
 * The app signs in with its secret and is given a token, good for about an
 * hour; the message goes with it. The token is kept in memory, for this run of
 * PHP alone: a form's notification and its confirmation ask for one between
 * them, and no file or table ever holds one. A token Microsoft no longer takes
 * (401) is asked for again, once.
 *
 * ── THE MESSAGE IS THE ONE EVERY OTHER WAY SENDS ────────────────────────────
 * `Mailer` composes it whole, as for a mail server, and Microsoft sends it as
 * it is given: the text and its HTML, its files, Reply-To and its own headers.
 * It is kept in the mailbox's Sent Items.
 *
 * Sent is a 2xx answer (202, accepted), which names no id to trace it by.
 * Anything else is not sent: `send()` returns false and logs Microsoft's
 * reason, never the secret or a token.
 */
final class Microsoft
{
    /** Where the app signs in, and the service the message is handed to. */
    public const LOGIN = 'https://login.microsoftonline.com';
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    /** What a token is asked for: whatever the app has been granted on Graph. */
    private const SCOPE = 'https://graph.microsoft.com/.default';

    /** config.php's keys, each of which has to be there. */
    private const KEYS = ['tenant_id', 'client_id', 'client_secret', 'mailbox'];

    /** Seconds for the sign-in, for the message, and for either's connection alone. */
    private const SIGN_IN_TIMEOUT = 10;
    private const TIMEOUT = 15;
    private const CONNECT_TIMEOUT = 5;

    /** Seconds before its end that a token is no longer used. */
    private const SPARE = 60;

    /** How much of an answer a failure logs. */
    private const LOGGED = 300;

    /** @var array<string, array{token: string, until: int}> the tokens this run of PHP was given, by who asked */
    private static array $tokens = [];

    /** Why the last message was not sent, for a screen to show; '' after one that was. */
    private string $error = '';

    /** @param array<string, string> $block config.php's, trimmed */
    private function __construct(private array $block, private string $login, private string $graph)
    {
    }

    /**
     * The transport config.php chooses, or null when it chooses none
     * (`mail_transport` is not 'microsoft'). One with something left out is
     * still Microsoft's: every send then fails and says what is missing.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): ?self
    {
        if (strtolower(trim((string) ($config['mail_transport'] ?? ''))) !== 'microsoft') {
            return null;
        }
        $given = is_array($config['microsoft'] ?? null) ? $config['microsoft'] : [];
        $text  = static fn (string $key): string => is_scalar($given[$key] ?? null) ? trim((string) $given[$key]) : '';
        $block = [];
        foreach (self::KEYS as $key) {
            $block[$key] = $text($key);
        }

        // `login_url` and `graph_url` are left out of config.example.php on
        // purpose: they point the transport at a local stand-in that records
        // requests for a test. A site has no reason to set them.
        return new self($block,
            rtrim($text('login_url') !== '' ? $text('login_url') : self::LOGIN, '/'),
            rtrim($text('graph_url') !== '' ? $text('graph_url') : self::GRAPH, '/'));
    }

    /** The mailbox mail is sent from, and who it is from when nobody else is named. */
    public function mailbox(): string
    {
        return $this->block['mailbox'];
    }

    /** @return list<string> config.php's keys that say nothing */
    public function missing(): array
    {
        return array_values(array_filter(self::KEYS, fn (string $key): bool => $this->block[$key] === ''));
    }

    /** Why nothing can be sent through it, in words a screen can show; '' when it can be tried. */
    public function problem(): string
    {
        $missing = $this->missing();
        if ($missing !== []) {
            $last = array_pop($missing);

            return 'config.php names Microsoft 365 and gives it no ' . ($missing !== [] ? implode(', ', $missing) . ' or ' : '') . $last . ', so nothing can be sent';
        }

        return filter_var($this->mailbox(), FILTER_VALIDATE_EMAIL) === false
            ? 'config.php names a Microsoft 365 mailbox that is not an email address, so nothing can be sent'
            : '';
    }

    /** Why the last `send()` failed, as it was logged; '' when it did not. */
    public function error(): string
    {
        return $this->error;
    }

    /** Hand one whole message over, headers and all, as a mail server is given it. True when Microsoft took it. */
    public function send(string $message): bool
    {
        $this->error = '';
        if ($this->problem() !== '') {
            return $this->fail($this->problem());
        }
        if (!function_exists('curl_init')) {
            return $this->fail('config.php sends mail through Microsoft 365, and this server\'s PHP has no curl');
        }

        $body = base64_encode($message);
        $url  = $this->graph . '/users/' . self::segment($this->mailbox()) . '/sendMail';
        [$status, $answer, $why] = [0, '', ''];
        // TWICE AT MOST: the second time with a token asked for afresh, for
        // one Microsoft ended before its hour was up.
        foreach ([false, true] as $afresh) {
            $token = $this->token($afresh);
            if ($token === '') {
                return false;
            }
            [$status, $answer, $why] = self::post($url, ['Authorization: Bearer ' . $token, 'Content-Type: text/plain'], $body, self::TIMEOUT);
            if ($status >= 200 && $status < 300) {
                return true;
            }
            if ($status !== 401) {
                break;
            }
        }
        if ($status === 0) {
            return $this->fail('Microsoft 365 could not be reached: ' . $why);
        }

        return $this->fail('Microsoft 365 answered HTTP ' . $status . ': ' . self::reason($answer) . $this->hint($status, $answer));
    }

    /**
     * A token to send with: the one this run of PHP has, or one asked for now.
     * '' when Microsoft gave none, which `error()` then explains.
     */
    private function token(bool $afresh): string
    {
        $who  = hash('sha256', implode("\n", [$this->login, $this->block['tenant_id'], $this->block['client_id'], $this->block['client_secret']]));
        $kept = self::$tokens[$who] ?? null;
        if (!$afresh && $kept !== null && $kept['until'] > time()) {
            return $kept['token'];
        }
        unset(self::$tokens[$who]);

        [$status, $answer, $why] = self::post(
            $this->login . '/' . self::segment($this->block['tenant_id']) . '/oauth2/v2.0/token',
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query([
                'client_id'     => $this->block['client_id'],
                'scope'         => self::SCOPE,
                'client_secret' => $this->block['client_secret'],
                'grant_type'    => 'client_credentials',
            ], '', '&', PHP_QUERY_RFC3986),
            self::SIGN_IN_TIMEOUT
        );
        if ($status === 0) {
            $this->fail('Microsoft 365 could not be reached to sign in: ' . $why);

            return '';
        }
        $given = json_decode($answer, true);
        $token = is_array($given) && is_string($given['access_token'] ?? null) ? $given['access_token'] : '';
        if ($status < 200 || $status >= 300 || $token === '') {
            $this->fail('Microsoft 365 refused the app\'s sign-in (HTTP ' . $status . '): ' . ($token === '' ? self::reason($answer) : 'no reason given'));

            return '';
        }
        self::$tokens[$who] = ['token' => $token, 'until' => time() + (int) ($given['expires_in'] ?? 0) - self::SPARE];

        return $token;
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: string} the status, 0 for no answer; the answer; and curl's reason when there was none
     */
    private static function post(string $url, array $headers, string $body, int $seconds): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, '', 'curl could not start a request'];
        }
        curl_setopt_array($handle, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            // No `Expect: 100-continue`, which only makes a large message wait.
            CURLOPT_HTTPHEADER     => [...$headers, 'Expect:'],
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_TIMEOUT        => $seconds,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            // The secret, or a token, goes with it: the certificate is checked.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $answer = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $why    = curl_error($handle);
        if ($answer === false || $status === 0) {
            return [0, '', $why !== '' ? $why : 'no answer'];
        }

        return [$status, (string) $answer, ''];
    }

    /**
     * Microsoft's own reason: a refused sign-in's sentence without the trace
     * numbers after it, or the message service's code and sentence. Anything
     * else that answered is quoted, its start.
     */
    private static function reason(string $answer): string
    {
        $said  = json_decode($answer, true);
        $error = is_array($said) ? ($said['error'] ?? null) : null;
        if (is_array($error)) {
            $parts = array_filter([$error['code'] ?? '', $error['message'] ?? ''], static fn ($p): bool => is_string($p) && trim($p) !== '');
            $words = implode(': ', $parts);
        } elseif (is_string($error)) {
            $words = is_string($said['error_description'] ?? null) ? (string) preg_replace('/\s*Trace ID:.*$/s', '', $said['error_description']) : $error;
        } else {
            $words = $answer;
        }
        $words = self::oneLine(mb_strcut($words, 0, self::LOGGED, 'UTF-8'));

        return $words !== '' ? $words : 'no reason given';
    }

    /** What to put right, after the two refusals whose own words do not say it. */
    private function hint(int $status, string $answer): string
    {
        return match (true) {
            str_contains($answer, 'ErrorSendAsDenied') => ' Exchange does not let ' . $this->mailbox() . ' send as the From address.',
            $status === 403                            => ' The app needs the Mail.Send application permission, with an administrator\'s consent, for ' . $this->mailbox() . '.',
            default                                    => '',
        };
    }

    /** Not sent, and why: kept for `error()` and logged. */
    private function fail(string $why): bool
    {
        $this->error = $this->clean($why);
        error_log('CMS mail error: ' . $this->error);

        return false;
    }

    /** One part of an address, "@" as it is. */
    private static function segment(string $part): string
    {
        return str_replace('%40', '@', rawurlencode($part));
    }

    /** Text with no line break or control character in it. */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }

    /** What is logged: one line, and never the secret or a token, whatever an answer echoes. */
    private function clean(string $text): string
    {
        $secret = $this->block['client_secret'];
        $hidden = array_filter([$secret, rawurlencode($secret), urlencode($secret), ...array_column(self::$tokens, 'token')], static fn (string $s): bool => $s !== '');

        return self::oneLine(str_replace($hidden, '[hidden]', $text));
    }
}
