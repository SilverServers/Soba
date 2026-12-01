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
            'title'  => 'Basket — ' . $this->siteName(),
            'robots' => 'noindex, nofollow',
        ]);

        $pageTitle = 'Basket';

        ob_start();
        require Template::locate('shop/cart.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }

    public function addToCart(array $vars = []): void
    {
        $this->requireCsrf();

        $postId      = (int) ($_POST['product_id'] ?? 0);
        $quantity    = (int) ($_POST['quantity'] ?? 1);
        $variationId = (int) ($_POST['variation_id'] ?? 0);

        // A QUANTITY OF ZERO OR LESS ON AN "ADD" IS A MALFORMED REQUEST, not an
        // instruction to remove. `Cart::add()` would treat a negative as a
        // decrement, so a crafted POST could empty a basket from a product
        // page; ask for at least one.
        $quantity = max(1, $quantity);

        $product = Product::find($postId);
        // ONLY WHAT A VISITOR CAN SEE IS SOLD. A product that is private, has
        // a publish date still to come or has had its unpublish date answers
        // 404 at its address, and a post made by hand reaches no further.
        $row = $product !== null ? \Cms\Models\Post::find($postId) : null;
        if ($row !== null && (!in_array(\Cms\Models\Post::siteStatus($row), ['published', 'password'], true)
                || \Cms\Models\Post::isScheduled($row) || \Cms\Models\Post::hasEnded($row))) {
            $product = null;
        }

        if ($product === null) {
            $this->notice('That product is no longer available.', 'error');
        } elseif ($row !== null && \Cms\Bookings\Offering::isType((string) $row['post_type'])) {
            // A BOOKABLE OFFERING IS BOOKED AT A TIME, on its page's Book form (`book()`).
            $this->notice($product['title'] . ' is booked at one of its times: choose one on its page.', 'error');
        } elseif (!empty($product['arranged'])) {
            $this->notice($product['title'] . ' is not sold here: access to it is arranged with us.', 'error');
        } elseif ($row !== null && \Cms\Content\Courses::isCourseType((string) $row['post_type']) && \Cms\Content\Courses::isFree($row)) {
            // A FREE COURSE IS TAKEN, NOT BOUGHT: one click on its page.
            $this->notice($product['title'] . ' is free: start it from its page.', 'error');
        } elseif ($row !== null && \Cms\Members\Access::has((int) \Cms\Members\Member::currentId(), \Cms\Content\Courses::accessId($row))) {
            $this->notice('You can open ' . $product['title'] . ' already.', 'success');
        } elseif (!$product['purchasable']) {
            $this->notice($product['title'] . ' is out of stock.', 'error');
        } elseif ($product['variations'] !== [] && $variationId <= 0) {
            // ── A CHOICE THAT WAS NOT MADE IS NOT A DEFAULT ────────────────
            // The select is `required`, so this is a hand-made POST or a
            // browser that ignored it — and "one shirt" with no size is an
            // order the shop cannot pack. Picking the first for them is worse
            // than asking again.
            $this->notice('Choose an option before adding this to your basket.', 'error');
        } elseif (Cart::add($postId, $quantity, $variationId)) {
            $chosen = '';
            foreach ($product['variations'] as $v) {
                if ((int) $v['id'] === $variationId) {
                    $chosen = ' — ' . (string) $v['label'];
                    break;
                }
            }
            $this->notice($product['title'] . $chosen . ' was added to your basket.', 'success');
        } else {
            $this->notice('That product could not be added.', 'error');
        }

        $this->back(BASE_URL . '/cart');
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
            || !in_array(\Cms\Models\Post::siteStatus($row), ['published', 'password', 'members'], true)
            || \Cms\Models\Post::isScheduled($row) || \Cms\Models\Post::hasEnded($row)
            // FOR MEMBERS, booked by those it is open to (`Members\Access::mayRead()`).
            || !\Cms\Members\Access::mayRead($row)) {
            $this->notice('That can no longer be booked.', 'error');
            $this->redirect(BASE_URL . '/');
        }
        $page  = \Cms\Helpers\Url::entry($row) . (\Cms\Bookings\Schedule::isDay($day) ? '?day=' . $day : '') . '#book';
        $kept  = ['day' => $day, 'time_id' => $timeId, 'typed' => ['party' => (string) $party, 'answers' => []], 'errors' => [], 'error' => ''];
        $refuse = function (array $kept) use ($postId, $page): void {
            \Cms\Bookings\BookForm::keep($postId, $kept);
            $this->redirect($page);
        };

        if (!\Cms\Bookings\Booking::tryFrom(\Cms\Security\ClientIp::key())) {
            $refuse(['error' => 'You have tried to book several times just now. Please wait a few minutes and try again.'] + $kept);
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
            $kept['error'] = 'Choose a time.';
        } elseif ($left === 0) {
            $kept['error'] = 'That time can no longer be booked: choose another.';
        } elseif (Cart::bookingDetails($key) !== null) {
            $kept['error'] = $product['title'] . ' at ' . \Cms\Bookings\Book::when($time) . ' is in your basket already: change its people there.';
        } elseif ((string) ($_POST['terms_version'] ?? '') !== $terms['version'] || (string) ($_POST['waiver_version'] ?? '') !== (string) ($waiver['version'] ?? '')) {
            // AGREED TO AS SHOWN: the wording changed while the page was open.
            $kept['error'] = 'The terms changed while this page was open: read them again below.';
        }
        if ($party < 1) {
            $kept['errors']['party'] = 'Give how many people.';
        } elseif ($time !== null && $left > 0 && $party > $left) {
            $kept['errors']['party'] = 'That time has places for ' . $left . ($left === 1 ? ' person.' : ' people.');
        }
        if ($terms['wording'] !== '' && ($_POST['agree_terms'] ?? '') !== '1') {
            $kept['errors']['terms'] = 'Agree to the cancellation terms to book.';
        }
        if ($waiver !== null && ($_POST['agree_waiver'] ?? '') !== '1') {
            $kept['errors']['waiver'] = 'Agree to the waiver to book.';
        }
        if ($kept['error'] !== '' || $kept['errors'] !== []) {
            if ($kept['error'] === '') {
                $kept['error'] = 'Something below needs fixing before this can be booked.';
            }
            $refuse($kept);
        }

        if ($time === null || !Cart::add($postId, $party, 0, $timeId)) {
            $refuse(['error' => 'That time can no longer be booked: choose another.'] + $kept);
        }
        Cart::setBookingDetails($key, [
            'answers'   => $read['answers'],
            'terms'     => $terms['version'],
            'waiver'    => (string) ($waiver['version'] ?? ''),
            'agreed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->notice($product['title'] . ', ' . \Cms\Bookings\Book::when($time) . ', for ' . $party . ($party === 1 ? ' person' : ' people') . ' was added to your basket.', 'success');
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
            $this->notice('That product is no longer available.', 'error');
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
            $this->notice('Choose which one you are waiting for.', 'error');
            $this->back(BASE_URL . '/');
            return;
        }
        $name = $product['title'] . ($option !== null ? ' in ' . (string) $option['label'] : '');

        // BACK ALREADY, while the page was open: said so, rather than kept for
        // an email that would wait for it to sell out and come back again.
        if ($option !== null ? \Cms\Commerce\Variation::isPurchasable($option) : $product['purchasable']) {
            $this->notice($name . ' is in stock again, and can be ordered now.', 'success', false);
            $this->back(BASE_URL . '/');
            return;
        }

        $error = \Cms\Commerce\StockAlert::waitFor((int) $product['id'], $option !== null ? (int) $option['id'] : null,
            (string) ($_POST['email'] ?? ''));
        $this->notice($error ?? 'We will email you when ' . $name . ' is back.', $error !== null ? 'error' : 'success', false);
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
            $this->notice('Item removed.', 'success');
        } else {
            $this->notice('Basket updated.', 'success');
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
            $this->notice('Discount code removed.', 'success');
            $this->redirect(BASE_URL . '/cart');

            return;
        }

        $typed  = Coupon::normalise((string) ($_POST['coupon_code'] ?? ''));
        if ($typed === '') {
            $this->notice('Type a code first.', 'error');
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
            $typed . ' applied — ' . $this->couponSays($coupon) . '.',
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
                    'cart' => 'Your basket changed while you were checking out. Please review it.',
                  ]);
            $this->renderCheckout($form, $errors);
            return;
        }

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
            $why = \Cms\Bookings\Lifecycle::holdAgain((int) $order['id']);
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
        $subtotal  = Cart::subtotal();
        // FOR THE ADDRESS ON THE FORM AND HOW IT IS GOT — delivered there, or
        // collected — or estimated for the shop's own place until the address
        // names a province (`Checkout::deliveryPlace()`).
        $totals    = Totals::forCart(Checkout::deliveryPlace($form), Checkout::method($form));
        $methods   = PaymentMethods::enabled();
        $countries = Countries::ALL;
        // A COURSE IN THE BASKET AND NO MEMBER SIGNED IN: the page asks them
        // to sign in or make an account first, and comes back here.
        $signInFor = Checkout::accountNeeded();
        $signInAt  = \Cms\Helpers\Url::page('account/sign-in') . '?next=' . rawurlencode('/checkout');
        $joinAt    = \Cms\Members\Member::open() ? \Cms\Helpers\Url::page('account/join') . '?next=' . rawurlencode('/checkout') : null;

        Head::set([
            'title'  => 'Checkout — ' . $this->siteName(),
            'robots' => 'noindex, nofollow',
        ]);

        $pageTitle = 'Checkout';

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
        ])));
        $totals = Totals::forCart(Checkout::deliveryPlace($form), Checkout::method($form));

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

        $items       = Order::items((int) $order['id']);
        $instructions = PaymentMethods::describe((string) $order['payment_method'])['instructions'];

        Head::set([
            'title'  => 'Order ' . Order::number($order) . ' — ' . $this->siteName(),
            'robots' => 'noindex, nofollow',
        ]);

        $pageTitle = 'Thank you';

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
        $says = array_filter([
            $off > 0 ? Money::format($off) . ' off' : '',
            !empty($coupon['free_shipping']) ? 'free delivery' : '',
        ]);

        return $says !== [] ? implode(' and ', $says) : 'nothing off this basket yet';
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
