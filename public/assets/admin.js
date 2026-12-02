/* rostek Backend: Zeilen hinzufügen/entfernen, Rückfragen vor dem Löschen, Preismodus-Anzeige. */
(function () {
  'use strict';
  var counter = 1000;

  document.addEventListener('click', function (e) {
    var add = e.target.closest('[data-add]');
    if (add) {
      var key = add.getAttribute('data-add');
      var tpl = document.getElementById('tpl-' + key);
      var box = document.querySelector('[data-rows="' + key + '"]');
      var div = document.createElement('div');
      div.innerHTML = tpl.innerHTML.replace(/__i__/g, String(counter++));
      var row = div.firstElementChild;
      box.appendChild(row);
      var first = row.querySelector('input:not([type=hidden]), textarea, select');
      if (first) first.focus();
      syncMode();
      return;
    }
    var rm = e.target.closest('[data-remove]');
    if (rm) {
      rm.closest('.ad-row').remove();
    }
  });

  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  function syncMode() {
    var checked = document.querySelector('input[name="price_mode"]:checked');
    if (!checked) return;
    document.querySelectorAll('[data-show-mode]').forEach(function (el) {
      el.hidden = el.getAttribute('data-show-mode') !== checked.value;
    });
  }
  document.addEventListener('change', function (e) {
    if (e.target.name === 'price_mode') syncMode();
  });
  document.addEventListener('DOMContentLoaded', syncMode);
})();
