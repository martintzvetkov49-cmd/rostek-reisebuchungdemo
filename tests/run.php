<?php
declare(strict_types=1);

/**
 * Testfälle aus dem Auftrag (Rechenlogik + Platzlogik). Aufruf: php tests/run.php
 * Läuft gegen eine Datenbank im Arbeitsspeicher, die echte Daten bleiben unberührt.
 */
putenv('RR_DB_PATH=:memory:');
require dirname(__DIR__) . '/src/bootstrap.php';

$fail = 0;
$count = 0;
function check(string $name, $expected, $actual): void
{
    global $fail, $count;
    $count++;
    if ($expected === $actual) {
        echo "  ✓ $name\n";
    } else {
        $fail++;
        echo "  ✗ $name\n      erwartet: " . var_export($expected, true) . "\n      erhalten: " . var_export($actual, true) . "\n";
    }
}

/* ---------------------------------------------------------------- Preise */
echo "Rechenlogik – Innsbruck mit Christkindlmarkt\n";
$innsbruckA = [
    'price_mode' => 'surcharge', 'base_price' => 98900,
    'room_types' => [['name' => 'Doppelzimmer', 'price' => 0], ['name' => 'Einzelzimmer', 'price' => 28800]],
    'boarding' => [['ort' => 'Wiener Neustadt', 'zeit' => '06:00', 'aufpreis' => 0]],
    'extras' => [], 'deposit_percent' => 20.0, 'balance_days' => 20,
];
$innsbruckB = $innsbruckA;
$innsbruckB['price_mode'] = 'per_room';
$innsbruckB['room_types'] = [['name' => 'Doppelzimmer', 'price' => 98900], ['name' => 'Einzelzimmer', 'price' => 127700]];

foreach (['A (Aufschlag)' => $innsbruckA, 'B (Preis je Zimmer)' => $innsbruckB] as $variant => $trip) {
    $p = rr_calc_price($trip, ['persons' => 2, 'rooms' => [0, 0], 'boarding' => 0, 'extras' => [], 'start_date' => '2026-11-15']);
    check("Variante $variant: 2 × DZ Gesamt", '€ 1.978,00', rr_money($p['total']));
    check("Variante $variant: 2 × DZ Anzahlung", '€ 395,60', rr_money($p['deposit']));
    check("Variante $variant: 2 × DZ Rest", '€ 1.582,40', rr_money($p['balance']));
    check("Variante $variant: 2 × DZ Rest fällig", '26.10.2026', rr_date($p['balance_due']));

    $p = rr_calc_price($trip, ['persons' => 2, 'rooms' => [0, 1], 'boarding' => 0, 'extras' => [], 'start_date' => '2026-11-15']);
    check("Variante $variant: DZ + EZ Gesamt", '€ 2.266,00', rr_money($p['total']));
    check("Variante $variant: DZ + EZ Anzahlung", '€ 453,20', rr_money($p['deposit']));
    check("Variante $variant: DZ + EZ Rest", '€ 1.812,80', rr_money($p['balance']));
    check("Variante $variant: DZ + EZ Rest fällig", '26.10.2026', rr_date($p['balance_due']));
}

echo "Rechenlogik – Tagesfahrt Adventmeile Seebenstein\n";
$seebenstein = ['price_mode' => 'surcharge', 'base_price' => 4500, 'room_types' => [],
    'boarding' => [['ort' => 'Pitten', 'zeit' => '13:00', 'aufpreis' => 0]], 'extras' => [],
    'deposit_percent' => 100.0, 'balance_days' => null];
$p = rr_calc_price($seebenstein, ['persons' => 3, 'rooms' => [], 'boarding' => 0, 'extras' => [], 'start_date' => '2026-11-29']);
check('3 Personen Gesamt', '€ 135,00', rr_money($p['total']));
check('3 Personen zahlbar nach Rechnung', true, $p['invoice_only']);
check('Zahlungstext', 'Zahlbar nach Rechnung.', rr_payment_text($p));

echo "Rechenlogik – Zustieg mit Aufpreis und Zusatzleistungen (Annahme)\n";
$x = $innsbruckA;
$x['boarding'][] = ['ort' => 'Wien', 'zeit' => '05:30', 'aufpreis' => 1000];
$x['extras'] = [['name' => 'Versicherung', 'price' => 3500, 'per' => 'person'], ['name' => 'Sitzplatz vorne', 'price' => 2000, 'per' => 'flat']];
$p = rr_calc_price($x, ['persons' => 2, 'rooms' => [0, 1], 'boarding' => 1, 'extras' => [0, 1], 'start_date' => '2026-11-15']);
// 2266 + 2×10 + 2×35 + 20 = 2376
check('DZ + EZ, Zustieg +10, Versicherung p. P., Sitzplatz pauschal', '€ 2.376,00', rr_money($p['total']));
check('fehlende Zimmerwahl wird erkannt', true,
    rr_calc_price($innsbruckA, ['persons' => 2, 'rooms' => [0], 'boarding' => 0, 'extras' => []])['missing_room']);
check('Geldeingabe "1.277,00"', 127700, rr_parse_money('1.277,00'));
check('Geldeingabe "989"', 98900, rr_parse_money('989'));
check('Geldeingabe "€ 45,5"', 4550, rr_parse_money('€ 45,5'));
check('Format de-AT', '€ 1.277,00', rr_money(127700));

/* ------------------------------------------------------------ Platzlogik */
echo "Platzlogik (Plätze erst bei Bestätigung belegt)\n";
$future = (new DateTimeImmutable('today'))->modify('+60 days')->format('Y-m-d');
$base = $innsbruckA + ['title' => 'Testreise', 'active' => 1, 'category' => '', 'destination' => '', 'short_desc' => '',
    'description' => '', 'notes' => '', 'image' => '', 'itinerary' => [], 'included' => [], 'excluded' => [], 'accommodation' => []];

function book(array $trip, int $persons): array
{
    $travellers = [];
    for ($i = 0; $i < $persons; $i++) {
        $travellers[] = ['vorname' => 'Vor' . $i, 'nachname' => 'Nach' . $i, 'zimmer' => '0'];
    }
    return rr_create_booking(rr_trip($trip['id']), [
        'date_id' => rr_trip($trip['id'])['dates'][0]['id'], 'persons' => $persons, 'travellers' => $travellers,
        'boarding' => '0', 'email' => 'test@example.com', 'phone' => '0660 1234567', 'street' => 'Hauptplatz 1',
        'zip' => '2620', 'city' => 'Neunkirchen', 'consent' => '1',
    ]);
}
function dateOf(int $tripId): array
{
    return rr_trip($tripId)['dates'][0];
}

[$tid] = rr_save_trip(null, $base + ['dates' => [['start_date' => $future, 'end_date' => $future, 'book_until' => null, 'seats' => 47]]]);
$trip = rr_trip($tid);
$r = book($trip, 3);
check('Anfrage 3 Personen gespeichert', true, $r['ok']);
$d = dateOf($tid);
check('47 Plätze, 3 angefragt → weiterhin 47 frei', 47, $d['free']);
check('Backend zeigt 3 angefragt', 3, $d['requested']);
[$ok] = rr_set_booking_status($r['booking']['id'], 'bestaetigt');
check('Bestätigung möglich', true, $ok);
check('nach Bestätigung 44 frei', 44, dateOf($tid)['free']);
rr_set_booking_status($r['booking']['id'], 'storniert');
check('nach Storno der bestätigten Buchung 47 frei', 47, dateOf($tid)['free']);

[$tid2] = rr_save_trip(null, $base + ['dates' => [['start_date' => $future, 'end_date' => $future, 'book_until' => null, 'seats' => 2]]]);
$r = book(rr_trip($tid2), 3);
check('2 frei, Anfrage für 3 Personen → abgelehnt', false, $r['ok']);
check('Hinweis auf höchstens 2 Personen', true, str_contains($r['errors']['persons'] ?? '', 'höchstens 2 Personen'));

$a = book(rr_trip($tid2), 2);
$b = book(rr_trip($tid2), 2);
check('zwei offene Anfragen zu je 2 Personen möglich', true, $a['ok'] && $b['ok']);
check('angefragt 4 bei 2 Plätzen', 4, dateOf($tid2)['requested']);
[$ok] = rr_set_booking_status($a['booking']['id'], 'bestaetigt');
check('erste bestätigt', true, $ok);
$d = dateOf($tid2);
check('0 frei', 0, $d['free']);
check('Termin „Ausgebucht“', 'Ausgebucht', $d['reason']);
check('Termin nicht buchbar', false, $d['bookable']);
[$ok, $msg] = rr_set_booking_status($b['booking']['id'], 'bestaetigt');
check('zweite Anfrage kann nicht bestätigt werden', false, $ok);
check('Hinweis an Betreiberin', true, str_contains($msg, 'nicht möglich'));
$r = book(rr_trip($tid2), 1);
check('Website: ausgebuchter Termin nicht wählbar', true, isset($r['errors']['date_id']));

echo "Pflichtfelder\n";
$r = rr_create_booking(rr_trip($tid), ['date_id' => dateOf($tid)['id'], 'persons' => 1, 'travellers' => [[]]]);
check('leeres Formular abgelehnt', false, $r['ok']);
foreach (['travellers.0.vorname', 'travellers.0.nachname', 'travellers.0.zimmer', 'boarding', 'email', 'phone', 'street', 'zip', 'city', 'consent'] as $f) {
    check("Fehlermeldung für $f", true, isset($r['errors'][$f]));
}

echo "Duplizieren & Termine mit Buchungen\n";
$copy = rr_duplicate_trip($tid);
$c = rr_trip($copy);
check('Kopie offline', 0, $c['active']);
check('Kopie hat Preise', $trip['room_types'], $c['room_types']);
check('Kopie hat Termine', 1, count($c['dates']));
$t2 = rr_trip($tid2);
[, $warn] = rr_save_trip($tid2, array_merge($t2, ['dates' => []]));
check('Termin mit Buchungen wird nicht gelöscht', 1, count(rr_trip($tid2)['dates']));
$t2 = rr_trip($tid2);
$t2['dates'][0]['seats'] = 1;
[, $warn] = rr_save_trip($tid2, $t2);
check('Plätze nicht unter bestätigte Personen senkbar', 2, rr_trip($tid2)['dates'][0]['seats']);

echo "\n" . ($fail ? "$fail von $count Tests FEHLGESCHLAGEN\n" : "Alle $count Tests bestanden.\n");
exit($fail ? 1 : 0);
