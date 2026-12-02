/* rostek – Buchungsformular: Mitreisende-Zeilen, Platzgrenze, Live-Preis.
 * Die Preislogik (calcPrice) ist eine 1:1-Kopie von rr_calc_price() in src/pricing.php.
 * Der Server rechnet beim Absenden immer selbst nach; diese Anzeige ist nur Komfort. */
(function (root) {
  'use strict';

  function line(label, qty, unit, flat) {
    return { label: label, qty: qty, unit: unit, sum: qty * unit, flat: !!flat };
  }

  function addDays(iso, days) {
    var p = iso.split('-').map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2]));
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
  }

  function calcPrice(trip, input) {
    var persons = Math.max(0, parseInt(input.persons, 10) || 0);
    var rooms = input.rooms || [];
    var roomTypes = trip.room_types || [];
    var hasRooms = roomTypes.length > 0;
    var mode = trip.price_mode === 'per_room' ? 'per_room' : 'surcharge';
    var base = parseInt(trip.base_price, 10) || 0;
    var lines = [];
    var missingRoom = false;
    var i;

    if (!hasRooms) {
      if (persons > 0) lines.push(line('Reisepreis', persons, base));
    } else {
      var counts = roomTypes.map(function () { return 0; });
      for (i = 0; i < persons; i++) {
        var r = rooms[i];
        if (r === undefined || r === null || r === '' || !roomTypes[+r]) { missingRoom = true; continue; }
        counts[+r]++;
      }
      if (mode === 'surcharge') {
        var assigned = counts.reduce(function (a, b) { return a + b; }, 0);
        if (assigned > 0) lines.push(line('Grundpreis', assigned, base));
        roomTypes.forEach(function (rt, idx) {
          var price = parseInt(rt.price, 10) || 0;
          if (counts[idx] > 0 && price !== 0) lines.push(line('Aufschlag ' + rt.name, counts[idx], price));
        });
      } else {
        roomTypes.forEach(function (rt, idx) {
          if (counts[idx] > 0) lines.push(line(String(rt.name), counts[idx], parseInt(rt.price, 10) || 0));
        });
      }
    }

    var boarding = trip.boarding || [];
    var bIdx = input.boarding;
    if (bIdx !== undefined && bIdx !== null && bIdx !== '' && boarding[+bIdx]) {
      var b = boarding[+bIdx];
      var add = parseInt(b.aufpreis, 10) || 0;
      if (add !== 0 && persons > 0) lines.push(line('Zustieg ' + b.ort, persons, add));
    }

    var extras = trip.extras || [];
    var seen = {};
    (input.extras || []).forEach(function (e) {
      e = parseInt(e, 10);
      if (seen[e] || !extras[e]) return;
      seen[e] = true;
      var flat = extras[e].per === 'flat';
      var qty = flat ? 1 : persons;
      if (qty > 0) lines.push(line(String(extras[e].name), qty, parseInt(extras[e].price, 10) || 0, flat));
    });

    var total = lines.reduce(function (a, l) { return a + l.sum; }, 0);
    var pct = trip.deposit_percent;
    pct = (pct === null || pct === undefined || pct === '') ? null : parseFloat(pct);
    var res = { lines: lines, total: total, deposit_percent: pct, deposit: null, balance: null,
      balance_due: null, invoice_only: false, missing_room: missingRoom };
    if (pct !== null && pct >= 100) {
      res.invoice_only = true;
    } else if (pct !== null && pct > 0) {
      res.deposit = Math.round(total * pct / 100);
      res.balance = total - res.deposit;
      var days = trip.balance_days;
      if (days !== null && days !== undefined && days !== '' && input.start_date) {
        res.balance_due = addDays(input.start_date, -parseInt(days, 10));
      }
    }
    return res;
  }

  function money(cents) {
    var neg = cents < 0;
    var s = (Math.abs(cents) / 100).toFixed(2).split('.');
    s[0] = s[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return (neg ? '- ' : '') + '€ ' + s[0] + ',' + s[1];
  }

  function dateDe(iso) {
    var p = iso.split('-');
    return p[2] + '.' + p[1] + '.' + p[0];
  }

  function pctDe(p) {
    return String(Math.round(p * 100) / 100).replace('.', ',');
  }

  root.RostekPricing = { calcPrice: calcPrice, money: money };
  if (typeof module !== 'undefined') module.exports = root.RostekPricing;
  if (typeof document === 'undefined') return;

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function init(form) {
    var trip = JSON.parse(form.getAttribute('data-trip'));
    var personsInput = form.querySelector('#rr-persons');
    var hint = form.querySelector('#rr-persons-hint');
    var box = form.querySelector('#rr-travellers');
    var tpl = form.querySelector('#rr-traveller-tpl');
    var priceEl = form.querySelector('#rr-price');

    function selectedDate() {
      var r = form.querySelector('input[name="date_id"]:checked');
      if (!r) return null;
      for (var i = 0; i < trip.dates.length; i++) if (String(trip.dates[i].id) === r.value) return trip.dates[i];
      return null;
    }

    function syncTravellers() {
      var n = Math.max(1, Math.min(99, parseInt(personsInput.value, 10) || 1));
      var rows = box.querySelectorAll('.rr-traveller');
      for (var i = rows.length; i < n; i++) {
        var html = tpl.innerHTML.replace(/__i__/g, i).replace(/__n__/g, i + 1);
        var div = document.createElement('div');
        div.innerHTML = html;
        box.appendChild(div.firstElementChild);
      }
      for (var j = rows.length - 1; j >= n; j--) box.removeChild(rows[j]);
    }

    function syncLimit() {
      var d = selectedDate();
      var max = d ? d.free : 99;
      personsInput.max = max;
      var n = parseInt(personsInput.value, 10) || 0;
      if (!d) {
        hint.textContent = 'Bitte zuerst einen Termin wählen.';
        hint.className = 'rr-hint';
      } else if (n > max) {
        hint.textContent = 'Für diesen Termin sind nur noch ' + max + (max === 1 ? ' Platz' : ' Plätze') +
          ' frei. Bitte wählen Sie höchstens ' + max + (max === 1 ? ' Person.' : ' Personen.');
        hint.className = 'rr-hint rr-hint--warn';
      } else {
        hint.textContent = 'Für diesen Termin können Sie bis zu ' + max + (max === 1 ? ' Person' : ' Personen') + ' anfragen.';
        hint.className = 'rr-hint';
      }
    }

    function render() {
      var d = selectedDate();
      var persons = parseInt(personsInput.value, 10) || 0;
      var rooms = [];
      box.querySelectorAll('select[name$="[zimmer]"]').forEach(function (s) { rooms.push(s.value); });
      var bSel = form.querySelector('input[name="boarding"]:checked');
      var extras = [];
      form.querySelectorAll('input[name="extras[]"]:checked').forEach(function (c) { extras.push(c.value); });
      var p = calcPrice(trip, { persons: persons, rooms: rooms, boarding: bSel ? bSel.value : null,
        extras: extras, start_date: d ? d.start_date : null });

      var h = '<table class="rr-ptable rr-ptable--sum">';
      p.lines.forEach(function (l) {
        h += '<tr><th>' + esc(l.label) + ' <span class="rr-muted">' +
          (l.flat ? 'pauschal' : l.qty + ' × ' + money(l.unit)) + '</span></th><td>' + money(l.sum) + '</td></tr>';
      });
      h += '<tr class="rr-total"><th>Gesamtpreis</th><td>' + money(p.total) + '</td></tr></table>';
      var notes = [];
      if (p.missing_room) notes.push('Bitte wählen Sie für jede Person eine Zimmerart – erst dann ist der Preis vollständig.');
      if (trip.boarding.length && !bSel) notes.push('Bitte wählen Sie noch Ihre Zustiegsstelle.');
      if (!d) notes.push('Bitte wählen Sie einen Termin.');
      if (p.invoice_only) h += '<p class="rr-small">Zahlbar nach Rechnung.</p>';
      else if (p.deposit !== null) {
        h += '<p class="rr-small">Anzahlung ' + pctDe(p.deposit_percent) + ' %: <strong>' + money(p.deposit) +
          '</strong> nach Bestätigung<br>Restzahlung: <strong>' + money(p.balance) + '</strong>' +
          (p.balance_due ? ' bis ' + dateDe(p.balance_due) : '') + '</p>';
      }
      notes.forEach(function (n) { h += '<p class="rr-hint rr-hint--warn">' + esc(n) + '</p>'; });
      priceEl.innerHTML = h;
    }

    function update() { syncTravellers(); syncLimit(); render(); }

    form.addEventListener('input', update);
    form.addEventListener('change', update);
    form.querySelectorAll('.rr-stepper__btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var d = selectedDate();
        var max = d ? d.free : 99;
        var v = (parseInt(personsInput.value, 10) || 1) + parseInt(btn.getAttribute('data-step'), 10);
        personsInput.value = Math.max(1, Math.min(max, v));
        update();
      });
    });

    form.addEventListener('submit', function (e) {
      var d = selectedDate();
      var n = parseInt(personsInput.value, 10) || 0;
      if (d && n > d.free) {
        e.preventDefault();
        personsInput.focus();
        syncLimit();
      }
    });

    update();
    var errBox = document.getElementById('rr-errors');
    if (errBox) errBox.focus();
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('form.rr-form[data-trip]').forEach(init);
  });
})(typeof window !== 'undefined' ? window : globalThis);
