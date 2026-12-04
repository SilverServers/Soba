<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Commerce\Money;
use Cms\Database\Database;
use Cms\Documents\Documents;
use Cms\Documents\Signing;
use Cms\Helpers\Url;
use Cms\Models\Media;
use Cms\Rentals\Counter;
use Cms\Rentals\Deposit;
use Cms\Rentals\Rental;
use Cms\Rentals\Settings;
use PDO;

/**
 * RENTALS, AS STAFF RUN THEM (`Rentals\*`): the list, and a rental's own
 * screen, which works on a phone, where staff take every step at the counter
 * (`Rentals\Counter`): confirm or decline a request, check out (each unit
 * chosen, photo ID examined with initials, condition photos, the documents
 * signed, the deposit approved or taken), check in (each unit back in good
 * order or damaged, with notes, photos and what to keep), the deposit, money
 * taken in person, a delivery's fee, notes. Every step is on its history with
 * who took it and when.
 *
 * For a Shop manager and up; a step Settings → Rentals keeps from a Shop
 * manager (keeping a deposit for damage, by default) is an administrator's.
 */
class RentalController
{
    public const ROLE = 'shop_manager';

    private const SAID = 'rentals_said';

    public function index(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $status  = is_string($_GET['status'] ?? null) && isset(Rental::STATUSES[$_GET['status']]) ? (string) $_GET['status'] : '';
        $q       = trim((string) ($_GET['q'] ?? ''));
        $where   = [];
        $params  = [];
        if ($status !== '') {
            $where[]  = 'r.status = ?';
            $params[] = $status;
        } else {
            $where[] = "r.status IN ('requested', 'confirmed', 'out', 'pending')";
        }
        if ($q !== '') {
            $where[] = '(r.name LIKE ? OR r.email LIKE ? OR r.phone LIKE ? OR r.id = ?)';
            array_push($params, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%', (int) ltrim($q, '#'));
        }
        $stmt = Database::getInstance()->prepare(
            'SELECT r.*, (SELECT GROUP_CONCAT(CONCAT(l.title, IF(l.quantity > 1, CONCAT(\' × \', l.quantity), \'\')) ORDER BY l.position SEPARATOR \', \')
                          FROM rental_lines l WHERE l.rental_id = r.id) AS items
             FROM rentals r WHERE ' . implode(' AND ', $where) . ' ORDER BY r.pickup_on, r.id LIMIT 200'
        );
        $stmt->execute($params);
        $rentals   = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $requested = (int) Database::getInstance()->query("SELECT COUNT(*) FROM rentals WHERE status = 'requested'")->fetchColumn();
        $said      = $this->takeSaid();
        $pageTitle   = 'Rentals';
        $currentPage = 'rentals';
        require ROOT_PATH . '/admin/templates/rentals/list.php';
    }

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $rental = $this->rental($vars);
        $this->render($rental, $this->takeSaid());
    }

    /** POST /admin/rentals/{id}/confirm — a reservation request confirmed; the renter told. */
    public function confirm(array $vars = []): void
    {
        $rental = $this->step($vars, 'confirm');
        $why    = Counter::confirm($rental, $this->userId());
        $this->back($rental, $why ?? 'Confirmed. The renter was told.', $why !== null);
    }

    /** POST /admin/rentals/{id}/decline — a reservation request declined, its units free; the renter told. */
    public function decline(array $vars = []): void
    {
        $rental = $this->step($vars, 'confirm');
        $why    = Counter::decline($rental, trim((string) ($_POST['reason'] ?? '')), $this->userId());
        $this->back($rental, $why ?? 'Declined. The renter was told.', $why !== null);
    }

    /** POST /admin/rentals/{id}/checkout — checked out at the counter, or refused saying what is missing. */
    public function checkout(array $vars = []): void
    {
        $rental = $this->step($vars, 'checkout');
        $photos = $this->photos('photos', $rental, 'out');
        $why    = Counter::checkOut($rental, [
            'units'    => is_array($_POST['unit'] ?? null) ? $_POST['unit'] : [],
            'id_seen'  => !empty($_POST['id_seen']),
            'initials' => trim((string) ($_POST['initials'] ?? '')),
        ], $photos, $this->userId());
        $this->back($rental, $why ?? 'Checked out.', $why !== null);
    }

    /** POST /admin/rentals/{id}/checkin — units back; the deposit released, or part kept for damage. */
    public function checkin(array $vars = []): void
    {
        $rental = $this->step($vars, 'checkin');
        $keeping = false;
        foreach ((array) ($_POST['back'] ?? []) as $unit) {
            if (is_array($unit) && ($unit['as'] ?? '') === 'damaged' && trim((string) ($unit['keep'] ?? '')) !== '' && Money::parse((string) $unit['keep']) > 0) {
                $keeping = true;
            }
        }
        if ($keeping && !$this->may('keep')) {
            $this->back($rental, 'Keeping part of a deposit for damage is an administrator\'s step here (Settings → Rentals).', true);
        }
        $photos = $this->photos('back_photos', $rental, 'back');
        $why    = Counter::checkIn($rental, is_array($_POST['back'] ?? null) ? $_POST['back'] : [], $photos, $this->userId());
        $this->back($rental, $why ?? 'Checked in.', $why !== null);
    }

    /** POST /admin/rentals/{id}/deposit — release it, or keep part for damage. */
    public function deposit(array $vars = []): void
    {
        $rental = $this->rental($vars);
        $what   = (string) ($_POST['do'] ?? '');
        if ($what === 'keep') {
            $this->require($rental, 'keep');
            $amount = Money::parse(trim((string) ($_POST['amount'] ?? ''))) ?? 0;
            $why    = Deposit::keep($rental, $amount, (string) ($_POST['reason'] ?? ''), $this->userId());
            if ($why === null) {
                \Cms\Rentals\RentalMail::depositKept(Rental::find((int) $rental['id']) ?? $rental);
            }
            $this->back($rental, $why ?? 'Kept for damage, the rest let go. The renter was told.', $why !== null);
        }
        $this->require($rental, 'release');
        $why = Deposit::release($rental, $this->userId());
        if ($why === null) {
            \Cms\Rentals\RentalMail::depositReleased(Rental::find((int) $rental['id']) ?? $rental);
        }
        $this->back($rental, $why ?? 'Deposit released. The renter was told.', $why !== null);
    }

    /** POST /admin/rentals/{id}/payment — money taken in person: the fee, the deposit or the delivery. */
    public function payment(array $vars = []): void
    {
        $rental = $this->step($vars, 'payments');
        $why    = Counter::payment($rental, (string) ($_POST['what'] ?? ''), (string) ($_POST['method'] ?? ''),
            trim((string) ($_POST['amount'] ?? '')), trim((string) ($_POST['reference'] ?? '')), $this->userId());
        $this->back($rental, $why ?? 'Recorded.', $why !== null);
    }

    /** POST /admin/rentals/{id}/delivery — a delivery's fee quoted. */
    public function delivery(array $vars = []): void
    {
        $rental = $this->step($vars, 'delivery');
        $why    = Counter::quoteDelivery($rental, trim((string) ($_POST['fee'] ?? '')), $this->userId());
        $this->back($rental, $why ?? 'Delivery fee quoted.', $why !== null);
    }

    /** POST /admin/rentals/{id}/note — a note on its history. */
    public function note(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $rental = $this->rental($vars);
        $body   = trim((string) ($_POST['note'] ?? ''));
        if ($body !== '') {
            Rental::log((int) $rental['id'], mb_substr($body, 0, 5000), $this->userId(), null, 'note');
        }
        $this->back($rental, $body !== '' ? 'Note added.' : 'Write a note first.', $body === '');
    }

    /** POST /admin/rentals/{id}/cancel — cancelled, its units free. */
    public function cancel(array $vars = []): void
    {
        $rental = $this->step($vars, 'confirm');
        $why    = Counter::cancel($rental, trim((string) ($_POST['reason'] ?? '')), $this->userId());
        $this->back($rental, $why ?? 'Cancelled. Its units are free.', $why !== null);
    }

    /** GET /admin/rentals/{id}/sign — the documents still unsigned, to sign at the counter on a tablet or a phone. */
    public function sign(array $vars = []): void
    {
        $rental    = $this->step($vars, 'checkout');
        $documents = Documents::unsignedFor((int) $rental['id']);
        $errors    = [];
        $typed     = [];
        $pageTitle   = 'Sign: rental #' . (int) $rental['id'];
        $currentPage = 'rentals';
        require ROOT_PATH . '/admin/templates/rentals/sign.php';
    }

    /** POST /admin/rentals/{id}/sign — each document signed with a typed name, a drawn signature and I agree. */
    public function signed(array $vars = []): void
    {
        $rental    = $this->step($vars, 'checkout');
        $documents = Documents::unsignedFor((int) $rental['id']);
        $typed     = is_array($_POST['doc'] ?? null) ? $_POST['doc'] : [];
        $result    = Counter::sign($rental, $documents, $typed, \Cms\Security\ClientIp::get(), $this->userId());
        if ($result !== []) {
            $errors      = $result;
            $pageTitle   = 'Sign: rental #' . (int) $rental['id'];
            $currentPage = 'rentals';
            http_response_code(422);
            require ROOT_PATH . '/admin/templates/rentals/sign.php';
            return;
        }
        $this->back($rental, 'Signed. The signed copies are on the rental and were emailed to the renter.');
    }

    /** GET /admin/rentals/{id}/documents/{sid} — a signed copy, as a PDF. */
    public function document(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $rental    = $this->rental($vars);
        $signature = Signing::find((int) ($vars['sid'] ?? 0));
        if ($signature === null || (int) $signature['rental_id'] !== (int) $rental['id'] || ($bytes = Signing::pdfBytes($signature)) === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            return;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . Signing::fileName($signature) . '"');
        \Cms\Http\Cache::noStore(true);
        echo $bytes;
    }

    /** GET /admin/rentals/new — a rental for a walk-in or a phone call. */
    public function create(array $vars = []): void
    {
        $this->require(['id' => 0], 'rent');
        $this->newForm(['pickup' => \Cms\Helpers\Dates::today(), 'return' => '', 'lines' => [['post_id' => '', 'quantity' => '1']],
            'name' => '', 'email' => '', 'phone' => '', 'delivery' => '', 'delivery_address' => '', 'delivery_notes' => ''], [], null);
    }

    /**
     * POST /admin/rentals — A RENTAL STAFF ADD, under the same rules as one
     * made online, each rule it breaks named and Rent anyway past exactly those
     * (`Counter::staffRules()`), as a staff booking is. Confirmed at once,
     * paid in person.
     */
    public function store(array $vars = []): void
    {
        $this->require(['id' => 0], 'rent');
        $form = [
            'pickup'           => trim((string) ($_POST['pickup'] ?? '')),
            'return'           => trim((string) ($_POST['return'] ?? '')),
            'lines'            => array_values(array_filter(is_array($_POST['lines'] ?? null) ? $_POST['lines'] : [],
                static fn ($l): bool => is_array($l) && (int) ($l['post_id'] ?? 0) > 0)),
            'name'             => trim((string) ($_POST['name'] ?? '')),
            'email'            => trim((string) ($_POST['email'] ?? '')),
            'phone'            => trim((string) ($_POST['phone'] ?? '')),
            'delivery'         => !empty($_POST['delivery']) ? '1' : '',
            'delivery_address' => trim((string) ($_POST['delivery_address'] ?? '')),
            'delivery_notes'   => trim((string) ($_POST['delivery_notes'] ?? '')),
        ];
        $want  = array_map(static fn (array $l): array => ['post_id' => (int) $l['post_id'], 'quantity' => max(1, (int) ($l['quantity'] ?? 1))], $form['lines']);
        $rules = Counter::staffRules($want, $form['pickup'], $form['return']);
        if ($form['name'] === '') {
            $rules['hard'][] = 'Give the renter\'s name.';
        }
        if ($form['email'] !== '' && filter_var($form['email'], FILTER_VALIDATE_EMAIL) === false) {
            $rules['hard'][] = 'The email address is not one.';
        }
        if ($form['delivery'] === '1' && $form['delivery_address'] === '') {
            $rules['hard'][] = 'Give the address to deliver to.';
        }
        $codes = array_keys($rules['broken']);
        $token = Counter::anywayToken($want, $form['pickup'], $form['return'], $codes);
        if ($rules['hard'] !== [] || ($codes !== [] && !hash_equals($token, (string) ($_POST['anyway'] ?? '')))) {
            http_response_code(422);
            $this->newForm($form, $rules['hard'], $rules['hard'] === [] && $codes !== [] ? ['broken' => $rules['broken'], 'token' => $token] : null);
            return;
        }
        try {
            $id = Rental::holdFor($rules['lines'], [
                'name' => $form['name'], 'email' => $form['email'], 'phone' => $form['phone'], 'delivery' => $form['delivery'] === '1',
                'delivery_address' => $form['delivery_address'], 'delivery_notes' => $form['delivery_notes'], 'created_by' => $this->userId(),
            ], false, $codes !== [], 'confirmed');
        } catch (\Cms\Rentals\Unavailable $e) {
            http_response_code(422);
            $this->newForm($form, [$e->getMessage()], null);
            return;
        }
        if ($codes !== []) {
            Rental::log($id, 'Rented anyway past: ' . implode(' ', $rules['broken']), $this->userId());
        }
        $this->back(['id' => $id], 'Rental added, confirmed and paid in person.');
    }

    /**
     * @param array<string, mixed>                                      $form
     * @param list<string>                                              $errors
     * @param array{broken: array<string, string>, token: string}|null $anyway
     */
    private function newForm(array $form, array $errors, ?array $anyway): void
    {
        $items = [];
        foreach (\Cms\Rentals\Item::types() as $type) {
            $stmt = Database::getInstance()->prepare("SELECT id, title FROM posts WHERE post_type = ? AND status = 'published' ORDER BY title, id");
            $stmt->execute([$type]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $items[(int) $r['id']] = (string) $r['title'];
            }
        }
        asort($items);
        $pageTitle   = 'New rental';
        $currentPage = 'rentals/new';
        require ROOT_PATH . '/admin/templates/rentals/new.php';
    }

    /** GET /admin/rentals/calendar — each unit across two weeks from `?from=`, today by default. */
    public function calendar(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $from  = is_string($_GET['from'] ?? null) && \Cms\Rentals\Availability::isDay((string) $_GET['from']) ? (string) $_GET['from'] : \Cms\Helpers\Dates::today();
        $board = \Cms\Rentals\Board::calendar($from, 14);
        $pageTitle   = 'Calendar';
        $currentPage = 'rentals/calendar';
        require ROOT_PATH . '/admin/templates/rentals/calendar.php';
    }

    /** GET /admin/rentals/sheet — a day's pickups and returns, `?day=`, today by default. */
    public function sheet(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day   = is_string($_GET['day'] ?? null) && \Cms\Rentals\Availability::isDay((string) $_GET['day']) ? (string) $_GET['day'] : \Cms\Helpers\Dates::today();
        $sheet = \Cms\Rentals\Board::sheet($day);
        $print = str_ends_with((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/print');
        $pageTitle   = 'Day sheet';
        $currentPage = 'rentals/sheet';
        require ROOT_PATH . '/admin/templates/rentals/' . ($print ? 'sheet-print.php' : 'sheet.php');
    }

    // ── HELPERS ───────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $rental */
    private function render(array $rental, ?array $said): void
    {
        $lines      = Rental::lines((int) $rental['id']);
        $history    = $this->history((int) $rental['id']);
        $payments   = $this->payments((int) $rental['id']);
        $photos     = $this->photoRows((int) $rental['id']);
        $signed     = Signing::forRental((int) $rental['id']);
        $unsigned   = Documents::unsignedFor((int) $rental['id']);
        $choices    = Counter::unitChoices($rental, $lines);
        $may        = array_combine(array_keys(Settings::MANAGER), array_map([$this, 'may'], array_keys(Settings::MANAGER)));
        $pageTitle   = 'Rental #' . (int) $rental['id'];
        $currentPage = 'rentals';
        require ROOT_PATH . '/admin/templates/rentals/show.php';
    }

    /** @return array<string, mixed> */
    private function rental(array $vars): array
    {
        $rental = Rental::find((int) ($vars['id'] ?? 0));
        if ($rental === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            exit;
        }

        return $rental;
    }

    /** The rental, once the account may take this step. @return array<string, mixed> */
    private function step(array $vars, string $step): array
    {
        Auth::requireRole(self::ROLE);
        $rental = $this->rental($vars);
        $this->require($rental, $step);

        return $rental;
    }

    /** @param array<string, mixed> $rental */
    private function require(array $rental, string $step): void
    {
        Auth::requireRole(self::ROLE);
        if (!$this->may($step)) {
            $this->back($rental, (Settings::MANAGER[$step] ?? 'That') . ' is an administrator\'s step here (Settings → Rentals).', true);
        }
    }

    /** Whether this account may take a counter step: an administrator any, a Shop manager those Settings → Rentals lets them. */
    public function may(string $step): bool
    {
        return Auth::hasRole('admin') || (Auth::hasRole(self::ROLE) && in_array($step, Settings::managerMay(), true));
    }

    private function userId(): ?int
    {
        $user = Auth::user();

        return $user !== null ? (int) $user['id'] : null;
    }

    /**
     * Condition photos from the phone's camera, kept privately with the rental.
     *
     * @param array<string, mixed> $rental
     * @return list<int> the library ids of what was kept
     */
    private function photos(string $field, array $rental, string $stage): array
    {
        $files = $_FILES[$field] ?? null;
        if (!is_array($files) || !is_array($files['tmp_name'] ?? null)) {
            return [];
        }
        $kept = [];
        foreach ($files['tmp_name'] as $i => $tmp) {
            if ((int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $tmp)) {
                continue;
            }
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $tmp);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true)) {
                continue;
            }
            try {
                $kept[] = Media::store((string) $tmp, (string) ($files['name'][$i] ?? 'photo.jpg'),
                    ['visibility' => 'private', 'alt_text' => 'Rental #' . (int) $rental['id'] . ', ' . ($stage === 'out' ? 'at check-out' : 'at check-in')], true);
            } catch (\Throwable $e) {
                error_log('Rentals: a condition photo for rental ' . (int) $rental['id'] . ' was not kept: ' . $e->getMessage());
            }
        }

        return $kept;
    }

    /** @return list<array<string, mixed>> */
    private function history(int $id): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT l.*, COALESCE(NULLIF(u.display_name, ''), u.username) AS who FROM rental_log l LEFT JOIN users u ON u.id = l.user_id
             WHERE l.rental_id = ? ORDER BY l.created_at, l.id"
        );
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function payments(int $id): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rental_payments WHERE rental_id = ? ORDER BY created_at, id');
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function photoRows(int $id): array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM rental_photos WHERE rental_id = ? ORDER BY created_at, id');
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Back to the rental's screen, saying what happened. Never returns. @param array<string, mixed> $rental */
    private function back(array $rental, string $text, bool $refused = false): never
    {
        $_SESSION[self::SAID] = ['text' => $text, 'refused' => $refused];
        header('Location: ' . Url::admin((int) $rental['id'] > 0 ? 'rentals/' . (int) $rental['id'] : 'rentals'), true, 303);
        exit;
    }

    /** @return array{text: string, refused: bool}|null */
    private function takeSaid(): ?array
    {
        $said = $_SESSION[self::SAID] ?? null;
        unset($_SESSION[self::SAID]);

        return is_array($said) ? $said : null;
    }
}
