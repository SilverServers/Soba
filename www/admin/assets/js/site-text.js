/**
 * site-text.js — Settings → Site text: the search over every phrase, and its
 * save.
 *
 * THE SEARCH looks in a phrase's English, the wording it ships with, the
 * wording typed and where it is seen, with no regard to capitals or accents.
 * It opens the parts that hold something and leaves the rest out; emptied, each
 * part is as it was before.
 *
 * THE SAVE sends the changed boxes alone, in one field: there are more boxes
 * than PHP takes from one form.
 *
 * ES5, no build step, no dependency.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-site-text]');
    if (!root) { return; }

    var find  = root.querySelector('[data-site-text-find]');
    var show  = root.querySelector('[data-site-text-show]');
    var none  = root.querySelector('[data-site-text-none]');
    var form  = root.querySelector('[data-site-text-form]');
    var parts = all(root, '[data-site-text-part]');
    var before = null;   // which parts were open before a search

    function all(el, selector) {
        return Array.prototype.slice.call(el.querySelectorAll(selector));
    }

    function plain(text) {
        return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[\u2018\u2019]/g, '\'').toLowerCase();
    }

    function boxes(el) {
        return all(el, '[data-phrase]');
    }

    /** Has the site its own wording in this row, as it is typed now? */
    function changed(row) {
        return boxes(row).some(function (box) { return box.value.trim() !== ''; });
    }

    function matches(row, want) {
        var says = row.textContent;
        boxes(row).forEach(function (box) { says += '\n' + box.placeholder + '\n' + box.value; });
        return plain(says).indexOf(want) !== -1;
    }

    function filter() {
        var want  = plain(find.value.trim().replace(/\s+/g, ' '));
        var only  = show.value === 'changed';
        var on    = want !== '' || only;
        var found = 0;

        if (on && before === null) { before = parts.map(function (part) { return part.open; }); }

        parts.forEach(function (part, i) {
            var here = 0;
            all(part, '[data-site-text-group]').forEach(function (group) {
                var left = 0;
                all(group, '[data-site-text-row]').forEach(function (row) {
                    var keep = (!only || changed(row)) && (want === '' || matches(row, want));
                    row.hidden = !keep;
                    if (keep) { left++; }
                });
                group.hidden = left === 0;
                here += left;
            });
            part.hidden = here === 0;
            if (on) { part.open = here > 0; } else if (before !== null) { part.open = before[i]; }
            found += here;
        });
        all(root, '[data-site-text-source]').forEach(function (source) {
            source.hidden = all(source, '[data-site-text-part]').every(function (part) { return part.hidden; });
        });
        none.hidden = found !== 0;
        if (!on) { before = null; }
    }

    find.addEventListener('input', filter);
    show.addEventListener('change', filter);

    // A LINK TO A PART opens it, from another screen or on this one.
    function openLinked() {
        var part = window.location.hash.length > 1 ? document.getElementById(decodeURIComponent(window.location.hash.slice(1))) : null;
        if (part && parts.indexOf(part) !== -1) {
            part.open = true;
            part.scrollIntoView({ block: 'start' });
        }
    }
    window.addEventListener('hashchange', openLinked);

    if (find.value !== '') { filter(); } else { openLinked(); }

    form.addEventListener('submit', function () {
        var changes = { own: {}, second: {} };
        boxes(root).forEach(function (box) {
            if (box.value !== box.defaultValue) {
                var at = box.getAttribute('data-phrase');
                changes[at.slice(0, at.indexOf(' '))][at.slice(at.indexOf(' ') + 1)] = box.value;
            }
        });
        form.elements.changes.value = JSON.stringify(changes);
        form.elements.open.value = parts.filter(function (part, i) { return before === null ? part.open : before[i]; })
            .map(function (part) { return part.id; }).join(' ');
    });

    // ENTER IN A PHRASE'S BOX SAVES, as it does in any form's.
    root.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.hasAttribute('data-phrase')) {
            e.preventDefault();
            if (form.requestSubmit) { form.requestSubmit(); } else { form.querySelector('[type="submit"]').click(); }
        }
    });
})();
