<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Commerce\Cart;
use Cms\Commerce\Checkout;
use Cms\Commerce\Countries;
use Cms\Commerce\Coupon;
use Cms\Commerce\Money;
use Cms\Commerce\PaymentMethods;
use Cms\Commerce\Product;
use Cms\Commerce\Totals;
use Cms\Helpers\Template;
use Cms\Http\Cache;
use Cms\Models\Option;
use Cms\Models\Order;
use Cms\Security\Csrf;
use Cms\SEO\Head;
use Cms\Site\Words;

/**
 * THE PUBLIC SHOP — basket, checkout, and the page a customer lands on after.
 *
 * ── EVERY WRITE IS A POST WITH A CSRF TOKEN, AND THEN A REDIRECT ────────────
 * `GET /cart/add/12` would let any page on the internet put things in a
 * visitor's basket with an `<img>` tag, and would let the browser's back button
 * and its prefetcher do it too. Every mutation here is a POST, checked, and
 * answered with a 303 — so a refresh on the cart page re-reads the cart rather
 * than re-adding to it.
 *
 * ── AND THE SHOP PAGES ARE NOT INDEXABLE ────────────────────────────────────
 * A basket is one visitor's, a checkout is a form, and an order-received page
 * is somebody's address behind an unguessable key. `Head`'s default is
 * `index, follow`, so each of these sets `noindex` explicitly. The one that
 * matters is the receipt: without it, a crawler that ever sees the URL puts a
 * customer's name and address into public search results.
 */
class ShopController
{
    // ── The basket ──────────────────────────────────────────────────────────

    public function cart(array $vars = []): void
    {
        $items    = Cart::items();
        // THE BASKET'S RENTALS, as the page and a theme word them (`Rentals\Basket::summary()`), or null;
        // and, without rentals, whether a booking in it is asked for on a day (`Bookings\Request`).
        $rentals  = \Cms\Rentals\Basket::summary($items);
        $bookingRequest = $rentals === null && \Cms\Bookings\Request::inBasket($items);
        // WHAT THE BASKET CHANGED AS IT WAS READ, said on the basket itself: a
        // time filled or closed, a size sold out, a line made smaller. Read
        // here, they were kept until a checkout emptied it, and a line that
        // went said nothing on the page the customer was looking at.
        $changed = Cart::takeNotices();
        if ($changed !== []) {
            // AFTER WHAT WAS ALREADY TO BE SAID, such as "added to your basket".
            $before = trim((string) ($_SESSION['shop_notice']['text'] ?? ''));
            $this->notice(trim($before . ' ' . implode(' ', $changed)), 'error', false);
        }
        $subtotal = Cart::subtotal();
        // ONE PLACE ADDS AN ORDER UP — `Commerce\Totals`. The basket, the
        // checkout page, `Order::place()` and the receipt all ask it, so they
        // cannot print different figures for the same cart.
        $totals   = Totals::forCart();

        Head::set([
            'title'  => Words::of('basket') . ' — ' . $this->siteName(),
            'robots' => 'noindex, nofollow',
        ]);

        $pageTitle = Words::of('basket');

        ob_start();
        require Template::locate('shop/cart.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    /**
     * The most lines one POST to `cart/add` puts in: each is checked against
     * the database, so a form of a thousand lines is not a thousand reads.
     */
    private const MOST_LINES = 50;

    /**
     * POST /cart/add — one line, or several from one form.
     *
     * One line is `product_id`, `quantity` and, for a product with options,
     * `variation_id`, as a product's page sends them. SEVERAL are
     * `items[n][product_id]`, `items[n][quantity]` and `items[n][variation_id]`,
     * beside those or instead of them, so a product's own form can carry its
     * extras as tick boxes and one button adds them all. Each line is checked
     * as one is (`line()`); a line with no product, an extra left unticked,
     * or a quantity of 0 is skipped, not refused. One notice says what went
     * in, and names each line that could not, and why.
     */
    public function addToCart(array $vars = []): void
    {
        $this->requireCsrf();

        $items = is_array($_POST['items'] ?? null) ? $_POST['items'] : null;
        $lines = [];
        // THE ONE LINE, AS IT ALWAYS WAS, when it is the form, or when a form
        // with several names its product beside them.
        if ($items === null || (int) ($_POST['product_id'] ?? 0) > 0) {
            // A QUANTITY OF ZERO OR LESS ON AN "ADD" IS A MALFORMED REQUEST, not an
            // instruction to remove. `Cart::add()` would treat a negative as a
            // decrement, so a crafted POST could empty a basket from a product
            // page; ask for at least one.
            $lines[] = [(int) ($_POST['product_id'] ?? 0), max(1, (int) ($_POST['quantity'] ?? 1)), (int) ($_POST['variation_id'] ?? 0)];
        }
        $over = 0;
        foreach ($items ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $postId = (int) ($item['product_id'] ?? 0);
            // NO QUANTITY IS ONE, as on the one line, so a tick box that sends
            // the product is the whole of an extra. 0 or less is a line not
            // chosen, never a decrement.
            $quantity = array_key_exists('quantity', $item) ? (int) $item['quantity'] : 1;
            if ($postId <= 0 || $quantity <= 0) {
                continue;
            }
            if (count($lines) >= self::MOST_LINES) {
                $over++;
                continue;
            }
            $lines[] = [$postId, $quantity, (int) ($item['variation_id'] ?? 0)];
        }

        // ONE LINE POSTED AS ONE: today's sentences, word for word.
        if ($items === null) {
            [$postId, $quantity, $variationId] = $lines[0];
            $said = $this->line($postId, $quantity, $variationId, false);
            $this->notice($said['text'], $said['tone']);
            $this->back(BASE_URL . '/cart');
        }

        if ($lines === []) {
            $this->notice(Words::of('basket_choose_something'), 'error');
            $this->back(BASE_URL . '/cart');
        }

        // ── ONE NOTICE FOR THE LOT ────────────────────────────────────────
        // What went in, by the first line's name and a count of the rest, and
        // then each line that did not, by its name and why, in the form's
        // order. A product the visitor cannot see is never named: it is
        // counted, as private as it was on its own.
        $added   = [];
        $reasons = [];
        $gone    = 0;
        // EVERY LINE NOT ADDED ONE THEY CAN OPEN ALREADY, which is said as good news.
        $allOpen = true;
        foreach ($lines as [$postId, $quantity, $variationId]) {
            $said = $this->line($postId, $quantity, $variationId, true);
            if ($said['added'] !== '') {
                $added[] = $said['added'];
                continue;
            }
            $allOpen = $allOpen && $said['tone'] === 'success';
            if ($said['gone']) {
                $gone++;
                $reasons['gone'] = '';
                continue;
            }
            $reasons[$said['text']] = $said['text'];
        }
        if ($gone > 0) {
            $reasons['gone'] = Words::many('basket_gone', $gone);
        }
        if ($over > 0) {
            $reasons['over'] = Words::of('basket_most_lines', ['n' => self::MOST_LINES]);
        }
        $first = $added === [] ? [] : [count($added) === 1
            ? Words::of('basket_added', ['title' => $added[0]])
            : Words::of('basket_added_more', ['title' => $added[0], 'n' => count($added) - 1])];
        $this->notice(implode(' ', array_merge($first, array_values($reasons))), $added !== [] || $allOpen ? 'success' : 'error');
        $this->back(BASE_URL . '/cart');
    }

    /**
     * One line into the basket, checked as every line is: what went in, by
     * its name and option, or why it did not. `$named` says each refusal by
     * the product's name, as a form of several lines needs; without it the
     * sentences are the one line's, as a product's page has always had them.
     *
     * @return array{added: string, text: string, tone: string, gone: bool}
     */
    private function line(int $postId, int $quantity, int $variationId, bool $named): array
    {
        $no = static fn (string $text, string $tone = 'error'): array
            => ['added' => '', 'text' => $text, 'tone' => $tone, 'gone' => false];

        $product = Product::find($postId);
        // ONLY WHAT A VISITOR CAN SEE IS SOLD. A product that is private, has
        // a publish date still to come or has had its unpublish date answers
        // 404 at its address, and a post made by hand reaches no further.
        $row = $product !== null ? \Cms\Models\Post::find($postId) : null;
        if ($row !== null && (!in_array(\Cms\Models\Post::siteStatus($row), ['published', \Cms\Models\Post::UNLISTED, 'password'], true)
                || \Cms\Models\Post::isScheduled($row) || \Cms\Models\Post::hasEnded($row))) {
            $product = null;
        }

        if ($product === null) {
            return ['added' => '', 'text' => Words::of('basket_gone'), 'tone' => 'error', 'gone' => true];
        }
        $title = (string) $product['title'];
        if ($row !== null && \Cms\Bookings\Offering::isType((string) $row['post_type'])) {
            // A BOOKABLE OFFERING IS BOOKED AT A TIME, on its page's Book form (`book()`).
            return $no(Words::of('basket_offering', ['title' => $title]));
        }
        if (!empty($product['arranged'])) {
            return $no(Words::of('basket_arranged', ['title' => $title]));
        }
        if ($row !== null && \Cms\Content\Courses::isCourseType((string) $row['post_type']) && \Cms\Content\Courses::isFree($row)) {
            // A FREE COURSE IS TAKEN, NOT BOUGHT: one click on its page.
            return $no(Words::of('basket_course_free', ['title' => $title]));
        }
        if ($row !== null && \Cms\Members\Access::has((int) \Cms\Members\Member::currentId(), \Cms\Content\Courses::accessId($row))) {
            return $no(Words::of('basket_course_open', ['title' => $title]), 'success');
        }
        if (!$product['purchasable']) {
            return $no(Words::of('out_of_stock_named', ['title' => $title]));
        }

        $chosen = null;
        foreach ($product['variations'] as $v) {
            if ((int) $v['id'] === $variationId) {
                $chosen = $v;
                break;
            }
        }
        // ── A CHOICE THAT WAS NOT MADE IS NOT A DEFAULT ────────────────────
        // The select is `required`, so this is a hand-made POST or a browser
        // that ignored it — and "one shirt" with no size is an order the shop
        // cannot pack. Picking the first for them is worse than asking again.
        if ($product['variations'] !== [] && ($variationId <= 0 || ($named && $chosen === null))) {
            return $no($named ? Words::of('basket_choose_option_for', ['title' => $title]) : Words::of('basket_choose_option'));
        }
        // A SOLD-OUT OPTION, by its name, where a line of several must say why.
        if ($named && $chosen !== null && !\Cms\Commerce\Variation::isPurchasable($chosen)) {
            return $no(Words::of('out_of_stock_named', ['title' => $title . ' — ' . (string) $chosen['label']]));
        }

        if (!Cart::add($postId, $quantity, $variationId)) {
            return $no($named ? Words::of('basket_not_added_named', ['title' => $title]) : Words::of('basket_not_added'));
        }
        $name = $title . ($chosen !== null ? ' — ' . (string) $chosen['label'] : '');

        return ['added' => $name, 'text' => Words::of('basket_added', ['title' => $name]), 'tone' => 'success', 'gone' => false];
    }

    /**
     * POST /cart/book — a time of a bookable offering into the basket, from
     * its page's Book form (`partials/book-form.php`): its party, their
     * answers to its questions (`Bookings\Questions`) and their agreement to
     * the terms and the waiver as they were shown (`Bookings\Terms`), each
     * checked; the places left asked of the engine (`Bookings\Book::left()`).
     * Refused, it goes back to the form with what was typed, saying why. Five
     * tries per address in ten minutes (`Bookings\Booking::tryFrom()`).
     */
    public function book(array $vars = []): void
    {
        $this->requireCsrf();
        $postId = (int) ($_POST['product_id'] ?? 0);
        $timeId = (int) ($_POST['time_id'] ?? 0);
        $party  = (int) ($_POST['party'] ?? 0);
        $day    = (string) ($_POST['day'] ?? '');

        // ONLY WHAT A VISITOR CAN SEE IS BOOKED, as `addToCart()` sells.
        $product = Product::find($postId);
        $row     = $product !== null ? \Cms\Models\Post::find($postId) : null;
        if ($row === null || !\Cms\Bookings\Offering::isType((string) $row['post_type'])
            || !in_array(\Cms\Models\Post::siteStatus($row), ['published', \Cms\Models\Post::UNLISTED, 'password', 'members'], true)
            || \Cms\Models\Post::isScheduled($row) || \Cms\Models\Post::hasEnded($row)
            // FOR MEMBERS, booked by those it is open to (`Members\Access::mayRead()`).
            || !\Cms\Members\Access::mayRead($row)) {
            $this->notice(Words::of('book_gone'), 'error');
            $this->redirect(BASE_URL . '/');
        }
        $page  = \Cms\Helpers\Url::entry($row) . (\Cms\Bookings\Schedule::isDay($day) ? '?day=' . $day : '') . '#book';
        $kept  = ['day' => $day, 'time_id' => $timeId, 'typed' => ['party' => (string) $party, 'answers' => []], 'errors' => [], 'error' => ''];
        $refuse = function (array $kept) use ($postId, $page): void {
            \Cms\Bookings\BookForm::keep($postId, $kept);
            $this->redirect($page);
        };

        if (!\Cms\Bookings\Booking::tryFrom(\Cms\Security\ClientIp::key())) {
            $refuse(['error' => Words::of('book_too_many')] + $kept);
        }

        // BOOKED BY REQUEST (`Bookings\Request`): the day and the part of it asked
        // for give the time it is a booking of, then it is booked as any time is.
        $offering = \Cms\Bookings\Offering::find($postId);
        if ($offering !== null && $offering['requests']) {
            $part         = (string) ($_POST['request_part'] ?? '');
            $kept['part'] = $part;
            $why          = \Cms\Bookings\Request::refused($offering, $day, $part, max(1, $party));
            if ($why !== null) {
                $refuse(['error' => $why] + $kept);
            }
            $timeId          = (int) \Cms\Bookings\Request::timeFor($offering, $day, $part);
            $kept['time_id'] = $timeId;
        }

        $time  = \Cms\Bookings\Book::time($timeId);
        $read  = \Cms\Bookings\BookForm::read(\Cms\Bookings\Questions::fields((string) $row['post_type']), is_array($_POST['answers'] ?? null) ? $_POST['answers'] : []);
        $kept['typed']['answers'] = $read['typed'];
        if ($read['errors'] !== []) {
            $kept['errors']['answers'] = $read['errors'];
        }
        $terms  = \Cms\Bookings\Terms::terms();
        $waiver = \Cms\Bookings\Terms::waiver();
        $left   = $time !== null && $time['offering_id'] === $postId ? \Cms\Bookings\Book::left($time) : 0;
        $key    = Cart::key($postId, 0, $timeId);

        if ($time === null || $time['offering_id'] !== $postId) {
            $kept['error'] = Words::of('book_choose_time');
        } elseif ($left === 0) {
            $kept['error'] = Words::of('book_time_gone');
        } elseif (Cart::bookingDetails($key) !== null) {
            $kept['error'] = Words::of('book_in_basket', ['title' => (string) $product['title'], 'time' => \Cms\Bookings\Book::when($time)]);
        } elseif ((string) ($_POST['terms_version'] ?? '') !== $terms['version'] || (string) ($_POST['waiver_version'] ?? '') !== (string) ($waiver['version'] ?? '')) {
            // AGREED TO AS SHOWN: the wording changed while the page was open.
            $kept['error'] = Words::of('book_terms_changed');
        }
        if ($party < 1) {
            $kept['errors']['party'] = Words::of('book_party_missing');
        } elseif ($time !== null && $left > 0 && $party > $left) {
            $kept['errors']['party'] = Words::many('book_party_most', $left);
        }
        if ($terms['wording'] !== '' && ($_POST['agree_terms'] ?? '') !== '1') {
            $kept['errors']['terms'] = Words::of('book_agree_terms');
        }
        if ($waiver !== null && ($_POST['agree_waiver'] ?? '') !== '1') {
            $kept['errors']['waiver'] = Words::of('book_agree_waiver');
        }
        if ($kept['error'] !== '' || $kept['errors'] !== []) {
            if ($kept['error'] === '') {
                $kept['error'] = Words::of('book_fix');
            }
            $refuse($kept);
        }

        if ($time === null || !Cart::add($postId, $party, 0, $timeId)) {
            $refuse(['error' => Words::of('book_time_gone')] + $kept);
        }
        Cart::setBookingDetails($key, [
            'answers'   => $read['answers'],
            'terms'     => $terms['version'],
            'waiver'    => (string) ($waiver['version'] ?? ''),
            'agreed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->notice(Words::many('book_added', $party, ['title' => (string) $product['title'], 'time' => \Cms\Bookings\Book::when($time)]), 'success');
        $this->redirect(BASE_URL . '/cart');
    }

    /**
     * An address left for a sold-out option, or a sold-out product: emailed
     * once when it is back, and not kept after that (`StockAlert`).
     */
    public function notifyWhenBack(array $vars = []): void
    {
        $this->requireCsrf();

        $product     = Product::find((int) ($_POST['product_id'] ?? 0));
        $variationId = (int) ($_POST['waitlist_option'] ?? 0);
        if ($product === null) {
            $this->notice(Words::of('basket_gone'), 'error');
            $this->back(BASE_URL . '/');
            return;
        }
        $option = null;
        foreach ($product['variations'] as $v) {
            if ((int) $v['id'] === $variationId) {
                $option = $v;
            }
        }
        if ($product['variations'] !== [] && $option === null) {
            $this->notice(Words::of('waitlist_choose'), 'error');
            $this->back(BASE_URL . '/');
            return;
        }
        $name = $option !== null ? Words::of('product_in_option', ['title' => (string) $product['title'], 'option' => (string) $option['label']]) : (string) $product['title'];

        // BACK ALREADY, while the page was open: said so, rather than kept for
        // an email that would wait for it to sell out and come back again.
        if ($option !== null ? \Cms\Commerce\Variation::isPurchasable($option) : $product['purchasable']) {
            $this->notice(Words::of('waitlist_back', ['title' => $name]), 'success', false);
            $this->back(BASE_URL . '/');
            return;
        }

        $error = \Cms\Commerce\StockAlert::waitFor((int) $product['id'], $option !== null ? (int) $option['id'] : null,
            (string) ($_POST['email'] ?? ''));
        $this->notice($error ?? Words::of('waitlist_kept', ['title' => $name]), $error !== null ? 'error' : 'success', false);
        $this->back(BASE_URL . '/');
    }

    public function updateCart(array $vars = []): void
    {
        $this->requireCsrf();

        // ONE FORM, EVERY LINE. The cart page posts `quantity[<key>]` for each
        // row at once, so "Update basket" means what it says rather than
        // applying the last box the customer touched.
        //
        // THE KEY IS A LINE, NOT A PRODUCT — `14` or `14:3`. A basket holding a
        // small and a large is two lines of one product, and addressing them by
        // product id would set both to whichever box was read last.
        $quantities = $_POST['quantity'] ?? [];
        if (is_array($quantities)) {
            foreach ($quantities as $lineKey => $quantity) {
                Cart::setQuantity((string) $lineKey, (int) $quantity);
            }
        }

        $remove = trim((string) ($_POST['remove'] ?? ''));
        if ($remove !== '') {
            Cart::remove($remove);
            $this->notice(Words::of('basket_removed'), 'success');
        } else {
            $this->notice(Words::of('basket_updated'), 'success');
        }

        $this->redirect(BASE_URL . '/cart');
    }

    /**
     * Apply or remove a discount code.
     *
     * ── THE REFUSAL IS THE INTERESTING HALF ─────────────────────────────────
     * Six different situations end with no discount, and "that code is not
     * valid" against a code read off a poster is the message that generates the
     * phone call. `Coupon::explain()` says which — expired, spent, not started,
     * too small a basket, withdrawn, never existed — because five of those the
     * customer can do something about.
     */
    public function applyCoupon(array $vars = []): void
    {
        $this->requireCsrf();

        // REMOVING IS ALWAYS ALLOWED and never an error. A customer taking a
        // code off should not be told anything is wrong.
        if (!empty($_POST['remove_coupon'])) {
            Cart::clearCoupon();
            $this->notice(Words::of('coupon_removed'), 'success');
            $this->redirect(BASE_URL . '/cart');

            return;
        }

        $typed  = Coupon::normalise((string) ($_POST['coupon_code'] ?? ''));
        if ($typed === '') {
            $this->notice(Words::of('coupon_type_first'), 'error');
            $this->redirect(BASE_URL . '/cart');

            return;
        }

        $coupon = Coupon::find($typed);
        if ($coupon === null) {
            $this->notice(Coupon::explain(Coupon::NOT_FOUND), 'error');
            $this->redirect(BASE_URL . '/cart');

            return;
        }

        // CHECKED AGAINST THE BASKET AS IT STANDS. A minimum-spend refusal has
        // to name the figure, which `explain()` does, or "spend more" is an
        // instruction nobody can follow.
        $refusal = Coupon::refusalFor(
            $coupon,
            Cart::subtotal(),
            \Cms\Helpers\Dates::today(),
            Coupon::eligible($coupon, Coupon::cartLines())
        );
        if ($refusal !== '') {
            $this->notice(Coupon::explain($refusal, $coupon), 'error');
            $this->redirect(BASE_URL . '/cart');

            return;
        }

        Cart::setCoupon($typed);
        $this->notice(
            Words::of('coupon_takes_off', ['code' => $typed, 'what' => $this->couponSays($coupon)]),
            'success'
        );
        $this->redirect(BASE_URL . '/cart');
    }

    // ── Checkout ────────────────────────────────────────────────────────────

    public function checkout(array $vars = []): void
    {
        $this->renderCheckout($this->blankForm(), []);
    }

    public function placeOrder(array $vars = []): void
    {
        $this->requireCsrf();

        $form   = Checkout::readForm($_POST);
        // A BASKET WITH RENTALS IS PAID AS ITS RENTALS ASK (`Rentals\Checkout::method()`):
        // a reservation request in person, the rest on Stripe's page. The page offers no choice.
        $rentalMethod = \Cms\Rentals\Checkout::method(Cart::items());
        if ($rentalMethod !== null) {
            $form['payment_method'] = $rentalMethod;
        }

        // "UPDATE THE TOTAL" — the form drawn again with the figures for the
        // address as it stands, nothing placed and nothing refused yet. What
        // `checkout.js` does in place, for a browser without it.
        if (!empty($_POST['refresh'])) {
            $this->renderCheckout($form, []);
            return;
        }

        $errors = Checkout::validate($form);

        if ($errors !== []) {
            // ── SAY WHAT CHANGED, NOT THAT SOMETHING DID ───────────────────
            // `validate()` reads the cart, and reading the cart is what PRUNES
            // it — so by the time it reports "There is nothing in your basket"
            // the reason is already known and one function call away.
            $notices = Cart::takeNotices();
            if ($notices !== [] && isset($errors['cart'])) {
                $errors['cart'] = implode(' ', $notices);
            }
            $this->renderCheckout($form, $errors);
            return;
        }

        $order = Checkout::place($form);

        if ($order === null) {
            // ── THE SPECIFIC REASON WINS OVER THE GENERIC ONE ──────────────
            // `place()` can refuse something `validate()` accepted a moment
            // earlier — the last unit sold to somebody else between the two.
            //
            // Re-validating FIRST gets the wrong answer: `Cart::items()` clamps
            // to what is in stock, so
            // the sold-out line is already gone from the basket by the time we
            // ask again, and `validate()` says "There is nothing in your
            // basket." to a customer who had something in it one second ago.
            //
            // True, useless, and alarming. `lastError()` knows WHICH product
            // went, so it is preferred whenever it has something to say.
            $reason = Checkout::lastError();
            $errors = $reason !== ''
                ? ['cart' => $reason]
                : (Checkout::validate($form) ?: [
                    'cart' => Words::of('checkout_basket_changed'),
                  ]);
            $this->renderCheckout($form, $errors);
            return;
        }

        // ITS RENTALS' AND BOOKINGS' DOCUMENTS SIGNED AND KEPT AS PDFS, and a
        // reservation request told to the renter and to staff (`Rentals\Checkout::afterOrder()`).
        \Cms\Rentals\Checkout::afterOrder($order, \Cms\Security\ClientIp::get());

        // ── A CARD IS PAID ON STRIPE'S PAGE (`Commerce\Stripe`) ─────────────
        // The order is placed, unpaid, and the customer is sent to pay it;
        // Stripe's webhook marks it paid. Stripe not answering leaves it on its
        // page, unpaid, with a way to try again.
        if (!PaymentMethods::isOffline((string) $order['payment_method'])) {
            $pay = \Cms\Commerce\Stripe::checkout($order);
            $this->redirect($pay ?? BASE_URL . '/order/' . $order['order_key'] . '?unpaid=1');
        }

        $this->redirect(BASE_URL . '/order/' . $order['order_key']);
    }

    /**
     * POST /order/{key}/pay — another try at paying an unpaid card order on
     * Stripe's page: a new one for it, as the order now stands. Any other
     * order goes back to its own page.
     */
    public function payAgain(array $vars = []): void
    {
        $this->requireCsrf();
        $order = Order::findByKey((string) ($vars['key'] ?? ''));
        if ($order === null) {
            Template::notFound();
            return;
        }
        $back = BASE_URL . '/order/' . $order['order_key'];
        if (!PaymentMethods::isOffline((string) $order['payment_method']) && (string) $order['status'] === 'pending') {
            // ITS PLACES HELD AGAIN FIRST, where a hold ran out (`Bookings\Lifecycle::holdAgain()`):
            // an order whose booking was let go, or whose time filled, is not paid for as it stands.
            $why = \Cms\Bookings\Lifecycle::holdAgain((int) $order['id']) ?? \Cms\Rentals\Lifecycle::holdAgain((int) $order['id']);
            if ($why !== null) {
                $this->notice($why, 'error', false);
                $this->redirect($back);
            }
            $pay = \Cms\Commerce\Stripe::checkout($order);
            $this->redirect($pay ?? $back . '?unpaid=1');
        }
        $this->redirect($back);
    }

    /**
     * @param array<string, string> $form
     * @param array<string, string> $errors
     */
    private function renderCheckout(array $form, array $errors): void
    {
        $items     = Cart::items();
        // THE BASKET'S RENTALS: the delivery, the deposits and what happens next
        // (`Rentals\Basket::summary()`), or null; and the documents its rentals
        // and bookings are signed with (`Rentals\Checkout::shown()`).
        $rentals   = \Cms\Rentals\Basket::summary($items);
        $documents = \Cms\Rentals\Checkout::shown($items);
        // WITHOUT RENTALS, A BOOKING ASKED FOR ON A DAY (`Bookings\Request`):
        // sent as a request, with nothing to choose and nothing paid online.
        $bookingRequest = $rentals === null && \Cms\Bookings\Request::inBasket($items);
        $subtotal  = Cart::subtotal();
        // FOR THE ADDRESS ON THE FORM AND HOW IT IS GOT — delivered there, or
        // collected — or estimated for the shop's own place until the address
        // names a province (`Checkout::taxPlace()`).
        $totals    = Totals::forCheckout($form);
        $methods   = PaymentMethods::enabled(Cart::hasDeliverable());
        $countries = Countries::ALL;
        // A COURSE IN THE BASKET AND NO MEMBER SIGNED IN: the page asks them
        // to sign in or make an account first, and comes back here; the course
        // called what its type calls it ("An online workshop").
        $needs      = Checkout::accountNeeded();
        $signInFor  = $needs !== null ? (string) $needs['title'] : null;
        $signInNoun = $needs !== null ? \Cms\Content\Courses::aNoun((string) $needs['post_type']) : null;
        $signInAt  = \Cms\Helpers\Url::page('account/sign-in') . '?next=' . rawurlencode('/checkout');
        $joinAt    = \Cms\Members\Member::open() ? \Cms\Helpers\Url::page('account/join') . '?next=' . rawurlencode('/checkout') : null;

        Head::set([
            'title'  => Words::of('checkout') . ' — ' . $this->siteName(),
            'robots' => 'noindex, nofollow',
        ]);

        $pageTitle = Words::of('checkout');

        ob_start();
        require Template::locate('shop/checkout.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    // ── The receipt ─────────────────────────────────────────────────────────

    /**
     * GET /checkout/totals — the checkout's figures for an address, drawn on
     * their own for `checkout.js` to put in place when the province changes.
     *
     * Read-only: the basket as it stands, taxed for the place the address
     * fields name. It takes only those fields, never the whole form — a GET
     * address ends up in logs, and nothing else on the checkout belongs in
     * one.
     */
    public function checkoutTotals(array $vars = []): void
    {
        $form   = Checkout::readForm(array_intersect_key($_GET, array_flip([
            'billing_country', 'billing_region', 'billing_region_text',
            'shipping_country', 'shipping_region', 'shipping_region_text', 'ship_elsewhere', 'delivery_method',
            'rental_delivery', 'rental_delivery_country', 'rental_delivery_region', 'rental_delivery_region_text',
        ])));
        $totals = Totals::forCheckout($form);

        header('Content-Type: text/html; charset=UTF-8');
        Cache::noStore();
        header('X-Robots-Tag: noindex');
        require Template::locate('shop/totals.php');
    }

    /**
     * The order-received page, found by key.
     *
     * BY KEY, NEVER BY ID — `Order::findByKey()`'s docblock has the reasoning.
     * A 404 for an unknown key rather than a message: "no such order" and "not
     * your order" must look identical, or the difference is a way to find out
     * which order numbers exist.
     */
    public function orderReceived(array $vars = []): void
    {
        $order = Order::findByKey((string) ($vars['key'] ?? ''));

        if ($order === null) {
            Template::notFound();
            return;
        }

        // BACK FROM STRIPE'S PAGE WITH THE SESSION PAID IN: settled now, from
        // what Stripe says of it, and the page drawn as it then stands.
        $session = $_GET['session'] ?? null;
        if (is_string($session) && $session !== '') {
            \Cms\Commerce\Stripe::returned($order, $session);
            $order = Order::find((int) $order['id']) ?? $order;
        }
        // BACK FROM STRIPE'S PAGE WITHOUT PAYING: that page closed at Stripe,
        // so a tab left open on it cannot pay the order later.
        if (!empty($_GET['cancelled'])) {
            \Cms\Commerce\Stripe::cancelled($order);
        }

        $items       = Order::items((int) $order['id']);
        $instructions = PaymentMethods::describe((string) $order['payment_method'], Order::delivers($order))['instructions'];
        // ITS RENTALS: what happens next, the signed copies (`Rentals\Checkout::confirmation()`).
        $rentals     = \Cms\Rentals\Checkout::confirmation($order);

        Head::set([
            'title'  => Words::of('order_title', ['number' => Order::number($order)]) . ' — ' . $this->siteName(),
            'robots' => 'noindex, nofollow',
        ]);

        $pageTitle = Words::of('order_thanks');

        ob_start();
        require Template::locate('shop/order-received.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    // ── Plumbing ────────────────────────────────────────────────────────────

    /**
     * What an applied code does to this basket, for the notice that says it
     * was applied: "$4.50 off", "free delivery", or both.
     */
    private function couponSays(array $coupon): string
    {
        $off  = Coupon::discountOn($coupon, Cart::subtotal(), null, Coupon::cartLines());
        $off  = $off > 0 ? Words::of('coupon_what_off', ['amount' => Money::format($off)]) : '';
        $free = !empty($coupon['free_shipping']) ? Words::of('coupon_what_delivery') : '';

        return match (true) {
            $off !== '' && $free !== '' => Words::of('coupon_what_both', ['off' => $off, 'delivery' => $free]),
            $off !== '' || $free !== '' => $off . $free,
            default                     => Words::of('coupon_what_nothing'),
        };
    }

    private function siteName(): string
    {
        return \Cms\SEO\Head::globalTokens()['site_name'];
    }

    /** @return array<string, string> */
    private function blankForm(): array
    {
        $form = Checkout::readForm([]);
        $form['billing_country'] = Countries::shopDefault();

        // A CUSTOMER SIGNED IN starts from their newest order's addresses
        // (`Commerce\CustomerAccount`): only the checkout's own fields, and
        // every one still theirs to change.
        $email = \Cms\Commerce\CustomerAccount::email();
        if ($email !== null) {
            foreach (\Cms\Commerce\CustomerAccount::lastAddresses($email) as $key => $value) {
                if (array_key_exists($key, $form) && $value !== '') {
                    $form[$key] = $value;
                }
            }
        }
        // A MEMBER SIGNED IN starts from their own address and name, and their
        // newest order's addresses (`Members\Member::lastAddresses()`).
        $member = \Cms\Members\Member::current();
        if ($member !== null) {
            $form['email'] = (string) $member['email'];
            if (array_key_exists('billing_name', $form) && $form['billing_name'] === '') {
                $form['billing_name'] = (string) $member['name'];
            }
            foreach (\Cms\Members\Member::lastAddresses((int) $member['id']) as $key => $value) {
                if (array_key_exists($key, $form) && $value !== '') {
                    $form[$key] = $value;
                }
            }
        }

        return $form;
    }

    /**
     * POST /cart/rent — AN ITEM RENTED BY THE DAY, INTO THE BASKET FOR A SPAN
     * (`Rentals\Basket::add()`): `item_id`, `pickup`, `return` and
     * `quantity`; or, with neither day, for the basket's own span, so an
     * attachment goes in beside its machine in one tap. Refused, back where
     * it came from with what was sent and why, for the item's form to draw
     * again (`Basket::keep()`), and the first days it is free when it was
     * booked; added, back with a notice naming the span.
     */
    public function rent(array $vars = []): void
    {
        $this->requireCsrf();
        $itemId   = (int) ($_POST['item_id'] ?? 0);
        $quantity = max(1, (int) ($_POST['quantity'] ?? 1));
        $pickup   = trim((string) ($_POST['pickup'] ?? ''));
        $return   = trim((string) ($_POST['return'] ?? ''));
        if ($pickup === '' && $return === '' && ($span = \Cms\Rentals\Basket::span()) !== null) {
            [$pickup, $return] = [$span['pickup'], $span['return']];
        }
        $item = \Cms\Rentals\Item::find($itemId);
        $home = $item !== null ? $this->itemUrl($item) : \Cms\Helpers\Url::page('cart');
        $why  = \Cms\Rentals\Basket::add($itemId, $pickup, $return, $quantity, $next);
        if ($why !== null) {
            \Cms\Rentals\Basket::keep($itemId, ['pickup' => $pickup, 'return' => $return, 'quantity' => $quantity, 'error' => $why, 'next' => $next]);
            $this->notice($why . ($next !== null ? ' ' . $next['words'] : ''), 'error', false);
            $this->back($home . '#rent');
        }
        $this->notice(Words::of('rental_added', ['title' => (string) ($item['title'] ?? ''), 'dates' => \Cms\Rentals\Basket::spanWords($pickup, $return)]));
        $this->back($home);
    }

    /**
     * POST /cart/rent/dates — THE BASKET'S DATES CHANGED: every rental line to
     * the new span; a line whose item is not free then in full stays as it
     * was, named.
     */
    public function rentDates(array $vars = []): void
    {
        $this->requireCsrf();
        $missed = \Cms\Rentals\Basket::changeDates(trim((string) ($_POST['pickup'] ?? '')), trim((string) ($_POST['return'] ?? '')));
        if ($missed === []) {
            $this->notice(Words::of('rental_dates_changed'));
        } else {
            $this->notice(implode(' ', $missed), 'error');
        }
        $this->back(\Cms\Helpers\Url::page('cart'));
    }

    /**
     * GET /cart/rent/quote — WHAT A SPAN COMES TO, AS JSON (`Rentals\Basket::
     * answer()`): `item`, `pickup`, `return` and `quantity` asked; the days,
     * the fee and how it was made, the deposit and how many units are free
     * answered, by the same rule the basket uses, for an item's page to show
     * as the renter picks the days. How many, never which. Never kept by a cache.
     */
    public function quote(array $vars = []): void
    {
        header('Content-Type: application/json; charset=utf-8');
        Cache::noStore();
        header('X-Robots-Tag: noindex');
        $item = \Cms\Rentals\Item::find((int) ($_GET['item'] ?? 0));
        echo json_encode(\Cms\Rentals\Basket::answer($item, trim((string) ($_GET['pickup'] ?? '')), trim((string) ($_GET['return'] ?? '')),
            max(1, (int) ($_GET['quantity'] ?? 1))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** An item's own page. @param array{id: int, slug: string, type: string} $item */
    private function itemUrl(array $item): string
    {
        $stmt = \Cms\Database\Database::getInstance()->prepare('SELECT id, slug, lang FROM posts WHERE id = ?');
        $stmt->execute([$item['id']]);
        $post = $stmt->fetch(\PDO::FETCH_ASSOC) ?: ['slug' => $item['slug'], 'lang' => ''];

        return \Cms\Helpers\Url::entry($post, (string) \Cms\ContentType\Registry::publicSlug($item['type']));
    }

    /**
     * A one-shot message across a redirect.
     *
     * In the session rather than a query string: `?added=1` survives being
     * shared, bookmarked and crawled, so a stranger opening the link is told
     * something was added to a basket that is empty.
     *
     * READ AND CLEARED BY `base.php`, not by a controller — so it appears on
     * whichever page the visitor lands on. "Add to basket" returns them to the
     * product page they were reading, and drawing the notice only on the basket
     * template made that button look like it had done nothing.
     *
     * A notice about the basket links to it; one about something else (an
     * address left for a sold-out size) says `$toBasket` false.
     */
    private function notice(string $text, string $tone = 'success', bool $toBasket = true): void
    {
        \Cms\Security\Session::ensure();
        $_SESSION['shop_notice'] = ['text' => $text, 'tone' => $tone, 'basket' => $toBasket];
    }

    private function requireCsrf(): void
    {
        if (!Csrf::validate()) {
            http_response_code(400);
            require Template::locate('404.php');
            exit;
        }
    }

    /**
     * Back where they came from, or a stated fallback.
     *
     * ── THE REFERER IS CHECKED AGAINST OUR OWN HOST ────────────────────────
     * `Location: $_SERVER['HTTP_REFERER']` is an open redirect: a form posted
     * from another site sends the customer back to it, and a phishing page can
     * use our domain as the hop. Only a same-origin referer is honoured.
     */
    private function back(string $fallback): void
    {
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $target  = $fallback;

        if ($referer !== '' && str_starts_with($referer, BASE_URL . '/')) {
            $target = $referer;
        }

        $this->redirect($target);
    }

    /**
     * 303, not 302.
     *
     * After a POST, 303 tells the browser to follow with GET. 302's behaviour
     * is under-specified for that and browsers historically differed, which is
     * how a refresh ends up re-posting an order.
     */
    private function redirect(string $url): void
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}
