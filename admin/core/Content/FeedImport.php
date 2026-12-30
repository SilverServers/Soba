<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Http\Fetch;
use Cms\Models\Media;
use Cms\Models\MediaRejected;
use Cms\Models\Meta;
use Cms\Models\Option;
use Cms\Models\Post;
use PDO;
use RuntimeException;

/**
 * POSTS BROUGHT IN FROM A FEED. A type whose settings name a publication (a
 * Substack's address, at its own domain too) or a feed's own address, RSS or
 * Atom, takes each post new to it as an entry published there.
 *
 * READ ON THE TIMETABLE, at most once an hour (`EVERY`): by
 * `admin/bin/run-due.php`, by visits as backups are (`onVisit()`), and by
 * Check now on the type's list. The fetch is the one the WordPress import
 * uses (`Http\Fetch`), and the feed is read with nothing in it looked up
 * elsewhere (`parse()`).
 *
 * EACH POST NEW TO THE TYPE becomes an entry: its title, its date as the
 * entry's date, its description as the excerpt, as plain text (its start,
 * where a feed sends a post's whole text there: `excerpt()`), its link as
 * `_offsite_url` and its source as `_offsite_source`: Substack where the feed
 * says it comes from Substack, else the feed's own title. Its picture is
 * copied into the library, named for the post, and set as the featured image,
 * never hotlinked. It arrives Published, or Private for review, as the type
 * says.
 *
 * NONE COMES TWICE. A post is known by its GUID, else its link (`feed_items`,
 * migration 181), and a known post is never touched again: an entry edited on
 * the site keeps its edits, and a deleted one is remembered and never comes
 * back.
 */
final class FeedImport
{
    /** How often a type's feed is read, at most: an hour. */
    public const EVERY = 3600;

    /** A feed failing this long is listed by System health: a day. */
    public const FAILING = 86400;

    /** What a new post arrives as, by the type's choice. */
    public const STATUSES = ['published' => 'Published', 'private' => 'Private, for review'];

    /** When a visit last looked for a feed that is due (`claim()`). */
    public const RAN_KEY = 'feeds_checked_at';

    /** How often a visit looks. */
    private const LOOK = 600;

    /** Each type's last read, under this and its key (`state()`). */
    private const STATE = 'feed_read:';

    /** How long one read of the timetable's may spend making entries; the rest wait for the next look. */
    private const BUDGET = 30.0;

    /**
     * An excerpt's length at most, in characters. A longer description is a
     * post's whole text, as some feeds send it, and is cut there (`excerpt()`).
     */
    private const EXCERPT = 300;

    // XML namespaces a feed's elements are known by.
    private const ATOM    = 'http://www.w3.org/2005/Atom';
    private const RSS1    = 'http://purl.org/rss/1.0/';
    private const CONTENT = 'http://purl.org/rss/1.0/modules/content/';
    private const DC      = 'http://purl.org/dc/elements/1.1/';
    private const RDF     = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

    // ----------------------------------------------------------------
    // Which types bring in posts
    // ----------------------------------------------------------------

    /**
     * A type's feed, or null when it brings in nothing: `from`, the address
     * its settings name; `status`, what a new post arrives as; `by`, the
     * account that saved it on the type's screen, which its entries are
     * written as.
     *
     * @param array<string, mixed> $type a `Registry` definition
     * @return array{from: string, status: string, by: ?int}|null
     */
    public static function of(array $type): ?array
    {
        $feed = $type['feed'] ?? null;
        $from = is_array($feed) ? trim((string) ($feed['from'] ?? '')) : '';
        if ($from === '') {
            return null;
        }
        return [
            'from'   => $from,
            'status' => ($feed['status'] ?? '') === 'published' ? 'published' : 'private',
            'by'     => isset($feed['by']) && (int) $feed['by'] > 0 ? (int) $feed['by'] : null,
        ];
    }

    /** @return array<string, array{from: string, status: string, by: ?int}> each type that brings in posts, by key */
    public static function types(): array
    {
        $out = [];
        foreach (Registry::all() as $key => $type) {
            $feed = self::of($type);
            if ($feed !== null) {
                $out[(string) $key] = $feed;
            }
        }
        return $out;
    }

    /**
     * Whether an address is one a type may name: http(s), with a host, and no
     * longer than the column. Nothing is fetched.
     */
    public static function isAddress(string $from): bool
    {
        $p = parse_url($from);
        return is_array($p) && in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)
            && (string) ($p['host'] ?? '') !== '' && strlen($from) <= 2048 && !preg_match('/\s/', $from);
    }

    // ----------------------------------------------------------------
    // On a visit, and on the timetable
    // ----------------------------------------------------------------

    /** On every visit: nothing when no type brings in posts, one read when none is due, the reading after the page when one is. */
    public static function onVisit(): void
    {
        if (self::types() === [] || \Cms\Update\Updater::isProbe($_SERVER)) {
            return;
        }
        if (time() - (int) (Option::get(self::RAN_KEY, '0') ?? '0') < self::LOOK) {
            return;
        }
        register_shutdown_function([self::class, 'due']);
    }

    /** The feeds that are due, read, when this request wins the claim to it. Never throws: a feed that fails must not become a broken page. */
    public static function due(): void
    {
        try {
            if (!self::claim()) {
                return;
            }
            if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
            }
            @set_time_limit(120);
            self::readDue();
        } catch (\Throwable $e) {
            error_log('CMS feeds: ' . $e->getMessage());
        }
    }

    /**
     * Each feed that is due, read: one never read, one whose address has
     * changed, one with posts left waiting by its last read, and one last
     * read an hour ago or more.
     *
     * @return array<string, array<string, mixed>> each read, by the type's key
     */
    public static function readDue(?int $now = null): array
    {
        $now = $now ?? time();
        $out = [];
        foreach (self::types() as $key => $feed) {
            $last = self::state($key);
            if ($last !== null && ($last['from'] ?? '') === $feed['from'] && (int) ($last['more'] ?? 0) === 0
                && $now - (int) ($last['at'] ?? 0) < self::EVERY) {
                continue;
            }
            $out[$key] = self::read($key);
        }
        return $out;
    }

    /** One visit at a time, every ten minutes at most, as `Site\Backups` claims its turn. */
    private static function claim(): bool
    {
        $db   = Database::getInstance();
        $now  = time();
        $read = $db->prepare('SELECT option_value FROM options WHERE option_key = :k');
        $read->execute([':k' => self::RAN_KEY]);
        $last = $read->fetchColumn();
        if ($last === false) {
            $stmt = $db->prepare('INSERT IGNORE INTO options (option_key, option_value) VALUES (:k, :v)');
            $stmt->execute([':k' => self::RAN_KEY, ':v' => (string) $now]);
            return $stmt->rowCount() === 1;
        }
        if ($now - (int) $last < self::LOOK) {
            return false;
        }
        $stmt = $db->prepare('UPDATE options SET option_value = :v WHERE option_key = :k AND option_value <=> :was');
        $stmt->execute([':v' => (string) $now, ':k' => self::RAN_KEY, ':was' => $last]);
        return $stmt->rowCount() === 1;
    }

    // ----------------------------------------------------------------
    // A read
    // ----------------------------------------------------------------

    /**
     * Read a type's feed now, and make each post new to the type an entry.
     * Never throws: what went wrong is the read's `error`, in words. The read
     * is kept (`state()`) and returned: `at`; `ok_at`, the last read that
     * worked; `failing_since`, the first of the reads failing since;
     * `feed`, the feed's own address; `source`; `came`, the entries made
     * (`id`, `title`, and `picture` saying why it has none when its picture
     * could not be copied); `skipped`, posts not made and why; `more`, posts
     * left for the next read.
     *
     * @return array<string, mixed>
     */
    public static function read(string $key, float $seconds = self::BUDGET): array
    {
        $type = Registry::get($key);
        $feed = $type !== null ? self::of($type) : null;
        $was  = self::state($key) ?? [];
        $now  = time();
        $read = [
            'from' => $feed['from'] ?? '', 'at' => $now, 'ok_at' => $was['ok_at'] ?? null, 'failing_since' => null,
            'error' => '', 'feed' => '', 'source' => '', 'came' => [], 'skipped' => [], 'more' => 0,
        ];
        try {
            if ($feed === null) {
                throw new RuntimeException('This type brings in no posts.');
            }
            [$address, $parsed] = self::find($feed['from']);
            $read['feed']   = $address;
            $read['source'] = self::source($parsed['channel'], $address);
            self::make($key, $feed, $parsed['items'], $read, $seconds);
            $read['ok_at'] = $now;
        } catch (RuntimeException $e) {
            $read['error']         = $e->getMessage();
            $read['failing_since'] = isset($was['failing_since']) ? (int) $was['failing_since'] : $now;
        } catch (\Throwable $e) {
            error_log('CMS feeds: ' . $key . ': ' . $e->getMessage());
            $read['error']         = 'It could not be read here: ' . $e->getMessage();
            $read['failing_since'] = isset($was['failing_since']) ? (int) $was['failing_since'] : $now;
        }
        Option::set(self::STATE . $key, (string) json_encode($read, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $read;
    }

    /** A type's last read, as `read()` returned it, or null when it has had none. @return array<string, mixed>|null */
    public static function state(string $key): ?array
    {
        $raw   = Option::get(self::STATE . $key);
        $state = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($state) ? $state : null;
    }

    /**
     * The feed an address names, read: the address itself when it is a feed;
     * else, it being a page, the feed the page names in its head (`<link
     * rel="alternate">`, as every reader looks for it), else its `/feed`, a
     * Substack publication's own.
     *
     * @return array{0: string, 1: array{channel: array<string, string>, items: list<array<string, string>>}}
     * @throws RuntimeException why not, in words
     */
    private static function find(string $from): array
    {
        if (!self::isAddress($from)) {
            throw new RuntimeException('"' . $from . '" is not a web address.');
        }
        $temp = self::temp();
        try {
            $landed = $from;
            $why    = Fetch::toFile($from, $temp, self::agent(), $landed);
            if ($why !== null) {
                throw new RuntimeException($from . ' could not be read: ' . $why . '.');
            }
            if (self::isFeed($temp)) {
                return [$from, self::parse($temp)];
            }
            // A PAGE: the feed it names, else its /feed.
            $named   = self::named((string) @file_get_contents($temp, false, null, 0, 1048576), (string) $landed);
            $address = $named ?? rtrim((string) preg_replace('/[?#].*$/', '', (string) $landed), '/') . '/feed';
            $why     = Fetch::toFile($address, $temp, self::agent());
            if ($why === null && self::isFeed($temp)) {
                return [$address, self::parse($temp)];
            }
            throw new RuntimeException($named !== null
                ? $from . ' names a feed at ' . $address . ', but ' . ($why !== null ? 'it could not be read: ' . $why . '.' : 'that is not one.')
                : $from . ' is a page that names no feed, and it has none at ' . $address . '.');
        } finally {
            @unlink($temp);
        }
    }

    /** Whether the file begins as an RSS or Atom feed does, after any declaration, stylesheet, comment and DOCTYPE. */
    private static function isFeed(string $path): bool
    {
        $head = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) @file_get_contents($path, false, null, 0, 8192));
        // A DOCTYPE BEFORE THE ROOT IS LET THROUGH HERE, so that `parse()` refuses it in its own words.
        return preg_match('#^\s*(<\?[^>]*\?>\s*|<!--.*?-->\s*|<!DOCTYPE[^\[>]*(\[.*?\])?\s*>\s*)*<(rss|feed|rdf:RDF)\b#si', $head) === 1;
    }

    /** The feed a page names in its head, made a whole address, or null. */
    private static function named(string $html, string $page): ?string
    {
        if (preg_match_all('/<link\b[^>]*>/i', $html, $links) < 1) {
            return null;
        }
        foreach ($links[0] as $tag) {
            $attr = [];
            if (preg_match_all('/([a-z-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $a) {
                    $attr[strtolower($a[1])] = html_entity_decode($a[3] !== '' ? $a[3] : ($a[4] ?? '') . ($a[5] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
            $rel  = ' ' . strtolower($attr['rel'] ?? '') . ' ';
            $type = strtolower(trim($attr['type'] ?? ''));
            if (str_contains($rel, ' alternate ') && in_array($type, ['application/rss+xml', 'application/atom+xml'], true)
                && trim($attr['href'] ?? '') !== '') {
                return Fetch::resolve($page, trim($attr['href']));
            }
        }
        return null;
    }

    // ----------------------------------------------------------------
    // The feed, parsed
    // ----------------------------------------------------------------

    /**
     * RSS 2.0, RSS 1.0 or Atom, read as a stream, a post at a time.
     *
     * NOTHING IN THE FEED IS LOOKED UP ELSEWHERE. A feed with a DOCTYPE is
     * refused before anything after it is read (no feed needs one, and it is
     * where an entity that expands to gigabytes, or one that reads a file of
     * this server's, would be declared), and the parser loads nothing from the
     * network.
     *
     * The channel: `title`, `generator`, `link`. Each post: `title`, `link`,
     * `guid`, `date` (UTC, `Y-m-d H:i:s`, or ''), `summary` (plain text),
     * `picture` (an address, or ''), newest first as the feed has them.
     *
     * @return array{channel: array<string, string>, items: list<array<string, string>>}
     * @throws RuntimeException the feed cannot be read, said in a sentence
     */
    public static function parse(string $path): array
    {
        $reader = new \XMLReader();
        $old    = libxml_use_internal_errors(true);
        libxml_clear_errors();
        if (!$reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
            libxml_use_internal_errors($old);
            throw new RuntimeException('The feed could not be opened.');
        }
        $channel = ['title' => '', 'generator' => '', 'link' => ''];
        $items   = [];
        $atom    = null;
        try {
            $moved = false;
            while ($moved || self::advance($reader)) {
                $moved = false;
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    throw new RuntimeException('The feed declares a DOCTYPE, which no feed needs, so it is not read.');
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($atom === null) {
                    $atom = $reader->localName === 'feed' && $reader->namespaceURI === self::ATOM;
                    if (!$atom && !in_array($reader->localName, ['rss', 'RDF'], true)) {
                        throw new RuntimeException('That is not an RSS or Atom feed.');
                    }
                    continue;
                }
                $name = $reader->localName;
                $ns   = (string) $reader->namespaceURI;
                if (($atom && $name === 'entry' && $ns === self::ATOM) || (!$atom && $name === 'item' && in_array($ns, ['', self::RSS1], true))) {
                    $node = $reader->expand();
                    if ($node instanceof \DOMElement) {
                        $items[] = $atom ? self::entry($node) : self::item($node);
                    }
                    $moved = $reader->next();
                    continue;
                }
                // THE CHANNEL'S OWN FACTS: the children of <channel>, or of Atom's <feed>.
                if ($reader->depth === ($atom ? 1 : 2) && in_array($name, ['title', 'generator', 'link'], true)
                    && in_array($ns, ['', self::RSS1, self::ATOM], true)) {
                    if ($name === 'link' && $atom) {
                        $rel = (string) $reader->getAttribute('rel');
                        if (in_array($rel, ['', 'alternate'], true) && $channel['link'] === '') {
                            $channel['link'] = trim((string) $reader->getAttribute('href'));
                        }
                        continue;
                    }
                    if ($channel[$name] === '') {
                        $channel[$name] = self::plain($reader->readString());
                    }
                }
            }
            $fatal = array_values(array_filter(libxml_get_errors(), static fn (\LibXMLError $e): bool => $e->level >= LIBXML_ERR_ERROR));
            if ($fatal !== []) {
                throw new RuntimeException(sprintf('The feed is not whole: line %d says "%s".', $fatal[0]->line, trim($fatal[0]->message)));
            }
            if ($atom === null) {
                throw new RuntimeException('That is not an RSS or Atom feed.');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        return ['channel' => $channel, 'items' => $items];
    }

    /** `read()` that stops on a file cut short instead of looping on it. */
    private static function advance(\XMLReader $reader): bool
    {
        $ok   = @$reader->read();
        $last = libxml_get_last_error();
        return $ok && !($last instanceof \LibXMLError && $last->level === LIBXML_ERR_FATAL);
    }

    /** An RSS `<item>`. @return array<string, string> */
    private static function item(\DOMElement $node): array
    {
        $out  = ['title' => '', 'link' => '', 'guid' => '', 'date' => '', 'summary' => '', 'picture' => ''];
        $html = '';
        $pics = [];
        foreach ($node->childNodes as $c) {
            if (!$c instanceof \DOMElement) {
                continue;
            }
            $ns   = (string) $c->namespaceURI;
            $core = in_array($ns, ['', self::RSS1], true);
            switch (true) {
                case $core && $c->localName === 'title':
                    $out['title'] = self::plain($c->textContent);
                    break;
                case $core && $c->localName === 'link':
                    $out['link'] = trim($c->textContent);
                    break;
                case $core && $c->localName === 'guid':
                    $out['guid'] = trim($c->textContent);
                    if ($out['link'] === '' && strtolower($c->getAttribute('isPermaLink')) !== 'false' && preg_match('#^https?://#i', $out['guid']) === 1) {
                        $out['link'] = $out['guid'];
                    }
                    break;
                case $core && $c->localName === 'pubDate':
                case $ns === self::DC && $c->localName === 'date':
                    $out['date'] = $out['date'] !== '' ? $out['date'] : self::utc($c->textContent);
                    break;
                case $core && $c->localName === 'description':
                    $out['summary'] = self::plain($c->textContent);
                    $html = $html !== '' ? $html : $c->textContent;
                    break;
                case $ns === self::CONTENT && $c->localName === 'encoded':
                    $html = $c->textContent;
                    break;
                case $core && $c->localName === 'enclosure' && self::isPicture($c->getAttribute('type'), $c->getAttribute('url')):
                    $pics[2] ??= trim($c->getAttribute('url'));
                    break;
                default:
                    self::media($c, $pics);
            }
        }
        if ($out['guid'] === '' && $node->hasAttributeNS(self::RDF, 'about')) {
            $out['guid'] = trim($node->getAttributeNS(self::RDF, 'about'));
        }
        $out['picture'] = self::firstPicture($pics, $html, $out['link']);
        return $out;
    }

    /** An Atom `<entry>`. @return array<string, string> */
    private static function entry(\DOMElement $node): array
    {
        $out     = ['title' => '', 'link' => '', 'guid' => '', 'date' => '', 'summary' => '', 'picture' => ''];
        $html    = '';
        $pics    = [];
        $updated = '';
        foreach ($node->childNodes as $c) {
            if (!$c instanceof \DOMElement) {
                continue;
            }
            $atom = $c->namespaceURI === self::ATOM;
            switch (true) {
                case $atom && $c->localName === 'title':
                    $out['title'] = self::plain($c->textContent);
                    break;
                case $atom && $c->localName === 'link':
                    $rel = $c->getAttribute('rel');
                    if (in_array($rel, ['', 'alternate'], true) && $out['link'] === '') {
                        $out['link'] = trim($c->getAttribute('href'));
                    } elseif ($rel === 'enclosure' && self::isPicture($c->getAttribute('type'), $c->getAttribute('href'))) {
                        $pics[2] ??= trim($c->getAttribute('href'));
                    }
                    break;
                case $atom && $c->localName === 'id':
                    $out['guid'] = trim($c->textContent);
                    break;
                case $atom && $c->localName === 'published':
                    $out['date'] = self::utc($c->textContent);
                    break;
                case $atom && $c->localName === 'updated':
                    $updated = self::utc($c->textContent);
                    break;
                case $atom && $c->localName === 'summary':
                    $out['summary'] = self::plain($c->textContent);
                    $html = $html !== '' ? $html : $c->textContent;
                    break;
                case $atom && $c->localName === 'content':
                    $html = $c->textContent;
                    break;
                default:
                    self::media($c, $pics);
            }
        }
        $out['date']    = $out['date'] !== '' ? $out['date'] : $updated;
        $out['picture'] = self::firstPicture($pics, $html, $out['link']);
        return $out;
    }

    /** Media RSS's pictures: `<media:content>` first, then `<media:thumbnail>`, a `<media:group>`'s too. @param array<int, string> $pics */
    private static function media(\DOMElement $c, array &$pics): void
    {
        if (!str_starts_with((string) $c->namespaceURI, 'http://search.yahoo.com/mrss')) {
            return;
        }
        if ($c->localName === 'group') {
            foreach ($c->childNodes as $g) {
                if ($g instanceof \DOMElement) {
                    self::media($g, $pics);
                }
            }
        } elseif ($c->localName === 'content' && ($c->getAttribute('medium') === 'image' || self::isPicture($c->getAttribute('type'), $c->getAttribute('url')))) {
            $pics[0] ??= trim($c->getAttribute('url'));
        } elseif ($c->localName === 'thumbnail' && trim($c->getAttribute('url')) !== '') {
            $pics[1] ??= trim($c->getAttribute('url'));
        }
    }

    /** A picture's type, or else its address, says it is one. */
    private static function isPicture(string $type, string $url): bool
    {
        $type = strtolower(trim($type));
        if ($type !== '') {
            return str_starts_with($type, 'image/');
        }
        return preg_match('#\.(jpe?g|png|gif|webp|avif)(\?|$)#i', $url) === 1;
    }

    /** The post's picture: Media RSS's, then an enclosure's, then the first picture in its text. @param array<int, string> $pics */
    private static function firstPicture(array $pics, string $html, string $link): string
    {
        ksort($pics);
        foreach ($pics as $url) {
            if ($url !== '') {
                return $link !== '' ? Fetch::resolve($link, $url) : $url;
            }
        }
        if (preg_match('/<img\b[^>]*\bsrc\s*=\s*("([^"]+)"|\'([^\']+)\')/i', $html, $m) === 1) {
            $src = html_entity_decode($m[2] !== '' ? $m[2] : $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!str_starts_with(strtolower($src), 'data:')) {
                return $link !== '' ? Fetch::resolve($link, $src) : $src;
            }
        }
        return '';
    }

    /** Text with any markup taken out and its entities read: a title or a description, as plain text. */
    private static function plain(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * A post's description as its excerpt, which every card prints whole: as
     * it is, or, longer than `EXCERPT`, its start, cut at the last space
     * within it (at the length itself, for text written without spaces) and
     * ending with "…". Empty is null, as an editor's empty excerpt is.
     */
    private static function excerpt(string $summary): ?string
    {
        if ($summary === '') {
            return null;
        }
        if (mb_strlen($summary) <= self::EXCERPT) {
            return $summary;
        }
        $cut   = mb_substr($summary, 0, self::EXCERPT);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false ? mb_substr($cut, 0, $space) : $cut, ' ,;:') . '…';
    }

    /** A feed's date (RFC 822 or ISO 8601) in UTC, or '' when it is not one. */
    private static function utc(string $date): string
    {
        $date = trim($date);
        if ($date === '') {
            return '';
        }
        try {
            $at = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return '';
        }
        $year = (int) $at->format('Y');
        return $year >= 1970 && $year <= 9999 ? $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : '';
    }

    /** Who the posts are by: Substack, where the feed says so, else the feed's own title, else its host. @param array<string, string> $channel */
    private static function source(array $channel, string $address): string
    {
        $host = strtolower((string) parse_url($address, PHP_URL_HOST));
        if (stripos($channel['generator'], 'substack') !== false || str_ends_with($host, '.substack.com')) {
            return 'Substack';
        }
        if ($channel['title'] !== '') {
            return mb_substr($channel['title'], 0, 120);
        }
        return (string) preg_replace('/^www\./', '', $host);
    }

    // ----------------------------------------------------------------
    // The entries
    // ----------------------------------------------------------------

    /**
     * Each post new to the type, oldest first, made an entry; a known one
     * left as it is.
     *
     * @param array{from: string, status: string, by: ?int} $feed
     * @param list<array<string, string>> $items
     * @param array<string, mixed> $read
     */
    private static function make(string $key, array $feed, array $items, array &$read, float $seconds): void
    {
        $db     = Database::getInstance();
        $until  = microtime(true) + $seconds;
        $author = null;
        foreach (array_reverse($items) as $item) {
            $title = mb_substr($item['title'], 0, 255);
            $known = $item['guid'] !== '' ? $item['guid'] : $item['link'];
            if ($known === '') {
                $read['skipped'][] = ['title' => $title, 'why' => 'it has no GUID or link to know it by'];
                continue;
            }
            // NO LINK, NO LINK HASH: NULL matches nothing, where the empty
            // string's hash would match every other item without one.
            $linkHash = $item['link'] !== '' ? hash('sha256', $item['link']) : null;
            $seen = $db->prepare('SELECT 1 FROM feed_items WHERE type_key = ? AND (guid_hash = ? OR link_hash = ?) LIMIT 1');
            $seen->execute([$key, hash('sha256', $known), $linkHash]);
            if ($seen->fetchColumn() !== false) {
                continue;
            }
            if ($title === '') {
                $read['skipped'][] = ['title' => $item['link'], 'why' => 'it has no title'];
                continue;
            }
            if (!str_starts_with(strtolower($item['link']), 'https://')) {
                $read['skipped'][] = ['title' => $title, 'why' => $item['link'] === '' ? 'it has no link' : 'its link is not an https address'];
                continue;
            }
            if (microtime(true) > $until) {
                $read['more']++;
                continue;
            }

            // THE CLAIM: one read makes it, however many run at once.
            $claim = $db->prepare('INSERT IGNORE INTO feed_items (type_key, guid_hash, link_hash, guid, link, came_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
            $claim->execute([$key, hash('sha256', $known), $linkHash, mb_substr($known, 0, 2048), mb_substr($item['link'], 0, 2048)]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $claimId = (int) $db->lastInsertId();
            $picture = null;
            try {
                $author ??= self::author($feed['by']);
                $slug     = Post::generateSlug($title);
                $why      = null;
                if ($item['picture'] !== '') {
                    [$picture, $why] = self::picture($item['picture'], $slug, $author);
                }
                $id = Post::create([
                    'post_type' => $key, 'title' => $title, 'slug' => $slug, 'content' => '',
                    'excerpt' => self::excerpt($item['summary']),
                    'status' => $feed['status'], 'published_at' => $item['date'] !== '' ? $item['date'] : gmdate('Y-m-d H:i:s'),
                    'featured_image_id' => $picture, 'author_id' => $author,
                ]);
                Meta::set($id, '_offsite_url', $item['link']);
                Meta::set($id, '_offsite_source', (string) $read['source']);
                $db->prepare('UPDATE feed_items SET post_id = ? WHERE id = ?')->execute([$id, $claimId]);
                $read['came'][] = ['id' => $id, 'title' => $title] + ($why !== null ? ['picture' => $why] : []);
            } catch (\Throwable $e) {
                // NOT KNOWN AFTER ALL: the next read tries it again.
                $db->prepare('DELETE FROM feed_items WHERE id = ?')->execute([$claimId]);
                if ($picture !== null) {
                    Media::delete($picture);
                }
                error_log('CMS feeds: ' . $key . ': ' . $e->getMessage());
                $read['skipped'][] = ['title' => $title, 'why' => 'it could not be made here: ' . $e->getMessage()];
            }
        }
    }

    /**
     * The account a type's entries are written as: the one that saved its
     * feed on the type's screen, while it is there and not suspended; else
     * the site's first administrator.
     */
    private static function author(?int $by): int
    {
        $db = Database::getInstance();
        if ($by !== null) {
            $stmt = $db->prepare('SELECT id FROM users WHERE id = ? AND suspended_at IS NULL');
            $stmt->execute([$by]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }
        $id = $db->query("SELECT id FROM users WHERE role = 'admin' AND suspended_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();
        if ($id === false) {
            throw new RuntimeException('the site has no administrator to write it as');
        }
        return (int) $id;
    }

    /**
     * A post's picture, copied into the library and named for the post.
     *
     * @return array{0: ?int, 1: ?string} its id in the library, or why it is not there
     */
    private static function picture(string $url, string $slug, int $author): array
    {
        $temp = self::temp();
        try {
            $why = Fetch::toFile($url, $temp, self::agent());
            if ($why !== null) {
                return [null, 'The picture could not be copied: ' . $why . '.'];
            }
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($temp);
            $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'][$mime] ?? null;
            if ($ext === null) {
                return [null, 'The picture is not one the library keeps (' . $mime . ').'];
            }
            return [Media::importFile($temp, ['original_name' => $slug . '.' . $ext, 'uploaded_by' => $author]), null];
        } catch (MediaRejected $e) {
            return [null, 'The library refused the picture: ' . rtrim($e->getMessage(), '.') . '.'];
        } catch (\Throwable $e) {
            return [null, 'The picture could not be kept: ' . rtrim($e->getMessage(), '.') . '.'];
        } finally {
            @unlink($temp);
        }
    }

    // ----------------------------------------------------------------
    // Said on screens
    // ----------------------------------------------------------------

    /**
     * Each type's feed as a row of Tools → System health: where from and its
     * last read, needing attention once it has failed for a day.
     *
     * @return array<string, array{label: string, value: string, status: string, hint: string}>
     */
    public static function rows(?int $now = null): array
    {
        $now = $now ?? time();
        $out = [];
        foreach (self::types() as $key => $feed) {
            $last    = self::state($key);
            $since   = $last['failing_since'] ?? null;
            $failing = $since !== null && $now - (int) $since >= self::FAILING;
            $type    = Registry::get($key) ?? [];
            $out['feed:' . $key] = [
                'label'  => (string) ($type['label'] ?? $key),
                'value'  => $last === null ? 'Not read yet.' : self::sentence($last),
                'status' => $failing ? 'warning' : 'ok',
                'hint'   => $failing
                    ? 'Failing since ' . Dates::stamp((int) $since) . '. Check the address in its Bring in posts from (Structure → Content types), then Check now on its list.'
                    : 'From ' . $feed['from'] . '.',
            ];
        }
        return $out;
    }

    /** A read in words, as System health says it: "Read Dec 4, 2026, 10:05 AM: 2 new posts.", or what went wrong. */
    public static function sentence(array $read): string
    {
        $when = 'Read ' . Dates::stamp((int) ($read['at'] ?? 0));
        return ($read['error'] ?? '') !== '' ? $when . ': ' . (string) $read['error'] : $when . ': ' . self::brought($read) . '.';
    }

    /**
     * A read as its type's list says it, beside Last read: when, and what it
     * brought. A read that failed is its time alone: the alert above the list
     * says why.
     *
     * @param array<string, mixed> $read
     */
    public static function lastRead(array $read): string
    {
        $when = Dates::stamp((int) ($read['at'] ?? 0));
        return ($read['error'] ?? '') !== '' ? $when : $when . ': ' . self::brought($read) . '.';
    }

    /**
     * What a read brought: "nothing new", "2 new posts", and any it had no
     * time for.
     *
     * @param array<string, mixed> $read
     */
    private static function brought(array $read): string
    {
        $n = count((array) ($read['came'] ?? []));
        return ($n === 0 ? 'nothing new' : $n . ' new post' . ($n === 1 ? '' : 's'))
            . ((int) ($read['more'] ?? 0) > 0 ? ', and ' . (int) $read['more'] . ' more at the next read' : '');
    }

    // ----------------------------------------------------------------
    // Bookkeeping
    // ----------------------------------------------------------------

    /** Who asks, as the other server's log sees it. */
    private static function agent(): string
    {
        return 'CMS-feed/' . \Cms\Update\Release::version();
    }

    /** A file to fetch into, in the imports folder, outside the web site. */
    private static function temp(): string
    {
        $dir = WordPressImport::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create ' . $dir . '.');
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "# Imports waiting to be applied. Never served.\nRequire all denied\n");
        }
        return $dir . '/feed-' . bin2hex(random_bytes(8)) . '.part';
    }
}
