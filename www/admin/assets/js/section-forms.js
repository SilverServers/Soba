/**
 * section-forms.js — a screen of several forms that each save by themselves
 * (`[data-section-forms]`, Security's screens of settings).
 *
 * Saving one section loads the page again, so what was typed in another and
 * not saved would go without a word. A form is changed once anything in it
 * differs from how the page was drawn, or when it came back as typed after a
 * refused save (`data-typed`); leaving the page with a changed form other than
 * the one being sent asks first, in the browser's own words.
 *
 * ES5, no build step, no dependency.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-section-forms]');
    if (!root) { return; }

    /** What a form would send, as text; a control outside it that names it included. */
    function sent(form) {
        var out = [];
        for (var i = 0; i < form.elements.length; i++) {
            var el = form.elements[i];
            if (!el.name || el.type === 'hidden') { continue; }
            if (el.type === 'checkbox' || el.type === 'radio') {
                out.push(el.name + '=' + el.value + ':' + el.checked);
            } else {
                out.push(el.name + '=' + el.value);
            }
        }
        return out.join('\n');
    }

    var forms   = [];
    var sending = null;
    Array.prototype.forEach.call(root.querySelectorAll('form'), function (form) {
        // A passkey's name is offered, not typed: nothing is lost with it.
        if (form.id === 'passkey-add') { return; }
        forms.push({ form: form, was: form.hasAttribute('data-typed') ? null : sent(form) });
    });

    document.addEventListener('submit', function (e) {
        if (!e.defaultPrevented) { sending = e.target; }
    });

    window.addEventListener('beforeunload', function (e) {
        var lost = forms.some(function (f) { return f.form !== sending && f.was !== sent(f.form); });
        sending = null;
        if (lost) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
})();
