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
use Cms\Rentals\Agreement;
use Cms\Rentals\Charges;
use Cms\Rentals\Counter;
use Cms\Rentals\Deposit;
use Cms\Rentals\Move;
use Cms\Rentals\Rental;
use Cms\Rentals\Settings;
use PDO;

/**
 * RENTALS, AS STAFF RUN THEM (`Rentals\*`): the list, and a rental's own
 * screen, which works on a phone, where staff take every step at the counter
 * (`Rentals\Counter`): confirm or decline a request, check out (each unit
 * chosen and read as its item asks, its condition in words, photo ID examined
 * with initials, condition photos, the documents signed, the deposit approved
 * or taken, and staff's signature for the business), check in (each unit back
 * in good order or damaged, read again, with notes, photos and what to keep),
 * the rental's agreements, the deposit, money taken in person, a delivery's
 * fee, notes. One not yet out is moved to other days or another unit, here or
 * by dragging it on the calendar (`Rentals\Move`). Every step is on its
 * history with who took it and when.
 *
 * For a Shop manager and up; a step Settings → Rentals keeps from a Shop
 * manager (keeping a deposit for damage, by default) is an administrator's.
 */
class RentalController
{
    public const ROLE = 'shop_manager';

    public const SAID = 'rentals_said';

    /** What was typed into a check-out, or the charges at return, that was refused, drawn again in its fields. */
    public const TYPED = 'rentals_typed';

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
        $in     = [
            'units'           => is_array($_POST['unit'] ?? null) ? $_POST['unit'] : [],
            'id_seen'         => !empty($_POST['id_seen']),
            'initials'        => trim((string) ($_POST['initials'] ?? '')),
            'read'            => is_array($_POST['read'] ?? null) ? $_POST['read'] : [],
            'staff_name'      => is_string($_POST['staff_name'] ?? null) ? (string) $_POST['staff_name'] : '',
            'staff_signature' => is_string($_POST['staff_signature'] ?? null) ? (string) $_POST['staff_signature'] : '',
        ];
        $why    = Counter::checkOut($rental, $in, $photos, $this->userId());
        // Still confirmed: refused, so what was typed is drawn again; the signature is drawn afresh.
        if ($why !== null && (string) (Rental::find((int) $rental['id'])['status'] ?? '') === 'confirmed') {
            $_SESSION[self::TYPED] = ['rental' => (int) $rental['id'], 'id_seen' => $in['id_seen'], 'initials' => $in['initials'],
                'read' => $in['read'], 'staff_name' => $in['staff_name']];
        }
        $this->back($rental, $why ?? 'Checked out. The rental agreement was emailed to the renter.', $why !== null);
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
        // EVERYTHING BACK WITH CHARGES TO SETTLE (`Rentals\Charges`): staff are told where the next step is.
        $due = $why === null && (string) ((Rental::find((int) $rental['id']) ?? [])['charges_status'] ?? '') === 'due';
        $this->back($rental, $why ?? ($due ? 'Checked in. Settle its charges at return, below, before the deposit is.' : 'Checked in.'), $why !== null);
    }

    /**
     * POST /admin/rentals/{id}/charges — the charges at return settled, each
     * charged or waived as staff have it: what they and any damage come to
     * kept from the deposit, the rest let go, the rest owed; the agreement
     * written again and the renter emailed the statement. Refused, what was
     * typed is drawn again.
     */
    public function charges(array $vars = []): void
    {
        $rental = $this->step($vars, 'keep');
        $why    = Charges::settle($rental, $_POST, $this->userId());
        if ($why !== null) {
            $_SESSION[self::TYPED] = ['rental' => (int) $rental['id'], 'charges' => [
                'charge' => (array) ($_POST['charge'] ?? []), 'reason' => (array) ($_POST['reason'] ?? []), 'amount' => (array) ($_POST['amount'] ?? [])]];
            $this->back($rental, $why, true);
        }
        $unwritten = Counter::settled((int) $rental['id']);
        $this->back($rental, $unwritten ?? 'Settled. The renter was emailed what was charged, with the agreement.', $unwritten !== null);
    }

    /** POST /admin/rentals/{id}/card — what is owed at return charged to the card the rental kept. */
    public function card(array $vars = []): void
    {
        $rental = $this->step($vars, 'payments');
        $why    = Charges::chargeCard($rental, $this->userId());
        $this->back($rental, $why ?? 'Charged to the card kept.', $why !== null);
    }

    /** POST /admin/rentals/{id}/deposit — release it, or keep part for damage. */
    public function deposit(array $vars = []): void
    {
        $rental = $this->rental($vars);
        $what   = (string) ($_POST['do'] ?? '');
        if ($what === 'keep') {
            $this->require($rental, 'keep');
            if ((string) $rental['status'] !== 'returned') {
                $this->back($rental, 'Part of a deposit is kept once the rental is checked in.', true);
            }
            $amount = Money::parse(trim((string) ($_POST['amount'] ?? ''))) ?? 0;
            $why    = Deposit::keep($rental, $amount, (string) ($_POST['reason'] ?? ''), $this->userId());
            if ($why === null) {
                \Cms\Rentals\RentalMail::depositKept(Rental::find((int) $rental['id']) ?? $rental);
            }
            $this->back($rental, $why ?? 'Kept for damage, the rest let go. The renter was told.', $why !== null);
        }
        $this->require($rental, 'release');
        // ANY RENTAL NOT OUT: one returned, or one cancelled before it went out,
        // whose deposit cancelling could not let go. One that is out keeps it.
        if ((string) $rental['status'] === 'out') {
            $this->back($rental, 'A rental that is out keeps its deposit until it is checked in.', true);
        }
        $why = Deposit::letGo($rental, $this->userId());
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
        $rental  = $this->step($vars, 'confirm');
        $deposit = null;
        $why     = Counter::cancel($rental, trim((string) ($_POST['reason'] ?? '')), $this->userId(), $deposit);
        $this->back($rental, $why ?? trim('Cancelled. Its units are free. ' . ($deposit['said'] ?? '')), $why !== null || !empty($deposit['refused']));
    }

    /**
     * GET /admin/rentals/{id}/move — CHANGE DAYS OR UNIT: its pickup day and
     * each unit it has, and what the move would do shown before it is made.
     * `?box=1` is what it would do alone: the calendar draws that where a
     * rental is dropped, and this screen's script as a field changes.
     */
    public function move(array $vars = []): void
    {
        $this->moveScreen($this->step($vars, 'confirm'), $_GET);
    }

    /** POST /admin/rentals/{id}/move — moved as it was shown, the renter emailed when that is ticked; refused, drawn again saying why. */
    public function moved(array $vars = []): void
    {
        $rental = $this->step($vars, 'confirm');
        $said   = '';
        $why    = Move::make($rental, Move::read($rental, Rental::lines((int) $rental['id']), $_POST),
            is_string($_POST['seen'] ?? null) ? $_POST['seen'] : '', !empty($_POST['tell']), $this->userId(), $said);
        if ($why !== null) {
            http_response_code(422);
            $this->moveScreen(Rental::find((int) $rental['id']) ?? $rental, $_POST, $why);

            return;
        }
        $view = self::calendarView($_POST['view'] ?? '');
        if ($view === '') {
            $this->back($rental, $said);
        }
        $_SESSION[self::SAID] = ['text' => 'Rental #' . (int) $rental['id'] . ': ' . lcfirst($said), 'refused' => false];
        header('Location: ' . Url::admin('rentals/calendar') . '?' . $view, true, 303);
        exit;
    }

    /**
     * @param array<string, mixed> $rental
     * @param array<mixed>         $in      what was chosen: `Move::read()`'s fields, `view` and `tell`
     * @param string               $refused why the server did not move it, or ''
     */
    private function moveScreen(array $rental, array $in, string $refused = ''): void
    {
        $lines = Rental::lines((int) $rental['id']);
        $asked = Move::read($rental, $lines, $in);
        $plan  = Move::plan($rental, $lines, $asked);
        $seen  = Move::state($rental, $lines);
        $view  = self::calendarView($in['view'] ?? '');
        $tell  = $refused === '' || !empty($in['tell']);
        $why   = $refused !== '' && $plan['why'] === [] && $plan['time'] === null ? [$refused] : $plan['why'];
        $back  = $view !== '' ? ['url' => Url::admin('rentals/calendar') . '?' . $view, 'label' => 'Calendar']
            : ['url' => Url::admin('rentals/' . (int) $rental['id']), 'label' => 'Rental #' . (int) $rental['id']];
        if (($in['box'] ?? '') === '1') {
            \Cms\Http\Cache::noStore(true);
            require ROOT_PATH . '/admin/templates/rentals/move-box.php';

            return;
        }
        $units = [];
        foreach ($lines as $line) {
            $units[(int) $line['id']] = Move::numbers((int) $line['post_id']);
        }
        $pageTitle   = 'Change days or unit: rental #' . (int) $rental['id'];
        $currentPage = 'rentals';
        require ROOT_PATH . '/admin/templates/rentals/move.php';
    }

    /** The calendar as it was open (`from=…&days=…&item=…&q=…`), read back to those alone; '' for none. */
    private static function calendarView(mixed $view): string
    {
        parse_str(is_string($view) ? $view : '', $q);
        if (!is_string($q['from'] ?? null) || !\Cms\Rentals\Availability::isDay($q['from'])) {
            return '';
        }

        return http_build_query(array_filter([
            'from' => $q['from'],
            'days' => in_array((int) ($q['days'] ?? 0), [7, 28], true) ? (int) $q['days'] : null,
            'item' => (int) ($q['item'] ?? 0) > 0 ? (int) $q['item'] : null,
            'q'    => is_string($q['q'] ?? null) && trim($q['q']) !== '' ? trim($q['q']) : null,
        ]));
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

    /**
     * GET /admin/rentals/{id}/agreements/{aid} — a rental agreement, the
     * renter's copy, as a PDF; `/business` after it, the business's copy,
     * with each unit's serial.
     */
    public function agreement(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $rental    = $this->rental($vars);
        $agreement = Agreement::find((int) ($vars['aid'] ?? 0));
        $office    = ($vars['copy'] ?? '') === 'business';
        if ($agreement === null || (int) $agreement['rental_id'] !== (int) $rental['id'] || ($bytes = Agreement::pdfBytes($agreement, $office)) === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            return;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . Agreement::fileName($agreement, $office) . '"');
        \Cms\Http\Cache::noStore(true);
        echo $bytes;
    }

    /** GET /admin/rentals/new — a rental for a walk-in or a phone call. */
    public function create(array $vars = []): void
    {
        $this->require(['id' => 0], 'rent');
        // FROM THE CALENDAR: an empty day on a unit's row opens this with its
        // item and its day chosen.
        $pickup = is_string($_GET['pickup'] ?? null) && \Cms\Rentals\Availability::isDay((string) $_GET['pickup']) ? (string) $_GET['pickup'] : \Cms\Helpers\Dates::today();
        $itemId = max(0, (int) ($_GET['item'] ?? 0));
        $this->newForm(['pickup' => $pickup, 'return' => '', 'lines' => [['post_id' => $itemId > 0 ? (string) $itemId : '', 'quantity' => '1']],
            'name' => '', 'email' => '', 'phone' => '', 'delivery' => '', 'delivery_address' => '', 'delivery_notes' => '',
            'address' => '', 'pickup_time' => '', 'jobsite' => '', 'answers' => []], [], null);
    }

    /**
     * POST /admin/rentals — A RENTAL STAFF ADD, under the same rules as one
     * made online, each rule it breaks named and Rent anyway past exactly those
     * (`Counter::staffRules()`), as a staff booking is. Confirmed at once,
     * paid in person. It asks what the checkout asks (`Rentals\Checkout::problems()`):
     * the street address, a pickup's time and where it will be used, as
     * Settings → Rentals asks them, a time past the day's hours being a rule
     * Rent anyway goes past, and the questions of the items' types.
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
            'address'          => trim(str_replace("\r\n", "\n", (string) ($_POST['address'] ?? ''))),
            'pickup_time'      => trim((string) ($_POST['pickup_time'] ?? '')),
            'jobsite'          => trim(str_replace("\r\n", "\n", (string) ($_POST['jobsite'] ?? ''))),
            'answers'          => is_array($_POST['answers'] ?? null) ? array_map(static fn ($v): string => (string) $v, array_filter($_POST['answers'], 'is_scalar')) : [],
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
        // WHAT ITS AGREEMENT NEEDS, as the checkout asks it.
        if (\Cms\Rentals\Settings::asksStreet() && $form['address'] === '') {
            $rules['hard'][] = 'Give the renter\'s street address.';
        }
        $pickupTime = null;
        if ($form['delivery'] !== '1' && \Cms\Rentals\Settings::asksTime()) {
            $pickupTime = \Cms\Bookings\Schedule::time($form['pickup_time']);
            if ($pickupTime === null) {
                $rules['hard'][] = 'Give the pickup time.';
            } elseif (\Cms\Rentals\Availability::isDay($form['pickup'])
                      && ($late = \Cms\Rentals\Availability::pickupTimeProblem($form['pickup'], $pickupTime)) !== null) {
                $rules['broken']['time'] = $late;
            }
        }
        if ($form['delivery'] !== '1' && \Cms\Rentals\Settings::asksJobsite() && $form['jobsite'] === '') {
            $rules['hard'][] = 'Say where it will be used.';
        }
        $answered = \Cms\Bookings\BookForm::read(\Cms\Rentals\Questions::fields(\Cms\Rentals\Questions::typesOf(array_column($want, 'post_id'))), $form['answers'], 'rent');
        foreach ($answered['errors'] as $key => $problem) {
            $rules['hard'][] = $this->questionLabel($key) . ': ' . $problem;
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
                'address' => \Cms\Rentals\Settings::asksStreet() ? $form['address'] : null, 'pickup_time' => $pickupTime,
                'jobsite' => $form['delivery'] !== '1' && \Cms\Rentals\Settings::asksJobsite() ? $form['jobsite'] : null,
                'answers' => $answered['answers'],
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

    /** A question's label, by its key, for a refusal that names it. */
    private function questionLabel(string $key): string
    {
        foreach (\Cms\Rentals\Questions::fields(\Cms\Rentals\Item::types()) as $field) {
            if ((string) $field['key'] === $key) {
                return (string) ($field['label'] ?? $key);
            }
        }

        return $key;
    }

    /**
     * @param array<string, mixed>                                      $form
     * @param list<string>                                              $errors
     * @param array{broken: array<string, string>, token: string}|null $anyway
     */
    private function newForm(array $form, array $errors, ?array $anyway): void
    {
        // THE QUESTIONS OF EVERY RENTABLE TYPE: those of the items chosen are asked (`store()`).
        $questions = \Cms\Rentals\Questions::fields(\Cms\Rentals\Item::types());
        $answers   = \Cms\Bookings\BookForm::typed($questions, (array) ($form['answers'] ?? []));
        $shown     = \Cms\Bookings\BookForm::shown($questions, $answers);
        $items = [];
        foreach (\Cms\Rentals\Item::types() as $type) {
            $stmt = Database::getInstance()->prepare("SELECT id, title FROM posts WHERE post_type = ? AND status IN ('published', '" . \Cms\Models\Post::UNLISTED . "') ORDER BY title, id");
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

    /** GET /admin/rentals/calendar — each item and its units across `?days=` 7, 14 or 28 from `?from=`, today by default; `?item=` one item, `?q=` a search. */
    public function calendar(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $from  = is_string($_GET['from'] ?? null) && \Cms\Rentals\Availability::isDay((string) $_GET['from']) ? (string) $_GET['from'] : \Cms\Helpers\Dates::today();
        $span  = in_array((int) ($_GET['days'] ?? 14), [7, 14, 28], true) ? (int) ($_GET['days'] ?? 14) : 14;
        $item  = max(0, (int) ($_GET['item'] ?? 0));
        $find  = is_string($_GET['q'] ?? null) ? trim((string) $_GET['q']) : '';
        $board = \Cms\Rentals\Board::timeline($from, $span, $item, $find);
        $rentables = \Cms\Database\Database::getInstance()->query(
            "SELECT DISTINCT p.id, p.title FROM rental_units u JOIN posts p ON p.id = u.post_id WHERE u.retired_at IS NULL AND p.status <> 'trash' ORDER BY p.title"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $said        = $this->takeSaid();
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
        $agreements = Agreement::forRental((int) $rental['id']);
        $reads      = [];
        foreach ($lines as $line) {
            $reads[(int) $line['id']] = \Cms\Rentals\Item::find((int) $line['post_id'])['reads'] ?? ['hours' => false, 'fuel' => false];
        }
        $typedOut   = $_SESSION[self::TYPED] ?? null;
        unset($_SESSION[self::TYPED]);
        $typedOut   = is_array($typedOut) && (int) ($typedOut['rental'] ?? 0) === (int) $rental['id'] ? $typedOut : null;
        $user       = Auth::user();
        $staffName  = is_string($typedOut['staff_name'] ?? null) ? (string) $typedOut['staff_name']
            : trim((string) (($user['display_name'] ?? '') !== '' ? $user['display_name'] : ($user['username'] ?? '')));
        $may        = array_combine(array_keys(Settings::MANAGER), array_map([$this, 'may'], array_keys(Settings::MANAGER)));
        // THE CHARGES AT RETURN: offered while due, as typed after a refusal;
        // the statement once settled, and what is left owed.
        $offered    = (string) ($rental['charges_status'] ?? '') === 'due' ? Charges::proposed((int) $rental['id']) : [];
        $typedCharges = is_array($typedOut['charges'] ?? null) ? $typedOut['charges'] : null;
        $statement  = Charges::statement($rental);
        $owed       = Charges::owed($rental);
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
        return Settings::lets($step);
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
                    ['visibility' => 'private', 'belongs_to' => \Cms\Media\Access::RENTAL, 'alt_text' => 'Rental #' . (int) $rental['id'] . ', ' . ($stage === 'out' ? 'at check-out' : 'at check-in')], true);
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
