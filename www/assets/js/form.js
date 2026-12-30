/**
 * A FORM OF THE CMS'S, CHECKED AND SENT BY SCRIPT (`Helpers\Shortcode`).
 *
 * From this site's file, with nothing inline, so a page whose
 * Content-Security-Policy allows only this site's scripts still sends its
 * forms this way; and it shows and hides with the `hidden` attribute and
 * classes, never a style. Each form is bound once, however many forms, and
 * copies of this script, a page carries.
 *
 * IT ASKS FOR JSON: the controller answers a browser posting the form itself
 * with a page or a redirect, and a fetch that did not say so would get that
 * page and report a failure for a message that was sent. A real submission's
 * answer can carry its conversion, which `measure.js` sends.
 *
 * A FORM WITH AN AFTER-SENDING PAGE answers with it (`redirect`, a path on
 * this site), and the browser goes there instead of showing the thank-you
 * here, its button still disabled; the conversion, if any, waits for that
 * page in a cookie.
 *
 * A FORM THAT CHECKS ITS OWN ANSWERS (`novalidate`, its "Check each answer on
 * the page" setting) checks each field as it is left and as the form is sent:
 * left blank, a group with nothing chosen included, an address that is not
 * one, text over its length. The words are the server's, drawn into the
 * field's message element (`data-field-error`); an answer wrong is marked
 * `is-invalid` and `aria-invalid`, its message shown under it, and on sending
 * the first one wrong takes the focus and nothing goes.
 *
 * ANY OTHER FORM leaves to the browser what the browser checks. What it does
 * not, this does in every form: a group of tick boxes that needs one, text
 * over its length, which stays in its box, and a file, as it is chosen. A
 * file too large or of a kind the field does not take is refused there and
 * then, before anybody uploads it, and taken out of its box; the next send
 * stops once on that message, so nobody sends the form believing it went.
 *
 * A REFUSAL NAMES ITS FIELDS (`errors`, name => message): each message goes
 * under its field and the form's status region says to look at them. Words
 * for a field with no place of its own go in the region with it.
 *
 * A FORM IN STEPS (pages.js) asks for one step's fields to be checked
 * (`form.cmsCheck(step)`), and is asked for the step a wrong answer is on
 * (`cms:reveal`).
 *
 * A PAGE LEFT OPEN STILL SENDS. The form's token is renewed every half hour
 * (`data-token-url`), and an answer saying the form expired gets a new one
 * and sends once more, so nothing typed is lost to an open tab.
 */
(function () {
    'use strict';

    var RENEW_MS = 30 * 60 * 1000;
    // What an address looks like, as the server's own check takes it near
    // enough: something, an @, a name, a dot, a name, and no spaces.
    var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    function bind(form) {
        if (form.hasAttribute('data-cms-bound')) { return; }
        form.setAttribute('data-cms-bound', '');

        // ITS CONDITIONAL FIELDS, when logic.js is on the page: it is linked,
        // before this script, only for a form that has one, and it leaves a
        // form with none alone.
        if (window.Logic) { window.Logic.bind(form); }

        var wrap     = form.closest('.cms-form');
        var status   = wrap ? wrap.querySelector('[data-form-status]') : null;
        var label    = form.getAttribute('data-submit-label') || 'Submit';
        var sending  = form.getAttribute('data-sending-label') || 'Sending…';
        var fix      = form.getAttribute('data-msg-fix') || 'Please check the highlighted fields and try again.';
        var offline  = form.getAttribute('data-msg-offline') || 'We couldn’t send your message just now. Please try again.';
        var tokenUrl = form.getAttribute('data-token-url');
        var own      = form.noValidate;

        function button() { return form.querySelector('button[type="submit"]'); }

        function busy(on) {
            var btn = button();
            if (!btn) { return; }
            btn.disabled = on;
            btn.textContent = on ? sending : label;
        }

        // THE STATUS REGION: one message for the whole form, or none.
        function say(kind, words) {
            if (!status) { return; }
            ['error', 'success'].forEach(function (k) {
                status.classList.remove('cms-form__alert--' + k);
            });
            if (!words) {
                status.hidden = true;
                status.textContent = '';
                return;
            }
            status.classList.add('cms-form__alert--' + kind);
            status.hidden = false;
            status.textContent = words;
        }

        // A QUIZ'S RESULT in place of the thank-you (`Forms\Quiz`): its
        // title, linked when it has a link, and its words, a paragraph to each
        // blank line, as the page draws it after a send without the script.
        function result(r) {
            if (!status) { return; }
            say('success', ' ');
            status.textContent = '';
            status.classList.add('cms-form__result');
            status.setAttribute('data-quiz-result', '');
            var head  = document.createElement('p');
            var title = document.createElement('strong');
            head.className = 'cms-form__result-title';
            if (typeof r.link === 'string' && r.link !== '' && /^(\/(?![\/\\])|https?:\/\/)/i.test(r.link)) {
                var a = document.createElement('a');
                a.href = r.link;
                a.textContent = String(r.title || '');
                title.appendChild(a);
            } else {
                title.textContent = String(r.title || '');
            }
            head.appendChild(title);
            status.appendChild(head);
            String(r.words || '').replace(/\r\n?/g, '\n').split(/\n\s*\n/).forEach(function (p) {
                p = p.trim();
                if (p === '') { return; }
                var para = document.createElement('p');
                para.className = 'cms-form__result-words';
                p.split('\n').forEach(function (line, i) {
                    if (i > 0) { para.appendChild(document.createElement('br')); }
                    para.appendChild(document.createTextNode(line.trim()));
                });
                status.appendChild(para);
            });
        }

        function boxesOf(field) {
            return Array.prototype.slice.call(field.querySelectorAll('input, select, textarea'));
        }

        function controlOf(field) {
            return field.querySelector('input:not([type="hidden"]), select, textarea');
        }

        // The field's own message, shown now or not.
        function noteOf(field) {
            return field.querySelector('[data-field-error]');
        }
        function marked(field) {
            var note = noteOf(field);
            return !!note && !note.hidden;
        }

        // Whether a field has any answer: a box typed in, a choice made, a
        // file, a tag, a signature, or one row of several.
        function answered(field) {
            return boxesOf(field).some(function (box) {
                if (box.disabled) { return false; }
                if (box.type === 'radio' || box.type === 'checkbox') { return box.checked; }
                if (box.type === 'file') { return box.files ? box.files.length > 0 : box.value !== ''; }
                return String(box.value || '').trim() !== '';
            });
        }

        // TEXT OVER ITS LENGTH, counted as the server counts it: by letters,
        // a line break as one, and nothing for the space around it.
        function tooLong(field) {
            var note = noteOf(field);
            var ctrl = controlOf(field);
            var most = note ? parseInt(note.getAttribute('data-max') || '0', 10) : 0;
            if (!(most > 0) || !ctrl || ctrl.disabled || ctrl.type === 'radio' || ctrl.type === 'checkbox') { return ''; }
            return Array.from(String(ctrl.value || '').trim()).length > most ? note.getAttribute('data-long') || '' : '';
        }

        // A FILE THE SERVER WOULD REFUSE, by its size and by what this device
        // calls it. Where the device cannot say, a file with no name for its
        // kind or a kind of text, the server decides, from what is in it.
        function badFile(note, file) {
            var most = parseInt(note.getAttribute('data-bytes') || '0', 10);
            if (most > 0 && file.size > most) { return note.getAttribute('data-over') || ''; }
            var takes = (note.getAttribute('data-takes') || '').split(',');
            var type  = String(file.type || '').toLowerCase().split(';')[0];
            var ext   = (/\.([a-z0-9]+)$/.exec(String(file.name || '').toLowerCase()) || ['', ''])[1];
            if (!takes[0] || takes.indexOf(type) !== -1 || takes.indexOf(ext) !== -1) { return ''; }
            if (type === '' && ext === '') { return ''; }
            if ((type === '' || type.indexOf('text/') === 0) && takes.indexOf('text/plain') !== -1) { return ''; }
            return note.getAttribute('data-refused') || '';
        }

        // The files turned away and not yet seen to, by field: field name =>
        // its words, until another is chosen or one send has stopped on them.
        var turnedAway = {};

        function emptyFile(field) {
            var ctrl = controlOf(field);
            if (ctrl && ctrl.type === 'file' && ctrl.value !== '') { ctrl.value = ''; }
        }

        function chosen(field, ctrl) {
            var note  = noteOf(field);
            var words = '';
            if (!note) { return; }
            Array.prototype.forEach.call(ctrl.files || [], function (file) { words = words || badFile(note, file); });
            if (words) {
                turnedAway[field.getAttribute('data-field')] = words;
                emptyFile(field);
            } else {
                delete turnedAway[field.getAttribute('data-field')];
            }
            mark(field, words);
        }

        // What is wrong with one field's answer, in its own words, or ''.
        function problem(field) {
            var note = noteOf(field);
            var ctrl = controlOf(field);
            if (!note || field.hidden || !boxesOf(field).some(function (box) { return !box.disabled; })) { return ''; }
            // A question whose file was turned away: said until one is chosen.
            var held = turnedAway[field.getAttribute('data-field')];
            if (held) { return held; }
            var kind = note.getAttribute('data-kind') || '';
            if (kind !== '' && ctrl && ctrl.validity && ctrl.validity.badInput) { return note.getAttribute('data-format') || ''; }
            if (!answered(field)) { return note.getAttribute('data-required') || ''; }
            if (kind === 'email' ? !EMAIL.test(String(ctrl.value).trim())
                    : (kind !== '' && ctrl.validity && ctrl.validity.typeMismatch)) {
                return note.getAttribute('data-format') || '';
            }
            return tooLong(field);
        }

        // Shown under its field, or taken away; the outline is on each of a
        // group's boxes. A radio cannot be said to be invalid: its group is.
        function mark(field, words) {
            var note = noteOf(field);
            boxesOf(field).forEach(function (box) {
                if (box.type === 'hidden') { return; }
                box.classList.toggle('is-invalid', !!words);
                var says = box.type === 'radio' ? box.closest('[role="radiogroup"]') : box;
                if (!says) { return; }
                if (words) { says.setAttribute('aria-invalid', 'true'); } else { says.removeAttribute('aria-invalid'); }
            });
            if (!note) { return; }
            if (words) { note.textContent = words; }
            note.hidden = !words;
        }

        function fields(within) {
            return Array.prototype.slice.call((within || form).querySelectorAll('[data-field]'));
        }

        function focusOn(field) {
            var ctrl = controlOf(field) || field.querySelector('button');
            field.dispatchEvent(new CustomEvent('cms:reveal', { bubbles: true }));
            if (ctrl) { ctrl.focus(); }
        }

        // EVERY ANSWER, or one step's: each one wrong marked, the first given
        // the focus. True when there is none.
        function check(within) {
            var first = null;
            fields(within).forEach(function (field) {
                if (!noteOf(field)) { return; }
                var words = problem(field);
                mark(field, words);
                delete turnedAway[field.getAttribute('data-field')];
                if (words && !first) { first = field; }
            });
            if (first) { focusOn(first); }
            return !first;
        }
        form.cmsCheck = check;

        // A MESSAGE WAITS FOR THE PRESS THAT BROUGHT IT. Pressing the button
        // leaves the box before it, whose message would move the button from
        // under the pointer, and the press would do nothing.
        var pressing = false;
        var waiting  = [];
        function released() {
            pressing = false;
            window.setTimeout(function () { waiting.splice(0).forEach(function (f) { f(); }); }, 0);
        }
        document.addEventListener('pointerdown', function () { pressing = true; }, true);
        document.addEventListener('pointerup', released, true);
        document.addEventListener('pointercancel', released, true);

        fields().forEach(function (field) {
            if (!noteOf(field) || !controlOf(field)) { return; }
            var several = boxesOf(field).filter(function (box) { return box.type !== 'hidden'; }).length > 1;
            // LEFT, for a group when the focus goes to a box outside it: to
            // nothing is a press on one of its own labels as often as not. A
            // box for a file is left for its own window, and says what it has
            // to say when one is chosen.
            field.addEventListener('focusout', function (e) {
                if (e.target.type === 'file' || field.contains(e.relatedTarget) || (several && !e.relatedTarget)) { return; }
                var said = function () {
                    var words = own ? problem(field) : tooLong(field);
                    if (own || words) { mark(field, words); }
                };
                if (pressing) { waiting.push(said); } else { said(); }
            });
            // Put right, the message goes as it is typed or chosen; it is not
            // shown for the first time until the field is left.
            field.addEventListener('input', function (e) {
                if (e.target.type !== 'file' && marked(field)) { mark(field, problem(field)); }
            });
            field.addEventListener('change', function (e) {
                if (e.target.type === 'file') {
                    chosen(field, e.target);
                } else if (marked(field)) {
                    mark(field, problem(field));
                }
            });
        });

        // A NEW TOKEN for a page left open: the server takes the old one and
        // gives one that is good for as long again (`FormController::handleToken()`).
        function renew() {
            var t = form.querySelector('input[name="t"]');
            if (!tokenUrl || !t) { return Promise.resolve(false); }
            var body = new FormData();
            body.append('t', t.value);
            return fetch(tokenUrl, { method: 'POST', body: body, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (d && typeof d.token === 'string' && d.token !== '') { t.value = d.token; return true; }
                    return false;
                })
                .catch(function () { return false; });
        }
        if (tokenUrl) { window.setInterval(renew, RENEW_MS); }

        // BACK FROM THE AFTER-SENDING PAGE, a page the browser kept as it was
        // left has its button disabled: it can send again.
        window.addEventListener('pageshow', function (e) {
            if (e.persisted) { busy(false); }
        });

        function send(again) {
            busy(true);
            fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    d = d || {};
                    if (d.success) {
                        // Only a path on this site: one slash, not two, and no backslash.
                        if (typeof d.redirect === 'string' && /^\/(?![\/\\])/.test(d.redirect)) {
                            window.location.assign(d.redirect);
                            return;
                        }
                        if (d.result && typeof d.result === 'object') {
                            result(d.result);
                        } else {
                            say('success', d.message || '');
                        }
                        form.reset();
                        form.hidden = true;
                        if (d.conversion && window.cmsMeasure) { window.cmsMeasure.convert(d.conversion); }
                        return;
                    }
                    if (d.code === 'expired' && !again && tokenUrl) {
                        renew().then(function (ok) {
                            if (ok) { send(true); } else { say('error', d.message || offline); busy(false); }
                        });
                        return;
                    }
                    var named = d.errors && typeof d.errors === 'object' ? d.errors : null;
                    var first = null;
                    var rest  = [];
                    if (named) {
                        var placed = {};
                        fields().forEach(function (field) {
                            var name  = field.getAttribute('data-field');
                            var words = typeof named[name] === 'string' ? named[name] : '';
                            mark(field, words);
                            if (!words || !noteOf(field)) { return; }
                            placed[name] = true;
                            // A FILE REFUSED COMES OUT OF ITS BOX, or it would
                            // be sent, and refused, again with every try.
                            emptyFile(field);
                            first = first || field;
                        });
                        Object.keys(named).forEach(function (name) {
                            if (!placed[name] && typeof named[name] === 'string') { rest.push(named[name]); }
                        });
                    }
                    say('error', (first ? [fix] : []).concat(rest).join(' ') || d.message || offline);
                    busy(false);
                    if (first) { focusOn(first); }
                })
                .catch(function () {
                    // NOT SENT, AND NOT REFUSED: the network, or an answer
                    // that was not this form's. What was typed is still here.
                    say('error', offline);
                    busy(false);
                });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!check()) { return; }
            say('', '');
            send(false);
        });
    }

    function bindAll() {
        Array.prototype.forEach.call(document.querySelectorAll('form[data-cms-form]'), bind);
    }

    bindAll();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindAll);
    }
}());
