<?php
declare(strict_types=1);

/**
 * Rechenlogik Gesamtpreis. Reine Funktion ohne Datenbank, damit sie getestet werden kann.
 * Die identische Logik steckt in public/assets/booking.js (Live-Preis). Bei Änderungen beide anpassen,
 * tests/run.php prüft die PHP-Seite, tests/pricing.test.js die JS-Seite.
 *
 * Zimmerpreis-Logik (offener Punkt 1, pro Reise umschaltbar):
 *  - 'surcharge' (Variante A): Preis p. P. = Grundpreis + Aufschlag der Zimmerart
 *  - 'per_room'  (Variante B): Preis p. P. = eigener Preis der Zimmerart (Grundpreis wird nicht verwendet)
 *  Reisen ohne Zimmerarten (Tagesfahrten): Preis p. P. = Grundpreis.
 *
 * Gesamt = Summe Personenpreise + Personen × Aufpreis Zustieg + Zusatzleistungen (p. P. × Personen bzw. pauschal × 1)
 * Alle Beträge in Cent.
 *
 * @param array $trip   Felder: price_mode, base_price, room_types[], boarding[], extras[], deposit_percent, balance_days
 * @param array $input  Felder: persons (int), rooms (Liste Zimmer-Index je Person), boarding (Index|null),
 *                      extras (Liste Indizes), start_date (Y-m-d|null)
 */
function rr_calc_price(array $trip, array $input): array
{
    $persons = max(0, (int) ($input['persons'] ?? 0));
    $rooms = array_values($input['rooms'] ?? []);
    $roomTypes = array_values($trip['room_types'] ?? []);
    $hasRooms = count($roomTypes) > 0;
    $mode = ($trip['price_mode'] ?? 'surcharge') === 'per_room' ? 'per_room' : 'surcharge';
    $base = (int) ($trip['base_price'] ?? 0);

    $lines = [];
    $total = 0;
    $missingRoom = false;

    if (!$hasRooms) {
        if ($persons > 0) {
            $lines[] = rr_line('Reisepreis', $persons, $base);
        }
    } else {
        $counts = array_fill(0, count($roomTypes), 0);
        for ($i = 0; $i < $persons; $i++) {
            $r = $rooms[$i] ?? null;
            if ($r === null || $r === '' || !isset($roomTypes[(int) $r])) {
                $missingRoom = true;
                continue;
            }
            $counts[(int) $r]++;
        }
        if ($mode === 'surcharge') {
            $assigned = array_sum($counts);
            if ($assigned > 0) {
                $lines[] = rr_line('Grundpreis', $assigned, $base);
            }
            foreach ($roomTypes as $idx => $rt) {
                $price = (int) ($rt['price'] ?? 0);
                if ($counts[$idx] > 0 && $price !== 0) {
                    $lines[] = rr_line('Aufschlag ' . $rt['name'], $counts[$idx], $price);
                }
            }
        } else {
            foreach ($roomTypes as $idx => $rt) {
                if ($counts[$idx] > 0) {
                    $lines[] = rr_line((string) $rt['name'], $counts[$idx], (int) ($rt['price'] ?? 0));
                }
            }
        }
    }

    $boardingList = array_values($trip['boarding'] ?? []);
    $bIdx = $input['boarding'] ?? null;
    if ($bIdx !== null && $bIdx !== '' && isset($boardingList[(int) $bIdx])) {
        $b = $boardingList[(int) $bIdx];
        $add = (int) ($b['aufpreis'] ?? 0);
        if ($add !== 0 && $persons > 0) {
            $lines[] = rr_line('Zustieg ' . $b['ort'], $persons, $add);
        }
    }

    $extraList = array_values($trip['extras'] ?? []);
    foreach (array_unique(array_map('intval', $input['extras'] ?? [])) as $eIdx) {
        if (!isset($extraList[$eIdx])) {
            continue;
        }
        $e = $extraList[$eIdx];
        $qty = ($e['per'] ?? 'person') === 'flat' ? 1 : $persons;
        if ($qty > 0) {
            $lines[] = rr_line((string) $e['name'], $qty, (int) ($e['price'] ?? 0), ($e['per'] ?? 'person') === 'flat');
        }
    }

    foreach ($lines as $l) {
        $total += $l['sum'];
    }

    $pct = $trip['deposit_percent'] ?? null;
    $pct = ($pct === null || $pct === '') ? null : (float) $pct;
    $deposit = null;
    $balance = null;
    $balanceDue = null;
    $invoiceOnly = false;
    if ($pct !== null && $pct >= 100) {
        $invoiceOnly = true;
    } elseif ($pct !== null && $pct > 0) {
        $deposit = (int) round($total * $pct / 100);
        $balance = $total - $deposit;
        $days = $trip['balance_days'] ?? null;
        $start = $input['start_date'] ?? null;
        if ($days !== null && $days !== '' && $start && rr_valid_date($start)) {
            $balanceDue = (new DateTimeImmutable($start))->modify('-' . (int) $days . ' days')->format('Y-m-d');
        }
    }

    return [
        'lines' => $lines,
        'total' => $total,
        'deposit_percent' => $pct,
        'deposit' => $deposit,
        'balance' => $balance,
        'balance_due' => $balanceDue,
        'invoice_only' => $invoiceOnly,
        'missing_room' => $missingRoom,
    ];
}

function rr_line(string $label, int $qty, int $unit, bool $flat = false): array
{
    return ['label' => $label, 'qty' => $qty, 'unit' => $unit, 'sum' => $qty * $unit, 'flat' => $flat];
}

/** Ab-Preis p. P. für die Übersicht: günstigste Zimmerart + günstigster Zustieg. */
function rr_from_price(array $trip): int
{
    $base = (int) $trip['base_price'];
    $rooms = $trip['room_types'] ?? [];
    if ($rooms) {
        $prices = array_map(fn($r) => (int) $r['price'], $rooms);
        $p = ($trip['price_mode'] === 'per_room') ? min($prices) : $base + min($prices);
    } else {
        $p = $base;
    }
    $boarding = $trip['boarding'] ?? [];
    if ($boarding) {
        $p += min(array_map(fn($b) => (int) $b['aufpreis'], $boarding));
    }
    return $p;
}

/** Preisaufstellung als Text (für Mails). */
function rr_price_text(array $price): string
{
    $out = [];
    foreach ($price['lines'] as $l) {
        $qty = $l['flat'] ? 'pauschal' : $l['qty'] . ' × ' . rr_money($l['unit']);
        $out[] = rr_pad($l['label'], 40) . ' ' . rr_pad($qty, 18, STR_PAD_LEFT) . ' ' . rr_pad(rr_money($l['sum']), 14, STR_PAD_LEFT);
    }
    $out[] = str_repeat('-', 74);
    $out[] = rr_pad('Gesamtpreis', 59) . ' ' . rr_pad(rr_money($price['total']), 14, STR_PAD_LEFT);
    $out[] = '';
    $out[] = rr_payment_text($price);
    return implode("\n", $out);
}

/** str_pad für UTF-8 (€, ×, Umlaute). */
function rr_pad(string $s, int $len, int $type = STR_PAD_RIGHT): string
{
    $pad = max(0, $len - mb_strlen($s));
    return $type === STR_PAD_LEFT ? str_repeat(' ', $pad) . $s : $s . str_repeat(' ', $pad);
}

function rr_payment_text(array $price): string
{
    if ($price['invoice_only']) {
        return 'Zahlbar nach Rechnung.';
    }
    if ($price['deposit'] !== null) {
        $pct = rtrim(rtrim(number_format((float) $price['deposit_percent'], 2, ',', ''), '0'), ',');
        $s = 'Anzahlung ' . $pct . ' %: ' . rr_money($price['deposit']) . ' nach Bestätigung.' . "\n"
            . 'Restzahlung: ' . rr_money($price['balance']);
        if ($price['balance_due']) {
            $s .= ' bis ' . rr_date($price['balance_due']);
        }
        return $s . '.';
    }
    return 'Zahlungsbedingungen laut Buchungsbestätigung.';
}
