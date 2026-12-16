/**
 * passkeys.js — the browser's own passkey prompt (`navigator.credentials`),
 * on the two pages that use it. The server makes each challenge and checks
 * every answer (`Security\Passkeys`, `Security\WebAuthn`); this only carries
 * them, as base64url, between the server's JSON and the browser's bytes.
 *
 *   The sign-in page    [data-passkey-sign-in] asks the sign-in address for a
 *                       challenge (?action=passkey-options), the device offers
 *                       the passkeys it holds for this site, and its answer
 *                       is posted in #passkey-sign-in.
 *   An account's screen #passkey-add, sent by Add a passkey with the name
 *                       typed, asks /admin/passkeys/options, the device makes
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
 * line under the button ([data-passkey-said]).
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

  /** POST the form's token to `url`; the server's JSON back. */
  function ask(url, form) {
    var body = new FormData();
    body.append('_csrf_token', form.querySelector('input[name="_csrf_token"]').value);
    return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) {
        return r.json().catch(function () { return { error: 'This page had expired. Please reload it and try again.' }; });
      });
  }

  function say(line, text) {
    if (!line) { return; }
    line.textContent = text || '';
    line.hidden = !text;
  }

  /** The browser's reason, in plain words; '' when the person closed the prompt. */
  function why(err, adding) {
    var name = err && err.name;
    if (name === 'NotAllowedError' || name === 'AbortError') { return ''; }
    if (name === 'InvalidStateError') { return 'This device already has a passkey for your account.'; }
    if (name === 'SecurityError') { return 'This browser will not use a passkey at this address.'; }
    if (name === 'NotSupportedError') { return adding ? 'This device cannot make a passkey this site takes.' : 'This device has no passkey this site takes.'; }
    return adding ? 'The passkey was not made. Try again.' : 'The passkey did not answer. Try again.';
  }

  // ── The sign-in page ────────────────────────────────────────────────────
  var signIn = document.querySelector('[data-passkey-sign-in]');
  var signInForm = document.getElementById('passkey-sign-in');
  if (signIn && signInForm) {
    var signInSaid = signIn.parentNode.querySelector('[data-passkey-said]');
    signIn.hidden = false;
    signIn.closest('.auth__ways').hidden = false;

    signIn.addEventListener('click', function () {
      say(signInSaid, '');
      signIn.disabled = true;
      ask(signIn.getAttribute('data-passkey-sign-in'), signInForm).then(function (answer) {
        if (!answer.publicKey) { throw { said: answer.error || 'The passkey did not answer. Try again.' }; }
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
        say(signInSaid, err && err.said ? err.said : why(err, false));
      });
    });
  }

  // ── An account's own screen ─────────────────────────────────────────────
  var addForm = document.getElementById('passkey-add');
  if (addForm) {
    var addParts = document.querySelectorAll('[data-passkey-add]');
    for (var i = 0; i < addParts.length; i++) { addParts[i].hidden = false; }
    var addSaid = document.querySelector('[data-passkey-add] [data-passkey-said]');
    var addButton = document.querySelector('button[form="passkey-add"]');

    addForm.addEventListener('submit', function (e) {
      e.preventDefault();
      say(addSaid, '');
      if (addButton) { addButton.disabled = true; }
      ask(addForm.getAttribute('data-passkey-options'), addForm).then(function (answer) {
        // The password first, when it was not given just now: the page that
        // asks for it comes back here.
        if (answer.confirm) { window.location.href = answer.confirm; return null; }
        if (!answer.publicKey) { throw { said: answer.error || 'The passkey was not made. Try again.' }; }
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
        say(addSaid, err && err.said ? err.said : why(err, true));
      });
    });
  }
})();
