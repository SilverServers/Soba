/* ═══════════════════════════════════════════════════════════════════════════
   THE ADMIN THEME BUILDER'S PREVIEW (Settings → Admin themes → a theme).
   ═══════════════════════════════════════════════════════════════════════════

   Each colour field names its part (the page, the top bar or the sidebar)
   and its token; the preview beside the fields is painted from them as they
   change, the page's tokens on the preview, the top bar's and the sidebar's
   on theirs, so what is seen is what Save writes. A colour box and its text
   follow each other. Whether a part is light or dark follows its background,
   as Save works it out, and the bar's logo follows the bar's. The logo's
   place and height are painted the same way, and the tile under each logo's
   picker is the theme's own light or dark ground; the preview's corners and
   typeface are the viewer's own, as every page's are. Whether text reads on
   its colour is the server's to say, on Save, with its ratio. */
(function () {
  'use strict';

  var form = document.querySelector('[data-theme-editor]');
  var preview = document.querySelector('[data-theme-preview]');
  if (!form || !preview) return;

  var parts = {
    root: preview,
    nav: preview.querySelector('[data-preview-part="nav"]'),
    rail: preview.querySelector('[data-preview-part="rail"]')
  };
  var hex = /^#[0-9a-f]{6}$/i;
  // The CMS's solid green and the accent it belongs to, on a theme that has it.
  var green = JSON.parse(preview.getAttribute('data-green') || 'null');
  // The colour each part is painted with: the bar's is its --surface (nav.css).
  var grounds = { root: '--bg', nav: '--surface', rail: '--bg' };

  // WHETHER A #hex COLOUR IS DARK, as the server works it out (Ui\Theme):
  // its relative luminance is under 0.179, where white and black read equally
  // well on it. Null for a value that is no #hex colour.
  function dark(value) {
    var m = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(value).trim());
    if (!m) return null;
    var h = m[1].length === 3 ? m[1].replace(/./g, '$&$&') : m[1];
    var c = [0, 2, 4].map(function (at) {
      var v = parseInt(h.substr(at, 2), 16) / 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] < 0.179;
  }

  function paint(field) {
    var part = field.getAttribute('data-part');
    var token = field.getAttribute('data-token');
    var target = parts[part];
    if (!target) return;
    var value = field.value.trim();
    target.style.setProperty(token, value);
    if (part === 'root' && green && green.of[token]) button();
    if (token !== grounds[part]) return;
    if (part !== 'rail') tiles();
    // A PART'S BACKGROUND says whether it is light or dark: its own fields and
    // date pickers are drawn for it, and the bar's logo is the version for it.
    var is = dark(value);
    if (is !== null) {
      target.style.setProperty('--color-scheme', is ? 'dark' : 'light');
      target.style.setProperty('--picker-invert', is ? '0.6' : '0');
    }
    if (part === 'nav') logo();
  }

  // A BUTTON IS THE CMS'S SOLID GREEN only beside the accent that green belongs
  // to, as the server has it (Ui\Theme): beside another it is that accent, and
  // under the pointer the accent's own pressed tone.
  function button() {
    var is = function (token) {
      var field = form.querySelector('[data-part="root"][data-token="' + token + '"]');
      return !!field && green.of[token].indexOf(field.value.trim().toLowerCase()) >= 0;
    };
    var accent = is('--accent');
    var on = { '--accent-solid': accent, '--accent-solid-hover': accent && is('--accent-strong') };
    Object.keys(green.solid).forEach(function (token) {
      preview.style.setProperty(token, on[token] ? green.solid[token] : 'initial');
    });
  }

  form.addEventListener('input', function (ev) {
    var el = ev.target;
    if (el.matches('[data-pick-for]')) {
      var text = document.getElementById(el.getAttribute('data-pick-for'));
      if (text) {
        text.value = el.value;
        paint(text);
      }
      return;
    }
    if (el.matches('[data-part][data-token]')) {
      paint(el);
      var pick = form.querySelector('[data-pick-for="' + el.id + '"]');
      if (pick && hex.test(el.value.trim())) pick.value = el.value.trim().toLowerCase();
      return;
    }
    if (el.matches('[data-theme-logo-height]')) brand();
  });

  form.addEventListener('change', function (ev) {
    var el = ev.target;
    if (el.matches('[data-theme-place]')) brand();
    if (el.closest('[data-theme-logo]')) logo();
  });

  function brand() {
    var height = form.querySelector('[data-theme-logo-height]');
    if (height) preview.style.setProperty('--brand-mark-h', Math.max(16, Math.min(64, parseInt(height.value, 10) || 28)) + 'px');
    var place = form.querySelector('[data-theme-place]').value;
    var b = preview.querySelector('[data-preview-brand]');
    var mark = preview.querySelector('[data-preview-mark]');
    b.classList.toggle('is-name-only', place === 'name');
    b.classList.toggle('is-mark-only', place === 'logo' && mark && !mark.hidden);
  }

  // EACH LOGO'S TILE is the ground it stands on in this theme: the top bar's
  // background or the page's, the light one under the logo for light
  // backgrounds and the dark one under its inverse. A theme with no such
  // ground leaves that tile as every picker's.
  function tiles() {
    var colours = ['nav', 'root'].map(function (part) {
      var field = form.querySelector('[data-part="' + part + '"][data-token="' + grounds[part] + '"]');
      return field ? field.value.trim() : '';
    });
    [['light', false], ['dark', true]].forEach(function (kind) {
      var box = form.querySelector('[data-theme-logo="' + kind[0] + '"]');
      if (!box) return;
      var ground = colours.filter(function (colour) { return dark(colour) === kind[1]; })[0];
      if (ground) box.style.setProperty('--theme-tile', ground);
      else box.style.removeProperty('--theme-tile');
    });
  }

  // THE BAR'S LOGO: the theme's own pair when a picker holds either, else
  // Settings → Branding's; of the pair, the version for the bar's background
  // when there is one, else the other. With no logo at all, where one stands
  // and how tall it is have nothing to act on, so those fields wait for one.
  function logo() {
    var pic = function (which) {
      var img = form.querySelector('[data-theme-logo="' + which + '"] img');
      return img && img.getAttribute('src') ? img.getAttribute('src') : '';
    };
    var mark = preview.querySelector('[data-preview-mark]');
    var light = pic('light');
    var darkOne = pic('dark');
    if (!light && !darkOne) {
      light = mark.getAttribute('data-site-light') || '';
      darkOne = mark.getAttribute('data-site-dark') || '';
    }
    var ground = form.querySelector('[data-part="nav"][data-token="' + grounds.nav + '"]');
    var src = ground && dark(ground.value) === true ? (darkOne || light) : (light || darkOne);
    if (src) {
      mark.setAttribute('src', src);
      mark.hidden = false;
    } else {
      mark.hidden = true;
    }
    var needs = form.querySelector('[data-theme-needs-logo]');
    if (needs) needs.hidden = !src;
    brand();
  }

  // The media picker draws its chosen picture after its own events: watch it.
  form.querySelectorAll('[data-theme-logo]').forEach(function (box) {
    new MutationObserver(logo).observe(box, { childList: true, subtree: true, attributes: true, attributeFilter: ['src', 'value'] });
  });
})();
