/* Support tickets: the admin's reply box and New ticket (templates/tickets/),
   and the customers' pages (templates/tickets/portal/).

   ATTACHMENTS go up as they are picked, dropped or pasted: one POST each to
   the picker's data-upload, the raw file, so a reply never meets PHP's limit
   on a form's files. The form then sends only their ids (files[]). The admin's
   carry its CSRF token; the customer's carry the page's time-trap token.

   THE CUSTOMER'S FORMS ([data-ticket-form]) post asking for JSON: {ok, go}
   sends the browser on, {ok: false, errors, say} puts each problem at its
   field. Without JavaScript every form posts as it is and the server draws the
   page again. The admin's forms post as they are, once their files are up;
   Ctrl or Cmd + Enter in the reply box sends the reply. */
(function () {
    'use strict';

    var forms = [];
    Array.prototype.forEach.call(document.querySelectorAll('[data-ticket-form], [data-ticket-composer]'), function (f) {
        forms.push(f);
    });
    if (!forms.length) return;

    /* A phrase from an element, in the page's language, or its English. */
    function words(el, name, english) {
        return (el && el.getAttribute('data-' + name)) || english;
    }

    function sizeText(box, bytes) {
        if (bytes >= 1048576) return words(box, 'size-mb', '{n} MB').split('{n}').join((bytes / 1048576).toFixed(1));
        if (bytes >= 1024) return words(box, 'size-kb', '{n} KB').split('{n}').join(String(Math.round(bytes / 1024)));
        return words(box, 'size-bytes', '{n} bytes').split('{n}').join(String(bytes));
    }

    /* A line under a field, or the form's own: its words, or hidden when none. */
    function sayAt(el, text) {
        if (!el) return;
        var span = el.querySelector('span');
        (span || el).textContent = text || '';
        el.hidden = !text;
    }

    function showErrors(form, errors, say) {
        Array.prototype.forEach.call(form.querySelectorAll('[data-ticket-error]'), function (p) {
            var key = p.getAttribute('data-ticket-error');
            var field = form.querySelector('[name="' + key + '"]');
            var text = errors && errors[key] ? errors[key] : (errors && errors['find_' + key] ? errors['find_' + key] : '');
            sayAt(p, text);
            if (field) {
                if (text) field.setAttribute('aria-invalid', 'true'); else field.removeAttribute('aria-invalid');
            }
        });
        sayAt(form.querySelector('[data-ticket-say]'), say);
        var first = form.querySelector('[aria-invalid="true"]');
        if (first && first.focus) first.focus();
    }

    forms.forEach(function (form) {
        var kind     = form.getAttribute('data-ticket-form');   // reply, find: the customer's
        var box      = form.querySelector('[data-ticket-attach]');
        var pending  = [];
        var inflight = 0;

        /* A page left open past its token's two hours keeps working. */
        var tokenUrl = form.getAttribute('data-token');
        if (tokenUrl && window.fetch) {
            setInterval(function () {
                fetch(tokenUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (!j || !j.t) return;
                        Array.prototype.forEach.call(document.querySelectorAll('form input[name="t"]'), function (i) { i.value = j.t; });
                    })
                    .catch(function () {});
            }, 30 * 60 * 1000);
        }

        if (box) {
            var input   = box.querySelector('input[type="file"]');
            var list    = box.querySelector('[data-ticket-files]');
            var chip    = box.querySelector('template[data-ticket-chip]');
            var refuse  = box.querySelector('[data-ticket-error="files"]');
            var url     = input.getAttribute('data-upload');
            var max     = parseInt(input.getAttribute('data-max'), 10);
            var most    = parseInt(input.getAttribute('data-count'), 10);
            var allowed = input.getAttribute('accept').split(',');

            var add = function (file) {
                if (list.querySelectorAll('.ticket-up:not(.is-failed)').length >= most) {
                    sayAt(refuse, words(box, 'say-most', 'Too many files.'));
                    return;
                }
                sayAt(refuse, '');
                var li = chip.content.firstElementChild.cloneNode(true);
                li.querySelector('.ticket-up__name').textContent = file.name;
                li.querySelector('.ticket-up__size').textContent = sizeText(box, file.size);
                var drop = li.querySelector('.ticket-up__drop');
                drop.setAttribute('aria-label', words(box, 'say-drop', 'Remove {file}').split('{file}').join(file.name));
                list.appendChild(li);

                var hidden = null;
                var xhr = null;
                var fail = function (why) {
                    li.classList.add('is-failed');
                    li.querySelector('.ticket-up__size').textContent = why;
                };
                drop.addEventListener('click', function () {
                    if (xhr) xhr.abort();
                    if (hidden) hidden.remove();
                    li.remove();
                });
                var ext = '.' + (file.name.split('.').pop() || '').toLowerCase();
                if (file.name.indexOf('.') < 0 || allowed.indexOf(ext) < 0) {
                    fail(words(box, 'say-kind', 'That kind of file can’t be attached.'));
                    return;
                }
                if (file.size > max) {
                    fail(words(box, 'say-over', 'That file is too large.'));
                    return;
                }
                inflight++;
                pending.push(new Promise(function (resolve) {
                    var done = function () { inflight--; resolve(); };
                    var csrf = form.querySelector('input[name="_csrf_token"]');
                    var trap = form.querySelector('input[name="t"]');
                    xhr = new XMLHttpRequest();
                    xhr.open('POST', url);
                    xhr.setRequestHeader('Accept', 'application/json');
                    xhr.setRequestHeader('Content-Type', 'application/octet-stream');
                    xhr.setRequestHeader('X-File-Name', encodeURIComponent(file.name));
                    if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf.value);
                    if (trap) xhr.setRequestHeader('X-Form-Token', trap.value);
                    xhr.upload.addEventListener('progress', function (e) {
                        if (e.lengthComputable) li.style.setProperty('--p', String(e.loaded / e.total));
                    });
                    xhr.addEventListener('load', function () {
                        var j = null;
                        try { j = JSON.parse(xhr.responseText); } catch (err) { j = null; }
                        if (j && j.ok && j.file) {
                            li.style.setProperty('--p', '1');
                            li.classList.add('is-done');
                            hidden = document.createElement('input');
                            hidden.type = 'hidden';
                            hidden.name = 'files[]';
                            hidden.value = j.file.id;
                            form.appendChild(hidden);
                        } else {
                            fail((j && j.say) || words(box, 'say-lost', 'It didn’t arrive. Try it again.'));
                        }
                        done();
                    });
                    xhr.addEventListener('error', function () { fail(words(box, 'say-lost', 'It didn’t arrive. Try it again.')); done(); });
                    xhr.addEventListener('abort', function () { done(); });
                    xhr.send(file);
                }));
            };
            var addAll = function (files) { Array.prototype.forEach.call(files || [], add); };

            input.addEventListener('change', function () {
                addAll(input.files);
                input.value = '';
            });
            // Dropped anywhere on the form, or pasted into it (a screenshot on the clipboard).
            ['dragenter', 'dragover'].forEach(function (t) {
                form.addEventListener(t, function (e) {
                    if (!e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') < 0) return;
                    e.preventDefault();
                    box.classList.add('is-over');
                });
            });
            ['dragleave', 'drop'].forEach(function (t) {
                form.addEventListener(t, function (e) {
                    if (t === 'dragleave' && form.contains(e.relatedTarget)) return;
                    box.classList.remove('is-over');
                });
            });
            form.addEventListener('drop', function (e) {
                if (!e.dataTransfer || !e.dataTransfer.files.length) return;
                e.preventDefault();
                addAll(e.dataTransfer.files);
            });
            form.addEventListener('paste', function (e) {
                var files = e.clipboardData && e.clipboardData.files;
                if (!files || !files.length) return;
                e.preventDefault();
                Array.prototype.forEach.call(files, function (f) {
                    // A pasted screenshot is called image.png everywhere: named for when it was taken.
                    var named = f;
                    if (/^image\.(png|jpe?g|gif|webp)$/i.test(f.name)) {
                        try {
                            named = new File([f], 'screenshot-' + new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-') + '.' + f.name.split('.').pop(), { type: f.type });
                        } catch (err) { named = f; }
                    }
                    add(named);
                });
            });
        }

        if (!kind) {
            // THE ADMIN'S: posted as it is, once the files still going up have arrived.
            var sending = false;
            form.addEventListener('submit', function (e) {
                if (sending || inflight === 0) return;
                e.preventDefault();
                var button = e.submitter;
                Promise.all(pending).then(function () {
                    sending = true;
                    if (form.requestSubmit && button) form.requestSubmit(button); else form.submit();
                });
            });
            var body = form.querySelector('textarea[name="body"]');
            var send = form.querySelector('button[name="kind"][value="reply"]');
            if (body && send) {
                body.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                        e.preventDefault();
                        if (form.requestSubmit) form.requestSubmit(send); else send.click();
                    }
                });
            }
            return;
        }

        if (!window.fetch || !window.FormData) return;
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (form.classList.contains('is-sending')) return;
            form.classList.add('is-sending');
            var button = form.querySelector('button[type="submit"]');
            if (button) button.disabled = true;
            var finish = function () {
                form.classList.remove('is-sending');
                if (button) button.disabled = false;
            };
            var failed = words(form, 'say-failed', 'Something went wrong sending that. Please try again.');

            Promise.all(pending).then(function () {
                var data = new FormData(form);
                data.delete('upload[]');
                return fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            }).then(function (r) {
                return r.json().catch(function () { return { ok: false, say: '' }; });
            }).then(function (j) {
                if (j && j.ok) {
                    if (kind === 'find') {
                        showErrors(form, {}, '');
                        form.querySelector('[data-ticket-sent]').hidden = false;
                        finish();
                        return;
                    }
                    var go = j.go || location.pathname;
                    if (go.split('#')[0] === location.pathname) {
                        history.replaceState(null, '', go);
                        location.reload();
                    } else {
                        location.assign(go);
                    }
                    return;
                }
                var errors = (j && j.errors) || {};
                showErrors(form, errors, (j && j.say) || (Object.keys(errors).length ? '' : failed));
                if (kind === 'find') form.querySelector('[data-ticket-sent]').hidden = true;
                finish();
            }).catch(function () {
                showErrors(form, {}, failed);
                finish();
            });
        });
    });
})();
