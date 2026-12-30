/**
 * SIGNATURE — the visitor draws, and a PNG goes into a hidden input.
 *
 * ── POINTER EVENTS, FOR THE SAME REASON EVERYTHING ELSE HERE USES THEM ─────
 * A signature is the one field almost nobody fills in with a mouse. Pointer
 * events unify mouse, pen and touch, so a finger on a tablet and a stylus draw
 * through one code path — and `touch-action: none` on the canvas is what stops
 * the browser scrolling the page instead of drawing on it.
 *
 * ── THE CANVAS IS SIZED IN DEVICE PIXELS ───────────────────────────────────
 * A canvas has two sizes: its CSS box and its bitmap. Left equal on a 2x
 * display the signature is drawn at half resolution and stored blurry, which
 * looks like a bad scan of a real signature — the one thing a signature must
 * not look like.
 */
(function (window, document) {
    'use strict';

    Array.prototype.forEach.call(document.querySelectorAll('[data-signature]'), function (box) {
        var pad   = box.querySelector('[data-signature-pad]');
        var value = box.querySelector('[data-signature-value]');
        var clear = box.querySelector('[data-signature-clear]');
        if (!pad || !value) { return; }

        var ctx     = pad.getContext('2d');
        var drawing = false;
        var drawn   = false;

        function resize() {
            var ratio = window.devicePixelRatio || 1;
            var rect  = pad.getBoundingClientRect();
            if (!rect.width) { return; }
            pad.width  = Math.round(rect.width * ratio);
            pad.height = Math.round(rect.height * ratio);
            ctx.scale(ratio, ratio);
            // The ink. `currentColor` is not available to a canvas, so the
            // stroke is read off the element — one place decides the colour and
            // it is the stylesheet, like everything else.
            ctx.lineWidth   = 2;
            ctx.lineCap     = 'round';
            ctx.lineJoin    = 'round';
            ctx.strokeStyle = window.getComputedStyle(pad).color || '#000';
        }

        function at(e) {
            var r = pad.getBoundingClientRect();
            return { x: e.clientX - r.left, y: e.clientY - r.top };
        }

        pad.addEventListener('pointerdown', function (e) {
            drawing = true;
            pad.setPointerCapture(e.pointerId);
            var p = at(e);
            ctx.beginPath();
            ctx.moveTo(p.x, p.y);
            e.preventDefault();
        });

        pad.addEventListener('pointermove', function (e) {
            if (!drawing) { return; }
            var p = at(e);
            ctx.lineTo(p.x, p.y);
            ctx.stroke();
            drawn = true;
            e.preventDefault();
        });

        function stop() {
            if (!drawing) { return; }
            drawing = false;
            // WRITTEN ON EVERY STROKE END, not on submit. A `submit` handler
            // that fills the input races the AJAX one that reads it, and which
            // runs first depends on the order they were bound — the kind of
            // bug that works until somebody adds a listener.
            value.value = drawn ? pad.toDataURL('image/png') : '';
        }

        pad.addEventListener('pointerup', stop);
        pad.addEventListener('pointercancel', stop);
        pad.addEventListener('pointerleave', stop);

        if (clear) {
            clear.addEventListener('click', function () {
                ctx.clearRect(0, 0, pad.width, pad.height);
                drawn = false;
                value.value = '';
            });
        }

        // RESIZING CLEARS THE CANVAS — setting `width` resets the bitmap. That
        // is why it happens once at setup and on an actual width change, not on
        // every resize event: a phone's address bar sliding away must not wipe
        // a signature somebody just drew.
        var lastWidth = 0;
        function maybeResize() {
            var w = Math.round(pad.getBoundingClientRect().width);
            if (w === lastWidth) { return; }
            lastWidth = w;
            resize();
            drawn = false;
            value.value = '';
        }
        maybeResize();
        window.addEventListener('resize', maybeResize);
    });
})(window, document);

/**
 * NAMES AND INITIALS IN ANY SCRIPT — drawn here, for the signed copy.
 *
 * A document's signed copy is a PDF with the letters of Western European
 * languages and no others. A signer who types their name as 陳大文 has the
 * font for it on the device they typed it on, so the line is drawn here as a
 * small picture and sent beside the text (`doc[id][drawn][name]`, and
 * `doc[id][drawn][initials][n]` for each mark's initials). The server keeps
 * the text as typed, and prints the picture only where it has no letters of
 * its own (`Documents\Signing`).
 *
 * Nothing is sent for a plain name, for a letter this device has no font for,
 * or where the browser keeps a page from reading what it drew: the copy then
 * says that the name is kept with the signing record.
 *
 * The fields are found by name, so a theme's own checkout needs nothing more
 * than the ones it posts already.
 */
(function (window, document) {
    'use strict';

    // THE PDF'S OWN MEASURES (`Documents\Pdf`): four pixels to the point, in
    // its size of type, the letters standing on the 48th of 68 rows.
    var TALL = 68, LINE = 48, SIZE = 42, WIDEST = 1520;
    var FIELD = /^(doc\[\d+\])\[(name|initials)\]((?:\[\d+\])?)$/;

    var canvas = document.createElement('canvas');
    var ctx    = canvas.getContext ? canvas.getContext('2d') : null;
    if (!ctx) { return; }

    function font(size, bold) {
        return (bold ? 'bold ' : '') + size + 'px Helvetica, Arial, sans-serif';
    }

    // WHETHER THIS DEVICE HAS THE LETTER: one it has no font for is drawn as
    // the same empty box as a number no letter was ever given (U+0378).
    var seen = {};
    function boxed(letter) {
        canvas.width  = 84;
        canvas.height = TALL;
        ctx.font = font(SIZE, false);
        ctx.fillText(letter, 8, LINE);
        return canvas.toDataURL();
    }
    function has(letter) {
        if (!(letter in seen)) {
            var drawn = boxed(letter);
            seen[letter] = drawn === boxed(' ') || drawn !== boxed('\u0378');
        }
        return seen[letter];
    }

    function picture(text, bold) {
        var letters = Array.from(text).filter(function (c) { return c > '\u00FF'; });
        if (!letters.length || !letters.every(has)) { return ''; }

        // MADE TO FIT, a long name or a tall script by a smaller type.
        ctx.font = font(SIZE, bold);
        var m    = ctx.measureText(text);
        var size = Math.floor(SIZE * Math.min(1, WIDEST / Math.max(m.width, 1),
            LINE / Math.max(m.actualBoundingBoxAscent || 0, 1), (TALL - LINE) / Math.max(m.actualBoundingBoxDescent || 0, 1)));
        ctx.font = font(size, bold);
        m = ctx.measureText(text);
        var before = Math.max(0, Math.ceil(m.actualBoundingBoxLeft || 0));

        canvas.width  = before + Math.ceil(Math.max(m.width, m.actualBoundingBoxRight || 0, 1));
        canvas.height = TALL;
        ctx.font      = font(size, bold);
        ctx.fillStyle = '#000';
        ctx.fillText(text, before, LINE);
        return canvas.toDataURL('image/png');
    }

    function keep(field) {
        var part = FIELD.exec(field.name || '');
        if (!part || !field.form) { return; }
        var initials = part[2] === 'initials';
        // INITIALS ARE KEPT IN CAPITALS, with the spaces and full stops
        // between them left out (`Documents\Marks`), so they are drawn so.
        var text  = initials ? field.value.replace(/[\s.]+/g, '').toUpperCase() : field.value.trim();
        var name  = part[1] + '[drawn][' + part[2] + ']' + part[3];
        var value = field.form.elements.namedItem(name);
        var drawn = text === '' ? '' : picture(text, initials);
        if (!value) {
            if (drawn === '') { return; }
            value = document.createElement('input');
            value.type = 'hidden';
            value.name = name;
            field.form.appendChild(value);
        }
        value.value = drawn;
    }

    var forms = [];
    Array.prototype.forEach.call(document.querySelectorAll('[data-signature]'), function (box) {
        var form = box.closest('form');
        if (!form || forms.indexOf(form) !== -1) { return; }
        forms.push(form);
        // AS IT IS TYPED, not on submit, as a signature is written above.
        ['input', 'change'].forEach(function (type) {
            form.addEventListener(type, function (e) { keep(e.target); });
        });
        Array.prototype.forEach.call(form.elements, keep);
    });
})(window, document);
