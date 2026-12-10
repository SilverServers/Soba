<?php

declare(strict_types=1);

namespace Cms\Documents;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Media;
use Cms\Models\Option;
use PDO;

/**
 * SIGNING A DOCUMENT, and the signed copy kept as a PDF (migration 166).
 *
 * A signature is a typed full name, a signature drawn with a finger or a
 * mouse (posted as a PNG, as the form builder's Signature field posts one),
 * and an "I agree", for one version of one document, for a rental or a
 * booking. The drawn PNG is checked as a form's is (decoded and sniffed, never
 * trusted) and kept as a private library file. The signed copy is a PDF the
 * site writes itself (`Pdf`): the document's wording and version, what it is
 * signed for, the typed name, the drawn signature, when, and the address it
 * came from; kept as a private library file beside it, and listed on the
 * rental's or booking's screen.
 */
final class Signing
{
    /** The most a drawn signature may weigh. */
    public const MOST_BYTES = 2 * 1024 * 1024;

    /**
     * The drawn signature as PNG bytes, or null with why.
     */
    public static function admit(string $dataUrl, ?string &$error = null): ?string
    {
        $error = null;
        if (preg_match('~^data:image/png;base64,([A-Za-z0-9+/=]+)$~', trim($dataUrl), $m) !== 1) {
            $error = 'Draw the signature.';
            return null;
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MOST_BYTES) {
            $error = 'That signature could not be read.';
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo !== false ? (string) finfo_buffer($finfo, $bytes) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        if ($mime !== 'image/png' || @imagecreatefromstring($bytes) === false) {
            $error = 'That signature could not be read.';
            return null;
        }

        return $bytes;
    }

    /**
     * SIGN: keep the drawn signature and the signed copy, and record both.
     * Returns the signature's id.
     *
     * @param array<string, mixed> $doc     `Documents::find()`, signed at its current version
     * @param list<string>         $covers  what it is signed for, one line each ("Mini excavator × 1, Mon, Jan 4 to Thu, Jan 7")
     * @param string               $for     "Rental #12" or "Booking #40"
     * @param list<array{label: string, initials: string}> $initials each mark's, in order (`Marks::read()`)
     */
    public static function sign(array $doc, ?int $rentalId, ?int $bookingId, string $name, string $png, string $ip, string $where,
                                ?int $userId, array $covers, string $for, array $initials = []): int
    {
        $site   = trim((string) (Option::get('site_name', '') ?? ''));
        $now    = new \DateTimeImmutable('now', Dates::zone());
        $kept   = Documents::version((int) $doc['id'], (string) $doc['version']) ?? ['title' => (string) $doc['title'], 'wording' => (string) $doc['wording']];
        $when   = $now->format('j F Y') . ' at ' . $now->format('H:i') . ' (' . Dates::offset($now->getTimestamp()) . ')';

        $pdf = new Pdf($kept['title'] . ' — signed', $name, $site !== '' ? $site : 'Website', $now);
        $pdf->heading($kept['title'])
            ->fields([
                'Version'     => (string) $doc['version'],
                'Signed for'  => $for,
                'It covers'   => $covers !== [] ? implode("\n", $covers) : $for,
                'Signed by'   => $name,
                'Signed on'   => $when,
                'IP address'  => $ip !== '' ? $ip : 'Not known',
                'Signed at'   => $where === 'counter' ? 'The counter, with staff' : 'The checkout of ' . ($site !== '' ? $site : 'the website'),
            ])
            ->rule();
        // A RENTAL'S PARTIES, at the head of its agreement: the business, from
        // Business details, and the renter with what their rental told us
        // (`Rentals\Questions::details()`).
        $parties = $rentalId !== null ? self::parties($rentalId, $site) : [];
        foreach ($parties as $party => $lines) {
            $pdf->subheading($party)->fields($lines);
        }
        if ($parties !== []) {
            $pdf->rule();
        }
        // THE WORDING, each mark for initials where it stands with the
        // initials typed in it (`Marks`).
        foreach (Marks::parts($kept['wording']) as $part) {
            if (isset($part['mark'])) {
                $pdf->initials($part['label'], (string) ($initials[$part['mark'] - 1]['initials'] ?? ''));
            } else {
                $pdf->paragraph($part['text']);
            }
        }
        $pdf->rule()
            ->subheading('Signature')
            ->paragraph('Signed by ' . $name . ' on ' . $when . ', who typed their full name, ' . ($initials !== [] ? 'their initials where asked, ' : '')
                . 'drew this signature and ticked I agree.')
            ->image($png, 240.0, 'The signature, as drawn.');
        $pdfBytes = $pdf->output();

        $label     = self::slug($kept['title']);
        $signature = self::keep($png, 'png', 'image/png', 'signature-' . $label . '.png', 'Signature on ' . $kept['title']);
        $pdfId     = self::keep($pdfBytes, 'pdf', 'application/pdf', $label . '-signed.pdf', $kept['title'] . ', signed');

        $pdo = Database::getInstance();
        $pdo->prepare('INSERT INTO document_signatures (document_id, version, rental_id, booking_id, name, initials, signature_id, pdf_id, ip, signed_where, user_id)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int) $doc['id'], (string) $doc['version'], $rentalId, $bookingId, mb_substr($name, 0, 190),
                $initials !== [] ? json_encode($initials, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null, $signature, $pdfId,
                mb_substr($ip, 0, 45), $where === 'counter' ? 'counter' : 'checkout', $userId]);
        $id = (int) $pdo->lastInsertId();
        if ($rentalId !== null) {
            $marked = array_map(static fn (array $m): string => '"' . $m['label'] . '" ' . $m['initials'], $initials);
            \Cms\Rentals\Rental::log($rentalId, $kept['title'] . ' (version ' . $doc['version'] . ') signed by ' . $name . ($where === 'counter' ? ' at the counter' : ' at the checkout')
                . ($marked !== [] ? ', initialled ' . implode('; ', $marked) : '') . '.', $userId);
        }

        return $id;
    }

    /**
     * A RENTAL'S PARTIES, for the head of its agreement: the business as
     * Business details has it (its name, else the site's), and the renter
     * with what their rental told us, each label => value, a party with
     * nothing known left out.
     *
     * @return array<string, array<string, string>>
     */
    public static function parties(int $rentalId, string $site): array
    {
        $rental = \Cms\Rentals\Rental::find($rentalId);
        if ($rental === null) {
            return [];
        }
        $biz   = \Cms\Site\Business::get();
        $place = (array) ($biz['place'] ?? []);
        $town  = trim(implode(' ', array_filter([(string) ($place['city'] ?? ''), (string) ($place['region'] ?? ''), (string) ($place['postcode'] ?? '')],
            static fn (string $part): bool => trim($part) !== '')));
        $phone = (array) (((array) ($biz['phones'] ?? []))[(string) ($biz['phone'] ?? '')] ?? []);
        $known = static fn (array $lines): array => array_filter(array_map('trim', $lines), static fn (string $v): bool => $v !== '');
        $business = $known([
            'Name'    => trim((string) ($biz['name'] ?? '')) !== '' ? (string) $biz['name'] : $site,
            'Address' => implode("\n", $known([(string) ($place['street'] ?? ''), $town])),
            'Phone'   => (string) ($phone['number'] ?? ''),
            'Email'   => (string) ($biz['email'] ?? ''),
        ]);
        $renter = $known(['Name' => (string) $rental['name'], 'Email' => (string) $rental['email'], 'Phone' => (string) $rental['phone']]);
        foreach (\Cms\Rentals\Questions::details($rental) as $detail) {
            $renter[$detail['label']] = $detail['value'];
        }

        return array_filter(['The business' => $business, 'The renter' => $renter], static fn (array $lines): bool => $lines !== []);
    }

    /**
     * A rental's signed copies, newest last, each with its document's title.
     *
     * @return list<array<string, mixed>>
     */
    public static function forRental(int $rentalId): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT s.*, d.title FROM document_signatures s JOIN documents d ON d.id = s.document_id
             WHERE s.rental_id = ? ORDER BY s.signed_at, s.id'
        );
        $stmt->execute([$rentalId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null one signed copy */
    public static function find(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT s.*, d.title FROM document_signatures s JOIN documents d ON d.id = s.document_id WHERE s.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** A signed copy's PDF, as kept; null when its file is gone. */
    public static function pdfBytes(array $signature): ?string
    {
        return self::fileBytes((int) ($signature['pdf_id'] ?? 0));
    }

    /** A file `keep()` kept, by its library id; null when it is gone. */
    public static function fileBytes(int $mediaId): ?string
    {
        $media = $mediaId > 0 ? Media::find($mediaId) : null;
        if ($media === null) {
            return null;
        }
        $path  = PUBLIC_PATH . '/uploads/private/' . basename((string) $media['filename']);
        $bytes = is_file($path) ? @file_get_contents($path) : false;

        return $bytes === false ? null : $bytes;
    }

    /** A signed copy's file name, as a customer saves it. */
    public static function fileName(array $signature): string
    {
        return self::slug((string) ($signature['title'] ?? 'document')) . '-signed.pdf';
    }

    /** Bytes kept as a private library file, under a name of its own. Returns its id. */
    public static function keep(string $bytes, string $ext, string $mime, string $name, string $alt): int
    {
        $dir    = PUBLIC_PATH . '/uploads/private';
        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        if ((!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) || @file_put_contents($dir . '/' . $stored, $bytes) === false) {
            throw new \RuntimeException($name . ' could not be kept.');
        }
        // Readable by the site's group (a backup job, say), as an upload is.
        @chmod($dir . '/' . $stored, 0640);
        $size = $ext === 'png' ? @getimagesize($dir . '/' . $stored) : false;

        return Media::create([
            'filename'      => $stored,
            'original_name' => $name,
            'mime_type'     => $mime,
            'file_size'     => strlen($bytes),
            'width'         => is_array($size) ? (int) $size[0] : null,
            'height'        => is_array($size) ? (int) $size[1] : null,
            'folder_id'     => null,
            'visibility'    => 'private',
            'alt_text'      => $alt,
        ]);
    }

    private static function slug(string $title): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title), '-'));

        return $slug !== '' ? $slug : 'document';
    }
}
