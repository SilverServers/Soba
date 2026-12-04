/* ═══════════════════════════════════════════════════════════════════════════
   AN ACCOUNT'S THEME AND CORNERS, on its page.
   ═══════════════════════════════════════════════════════════════════════════

   A theme names its own corners (each theme's option carries `data-corners`),
   and they are the default, marked so: Corners at the old theme's moves to
   the new one's as another theme is picked, and one chosen otherwise stays.
   On one's own account the change it sends lets appearance.js repaint them. */
(function () {
  'use strict';

  var themeSelect = document.getElementById('f-admin-theme');
  var corners = document.getElementById('f-corners');
  if (!themeSelect || !corners) return;

  var cornersOf = function (key) {
    var option = Array.from(themeSelect.options).find(function (o) { return o.value === key; });
    return (option && option.getAttribute('data-corners')) || 'classic';
  };
  var theme = themeSelect.value;

  themeSelect.addEventListener('change', function () {
    var wasCorners = cornersOf(theme);
    theme = themeSelect.value;
    var own = cornersOf(theme);
    Array.from(corners.options).forEach(function (o) {
      o.textContent = (o.getAttribute('data-label') || o.value) + (o.value === own ? ' (default)' : '');
    });
    if (corners.value === wasCorners && own !== wasCorners) {
      corners.value = own;
      corners.dispatchEvent(new Event('change', { bubbles: true }));
    }
  });
})();
