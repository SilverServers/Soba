/**
 * A RENTAL MOVED, on the calendar and on its own screen's Change days or unit.
 *
 * On Rentals → Calendar a bar not yet out is dragged with a mouse or a pen
 * to another day, or to another unit of the same item. It goes a day at a
 * time, and where it is let go the server is asked what the move would do
 * (`GET /admin/rentals/{id}/move?box=1`), which is drawn in the dialog with
 * Move it. Nothing is worked out here, so what the dialog says is what the
 * move does. Escape puts the bar back. On a phone a finger scrolls the
 * calendar, and Change days or unit on the rental's screen does the same.
 *
 * On Change days or unit the same answer is drawn again under the fields as
 * they change. With no script, See the change asks for it.
 *
 * ES5, no build step, no dependency.
 */
(function () {
    'use strict';

    if (!window.fetch || !window.URLSearchParams || !window.DOMParser) { return; }

    // WHAT THE MOVE WOULD DO, as the server draws it; null when it answered
    // with anything else (signed out, not theirs to move).
    function ask(url, params) {
        params.set('box', '1');
        return window.fetch(url + '?' + params.toString(), { credentials: 'same-origin' }).then(function (r) {
            return r.text();
        }).then(function (html) {
            var box = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-move-box]');
            return box ? document.importNode(box, true) : null;
        });
    }

    function put(into, box) {
        into.textContent = '';
        into.appendChild(box);
    }

    // MOVE IT ONCE: a second press while the first is on its way does nothing.
    var sent = 0;
    document.addEventListener('submit', function (e) {
        if (!e.target.hasAttribute('data-move-go-form')) { return; }
        if (Date.now() - sent < 5000) { e.preventDefault(); return; }
        sent = Date.now();
    });

    // ── CHANGE DAYS OR UNIT ──
    var form = document.querySelector('[data-move-form]');
    if (form) {
        var under = document.querySelector('[data-move-in]');
        var timer = null;
        var asked = 0;

        form.querySelector('[data-move-see]').hidden = true;
        form.addEventListener('submit', function (e) { e.preventDefault(); see(); });
        form.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(see, 200);
        });
    }

    function see() {
        var url    = form.getAttribute('action');
        var params = new URLSearchParams();
        var fields = form.querySelectorAll('[name]');
        for (var i = 0; i < fields.length; i++) { params.set(fields[i].name, fields[i].value); }
        // ONLY THE LATEST ANSWER IS DRAWN, whichever comes back first.
        var mine = ++asked;
        ask(url, params).then(function (box) {
            if (mine !== asked) { return; }
            if (!box) { form.submit(); return; }
            put(under, box);
        }).catch(function () { if (mine === asked) { form.submit(); } });
    }

    // ── THE CALENDAR ──
    var table  = document.querySelector('.rental-calendar');
    var dialog = document.querySelector('[data-move-dialog]');
    if (!table || !dialog || typeof dialog.showModal !== 'function') { return; }

    var wrap  = table.parentNode;
    var heads = table.querySelectorAll('thead th[data-calendar-day]');
    var days  = [];
    for (var h = 0; h < heads.length; h++) { days.push(heads[h].getAttribute('data-calendar-day')); }

    var drag = null;    // the bar pressed, and once it moves, the copy carried
    var hush = false;   // put back with Escape, the button still held down

    function utc(day) {
        var p = day.split('-');
        return Date.UTC(+p[0], +p[1] - 1, +p[2]);
    }
    function between(a, b) { return Math.round((utc(b) - utc(a)) / 86400000); }
    function plus(day, by) { return new Date(utc(day) + by * 86400000).toISOString().slice(0, 10); }

    // The day under the pointer, the first or the last for one past the edge.
    function dayAt(x) {
        for (var i = 0; i < heads.length; i++) {
            if (x < heads[i].getBoundingClientRect().right) { return i; }
        }
        return heads.length - 1;
    }

    // The unit of the same item under the pointer, the nearest for one past it.
    function rowAt(y) {
        var rows = drag.rows;
        for (var i = 0; i < rows.length; i++) {
            if (y < rows[i].getBoundingClientRect().bottom) { return rows[i]; }
        }
        return rows[rows.length - 1];
    }

    function lift() {
        drag.lifted = true;
        drag.ghost  = drag.bar.cloneNode(true);
        drag.ghost.removeAttribute('popovertarget');
        drag.ghost.removeAttribute('data-calendar-bar');
        drag.ghost.removeAttribute('data-move-url');
        drag.ghost.setAttribute('data-move-ghost', '');
        drag.ghost.setAttribute('aria-hidden', 'true');
        drag.ghost.setAttribute('tabindex', '-1');
        drag.ghost.classList.add('rental-bar--carried');
        drag.bar.classList.add('is-moved');
        table.classList.add('is-moving');
        drag.edge = window.setInterval(scroll, 60);
    }

    // PAST THE CALENDAR'S EDGE it scrolls, where its days are wider than the screen.
    function scroll() {
        var r     = wrap.getBoundingClientRect();
        var names = table.querySelector('.rental-calendar__corner').getBoundingClientRect().width;
        var by    = drag.x > r.right - 24 ? 24 : (drag.x < r.left + names + 24 ? -24 : 0);
        if (!by) { return; }
        wrap.scrollLeft += by;
        carry();
    }

    function carry() {
        drag.by  = dayAt(drag.x) - drag.held;
        drag.row = rowAt(drag.y);
        var first = between(days[0], plus(drag.from, drag.by));
        var last  = between(days[0], plus(drag.to, drag.by));
        var at    = Math.max(0, first);
        var end   = Math.min(days.length - 1, last);
        drag.ghost.style.setProperty('--span', String(end - at + 1));
        drag.ghost.classList.toggle('rental-bar--before', first < 0);
        drag.ghost.classList.toggle('rental-bar--after', last > days.length - 1);
        drag.row.querySelectorAll('td')[at].appendChild(drag.ghost);
    }

    // PUT BACK: the copy gone, the bar as it was.
    function drop() {
        if (!drag) { return; }
        window.clearInterval(drag.edge);
        if (drag.ghost && drag.ghost.parentNode) { drag.ghost.parentNode.removeChild(drag.ghost); }
        drag.bar.classList.remove('is-moved');
        table.classList.remove('is-moving');
        drag = null;
    }

    table.addEventListener('pointerdown', function (e) {
        var bar = e.target.closest ? e.target.closest('[data-move-url]') : null;
        if (!bar || drag || e.button !== 0 || e.pointerType === 'touch') { return; }
        drag = {
            bar: bar, lifted: false, let: false, startX: e.clientX, startY: e.clientY, x: e.clientX, y: e.clientY, by: 0,
            held: dayAt(e.clientX), from: bar.getAttribute('data-move-from'), to: bar.getAttribute('data-move-to'),
            row: bar.closest('tr'), own: bar.closest('tr'), rows: bar.closest('tbody').querySelectorAll('tr[data-calendar-unit]')
        };
    });

    document.addEventListener('pointermove', function (e) {
        if (!drag || drag.let) { return; }
        drag.x = e.clientX;
        drag.y = e.clientY;
        if (!drag.lifted) {
            if (Math.abs(e.clientX - drag.startX) < 5 && Math.abs(e.clientY - drag.startY) < 5) { return; }
            lift();
        }
        carry();
    });

    document.addEventListener('pointerup', function () {
        if (hush) { hush = false; still(); return; }
        if (!drag || drag.let) { return; }
        if (!drag.lifted) { drop(); return; }
        still();
        if (drag.by === 0 && drag.row === drag.own) { drop(); return; }
        show();
    });

    document.addEventListener('pointercancel', function () { if (drag && !drag.let) { drop(); } });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && drag && !drag.let) { hush = drag.lifted; drop(); }
    });

    // THE PRESS THAT ENDS A DRAG opens nothing: not the bar's panel, nor a day under it.
    function still() {
        document.addEventListener('click', quiet, true);
        window.setTimeout(function () { document.removeEventListener('click', quiet, true); }, 0);
    }
    function quiet(e) { e.preventDefault(); e.stopPropagation(); }

    // LET GO: the copy waits where it is while the dialog says what the move does.
    function show() {
        var url    = drag.bar.getAttribute('data-move-url');
        var params = new URLSearchParams();
        drag.let = true;
        window.clearInterval(drag.edge);
        table.classList.remove('is-moving');
        params.set('pickup', plus(drag.bar.getAttribute('data-move-pickup'), drag.by));
        params.set('unit[' + drag.bar.getAttribute('data-move-line') + '][' + drag.bar.getAttribute('data-move-unit') + ']', drag.row.getAttribute('data-calendar-unit'));
        params.set('view', dialog.getAttribute('data-move-view'));
        ask(url, params).then(function (box) {
            if (!box) { throw new Error('no box'); }
            dialog.querySelector('.modal__title').textContent = box.getAttribute('data-move-title');
            put(dialog.querySelector('[data-move-in]'), box);
            dialog.showModal();
            (box.querySelector('[data-move-time]') || box.querySelector('[data-move-go]') || box.querySelector('[data-move-cancel]')).focus();
        }).catch(function () {
            // ITS SCREEN SAYS WHY, or offers the same move.
            params.delete('box');
            window.location.href = url + '?' + params.toString();
        });
    }

    dialog.addEventListener('click', function (e) {
        if (e.target === dialog || (e.target.closest && e.target.closest('[data-move-cancel]'))) {
            e.preventDefault();
            dialog.close();
        }
    });
    dialog.addEventListener('close', drop);
}());
