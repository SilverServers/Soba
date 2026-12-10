/**
 * document-wording.js — a document's wording as the signer sees it, beside
 * its textarea (Rentals → Documents → a document), drawn again as it is typed.
 *
 * It reads the wording as `Documents\Marks::parts()` does: a line of its own
 * reading `[initials: what they initial]` is a mark, drawn as the field the
 * counter and the checkout ask the initials in; every other line is text. The
 * page draws the same from PHP, so without this file the preview is the
 * wording as it was loaded.
 */
(function () {
    'use strict';

    var MARK = /^\[initials:[ \t]*(.*?)[ \t]*\]$/i;

    document.querySelectorAll('[data-document-wording]').forEach(function (box) {
        var source  = box.querySelector('textarea');
        var preview = box.querySelector('[data-document-preview]');
        if (!source || !preview) {
            return;
        }

        function text(lines) {
            var joined = lines.join('\n').replace(/^\n+|\n+$/g, '');
            if (joined.trim() === '') {
                return null;
            }
            var div = document.createElement('div');
            div.className = 'sign__text';
            joined.split('\n').forEach(function (line, i) {
                if (i > 0) {
                    div.appendChild(document.createElement('br'));
                }
                div.appendChild(document.createTextNode(line));
            });
            return div;
        }

        function mark(n, label) {
            var field = document.createElement('div');
            field.className = 'field sign__mark';
            field.setAttribute('data-sign-mark', String(n));
            var id = 'f-document-preview-mark-' + n;
            var name = document.createElement('label');
            name.className = 'label';
            name.htmlFor = id;
            name.textContent = label;
            var input = document.createElement('input');
            input.className = 'input sign__initials';
            input.type = 'text';
            input.id = id;
            input.disabled = true;
            field.appendChild(name);
            field.appendChild(input);
            return field;
        }

        function draw() {
            var parts = [];
            var lines = [];
            var n = 0;
            source.value.replace(/\r\n/g, '\n').split('\n').forEach(function (line) {
                var m = line.trim().match(MARK);
                if (m && m[1] !== '') {
                    var before = text(lines);
                    if (before) {
                        parts.push(before);
                    }
                    lines = [];
                    parts.push(mark(++n, m[1]));
                    return;
                }
                lines.push(line);
            });
            var after = text(lines);
            if (after) {
                parts.push(after);
            }
            preview.replaceChildren.apply(preview, parts);
        }

        source.addEventListener('input', draw);
    });
})();
