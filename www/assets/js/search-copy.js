/**
 * A STATIC COPY'S SEARCH (`Public\SearchController`, `Export\StaticCopy`).
 *
 * The copy's search page is the site's with nothing searched yet; this does
 * the search, in the visitor's browser, against the copy's index
 * (`search/index.js`): every page and entry the site's search can find, each
 * with its result drawn as the site draws it. The rules are the site's: the
 * words anywhere in a title or in the words a visitor reads (the index holds
 * those, without the markup), with no regard to capitals or accents, spaces
 * typed twice as one, title matches first and then the newest, the first 50.
 *
 * THE INDEX IS A SCRIPT, loaded only once something is searched for: a page
 * opened from a folder, with no web server, may load a script beside it and
 * may not fetch a file.
 *
 * Linked only in a copy, on its search page.
 */
(function () {
    'use strict';

    var box = document.querySelector('[data-search-index]');
    if (!box) { return; }

    var q = (new URLSearchParams(window.location.search).get('q') || '').trim().slice(0, 100);
    var input = document.querySelector('.search-form input[name="q"]');
    if (input) { input.value = q; }
    if (q === '') { return; }

    var limit = parseInt(box.getAttribute('data-search-limit') || '50', 10);
    // WHAT THE PAGE SAYS, in its own language: each phrase is on the box, with
    // {q} and {n} where what was searched for and how many were found go.
    function words(name, english, n) {
        return (box.getAttribute('data-' + name) || english).split('{n}').join(String(n)).split('{q}').join(q);
    }

    var heading = box.getAttribute('data-word') || 'Search';
    if (document.title.indexOf(heading) === 0) {
        document.title = words('title', 'Search: {q}') + document.title.slice(heading.length);
    }

    function plain(s) {
        return String(s).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }

    function say(tag, cls, words) {
        var el = document.createElement(tag);
        el.className = cls;
        el.textContent = words;
        return el;
    }

    function show(index) {
        var want = plain(q.replace(/\s+/g, ' '));
        var found = [];
        (index.items || []).forEach(function (item) {
            var inTitle = plain(item.t).indexOf(want) !== -1;
            if (inTitle || plain(item.x).indexOf(want) !== -1) {
                found.push({ inTitle: inTitle, item: item });
            }
        });
        found.sort(function (a, b) {
            if (a.inTitle !== b.inTitle) { return a.inTitle ? -1 : 1; }
            return a.item.d < b.item.d ? 1 : (a.item.d > b.item.d ? -1 : 0);
        });
        var capped = found.length >= limit;
        found = found.slice(0, limit);

        box.textContent = '';
        if (found.length === 0) {
            box.appendChild(say('p', 'post-list-empty', words('none', 'Nothing on this site matches “{q}”.')));
            return;
        }
        box.appendChild(say('p', 'search-summary', capped ? words('first', 'The first {n} results for “{q}”', found.length)
            : (found.length === 1 ? words('one', '{n} result for “{q}”', 1) : words('many', '{n} results for “{q}”', found.length))));
        var list = document.createElement('ul');
        list.className = 'post-list';
        // Each result as the site drew it, when the copy was made.
        list.innerHTML = found.map(function (f) { return f.item.h; }).join('\n');
        box.appendChild(list);
    }

    var script = document.createElement('script');
    script.src = box.getAttribute('data-search-index');
    script.onload = function () { show(window.cmsSearchIndex || { items: [] }); };
    document.head.appendChild(script);
}());
