<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Media;
use Cms\Models\Option;

/**
 * WHAT A CUSTOMER AGREES TO AS THEY BOOK: the site's cancellation terms and,
 * when one is set, its waiver (a PDF from the library), both on Settings →
 * Bookings.
 *
 * ── KEPT BY VERSION ─────────────────────────────────────────────────────────
 * Each has a version made from what it says: the day its wording (or the
 * waiver's file) last changed and six characters of its hash. A booking keeps
 * the versions it agreed to, and `booking_wordings` keeps what each version
 * said, so a booking shows its own wording after the site's has changed. The
 * Book form sends the versions it showed, and a booking is refused if either
 * changed while the page was open: nobody agrees to wording they never saw.
 */
final class Terms
{
    private const TERMS_KEY          = 'booking_terms';
    private const TERMS_VERSION_KEY  = 'booking_terms_version';
    private const WAIVER_KEY         = 'booking_waiver';
    private const WAIVER_VERSION_KEY = 'booking_waiver_version';

    /** The most the terms may say, in characters. */
    public const LONGEST = 20000;

    /** @return array{wording: string, version: string} the terms as they are, '' when there are none */
    public static function terms(): array
    {
        $o = Option::getMany([self::TERMS_KEY => '', self::TERMS_VERSION_KEY => '']);
        $wording = trim((string) $o[self::TERMS_KEY]);

        return ['wording' => $wording, 'version' => $wording !== '' ? (string) $o[self::TERMS_VERSION_KEY] : ''];
    }

    /**
     * The waiver as it is, or null when none is set or its file is gone.
     *
     * @return array{id: int, url: string, name: string, version: string}|null
     */
    public static function waiver(): ?array
    {
        $o    = Option::getMany([self::WAIVER_KEY => '0', self::WAIVER_VERSION_KEY => '']);
        $id   = (int) $o[self::WAIVER_KEY];
        $file = $id > 0 ? Media::file($id) : null;

        return $file !== null ? ['id' => $id, 'url' => $file['url'], 'name' => $file['name'], 'version' => (string) $o[self::WAIVER_VERSION_KEY]] : null;
    }

    /** Why a waiver cannot be this library file, or null. */
    public static function waiverProblem(int $id): ?string
    {
        if ($id === 0) {
            return null;
        }
        $file = Media::file($id);

        return $file === null ? 'That waiver is not in the library any more.'
            : ($file['extension'] !== 'pdf' ? 'The waiver is a PDF: ' . $file['name'] . ' is not one.' : null);
    }

    /** The terms set; a new version when their wording changed. */
    public static function setTerms(string $wording): void
    {
        $wording = trim(str_replace("\r\n", "\n", $wording));
        if ($wording === self::terms()['wording']) {
            return;
        }
        $version = $wording !== '' ? self::version($wording) : '';
        Option::set(self::TERMS_KEY, $wording);
        Option::set(self::TERMS_VERSION_KEY, $version);
        if ($wording !== '') {
            self::keep('terms', $version, $wording);
        }
    }

    /** The waiver set to a library file, or none (0); a new version when its file changed. */
    public static function setWaiver(int $id): void
    {
        $row  = $id > 0 ? Media::find($id) : null;
        $hash = $row !== null && is_file(Media::getFilePath($row)) ? (string) sha1_file(Media::getFilePath($row)) : '';
        $now  = self::waiver();
        if ($row === null) {
            Option::set(self::WAIVER_KEY, '0');
            Option::set(self::WAIVER_VERSION_KEY, '');
            return;
        }
        if ($now !== null && $now['id'] === $id && str_ends_with($now['version'], substr($hash, 0, 6))) {
            return;
        }
        $version = Dates::today() . '-' . substr($hash, 0, 6);
        Option::set(self::WAIVER_KEY, (string) $id);
        Option::set(self::WAIVER_VERSION_KEY, $version);
        $file = Media::file($id);
        self::keep('waiver', $version, (string) json_encode(['id' => $id, 'name' => $file['name'] ?? '', 'sha1' => $hash]));
    }

    /** What a version of the terms or the waiver said, or null. */
    public static function wordingOf(string $kind, string $version): ?string
    {
        $stmt = Database::getInstance()->prepare('SELECT wording FROM booking_wordings WHERE kind = ? AND version = ?');
        $stmt->execute([$kind, $version]);
        $wording = $stmt->fetchColumn();

        return $wording !== false ? (string) $wording : null;
    }

    private static function version(string $wording): string
    {
        return Dates::today() . '-' . substr(sha1($wording), 0, 6);
    }

    private static function keep(string $kind, string $version, string $wording): void
    {
        Database::getInstance()->prepare('INSERT IGNORE INTO booking_wordings (kind, version, wording) VALUES (?, ?, ?)')
            ->execute([$kind, $version, $wording]);
    }
}
