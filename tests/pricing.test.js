// Prüft, dass der Live-Preis im Browser dieselben Werte liefert wie PHP. Aufruf: node tests/pricing.test.js
const { calcPrice, money } = require('../public/assets/booking.js');
let fail = 0;
function check(name, exp, act) {
  if (exp === act) console.log('  ✓ ' + name);
  else { fail++; console.log('  ✗ ' + name + '\n      erwartet: ' + exp + '\n      erhalten: ' + act); }
}
const A = { price_mode: 'surcharge', base_price: 98900,
  room_types: [{ name: 'Doppelzimmer', price: 0 }, { name: 'Einzelzimmer', price: 28800 }],
  boarding: [{ ort: 'Wiener Neustadt', zeit: '06:00', aufpreis: 0 }], extras: [], deposit_percent: 20, balance_days: 20 };
const B = Object.assign({}, A, { price_mode: 'per_room',
  room_types: [{ name: 'Doppelzimmer', price: 98900 }, { name: 'Einzelzimmer', price: 127700 }] });

for (const [v, t] of [['A', A], ['B', B]]) {
  let p = calcPrice(t, { persons: 2, rooms: ['0', '0'], boarding: '0', extras: [], start_date: '2026-11-15' });
  check(v + ' 2×DZ Gesamt', '€ 1.978,00', money(p.total));
  check(v + ' 2×DZ Anzahlung', '€ 395,60', money(p.deposit));
  check(v + ' 2×DZ Rest', '€ 1.582,40', money(p.balance));
  check(v + ' 2×DZ fällig', '2026-10-26', p.balance_due);
  p = calcPrice(t, { persons: 2, rooms: ['0', '1'], boarding: '0', extras: [], start_date: '2026-11-15' });
  check(v + ' DZ+EZ Gesamt', '€ 2.266,00', money(p.total));
  check(v + ' DZ+EZ Anzahlung', '€ 453,20', money(p.deposit));
  check(v + ' DZ+EZ Rest', '€ 1.812,80', money(p.balance));
}
const S = { price_mode: 'surcharge', base_price: 4500, room_types: [], boarding: [{ ort: 'Pitten', zeit: '', aufpreis: 0 }],
  extras: [], deposit_percent: 100, balance_days: null };
const p = calcPrice(S, { persons: 3, rooms: [], boarding: '0', extras: [], start_date: '2026-11-29' });
check('Seebenstein 3 P. Gesamt', '€ 135,00', money(p.total));
check('Seebenstein nach Rechnung', true, p.invoice_only);
const X = Object.assign({}, A, { boarding: A.boarding.concat([{ ort: 'Wien', zeit: '05:30', aufpreis: 1000 }]),
  extras: [{ name: 'Versicherung', price: 3500, per: 'person' }, { name: 'Sitzplatz vorne', price: 2000, per: 'flat' }] });
check('Zustieg + Extras', '€ 2.376,00', money(calcPrice(X, { persons: 2, rooms: ['0', '1'], boarding: '1', extras: ['0', '1'] }).total));
console.log(fail ? fail + ' JS-Tests FEHLGESCHLAGEN' : 'Alle JS-Tests bestanden.');
process.exit(fail ? 1 : 0);
