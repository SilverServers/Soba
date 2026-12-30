<?php

declare(strict_types=1);

namespace Cms\Tickets;

/**
 * IMAP: THE FEW COMMANDS THE MAILBOX READER NEEDS, spoken directly, so the
 * reader works where PHP has no imap extension. Over TLS always, but to a
 * server on this machine (a test's stand-in), and with the certificate
 * checked.
 */
final class Imap
{
    /** @var resource|null */
    private $s = null;

    private int $tag = 0;

    private bool $canMove = false;

    public function __construct(string $host, int $port, bool $tls = true)
    {
        if (!$tls && !in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
            throw new \RuntimeException('Plain IMAP is only for a server on this machine.');
        }
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $error, 20, STREAM_CLIENT_CONNECT, $context);
        if ($s === false) {
            throw new \RuntimeException('Could not reach ' . $host . ':' . $port . ($error !== '' ? ' (' . $error . ')' : '') . '.');
        }
        stream_set_timeout($s, 60);
        $this->s = $s;
        $greeting = $this->line();
        if (!str_starts_with($greeting, '* OK')) {
            throw new \RuntimeException('The mail server did not say hello: ' . trim($greeting));
        }
    }

    public function login(string $user, string $password): void
    {
        // One try only, with what the server offers: a wrong password is never sent twice.
        $plain = false;
        foreach ($this->send('CAPABILITY') as $line) {
            $plain = $plain || preg_match('/\bAUTH=PLAIN\b/i', $line) === 1;
        }
        $refused = 'The mailbox refused the address or password.';
        $none    = null;
        if ($plain) {
            $this->send('AUTHENTICATE PLAIN', $none, base64_encode("\0" . $user . "\0" . $password), $refused);
        } else {
            $this->send('LOGIN ' . $this->quote($user) . ' ' . $this->quote($password), $none, null, $refused);
        }
        foreach ($this->send('CAPABILITY') as $line) {
            if (str_starts_with($line, '* CAPABILITY') && preg_match('/\bMOVE\b/i', $line) === 1) {
                $this->canMove = true;
            }
        }
    }

    /** @return array{0: int, 1: int} UIDVALIDITY and UIDNEXT */
    public function select(string $mailbox): array
    {
        $validity = 0;
        $next     = 0;
        foreach ($this->send('SELECT ' . $this->quote($mailbox)) as $line) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/', $line, $m) === 1) {
                $validity = (int) $m[1];
            }
            if (preg_match('/\[UIDNEXT (\d+)\]/', $line, $m) === 1) {
                $next = (int) $m[1];
            }
        }
        return [$validity, $next];
    }

    /** @return list<int> */
    public function search(string $criteria): array
    {
        $uids = [];
        foreach ($this->send('UID SEARCH ' . $criteria) as $line) {
            if (preg_match('/^\* SEARCH\b(.*)$/', $line, $m) === 1) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $u) {
                    if (ctype_digit($u)) {
                        $uids[] = (int) $u;
                    }
                }
            }
        }
        sort($uids);
        return $uids;
    }

    public function size(int $uid): int
    {
        foreach ($this->send('UID FETCH ' . $uid . ' (RFC822.SIZE)') as $line) {
            if (preg_match('/RFC822\.SIZE (\d+)/', $line, $m) === 1) {
                return (int) $m[1];
            }
        }
        return 0;
    }

    /** The whole message, without marking it read. */
    public function fetch(int $uid): string
    {
        $literal = '';
        $this->send('UID FETCH ' . $uid . ' (BODY.PEEK[])', $literal);
        return (string) $literal;
    }

    public function create(string $mailbox): void
    {
        try {
            $this->send('CREATE ' . $this->quote($mailbox));
        } catch (\RuntimeException) {
            // It is there already.
        }
    }

    public function move(int $uid, string $mailbox): void
    {
        if ($this->canMove) {
            $this->send('UID MOVE ' . $uid . ' ' . $this->quote($mailbox));
            return;
        }
        $this->send('UID COPY ' . $uid . ' ' . $this->quote($mailbox));
        $this->send('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Deleted)');
        $this->send('EXPUNGE');
    }

    public function logout(): void
    {
        try {
            $this->send('LOGOUT');
        } catch (\RuntimeException) {
        }
    }

    public function close(): void
    {
        if (is_resource($this->s)) {
            fclose($this->s);
        }
        $this->s = null;
    }

    private function quote(string $s): string
    {
        return '"' . addcslashes($s, '"\\') . '"';
    }

    private function line(): string
    {
        $line = is_resource($this->s) ? fgets($this->s) : false;
        if ($line === false) {
            throw new \RuntimeException('The mail server stopped answering.');
        }
        return $line;
    }

    /**
     * Sends one command; returns its untagged lines. A literal ({n} at a
     * line's end) is read whole into $literal; $continue is sent when the
     * server asks for more ("+").
     *
     * @return list<string>
     */
    private function send(string $command, ?string &$literal = null, ?string $continue = null, string $refused = ''): array
    {
        $tag = 'T' . (++$this->tag);
        fwrite($this->s, $tag . ' ' . $command . "\r\n");
        $lines = [];
        while (true) {
            $line = $this->line();
            if (str_starts_with($line, '+') && $continue !== null) {
                fwrite($this->s, $continue . "\r\n");
                $continue = null;
                continue;
            }
            while (preg_match('/\{(\d+)\}\r\n$/', $line, $m) === 1) {
                $need = (int) $m[1];
                $data = '';
                while (strlen($data) < $need) {
                    $chunk = fread($this->s, min(65536, $need - strlen($data)));
                    if ($chunk === false || $chunk === '') {
                        throw new \RuntimeException('The mail server stopped in the middle of a message.');
                    }
                    $data .= $chunk;
                }
                $literal = $data;
                $line    = rtrim($line) . ' ' . $this->line();
            }
            if (str_starts_with($line, $tag . ' ')) {
                if (preg_match('/^' . $tag . ' OK\b/i', $line) !== 1) {
                    throw new \RuntimeException($refused !== '' ? $refused : 'The mail server said no: ' . trim(substr($line, strlen($tag) + 1)));
                }
                return $lines;
            }
            $lines[] = rtrim($line, "\r\n");
        }
    }
}
