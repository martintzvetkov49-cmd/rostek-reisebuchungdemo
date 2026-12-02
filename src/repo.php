<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ Reisen */

const RR_TRIP_JSON = ['itinerary', 'included', 'excluded', 'accommodation', 'room_types', 'boarding', 'extras'];

function rr_trip_hydrate(array $row): array
{
    foreach (RR_TRIP_JSON as $f) {
        $row[$f] = rr_json_decode($row[$f] ?? '[]');
    }
    $row['id'] = (int) $row['id'];
    $row['base_price'] = (int) $row['base_price'];
    $row['active'] = (int) $row['active'];
    $row['balance_days'] = $row['balance_days'] === null ? null : (int) $row['balance_days'];
    $row['deposit_percent'] = $row['deposit_percent'] === null ? null : (float) $row['deposit_percent'];
    return $row;
}

function rr_trip(int $id): ?array
{
    $st = rr_db()->prepare('SELECT * FROM trips WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $trip = rr_trip_hydrate($row);
    $trip['dates'] = rr_trip_dates($id);
    return $trip;
}

/** @return array[] alle Reisen inkl. Termine; $onlyActive = nur für Website. */
function rr_trips(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM trips' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY title COLLATE NOCASE';
    $trips = [];
    foreach (rr_db()->query($sql) as $row) {
        $t = rr_trip_hydrate($row);
        $t['dates'] = rr_trip_dates($t['id']);
        $trips[] = $t;
    }
    // Website: nach nächstem Termin sortieren
    usort($trips, function ($a, $b) {
        $na = rr_next_date($a)['start_date'] ?? '9999';
        $nb = rr_next_date($b)['start_date'] ?? '9999';
        return [$na, $a['title']] <=> [$nb, $b['title']];
    });
    return $trips;
}

/** Termine einer Reise mit Platzzahlen: confirmed, requested, free, bookable, reason. */
function rr_trip_dates(int $tripId): array
{
    $st = rr_db()->prepare(<<<SQL
SELECT d.*,
  COALESCE(SUM(CASE WHEN b.status = 'bestaetigt' THEN b.persons END), 0) AS confirmed,
  COALESCE(SUM(CASE WHEN b.status = 'neu' THEN b.persons END), 0) AS requested,
  COUNT(b.id) AS booking_count
FROM trip_dates d LEFT JOIN bookings b ON b.date_id = d.id
WHERE d.trip_id = ?
GROUP BY d.id ORDER BY d.start_date, d.id
SQL);
    $st->execute([$tripId]);
    $out = [];
    foreach ($st as $d) {
        $out[] = rr_date_enrich($d);
    }
    return $out;
}

function rr_date_enrich(array $d): array
{
    foreach (['id', 'trip_id', 'seats', 'confirmed', 'requested', 'booking_count'] as $f) {
        $d[$f] = (int) ($d[$f] ?? 0);
    }
    $d['free'] = max(0, $d['seats'] - $d['confirmed']);
    $today = rr_today();
    $deadline = $d['book_until'] ?: (new DateTimeImmutable($d['start_date']))->modify('-1 day')->format('Y-m-d');
    $d['deadline'] = $deadline;
    if ($d['start_date'] < $today) {
        $d['bookable'] = false;
        $d['reason'] = 'vorbei';
    } elseif ($deadline < $today) {
        $d['bookable'] = false;
        $d['reason'] = 'Buchungsschluss vorbei';
    } elseif ($d['free'] <= 0) {
        $d['bookable'] = false;
        $d['reason'] = 'Ausgebucht';
    } else {
        $d['bookable'] = true;
        $d['reason'] = '';
    }
    return $d;
}

function rr_date_by_id(int $dateId): ?array
{
    $st = rr_db()->prepare('SELECT trip_id FROM trip_dates WHERE id = ?');
    $st->execute([$dateId]);
    $tripId = $st->fetchColumn();
    if ($tripId === false) {
        return null;
    }
    foreach (rr_trip_dates((int) $tripId) as $d) {
        if ($d['id'] === $dateId) {
            return $d;
        }
    }
    return null;
}

/** Nächster noch nicht vergangener Termin (für Übersicht). */
function rr_next_date(array $trip): ?array
{
    foreach ($trip['dates'] as $d) {
        if ($d['bookable']) {
            return $d;
        }
    }
    foreach ($trip['dates'] as $d) {
        if ($d['start_date'] >= rr_today()) {
            return $d;
        }
    }
    return null;
}

/**
 * Reise speichern (neu oder Update). $data wie aus rr_trip_from_post().
 * Termine: vorhandene per id aktualisieren, neue anlegen, entfernte löschen (nur ohne Buchungen).
 * @return array [int $id, string[] $warnings]
 */
function rr_save_trip(?int $id, array $data): array
{
    $db = rr_db();
    $now = date('c');
    $warnings = [];
    $cols = ['title', 'category', 'destination', 'short_desc', 'description', 'image', 'price_mode', 'base_price',
        'deposit_percent', 'balance_days', 'notes', 'active'];
    $values = [];
    foreach ($cols as $c) {
        $values[$c] = $data[$c] ?? null;
    }
    foreach (RR_TRIP_JSON as $f) {
        $cols[] = $f;
        $values[$f] = rr_json($data[$f] ?? []);
    }

    $db->beginTransaction();
    try {
        if ($id) {
            $set = implode(', ', array_map(fn($c) => "$c = :$c", $cols));
            $st = $db->prepare("UPDATE trips SET $set, updated_at = :now WHERE id = :id");
            $st->execute($values + ['now' => $now, 'id' => $id]);
        } else {
            $names = implode(', ', $cols);
            $ph = implode(', ', array_map(fn($c) => ":$c", $cols));
            $st = $db->prepare("INSERT INTO trips ($names, created_at, updated_at) VALUES ($ph, :now, :now)");
            $st->execute($values + ['now' => $now]);
            $id = (int) $db->lastInsertId();
        }

        $existing = [];
        foreach (rr_trip_dates($id) as $d) {
            $existing[$d['id']] = $d;
        }
        $kept = [];
        foreach ($data['dates'] ?? [] as $d) {
            $did = (int) ($d['id'] ?? 0);
            if ($did && isset($existing[$did])) {
                if ($d['seats'] < $existing[$did]['confirmed']) {
                    $warnings[] = 'Termin ' . rr_date($d['start_date']) . ': Plätze nicht unter die bereits bestätigten '
                        . $existing[$did]['confirmed'] . ' Personen gesenkt.';
                    $d['seats'] = $existing[$did]['confirmed'];
                }
                $db->prepare('UPDATE trip_dates SET start_date = ?, end_date = ?, book_until = ?, seats = ? WHERE id = ?')
                    ->execute([$d['start_date'], $d['end_date'], $d['book_until'], $d['seats'], $did]);
                $kept[$did] = true;
            } else {
                $db->prepare('INSERT INTO trip_dates (trip_id, start_date, end_date, book_until, seats) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$id, $d['start_date'], $d['end_date'], $d['book_until'], $d['seats']]);
            }
        }
        foreach ($existing as $did => $d) {
            if (isset($kept[$did])) {
                continue;
            }
            if ($d['booking_count'] > 0) {
                $warnings[] = 'Termin ' . rr_date($d['start_date']) . ' hat Buchungen und wurde deshalb nicht gelöscht.';
                continue;
            }
            $db->prepare('DELETE FROM trip_dates WHERE id = ?')->execute([$did]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return [$id, $warnings];
}

/** Reise duplizieren inkl. Preise und Termine. Kopie ist offline, damit sie erst geprüft wird. */
function rr_duplicate_trip(int $id): ?int
{
    $t = rr_trip($id);
    if (!$t) {
        return null;
    }
    $t['title'] .= ' (Kopie)';
    $t['active'] = 0;
    $t['dates'] = array_map(fn($d) => [
        'start_date' => $d['start_date'], 'end_date' => $d['end_date'], 'book_until' => $d['book_until'], 'seats' => $d['seats'],
    ], $t['dates']);
    [$newId] = rr_save_trip(null, $t);
    return $newId;
}

function rr_delete_trip(int $id): void
{
    rr_db()->prepare('DELETE FROM trips WHERE id = ?')->execute([$id]);
}

function rr_set_trip_active(int $id, bool $active): void
{
    rr_db()->prepare('UPDATE trips SET active = ?, updated_at = ? WHERE id = ?')->execute([$active ? 1 : 0, date('c'), $id]);
}

function rr_trip_booking_count(int $id): int
{
    $st = rr_db()->prepare('SELECT COUNT(*) FROM bookings WHERE trip_id = ?');
    $st->execute([$id]);
    return (int) $st->fetchColumn();
}

/* ---------------------------------------------------------------- Buchungen */

function rr_booking_hydrate(array $b): array
{
    foreach (['travellers', 'extras', 'price'] as $f) {
        $b[$f] = rr_json_decode($b[$f]);
    }
    $b['boarding'] = rr_json_decode($b['boarding']);
    foreach (['id', 'trip_id', 'date_id', 'persons', 'total'] as $f) {
        $b[$f] = (int) $b[$f];
    }
    return $b;
}

function rr_booking(int $id): ?array
{
    $st = rr_db()->prepare('SELECT * FROM bookings WHERE id = ?');
    $st->execute([$id]);
    $b = $st->fetch();
    return $b ? rr_booking_hydrate($b) : null;
}

function rr_booking_by_token(string $token): ?array
{
    $st = rr_db()->prepare('SELECT * FROM bookings WHERE token = ?');
    $st->execute([$token]);
    $b = $st->fetch();
    return $b ? rr_booking_hydrate($b) : null;
}

/** Buchungsliste fürs Backend mit Reise- und Termindaten. */
function rr_bookings(array $filter = []): array
{
    $where = [];
    $args = [];
    if (!empty($filter['status'])) {
        $where[] = 'b.status = ?';
        $args[] = $filter['status'];
    }
    if (!empty($filter['trip_id'])) {
        $where[] = 'b.trip_id = ?';
        $args[] = (int) $filter['trip_id'];
    }
    if (!empty($filter['date_id'])) {
        $where[] = 'b.date_id = ?';
        $args[] = (int) $filter['date_id'];
    }
    $sql = 'SELECT b.*, t.title AS trip_title, d.start_date, d.end_date FROM bookings b
            JOIN trips t ON t.id = b.trip_id JOIN trip_dates d ON d.id = b.date_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . " ORDER BY CASE b.status WHEN 'neu' THEN 0 WHEN 'bestaetigt' THEN 1 ELSE 2 END, b.created_at DESC";
    $st = rr_db()->prepare($sql);
    $st->execute($args);
    return array_map('rr_booking_hydrate', $st->fetchAll());
}

/**
 * Buchungsanfrage prüfen und speichern. Plätze werden NICHT belegt (Kundenvorgabe).
 * @return array ['ok' => bool, 'errors' => [feld => text], 'booking' => array|null]
 */
function rr_create_booking(array $trip, array $in): array
{
    $errors = [];
    $date = null;
    foreach ($trip['dates'] as $d) {
        if ($d['id'] === (int) ($in['date_id'] ?? 0)) {
            $date = $d;
        }
    }
    if (!$trip['active']) {
        $errors['date_id'] = 'Diese Reise ist derzeit nicht buchbar.';
    } elseif (!$date) {
        $errors['date_id'] = 'Bitte wählen Sie einen Termin.';
    } elseif (!$date['bookable']) {
        $errors['date_id'] = 'Dieser Termin ist nicht mehr buchbar (' . $date['reason'] . ').';
    }

    $persons = (int) ($in['persons'] ?? 0);
    if ($persons < 1) {
        $errors['persons'] = 'Bitte geben Sie die Anzahl der Personen an.';
    } elseif ($date && $date['bookable'] && $persons > $date['free']) {
        $errors['persons'] = 'Für diesen Termin sind nur noch ' . $date['free'] . ' Plätze frei. Bitte wählen Sie höchstens '
            . $date['free'] . ($date['free'] === 1 ? ' Person.' : ' Personen.');
    }

    $roomTypes = $trip['room_types'];
    $travellers = [];
    $roomIdx = [];
    $tin = array_values($in['travellers'] ?? []);
    for ($i = 0; $i < max(0, min($persons, 99)); $i++) {
        $t = $tin[$i] ?? [];
        $vn = rr_str($t['vorname'] ?? '', 100);
        $nn = rr_str($t['nachname'] ?? '', 100);
        $n = $i + 1;
        if ($vn === '') {
            $errors["travellers.$i.vorname"] = "Person $n: Bitte Vornamen angeben.";
        }
        if ($nn === '') {
            $errors["travellers.$i.nachname"] = "Person $n: Bitte Nachnamen angeben.";
        }
        $room = null;
        if ($roomTypes) {
            $r = $t['zimmer'] ?? '';
            if ($r === '' || !isset($roomTypes[(int) $r])) {
                $errors["travellers.$i.zimmer"] = "Person $n: Bitte Zimmerart wählen.";
            } else {
                $room = (int) $r;
            }
        }
        $roomIdx[] = $room;
        $travellers[] = ['vorname' => $vn, 'nachname' => $nn, 'zimmer' => $room === null ? '' : $roomTypes[$room]['name']];
    }

    $boarding = null;
    $bIdx = $in['boarding'] ?? '';
    if ($trip['boarding']) {
        if ($bIdx === '' || !isset($trip['boarding'][(int) $bIdx])) {
            $errors['boarding'] = 'Bitte wählen Sie eine Zustiegsstelle.';
        } else {
            $boarding = $trip['boarding'][(int) $bIdx];
        }
    }

    $extrasIdx = array_values(array_filter(array_map('intval', (array) ($in['extras'] ?? [])), fn($i) => isset($trip['extras'][$i])));
    $extras = array_map(fn($i) => $trip['extras'][$i], $extrasIdx);

    $contact = [];
    $labels = ['email' => 'E-Mail-Adresse', 'phone' => 'Telefonnummer', 'street' => 'Straße und Hausnummer', 'zip' => 'PLZ', 'city' => 'Ort'];
    foreach ($labels as $f => $label) {
        $contact[$f] = rr_str($in[$f] ?? '', 200);
        if ($contact[$f] === '') {
            $errors[$f] = "Bitte $label angeben.";
        }
    }
    if ($contact['email'] !== '' && !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Bitte eine gültige E-Mail-Adresse angeben.';
    }
    if ($contact['phone'] !== '' && !preg_match('/^[0-9 +\/()\-.]{6,30}$/', $contact['phone'])) {
        $errors['phone'] = 'Bitte eine gültige Telefonnummer angeben.';
    }
    if ($contact['zip'] !== '' && !preg_match('/^[0-9A-Za-z \-]{3,10}$/', $contact['zip'])) {
        $errors['zip'] = 'Bitte eine gültige PLZ angeben.';
    }
    if (empty($in['consent'])) {
        $errors['consent'] = 'Bitte stimmen Sie den AGB/Reisebedingungen und der Datenschutzerklärung zu.';
    }

    if ($errors) {
        return ['ok' => false, 'errors' => $errors, 'booking' => null];
    }

    $price = rr_calc_price($trip, [
        'persons' => $persons, 'rooms' => $roomIdx, 'boarding' => $bIdx,
        'extras' => $extrasIdx, 'start_date' => $date['start_date'],
    ]);

    $token = rr_random_token();
    rr_db()->prepare('INSERT INTO bookings (trip_id, date_id, status, persons, travellers, boarding, boarding_index, extras,
        email, phone, street, zip, city, note, price, total, token, created_at)
        VALUES (?, ?, \'neu\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([
            $trip['id'], $date['id'], $persons, rr_json($travellers), rr_json($boarding ?? []),
            $boarding === null ? null : (int) $bIdx, rr_json($extras),
            $contact['email'], $contact['phone'], $contact['street'], $contact['zip'], $contact['city'],
            rr_str($in['note'] ?? '', 3000), rr_json($price), $price['total'], $token, date('c'),
        ]);
    $booking = rr_booking((int) rr_db()->lastInsertId());
    return ['ok' => true, 'errors' => [], 'booking' => $booking];
}

/**
 * Status ändern. Bestätigen nur, wenn genug Plätze frei (Transaktion gegen Doppelbestätigung).
 * @return array [bool $ok, string $message]
 */
function rr_set_booking_status(int $id, string $status): array
{
    if (!in_array($status, ['neu', 'bestaetigt', 'storniert'], true)) {
        return [false, 'Unbekannter Status.'];
    }
    $db = rr_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $b = rr_booking($id);
        if (!$b) {
            $db->exec('ROLLBACK');
            return [false, 'Buchung nicht gefunden.'];
        }
        if ($b['status'] === $status) {
            $db->exec('ROLLBACK');
            return [true, 'Status unverändert.'];
        }
        if ($status === 'bestaetigt') {
            $d = rr_date_by_id($b['date_id']);
            if ($b['persons'] > $d['free']) {
                $db->exec('ROLLBACK');
                return [false, 'Bestätigung nicht möglich: Für diesen Termin sind nur noch ' . $d['free']
                    . ' Plätze frei, die Anfrage umfasst ' . $b['persons'] . ' Personen. '
                    . 'Bitte Plätze des Termins erhöhen oder die Anfrage stornieren.'];
            }
        }
        $now = date('c');
        $db->prepare('UPDATE bookings SET status = ?,
            confirmed_at = CASE WHEN ? = \'bestaetigt\' THEN ? ELSE confirmed_at END,
            cancelled_at = CASE WHEN ? = \'storniert\' THEN ? ELSE cancelled_at END WHERE id = ?')
            ->execute([$status, $status, $now, $status, $now, $id]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    $msg = ['bestaetigt' => 'Buchung bestätigt, Plätze belegt.', 'storniert' => 'Buchung storniert.'
        . ($b['status'] === 'bestaetigt' ? ' Die Plätze sind wieder frei.' : ''), 'neu' => 'Buchung wieder auf „Neu“ gesetzt.'];
    return [true, $msg[$status]];
}

/**
 * Datensparsamkeit: personenbezogene Daten X Tage nach Reiseende entfernen.
 * Personenzahl, Status und Preis bleiben für die Statistik/Platzrechnung erhalten.
 */
function rr_anonymize_old(): int
{
    $days = (int) rr_setting('retention_days');
    if ($days <= 0) {
        return 0;
    }
    $limit = (new DateTimeImmutable('today'))->modify("-$days days")->format('Y-m-d');
    $st = rr_db()->prepare('SELECT b.id, b.persons FROM bookings b JOIN trip_dates d ON d.id = b.date_id
        WHERE b.anonymized_at IS NULL AND d.end_date < ?');
    $st->execute([$limit]);
    $n = 0;
    foreach ($st->fetchAll() as $row) {
        $anon = array_fill(0, (int) $row['persons'], ['vorname' => '–', 'nachname' => 'anonymisiert', 'zimmer' => '']);
        rr_db()->prepare('UPDATE bookings SET travellers = ?, email = NULL, phone = NULL, street = NULL, zip = NULL,
            city = NULL, note = NULL, anonymized_at = ? WHERE id = ?')->execute([rr_json($anon), date('c'), $row['id']]);
        $n++;
    }
    return $n;
}

/**
 * Teilnehmerliste eines Termins als CSV (Excel, Semikolon, UTF-8 mit BOM), sortiert nach Zustiegsstelle
 * in der Reihenfolge der Zustiegsliste, dann Nachname.
 */
function rr_participants_csv(int $dateId, bool $includeOpen): string
{
    $d = rr_date_by_id($dateId);
    $trip = rr_trip($d['trip_id']);
    $bookings = array_filter(rr_bookings(['date_id' => $dateId]),
        fn($b) => $b['status'] === 'bestaetigt' || ($includeOpen && $b['status'] === 'neu'));
    $rows = [];
    foreach ($bookings as $b) {
        foreach ($b['travellers'] as $i => $t) {
            $rows[] = [
                'sort' => $b['boarding_index'] ?? 999,
                'zeit' => $b['boarding']['zeit'] ?? '',
                'ort' => $b['boarding']['ort'] ?? '',
                'nachname' => $t['nachname'], 'vorname' => $t['vorname'], 'zimmer' => $t['zimmer'],
                'buchung' => $b['id'], 'status' => $b['status'] === 'neu' ? 'angefragt' : 'bestätigt',
                'telefon' => $i === 0 ? (string) $b['phone'] : '', 'email' => $i === 0 ? (string) $b['email'] : '',
                'anmerkung' => $i === 0 ? (string) $b['note'] : '',
            ];
        }
    }
    usort($rows, fn($a, $b) => [$a['sort'], $a['buchung'], 0] <=> [$b['sort'], $b['buchung'], 0]);
    $out = fopen('php://temp', 'r+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Reise', $trip['title'], 'Termin', rr_date_range($d['start_date'], $d['end_date'])], ';');
    fputcsv($out, [], ';');
    fputcsv($out, ['Nr.', 'Zustieg', 'Abfahrt', 'Nachname', 'Vorname', 'Zimmer', 'Buchung', 'Status', 'Telefon', 'E-Mail', 'Anmerkung'], ';');
    foreach ($rows as $i => $r) {
        fputcsv($out, [$i + 1, $r['ort'], $r['zeit'], $r['nachname'], $r['vorname'], $r['zimmer'], $r['buchung'],
            $r['status'], $r['telefon'], $r['email'], $r['anmerkung']], ';');
    }
    rewind($out);
    return stream_get_contents($out);
}
