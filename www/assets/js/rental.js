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
   before the pickup.

   At the checkout (`shop/checkout.php`), the delivery's address and notes are
   hidden while pickup is chosen; without this file they show, and the server
   reads them only for a delivery.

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
        var url      = section.getAttribute('data-quote-url');
        if (!form || !pickup || !back || !out || !url) { return; }

        var asked = 0;

        function ask() {
            if (pickup.value) { back.min = pickup.value; }
            if (!pickup.value || !back.value) {
                out.hidden = true;
                return;
            }
            var mine = ++asked;
            var q = url + (url.indexOf('?') < 0 ? '?' : '&')
                + 'item=' + encodeURIComponent(section.getAttribute('data-item'))
                + '&pickup=' + encodeURIComponent(pickup.value)
                + '&return=' + encodeURIComponent(back.value)
                + '&quantity=' + encodeURIComponent(quantity ? quantity.value : '1');
            fetch(q, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (quote) {
                    // ONLY THE LAST QUESTION'S ANSWER: one picked while another
                    // was on its way would otherwise show the dates before.
                    if (mine !== asked) { return; }
                    out.textContent = quote.text || quote.error || '';
                    out.setAttribute('data-rent-quote', quote.ok ? 'ok' : 'refused');
                    out.hidden = out.textContent === '';
                })
                .catch(function () {
                    if (mine === asked) { out.hidden = true; }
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

    // THE DELIVERY'S FIELDS, shown only when delivery is chosen.
    function delivery(choice) {
        var fields = doc.querySelector('[data-rental-delivery-fields]');
        if (!fields) { return; }
        function show() {
            var picked = choice.querySelector('input[name="rental_delivery"]:checked');
            fields.hidden = !picked || picked.value !== '1';
        }
        choice.addEventListener('change', show);
        show();
    }

    each(doc.querySelectorAll('[data-rent]'), wire);
    each(doc.querySelectorAll('[data-rental-delivery]'), delivery);
}());
