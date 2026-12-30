/**
 * passkeys.js — the browser's own passkey prompt (`navigator.credentials`),
 * on the pages that use it: the admin's, and a member's account on the site.
 * The server makes each challenge and checks every answer (`Security\Passkeys`,
 * `Security\WebAuthn`); this only carries them, as base64url, between the
 * server's JSON and the browser's bytes.
 *
 *   A sign-in page      [data-passkey-sign-in] asks the address it names for a
 *                       challenge, the device offers the passkeys it holds for
 *                       this site, and its answer is posted in #passkey-sign-in.
 *   An account's screen #passkey-add, sent by Add a passkey with the name
 *                       typed, asks its data-passkey-options, the device makes
 *                       a passkey, and what it made is posted in the same form.
 *
 * ── DRAWN HIDDEN, SHOWN WHERE THEY WORK ─────────────────────────────────────
 * The controls are in the page with `hidden`, and this shows them only in a
 * browser that has passkeys (`window.PublicKeyCredential`), so a browser
 * without them never has a button that does nothing.
 *
 * ── WHAT IS SAID ────────────────────────────────────────────────────────────
 * The browser's prompt says everything while it is open. Closed without an
 * answer, nothing is said: the person closed it. Anything else gets one plain
 * line under the button ([data-passkey-said]), in the words its form carries as
 * JSON in data-passkey-words: the admin's (`Passkeys::SAID`), or the site's own
 * from Settings → Site text.
 */
(function () {
  'use strict';

  if (!window.PublicKeyCredential || !navigator.credentials) {
    return;
  }

  function fromB64u(text) {
    var b64 = text.replace(/-/g, '+').replace(/_/g, '/');
    while (b64.length % 4) { b64 += '='; }
    var raw = atob(b64);
    var bytes = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
    return bytes.buffer;
  }

  function toB64u(buffer) {
    var bytes = new Uint8Array(buffer);
    var raw = '';
    for (var i = 0; i < bytes.length; i++) { raw += String.fromCharCode(bytes[i]); }
    return btoa(raw).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  /** The form's words for one of the things there are to say. */
  function word(form, key) {
    try { return JSON.parse(form.getAttribute('data-passkey-words') || '{}')[key] || ''; } catch (err) { return ''; }
  }

  /** POST the form, its token in it, to `url`; the server's JSON back. */
  function ask(url, form) {
    return fetch(url, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) {
        return r.json().catch(function () { return { error: word(form, 'expired') }; });
      });
  }

  function say(line, text) {
    if (!line) { return; }
    line.textContent = text || '';
    line.hidden = !text;
  }

  /** The browser's reason, in plain words; '' when the person closed the prompt. */
  function why(err, form, adding) {
    var name = err && err.name;
    if (name === 'NotAllowedError' || name === 'AbortError') { return ''; }
    if (name === 'InvalidStateError') { return word(form, 'held'); }
    if (name === 'SecurityError') { return word(form, 'address'); }
    if (name === 'NotSupportedError') { return word(form, adding ? 'cannot' : 'none'); }
    return word(form, adding ? 'unmade' : 'silent');
  }

  // ── A sign-in page ──────────────────────────────────────────────────────
  var signIn = document.querySelector('[data-passkey-sign-in]');
  var signInForm = document.getElementById('passkey-sign-in');
  if (signIn && signInForm) {
    var signInSaid = signIn.parentNode.querySelector('[data-passkey-said]');
    signIn.hidden = false;
    // What holds the button alone is hidden with it.
    var holder = signIn.closest('[data-passkey-ways]');
    if (holder) { holder.hidden = false; }

    signIn.addEventListener('click', function () {
      say(signInSaid, '');
      signIn.disabled = true;
      ask(signIn.getAttribute('data-passkey-sign-in'), signInForm).then(function (answer) {
        if (!answer.publicKey) { throw { said: answer.error || word(signInForm, 'silent') }; }
        var options = answer.publicKey;
        options.challenge = fromB64u(options.challenge);
        return navigator.credentials.get({ publicKey: options });
      }).then(function (cred) {
        var r = cred.response;
        signInForm.elements.id.value = toB64u(cred.rawId);
        signInForm.elements.client_data.value = toB64u(r.clientDataJSON);
        signInForm.elements.authenticator_data.value = toB64u(r.authenticatorData);
        signInForm.elements.signature.value = toB64u(r.signature);
        signInForm.elements.user_handle.value = r.userHandle ? toB64u(r.userHandle) : '';
        signInForm.submit();
      }).catch(function (err) {
        signIn.disabled = false;
        say(signInSaid, err && err.said ? err.said : why(err, signInForm, false));
      });
    });
  }

  // ── An account's own screen ─────────────────────────────────────────────
  var addForm = document.getElementById('passkey-add');
  if (addForm) {
    var addParts = document.querySelectorAll('[data-passkey-add]');
    for (var i = 0; i < addParts.length; i++) { addParts[i].hidden = false; }
    var addSaid = document.querySelector('[data-passkey-add] [data-passkey-said]');
    var addButton = document.querySelector('button[form="passkey-add"]') || addForm.querySelector('button[type="submit"]');

    addForm.addEventListener('submit', function (e) {
      e.preventDefault();
      say(addSaid, '');
      if (addButton) { addButton.disabled = true; }
      ask(addForm.getAttribute('data-passkey-options'), addForm).then(function (answer) {
        // The password first, when it was not given just now, or signing in
        // again: the page that asks for it comes back here.
        if (answer.confirm) { window.location.href = answer.confirm; return null; }
        if (!answer.publicKey) { throw { said: answer.error || word(addForm, 'unmade') }; }
        var options = answer.publicKey;
        options.challenge = fromB64u(options.challenge);
        options.user.id = fromB64u(options.user.id);
        (options.excludeCredentials || []).forEach(function (c) { c.id = fromB64u(c.id); });
        return navigator.credentials.create({ publicKey: options });
      }).then(function (cred) {
        if (!cred) { return; }
        addForm.elements.id.value = toB64u(cred.rawId);
        addForm.elements.client_data.value = toB64u(cred.response.clientDataJSON);
        addForm.elements.attestation.value = toB64u(cred.response.attestationObject);
        addForm.submit();
      }).catch(function (err) {
        if (addButton) { addButton.disabled = false; }
        say(addSaid, err && err.said ? err.said : why(err, addForm, true));
      });
    });
  }
})();
