<?php
declare(strict_types=1);

/**
 * Legt zwei Beispielreisen an (nach dem Vorbild der aktuellen Busreisebox-Seite, Termine ins Jahr 2027 verschoben).
 * Aufruf: php scripts/demo-daten.php [passwort]
 * Nur für Demo/Entwicklung – NICHT auf dem Live-System ausführen.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

if (rr_trips()) {
    exit("Es sind bereits Reisen vorhanden – Demo-Daten werden nicht angelegt.\n");
}
$common = ['destination' => '', 'image' => '', 'excluded' => [], 'accommodation' => [], 'itinerary' => [], 'extras' => [], 'notes' => ''];

rr_save_trip(null, array_merge($common, [
    'title' => 'Innsbruck mit Christkindlmarkt',
    'category' => 'Adventreisen',
    'destination' => 'Innsbruck, Tirol',
    'short_desc' => 'Vier stimmungsvolle Tage in der Alpenhauptstadt – Christkindlmärkte, Goldenes Dachl und Tiroler Gemütlichkeit.',
    'description' => "Wenn in der Innsbrucker Altstadt die Lichter angehen und der Duft von Glühwein und Lebkuchen durch die Gassen zieht, beginnt die schönste Zeit des Jahres.\n\nGemeinsam bummeln wir über die Christkindlmärkte, genießen den Blick auf die verschneiten Berge und lassen uns von der Adventstimmung verzaubern.",
    'itinerary' => [
        ['title' => '1. Tag: Anreise', 'text' => 'Fahrt über Salzburg nach Innsbruck, Zimmerbezug, Abendessen im Hotel.'],
        ['title' => '2. Tag: Altstadt & Christkindlmarkt', 'text' => 'Stadtführung mit Goldenem Dachl, Nachmittag zur freien Verfügung am Christkindlmarkt.'],
        ['title' => '3. Tag: Ausflug Hall in Tirol', 'text' => 'Besuch des Adventmarkts in Hall, am Abend Weihnachtskonzert (optional).'],
        ['title' => '4. Tag: Heimreise', 'text' => 'Nach dem Frühstück Heimreise mit Mittagspause unterwegs.'],
    ],
    'included' => ['Fahrt im modernen Reisebus', '3 × Nächtigung mit Frühstücksbuffet', '3 × Abendessen', 'Stadtführung Innsbruck', 'Reiseleitung durch Familie Rostek'],
    'excluded' => ['Eintritte, sofern nicht angeführt', 'Getränke zu den Mahlzeiten'],
    'accommodation' => [['hotel' => 'Hotel Beispielhof', 'ort' => 'Innsbruck', 'sterne' => 4]],
    'price_mode' => 'surcharge', 'base_price' => 98900,
    'room_types' => [['name' => 'Doppelzimmer', 'price' => 0], ['name' => 'Einzelzimmer', 'price' => 28800]],
    'extras' => [['name' => 'Reiserücktrittsversicherung', 'price' => 4500, 'per' => 'person']],
    'boarding' => [['ort' => 'Neunkirchen, Busbahnhof', 'zeit' => '06:00', 'aufpreis' => 0], ['ort' => 'Wiener Neustadt, Hauptbahnhof', 'zeit' => '06:20', 'aufpreis' => 0]],
    'dates' => [
        ['start_date' => '2027-11-14', 'end_date' => '2027-11-17', 'book_until' => '2027-10-15', 'seats' => 47],
        ['start_date' => '2027-12-05', 'end_date' => '2027-12-08', 'book_until' => null, 'seats' => 2],
    ],
    'deposit_percent' => 20.0, 'balance_days' => 20,
    'notes' => "Stornobedingungen laut Allgemeinen Reisebedingungen.\n\nPLATZHALTER – Wortlaut kommt von der Kundin.",
    'active' => 1,
]));

rr_save_trip(null, array_merge($common, [
    'title' => 'Adventmeile Seebenstein',
    'category' => 'Tagesfahrten',
    'destination' => 'Seebenstein, Bucklige Welt',
    'short_desc' => 'Romantischer Adventnachmittag im Schlosspark – Kunsthandwerk, Punsch und Kerzenschein.',
    'description' => 'Ein gemütlicher Nachmittag zwischen Lichterketten, Kunsthandwerk und regionalen Schmankerln.',
    'included' => ['Fahrt im Reisebus'],
    'price_mode' => 'surcharge', 'base_price' => 4500, 'room_types' => [],
    'boarding' => [['ort' => 'Pitten, Hauptplatz', 'zeit' => '13:00', 'aufpreis' => 0], ['ort' => 'Wien, Oper', 'zeit' => '12:15', 'aufpreis' => 800]],
    'dates' => [['start_date' => '2027-11-28', 'end_date' => '2027-11-28', 'book_until' => null, 'seats' => 50]],
    'deposit_percent' => 100.0, 'balance_days' => null,
    'active' => 1,
]));

rr_set_setting('notify_email', 'buchung@example.com');
if (!empty($argv[1])) {
    rr_set_setting('admin_password_hash', password_hash($argv[1], PASSWORD_DEFAULT));
}
echo "Demo-Daten angelegt.\n";
