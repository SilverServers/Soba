/**
 * APPEARANCE → ADMIN MENU — the column as a list (`[data-column-editor]`).
 *
 * The list is drawn by the server (`appearance/admin-menu.php`) in the order
 * the column is drawn: each heading, then the rows under it (`data-depth` 1),
 * and the rows at the top level (`data-depth` 0). This keeps it in one hidden
 * input, `items_json`, as `Ui\ColumnArrangement::fromPost()` reads it, after
 * every change; with no script the form posts the list as it was drawn.
 *
 * THE SAME HANDS AS THE MENUS SCREEN (`menu-builder.js`): a row's bar is
 * dragged up or down to move it and right or left to put it under the heading
 * above or take it out, the drop line moving right with it, from `Reorder`'s
 * shared parts; a heading carries its rows. The Move links do the same
 * without a pointer.
 *
 * THE RULES THE SERVER KEEPS TOO (`ColumnArrangement::merged()`): the
 * dashboard's row first, at the top level and shown; a heading at the top
 * level; a row under a heading only straight after it or after another row
 * under it.
 *
 * A ROW'S MARK, and a heading's, is chosen in one dialog for the whole list
 * (`[data-column-marks]`), the Menus screen's grid of every mark with its
 * search: Done writes it to the row (`data-column-icon`, blank for its own,
 * `data-column-own-icon`) and its glyph, and `items_json` carries it.
 *
 * THE PREVIEW is the column as the role chosen beside it sees it, drawn from
 * the list as it stands: each row that role opens (its `data-roles`) and that
 * is shown, and a heading only with such a row under it.
 */
(function () {
    'use strict';

    var doc  = document;
    var root = doc.querySelector('[data-column-editor]');
    if (!root) { return; }

    var json     = root.querySelector('[data-column-json]');
    var rows     = root.querySelector('[data-column-rows]');
    var template = root.querySelector('[data-column-heading-template]');
    var preview  = root.querySelector('[data-column-preview]');
    var as       = root.querySelector('[data-column-as]');
    if (!json || !rows) { return; }

    var headings = parseInt(rows.getAttribute('data-headings') || '0', 10);

    // ONE INDENT STEP, READ FROM THE STYLESHEET, as the Menus screen reads it.
    function indentStep() {
        var v = parseFloat(getComputedStyle(rows).getPropertyValue('--sp-5'));
        return v > 0 ? v : 24;
    }

    function all() {
        return Array.prototype.slice.call(rows.querySelectorAll(':scope > [data-column-row], :scope > [data-column-heading]'));
    }

    function isHeading(el) { return el.hasAttribute('data-column-heading'); }

    function depthOf(el) { return parseInt(el.getAttribute('data-depth') || '0', 10); }

    function setDepth(el, d) {
        el.setAttribute('data-depth', String(d));
        el.style.setProperty('--menu-depth', String(d));
    }

    /** A heading and the rows under it; a row alone. */
    function block(el) {
        var list = all();
        var out  = [el];
        if (!isHeading(el)) { return out; }
        for (var k = list.indexOf(el) + 1; k < list.length && !isHeading(list[k]) && depthOf(list[k]) === 1; k++) {
            out.push(list[k]);
        }
        return out;
    }

    function moveBlock(items, before) {
        items.forEach(function (el) { rows.insertBefore(el, before); });
    }

    /* ── THE RULES ──────────────────────────────────────────────────────── */
    function normalise() {
        var first = rows.querySelector('[data-column-first]');
        if (first && rows.firstElementChild !== first) { rows.insertBefore(first, rows.firstElementChild); }
        var under = false;
        all().forEach(function (el) {
            if (isHeading(el)) {
                setDepth(el, 0);
                under = true;
                return;
            }
            if (el.hasAttribute('data-column-first') || depthOf(el) > 1 || (depthOf(el) === 1 && !under)) {
                setDepth(el, 0);
            }
            under = depthOf(el) === 1;
        });
    }

    function textOf(el) {
        var input = el.querySelector('[data-column-label]');
        var v = input ? input.value.trim() : '';
        return { value: v, shown: v !== '' ? v : (input ? input.getAttribute('placeholder') || '' : '') };
    }

    /* ── THE LIST, AS THE SERVER READS IT ──────────────────────────────── */
    function sync() {
        var out = all().map(function (el) {
            var t    = textOf(el);
            var mark = el.getAttribute('data-column-icon') || '';
            var item;
            if (isHeading(el)) {
                item = { heading: el.getAttribute('data-column-heading'), label: t.value !== '' ? t.value : null };
            } else {
                var shown = el.querySelector('[data-column-shown]');
                item = {
                    row: el.getAttribute('data-column-row'),
                    label: t.value !== '' ? t.value : null,
                    hidden: !!(shown && !shown.checked),
                    depth: depthOf(el)
                };
            }
            if (mark !== '') { item.icon = mark; }
            return item;
        });
        json.value = JSON.stringify(out);
        drawPreview();
    }

    function drawState(el) {
        var title = el.querySelector('[data-column-title]');
        if (title) { title.textContent = textOf(el).shown || 'New heading'; }
        var state = el.querySelector('[data-column-state]');
        var shown = el.querySelector('[data-column-shown]');
        if (state) {
            var hidden = !!(shown && !shown.checked);
            var isNew  = el.hasAttribute('data-column-new');
            state.textContent = (hidden ? 'Hidden' : '') + (isNew ? (hidden ? ' · new' : 'New') : '');
        }
        el.classList.toggle('is-hidden', !!(shown && !shown.checked));
    }

    /* ── THE PREVIEW ───────────────────────────────────────────────────── */
    function glyphOf(el) {
        var g = el.querySelector('.menu-item__glyph');
        return g ? g.innerHTML : '';
    }

    function link(el, nested) {
        var li = doc.createElement('li');
        li.className = 'column-preview__row' + (nested ? ' column-preview__row--under' : '');
        var g = doc.createElement('span');
        g.className = 'column-preview__glyph';
        g.setAttribute('aria-hidden', 'true');
        g.innerHTML = glyphOf(el);
        var t = doc.createElement('span');
        t.textContent = textOf(el).shown;
        li.appendChild(g);
        li.appendChild(t);
        return li;
    }

    function drawPreview() {
        if (!preview || !as) { return; }
        var role = as.value;
        var list = doc.createElement('ul');
        list.className = 'column-preview__list';
        var group = null;
        var groupList = null;
        var groupGlyph = '';
        all().forEach(function (el) {
            if (isHeading(el)) {
                group = doc.createElement('li');
                group.className = 'column-preview__group';
                var head = doc.createElement('span');
                head.className = 'column-preview__heading';
                var g = doc.createElement('span');
                g.className = 'column-preview__glyph';
                g.setAttribute('aria-hidden', 'true');
                g.innerHTML = groupGlyph = glyphOf(el);
                var t = doc.createElement('span');
                t.textContent = textOf(el).shown || 'New heading';
                head.appendChild(g);
                head.appendChild(t);
                group.appendChild(head);
                groupList = doc.createElement('ul');
                group.appendChild(groupList);
                list.appendChild(group);
                group.hidden = true;   // until a row it holds is one this role sees
                return;
            }
            var shown = el.querySelector('[data-column-shown]');
            var roles = (el.getAttribute('data-roles') || '').split(' ');
            if ((shown && !shown.checked) || roles.indexOf(role) === -1) {
                if (depthOf(el) === 0) { group = null; }
                return;
            }
            if (depthOf(el) === 1 && group) {
                // A HEADING ADDED HERE TAKES ITS FIRST ROW'S MARK.
                if (groupGlyph === '') {
                    group.querySelector('.column-preview__glyph').innerHTML = groupGlyph = glyphOf(el);
                }
                groupList.appendChild(link(el, true));
                group.hidden = false;
            } else {
                group = null;
                list.appendChild(link(el, false));
            }
        });
        Array.prototype.forEach.call(list.querySelectorAll('.column-preview__group[hidden]'), function (g) { g.remove(); });
        preview.innerHTML = '';
        preview.appendChild(list);
    }

    /* ── A ROW'S MARK ──────────────────────────────────────────────────── */
    var marks   = doc.querySelector('[data-column-marks]');
    var grid    = marks ? marks.querySelector('[data-column-marks-grid]') : null;
    var search  = marks ? marks.querySelector('[data-column-marks-search]') : null;
    var marking = null;   // the row or heading whose mark is being chosen

    function choiceFor(slug) {
        var found = null;
        if (grid) {
            Array.prototype.forEach.call(grid.querySelectorAll('[data-column-mark-choice]'), function (r) {
                if (r.value === slug) { found = r; }
            });
        }
        return found;
    }

    /** A mark's glyph at the row's size, cloned from the grid: one source for the markup. */
    function markGlyph(slug) {
        var r   = slug ? choiceFor(slug) : null;
        var svg = r ? r.parentNode.querySelector('svg') : null;
        if (!svg) { return ''; }
        var copy = svg.cloneNode(true);
        copy.setAttribute('class', 'icon icon--sm');
        copy.setAttribute('width', '12');    // as `Icons::render()` sizes icon--sm
        copy.setAttribute('height', '12');
        return copy.outerHTML;
    }

    function markName(slug) {
        var r = slug ? choiceFor(slug) : null;
        return r ? r.getAttribute('aria-label') : 'Its own';
    }

    /** The row's glyph and its Mark button, from its mark or its own. */
    function drawMark(el) {
        var chosen = el.getAttribute('data-column-icon') || '';
        var html   = markGlyph(chosen || el.getAttribute('data-column-own-icon') || '');
        var bar    = el.querySelector('[data-column-glyph]');
        var glyph  = el.querySelector('[data-column-mark-glyph]');
        var name   = el.querySelector('[data-column-mark-name]');
        if (bar) { bar.innerHTML = html; }
        if (glyph) { glyph.innerHTML = html; }
        if (name) { name.textContent = markName(chosen); }
    }

    /** The dialog's preview and words follow the radio chosen. */
    function drawChoice() {
        var on    = grid ? grid.querySelector('[data-column-mark-choice]:checked') : null;
        var value = on ? on.value : '';
        var own   = marking ? marking.getAttribute('data-column-own-icon') || '' : '';
        var box   = marks.querySelector('[data-column-marks-preview]');
        var words = marks.querySelector('[data-column-marks-chosen]');
        if (box) { box.innerHTML = markGlyph(value || own); }
        if (words) {
            words.textContent = value !== '' ? markName(value)
                : (own !== '' ? 'Its own: ' + markName(own) : "Its own: its first row's");
        }
    }

    function filterMarks() {
        if (!grid || !search) { return; }
        var want  = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        var shown = 0;
        Array.prototype.forEach.call(grid.querySelectorAll('[data-column-mark-words]'), function (cell) {
            var hay = cell.getAttribute('data-column-mark-words');
            var ok  = want.every(function (w) { return hay.indexOf(w) !== -1; });
            cell.hidden = !ok;
            if (ok) { shown++; }
        });
        var empty = marks.querySelector('[data-column-marks-empty]');
        if (empty) { empty.hidden = shown > 0; }
    }

    function openMarks(el) {
        if (!marks || !grid || typeof marks.showModal !== 'function') { return; }
        marking = el;
        var r = choiceFor(el.getAttribute('data-column-icon') || '') || choiceFor('');
        if (r) { r.checked = true; }
        var whose = marks.querySelector('[data-column-marks-for]');
        if (whose) { whose.textContent = 'For ' + (textOf(el).shown || 'the new heading') + '.'; }
        if (search) { search.value = ''; }
        filterMarks();
        drawChoice();
        marks.showModal();
        if (r) { r.focus(); }
    }

    if (marks && grid) {
        grid.addEventListener('change', drawChoice);
        if (search) { search.addEventListener('input', filterMarks); }
        marks.addEventListener('click', function (e) {
            if (e.target.closest('[data-column-marks-cancel]')) {
                marks.close();
            } else if (e.target.closest('[data-column-marks-done]')) {
                var on = grid.querySelector('[data-column-mark-choice]:checked');
                if (marking) {
                    marking.setAttribute('data-column-icon', on ? on.value : '');
                    drawMark(marking);
                    sync();
                }
                marks.close();
            }
        });
        marks.addEventListener('close', function () {
            var back = marking ? marking.querySelector('[data-column-mark]') : null;
            marking = null;
            if (back) { back.focus(); }
        });
    }

    /* ── CLICKS ────────────────────────────────────────────────────────── */
    function addHeading() {
        if (!template) { return; }
        var made = template.content.firstElementChild.cloneNode(true);
        headings++;
        var id = 'h-' + headings;
        made.setAttribute('data-column-heading', id);
        var input = made.querySelector('[data-column-label]');
        var lab   = made.querySelector('[data-column-label-for]');
        if (input) { input.id = 'ch-' + id; }
        if (lab) { lab.setAttribute('for', 'ch-' + id); }
        rows.appendChild(made);
        normalise();
        sync();
        if (input) { input.focus(); }
    }

    root.addEventListener('click', function (e) {
        if (e.target.closest('[data-column-add-heading]')) {
            e.preventDefault();
            addHeading();
            return;
        }

        var el = e.target.closest('[data-column-row], [data-column-heading]');
        if (!el || !rows.contains(el)) { return; }

        if (e.target.closest('[data-column-mark]')) {
            e.preventDefault();
            openMarks(el);
            return;
        }

        var caret = e.target.closest('[data-column-caret]');
        if (caret) {
            e.preventDefault();
            var body = el.querySelector('[data-column-body]');
            if (!body) { return; }
            var open = body.hidden;
            body.hidden = !open;
            caret.setAttribute('aria-expanded', open ? 'true' : 'false');
            el.classList.toggle('is-open', open);
            return;
        }

        // REMOVING A HEADING KEEPS ITS ROWS where they are, at the top level.
        if (e.target.closest('[data-column-remove]')) {
            e.preventDefault();
            block(el).slice(1).forEach(function (k) { setDepth(k, 0); });
            el.remove();
            normalise();
            sync();
            return;
        }

        var list  = all();
        var i     = list.indexOf(el);
        var moved = true;
        if (e.target.closest('[data-column-in]')) {
            setDepth(el, 1);
        } else if (e.target.closest('[data-column-out]')) {
            // OUT FROM UNDER ITS HEADING: after the heading's last row, so the
            // rows below it stay under the heading.
            if (depthOf(el) === 1) {
                var k = i + 1;
                while (k < list.length && !isHeading(list[k]) && depthOf(list[k]) === 1) { k++; }
                setDepth(el, 0);
                rows.insertBefore(el, list[k] || null);
            }
        } else if (e.target.closest('[data-column-up]')) {
            // PAST WHAT IS ABOVE AS IT IS SEEN: a row under a heading one row
            // up; a heading or a row at the top level past the whole heading above.
            var above = null;
            for (var j = i - 1; j >= 0; j--) {
                if (depthOf(list[j]) <= depthOf(el)) { above = list[j]; break; }
            }
            if (above && !above.hasAttribute('data-column-first')) { moveBlock(block(el), above); }
        } else if (e.target.closest('[data-column-down]')) {
            var mine  = block(el);
            var after = mine[mine.length - 1].nextElementSibling;
            if (after && (after.hasAttribute('data-column-row') || after.hasAttribute('data-column-heading'))) {
                var next = block(after);
                moveBlock(mine, next[next.length - 1].nextElementSibling);
            }
        } else if (e.target.closest('[data-column-top]')) {
            if (!isHeading(el)) { setDepth(el, 0); }
            var first = rows.querySelector('[data-column-first]');
            moveBlock(block(el), first ? first.nextElementSibling : rows.firstElementChild);
        } else {
            moved = false;
        }

        if (moved) {
            e.preventDefault();
            normalise();
            sync();
        }
    });

    /* ── TYPING AND TICKING ────────────────────────────────────────────── */
    root.addEventListener('input', function (e) {
        var el = e.target.closest('[data-column-row], [data-column-heading]');
        if (el && e.target.matches('[data-column-label]')) {
            drawState(el);
            sync();
        }
    });
    root.addEventListener('change', function (e) {
        if (e.target === as) { drawPreview(); return; }
        var el = e.target.closest('[data-column-row]');
        if (el && e.target.matches('[data-column-shown]')) {
            drawState(el);
            sync();
        }
    });
    root.addEventListener('submit', sync);

    /* ── THE DRAG, as the Menus screen's ───────────────────────────────── */
    var drag = null;

    // THE DEPTH IS THE HORIZONTAL DISTANCE TRAVELLED, clamped to what the
    // rules allow where it lands: a heading at the top level; a row under a
    // heading only straight after it or after a row under it.
    function planAt(x, y, exclude) {
        var items = all().filter(function (r) { return exclude.indexOf(r) === -1; });
        var plan  = window.Reorder.dropPlan(rows, items, x, y);
        if (plan.index < 1) { plan.index = 1; }   // never above the dashboard's row
        // A HEADING LANDS BETWEEN GROUPS, never inside one: past the rows
        // under the heading it would otherwise split.
        while (drag.heading && items[plan.index] && !isHeading(items[plan.index]) && depthOf(items[plan.index]) === 1) {
            plan.index++;
        }

        var above = items[plan.index - 1] || null;
        var max   = drag.heading || !above || above.hasAttribute('data-column-first') ? 0
            : (isHeading(above) || depthOf(above) === 1 ? 1 : 0);
        var want  = Math.round((x - drag.originX) / indentStep());
        var depth = Math.max(0, Math.min(drag.baseDepth + want, max));

        return { plan: plan, items: items, depth: depth, before: items[plan.index] || null };
    }

    function showLine(p, y) {
        if (!drag.line) {
            drag.line = window.Reorder.indicator({});
            rows.appendChild(drag.line);
        }
        window.Reorder.placeIndicator(rows, drag.line, p.items, p.plan, y);
        drag.line.style.marginLeft = (p.depth * indentStep()) + 'px';
    }

    function endDrag() {
        if (!drag) { return; }
        if (drag.mirror) { drag.mirror.remove(); }
        if (drag.line)   { drag.line.remove(); }
        drag.block.forEach(function (el) { el.classList.remove('is-dragging'); });
        if (drag.hadStatic) { rows.style.position = ''; }
        rows.classList.remove('is-dropzone');
        doc.documentElement.classList.remove('is-dragging-menu');
        drag = null;
    }

    doc.addEventListener('pointerdown', function (e) {
        if (e.button !== 0 || !window.Reorder) { return; }
        if (e.target.closest('input, select, textarea, button, a')) { return; }
        var grip = e.target.closest('[data-column-grip]');
        if (!grip || !rows.contains(grip)) { return; }
        var el = grip.closest('[data-column-row], [data-column-heading]');

        var stopSel = function (ev) { ev.preventDefault(); };
        doc.addEventListener('selectstart', stopSel);
        doc.addEventListener('pointerup', function off() {
            doc.removeEventListener('selectstart', stopSel);
            doc.removeEventListener('pointerup', off);
        });

        drag = {
            block: block(el),
            heading: isHeading(el),
            baseDepth: depthOf(el),
            originX: e.clientX,
            startX: e.clientX,
            startY: e.clientY,
            armed: false,
            mirror: null,
            line: null,
            hadStatic: false,
            source: el
        };
    });

    doc.addEventListener('pointermove', function (e) {
        if (!drag) { return; }
        if (!drag.armed) {
            if (Math.abs(e.clientX - drag.startX) < 4 && Math.abs(e.clientY - drag.startY) < 4) { return; }
            drag.armed = true;
            drag.mirror = window.Reorder.mirror({ clone: drag.source });
            doc.body.appendChild(drag.mirror);
            drag.block.forEach(function (el) { el.classList.add('is-dragging'); });
            drag.hadStatic = getComputedStyle(rows).position === 'static';
            if (drag.hadStatic) { rows.style.position = 'relative'; }
            rows.classList.add('is-dropzone');
            doc.documentElement.classList.add('is-dragging-menu');
            var sel = window.getSelection && window.getSelection();
            if (sel && sel.removeAllRanges) { sel.removeAllRanges(); }
        }

        e.preventDefault();
        drag.mirror.at(e.clientX + 12, e.clientY + 12);

        // THE DROP ZONE IS A BAND, NOT A BOX: x is the nesting axis.
        var box  = rows.getBoundingClientRect();
        var near = e.clientY >= box.top - 40 && e.clientY <= box.bottom + 80;
        if (!near) {
            if (drag.line) { drag.line.remove(); drag.line = null; }
            return;
        }
        showLine(planAt(e.clientX, e.clientY, drag.block), e.clientY);
    });

    doc.addEventListener('pointerup', function (e) {
        if (!drag) { return; }
        if (!drag.armed) { drag = null; return; }
        if (!drag.line) { endDrag(); return; }

        var p = planAt(e.clientX, e.clientY, drag.block);
        if (drag.heading) {
            moveBlock(drag.block, p.before);
        } else {
            setDepth(drag.source, p.depth);
            moveBlock(drag.block, p.before);
        }
        endDrag();
        normalise();
        sync();
    });

    doc.addEventListener('pointercancel', endDrag);
    doc.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && drag) { endDrag(); }
    });

    all().forEach(drawState);
    normalise();
    sync();
}());
