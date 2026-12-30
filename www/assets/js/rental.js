/* RENTAL — what the renter's days come to, as they pick them.
   ════════════════════════════════════════════════════════════════════════════

   ── WHAT THE SERVER ALREADY DREW ────────────────────────────────────────────
   An item rented by the day has its rates and its form on its page
   (`partials/rent-form.php`): a pickup day, a return day and, for an item with
   more than one unit, how many. Without this file the form still sends, and
   the basket says what the span came to.

   ── WHAT THIS DOES ──────────────────────────────────────────────────────────
   Once both days are picked, and again as either or the number changes, it
   asks `GET /cart/rent/quote` (the section's `data-quote-url`) what the span
   comes to, by the same rule the basket uses, and shows its answer in the
   form: the days, the fee and how it was made, the deposit, and how many are
   free; or why the span cannot be rented. The return day cannot be picked
   before the pickup. Booked for those days, the answer's `next` is the first
   days as long that the item is free: a button in the form's
   `[data-rent-next]` that puts them in and asks again. A form with no such
   place shows only why.

   At the checkout (`shop/checkout.php`), the delivery's address and notes are
   hidden while pickup is chosen, and a pickup's time and where it will be used
   while delivery is; without this file they all show, and the server reads
   each only for the one it belongs to. Same as my address copies the street
   address typed above into where it will be used.

   It decides nothing. The basket and the checkout ask the server again. */
(function () {
    'use strict';

    var doc = document;

    function each(list, fn) {
        for (var i = 0; i < list.length; i++) { fn(list[i]); }
    }

    function wire(section) {
        var form     = section.querySelector('[data-rent-form]');
        var pickup   = section.querySelector('[data-rent-pickup]');
        var back     = section.querySelector('[data-rent-return]');
        var quantity = section.querySelector('[data-rent-quantity]');
        var out      = section.querySelector('[data-rent-quote]');
        var next     = section.querySelector('[data-rent-next]');
        var url      = section.getAttribute('data-quote-url');
        if (!form || !pickup || !back || !out || !url) { return; }

        var asked = 0;

        // THE FIRST DAYS IT IS FREE, or null for none: the button puts them
        // in, and what they come to is read from where the refusal was.
        function offer(days) {
            if (!next) { return; }
            next.textContent = '';
            next.hidden = !days;
            if (!days) { return; }
            var button = doc.createElement('button');
            button.type = 'button';
            button.className = 'shop-btn shop-btn--quiet';
            button.textContent = days.words;
            button.addEventListener('click', function () {
                pickup.value = days.pickup;
                back.value = days['return'];
                out.tabIndex = -1;
                out.focus();
                ask();
            });
            next.appendChild(button);
        }

        function ask() {
            var mine = ++asked;
            if (pickup.value) { back.min = pickup.value; }
            if (!pickup.value || !back.value) {
                out.hidden = true;
                offer(null);
                return;
            }
            var q = url + (url.indexOf('?') < 0 ? '?' : '&')
                + 'item=' + encodeURIComponent(section.getAttribute('data-item'))
                + '&pickup=' + encodeURIComponent(pickup.value)
                + '&return=' + encodeURIComponent(back.value)
                + '&quantity=' + encodeURIComponent(quantity ? quantity.value : '1');
            fetch(q, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (quote) {
                    // ONLY THE LAST QUESTION'S ANSWER: one picked or cleared
                    // while another was on its way would otherwise show the
                    // dates before.
                    if (mine !== asked) { return; }
                    out.textContent = quote.text || quote.error || '';
                    out.setAttribute('data-rent-quote', quote.ok ? 'ok' : 'refused');
                    out.hidden = out.textContent === '';
                    offer(quote.next || null);
                    // A REFUSED ADD'S OWN WORDS, when these say them again.
                    if (!quote.ok) {
                        each(section.querySelectorAll('[data-rent-error]'), function (el) { el.hidden = true; });
                    }
                })
                .catch(function () {
                    if (mine === asked) { out.hidden = true; offer(null); }
                });
        }

        // AS IT IS TYPED, and once more when it is left: the last question's
        // answer is the one shown.
        each([pickup, back, quantity], function (el) {
            if (el) {
                el.addEventListener('change', ask);
                el.addEventListener('input', ask);
            }
        });
        ask();
    }

    // THE DELIVERY'S FIELDS, shown only when delivery is chosen, and a
    // pickup's only when it is not.
    function delivery(choice) {
        var fields = doc.querySelector('[data-rental-delivery-fields]');
        var pickup = doc.querySelector('[data-rental-pickup-fields]');
        function show() {
            var picked = choice.querySelector('input[name="rental_delivery"]:checked');
            var deliver = !!picked && picked.value === '1';
            if (fields) { fields.hidden = !deliver; }
            if (pickup) { pickup.hidden = deliver; }
        }
        choice.addEventListener('change', show);
        show();
    }

    // SAME AS MY ADDRESS: the street address typed above, a line each.
    function same(button) {
        var form = button.form;
        var box = doc.getElementById('co-rental_jobsite');
        if (!form || !box) { return; }
        function value(name) {
            var el = form.elements[name];
            return el && !el.disabled && el.offsetParent !== null ? String(el.value).trim() : '';
        }
        button.hidden = false;
        button.addEventListener('click', function () {
            var town = [value('billing_city'), value('billing_region') || value('billing_region_text'), value('billing_post')]
                .filter(function (part) { return part !== ''; }).join(' ');
            box.value = [value('billing_line1'), value('billing_line2'), town]
                .filter(function (line) { return line !== ''; }).join('\n');
            box.dispatchEvent(new Event('input', {bubbles: true}));
            box.focus();
        });
    }

    each(doc.querySelectorAll('[data-rent]'), wire);
    each(doc.querySelectorAll('[data-rental-delivery]'), delivery);
    each(doc.querySelectorAll('[data-rental-jobsite-same]'), same);
}());
