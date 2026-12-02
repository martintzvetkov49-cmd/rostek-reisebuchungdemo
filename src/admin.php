<?php
declare(strict_types=1);

/* Backend der Betreiberin: Reisen pflegen, Buchungen bestätigen, Teilnehmerlisten, Einstellungen. */

const RR_STATUS = ['neu' => 'Neu', 'bestaetigt' => 'Bestätigt', 'storniert' => 'Storniert'];

function rr_flash(?string $msg = null, string $type = 'ok')
{
    if ($msg !== null) {
        $_SESSION['rr_flash'][] = [$type, $msg];
        return null;
    }
    $f = $_SESSION['rr_flash'] ?? [];
    unset($_SESSION['rr_flash']);
    return $f;
}

function rr_admin_url(array $params = []): string
{
    return '?' . http_build_query($params);
}

/* ------------------------------------------------------------ Formular -> Daten */

/** Reiseformular auslesen und prüfen. @return array [$data, $errors] */
function rr_trip_from_post(array $p, array $files, ?array $old): array
{
    $e = [];
    $money = function ($val, string $label, bool $required = true) use (&$e): ?int {
        $c = rr_parse_money($val);
        if ($c === null) {
            if ($required || trim((string) $val) !== '') {
                $e[] = "$label: bitte einen gültigen Betrag eingeben (z. B. 989,00).";
            }
            return $required ? null : 0;
        }
        if ($c < 0) {
            $e[] = "$label: Der Betrag darf nicht negativ sein.";
        }
        return $c;
    };

    $d = [
        'title' => rr_str($p['title'] ?? '', 200),
        'category' => rr_str($p['category'] ?? '', 100),
        'destination' => rr_str($p['destination'] ?? '', 200),
        'short_desc' => rr_str($p['short_desc'] ?? '', 400),
        'description' => rr_str($p['description'] ?? '', 20000),
        'notes' => rr_str($p['notes'] ?? '', 20000),
        'price_mode' => ($p['price_mode'] ?? '') === 'per_room' ? 'per_room' : 'surcharge',
        'active' => !empty($p['active']) ? 1 : 0,
        'included' => rr_lines($p['included'] ?? ''),
        'excluded' => rr_lines($p['excluded'] ?? ''),
        'image' => $old['image'] ?? '',
    ];
    if ($d['title'] === '') {
        $e[] = 'Bitte einen Titel eingeben.';
    }

    $rows = fn($key) => array_values(is_array($p[$key] ?? null) ? $p[$key] : []);

    $d['room_types'] = [];
    foreach ($rows('room_types') as $i => $r) {
        $name = rr_str($r['name'] ?? '', 100);
        if ($name === '' && trim((string) ($r['price'] ?? '')) === '') {
            continue;
        }
        if ($name === '') {
            $e[] = 'Zimmerart ' . ($i + 1) . ': bitte eine Bezeichnung eingeben.';
        }
        $d['room_types'][] = ['name' => $name, 'price' => $money($r['price'] ?? '', 'Zimmerart „' . $name . '“', $d['price_mode'] === 'per_room') ?? 0];
    }
    $needBase = $d['price_mode'] === 'surcharge' || !$d['room_types'];
    $d['base_price'] = $needBase ? ($money($p['base_price'] ?? '', 'Grundpreis') ?? 0) : (rr_parse_money($p['base_price'] ?? '') ?? 0);

    $d['extras'] = [];
    foreach ($rows('extras') as $r) {
        $name = rr_str($r['name'] ?? '', 150);
        if ($name === '') {
            continue;
        }
        $d['extras'][] = ['name' => $name, 'price' => $money($r['price'] ?? '', 'Zusatzleistung „' . $name . '“') ?? 0,
            'per' => ($r['per'] ?? '') === 'flat' ? 'flat' : 'person'];
    }

    $d['boarding'] = [];
    foreach ($rows('boarding') as $r) {
        $ort = rr_str($r['ort'] ?? '', 150);
        if ($ort === '') {
            continue;
        }
        $zeit = rr_str($r['zeit'] ?? '', 10);
        if ($zeit !== '' && !preg_match('/^\d{1,2}[:.]\d{2}$/', $zeit)) {
            $e[] = "Zustieg „{$ort}“: Abfahrtszeit bitte als HH:MM eingeben.";
        }
        $d['boarding'][] = ['ort' => $ort, 'zeit' => str_replace('.', ':', $zeit), 'aufpreis' => $money($r['aufpreis'] ?? '', "Aufpreis Zustieg „{$ort}“", false) ?? 0];
    }
    if (!$d['boarding']) {
        $e[] = 'Bitte mindestens eine Zustiegsstelle eingeben.';
    }

    $d['dates'] = [];
    foreach ($rows('dates') as $i => $r) {
        $start = (string) ($r['start_date'] ?? '');
        if ($start === '' && empty($r['seats'])) {
            continue;
        }
        $n = 'Termin ' . ($i + 1);
        $end = (string) ($r['end_date'] ?? '') ?: $start;
        $until = (string) ($r['book_until'] ?? '');
        $seats = (int) ($r['seats'] ?? 0);
        if (!rr_valid_date($start)) {
            $e[] = "$n: bitte ein gültiges Datum „von“ eingeben.";
        } elseif (!rr_valid_date($end) || $end < $start) {
            $e[] = "$n: Das Datum „bis“ darf nicht vor „von“ liegen.";
        }
        if ($until !== '' && (!rr_valid_date($until) || $until > $start)) {
            $e[] = "$n: „Buchbar bis“ muss ein Datum vor oder am Reisebeginn sein.";
        }
        if ($seats < 1) {
            $e[] = "$n: Die Plätze müssen größer als 0 sein.";
        }
        $d['dates'][] = ['id' => (int) ($r['id'] ?? 0), 'start_date' => $start, 'end_date' => $end, 'book_until' => $until ?: null, 'seats' => $seats];
    }
    if (!$d['dates']) {
        $e[] = 'Bitte mindestens einen Termin eingeben.';
    }

    $pct = trim(str_replace(',', '.', (string) ($p['deposit_percent'] ?? '')));
    $d['deposit_percent'] = null;
    if ($pct !== '') {
        if (!is_numeric($pct) || $pct < 0 || $pct > 100) {
            $e[] = 'Anzahlung: bitte einen Prozentwert zwischen 0 und 100 eingeben.';
        } else {
            $d['deposit_percent'] = (float) $pct;
        }
    }
    $days = trim((string) ($p['balance_days'] ?? ''));
    $d['balance_days'] = null;
    if ($days !== '') {
        if (!ctype_digit($days)) {
            $e[] = 'Restzahlung: bitte die Anzahl Tage als ganze Zahl eingeben.';
        } else {
            $d['balance_days'] = (int) $days;
        }
    }

    $d['itinerary'] = [];
    foreach ($rows('itinerary') as $r) {
        $t = rr_str($r['title'] ?? '', 200);
        $x = rr_str($r['text'] ?? '', 5000);
        if ($t !== '' || $x !== '') {
            $d['itinerary'][] = ['title' => $t, 'text' => $x];
        }
    }
    $d['accommodation'] = [];
    foreach ($rows('accommodation') as $r) {
        $hotel = rr_str($r['hotel'] ?? '', 200);
        if ($hotel !== '') {
            $d['accommodation'][] = ['hotel' => $hotel, 'ort' => rr_str($r['ort'] ?? '', 200), 'sterne' => max(0, min(5, (int) ($r['sterne'] ?? 0)))];
        }
    }

    // Bild
    if (!empty($p['image_remove'])) {
        $d['image'] = '';
    }
    $f = $files['image'] ?? null;
    if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 6 * 1024 * 1024) {
            $e[] = 'Bild: Upload fehlgeschlagen oder größer als 6 MB.';
        } else {
            $info = @getimagesize($f['tmp_name']);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
            if (!$ext) {
                $e[] = 'Bild: bitte eine JPG-, PNG- oder WebP-Datei hochladen.';
            } elseif (!$e) {
                $dir = (string) rr_config('upload_dir');
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                $name = date('Ymd') . '-' . rr_random_token(6) . '.' . $ext;
                if (move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
                    $d['image'] = $name;
                } else {
                    $e[] = 'Bild konnte nicht gespeichert werden.';
                }
            }
        }
    }
    return [$d, $e];
}

/* ------------------------------------------------------------------ Layout */

function rr_admin_layout(string $title, string $content, string $active = ''): string
{
    $new = (int) rr_db()->query("SELECT COUNT(*) FROM bookings WHERE status = 'neu'")->fetchColumn();
    $nav = '';
    if (rr_is_logged_in()) {
        $items = ['reisen' => 'Reisen', 'buchungen' => 'Buchungen' . ($new ? ' <span class="ad-count">' . $new . '</span>' : ''),
            'termine' => 'Termine &amp; Plätze', 'einstellungen' => 'Einstellungen'];
        foreach ($items as $k => $label) {
            $nav .= '<a href="' . rr_admin_url(['p' => $k]) . '"' . ($active === $k ? ' class="is-active" aria-current="page"' : '') . '>' . $label . '</a>';
        }
        $nav .= '<a href="../" target="_blank" rel="noopener">Website ↗</a>'
            . '<form method="post" action="' . rr_admin_url(['p' => 'logout']) . '" class="ad-inline">' . rr_csrf_field() . '<button class="ad-linkbtn">Abmelden</button></form>';
    }
    $flash = '';
    foreach (rr_flash() as [$type, $msg]) {
        $flash .= '<div class="ad-flash ad-flash--' . h($type) . '" role="status">' . h($msg) . '</div>';
    }
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' – Backend Rostek Reisen</title>'
        . '<link rel="stylesheet" href="../assets/admin.css"></head><body>'
        . '<header class="ad-top"><a class="ad-brand" href="' . rr_admin_url() . '">✦ Rostek Reisen <span>Backend</span></a>'
        . ($nav ? '<nav class="ad-nav">' . $nav . '</nav>' : '') . '</header>'
        . '<main class="ad-main">' . $flash . $content . '</main>'
        . '<script src="../assets/admin.js" defer></script></body></html>';
}

/* ------------------------------------------------------------- Login/Setup */

function rr_view_setup(string $error = ''): string
{
    return '<section class="ad-card ad-narrow"><h1>Erstes Einrichten</h1><p>Bitte legen Sie das Passwort für das Backend fest (mindestens 10 Zeichen).</p>'
        . ($error ? '<p class="ad-err">' . h($error) . '</p>' : '')
        . '<form method="post">' . rr_csrf_field() . '<input type="hidden" name="action" value="setup">'
        . '<label>Passwort<input type="password" name="password" minlength="10" required autocomplete="new-password"></label>'
        . '<label>Passwort wiederholen<input type="password" name="password2" minlength="10" required autocomplete="new-password"></label>'
        . '<button class="ad-btn">Passwort speichern</button></form></section>';
}

function rr_view_login(string $error = ''): string
{
    return '<section class="ad-card ad-narrow"><h1>Anmelden</h1>'
        . ($error ? '<p class="ad-err">' . h($error) . '</p>' : '')
        . '<form method="post">' . rr_csrf_field() . '<input type="hidden" name="action" value="login">'
        . '<label>Passwort<input type="password" name="password" required autofocus autocomplete="current-password"></label>'
        . '<button class="ad-btn">Anmelden</button></form></section>';
}

/* ------------------------------------------------------------------ Reisen */

function rr_view_trips(): string
{
    $trips = rr_trips(false);
    $h = '<div class="ad-head"><h1>Reisen</h1><a class="ad-btn" href="' . rr_admin_url(['p' => 'reise']) . '">+ Neue Reise</a></div>';
    if (!$trips) {
        return $h . '<p class="ad-card">Noch keine Reisen angelegt.</p>';
    }
    $h .= '<div class="ad-tablewrap"><table class="ad-table"><thead><tr><th>Reise</th><th>Nächster Termin</th><th>Termine</th><th>Status</th><th>Aktionen</th></tr></thead><tbody>';
    foreach ($trips as $t) {
        $next = rr_next_date($t);
        $count = rr_trip_booking_count($t['id']);
        $h .= '<tr><td data-label="Reise"><a href="' . rr_admin_url(['p' => 'reise', 'id' => $t['id']]) . '"><strong>' . h($t['title']) . '</strong></a>'
            . ($t['category'] ? '<br><span class="ad-muted">' . h($t['category']) . '</span>' : '') . '</td>'
            . '<td data-label="Nächster Termin">' . ($next ? h(rr_date_range($next['start_date'], $next['end_date'])) . '<br><span class="ad-muted">'
                . $next['confirmed'] . ' best. / ' . $next['requested'] . ' angefr. / ' . $next['free'] . ' frei</span>' : '<span class="ad-muted">kein künftiger Termin</span>') . '</td>'
            . '<td data-label="Termine">' . count($t['dates']) . '</td>'
            . '<td data-label="Status">' . ($t['active'] ? '<span class="ad-pill ad-pill--ok">online</span>' : '<span class="ad-pill">offline</span>') . '</td>'
            . '<td data-label="Aktionen" class="ad-actions">'
            . '<a class="ad-btn ad-btn--sm" href="' . rr_admin_url(['p' => 'reise', 'id' => $t['id']]) . '">Bearbeiten</a>'
            . rr_post_button('toggle', $t['id'], $t['active'] ? 'Offline stellen' : 'Online stellen')
            . rr_post_button('duplicate', $t['id'], 'Duplizieren')
            . rr_post_button('delete', $t['id'], 'Löschen', 'ad-btn--danger',
                'Reise „' . $t['title'] . '“ wirklich löschen?' . ($count ? " Dabei werden auch $count Buchung(en) gelöscht!" : ''))
            . ($t['active'] ? '<a class="ad-btn ad-btn--sm ad-btn--ghost" href="../?reise=' . $t['id'] . '" target="_blank" rel="noopener">Ansehen</a>' : '')
            . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
}

function rr_post_button(string $action, int $id, string $label, string $cls = 'ad-btn--ghost', string $confirm = ''): string
{
    return '<form method="post" class="ad-inline"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . rr_csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button class="ad-btn ad-btn--sm ' . $cls . '">' . h($label) . '</button></form>';
}

/** Bearbeitungsformular. $t = gespeicherte Reise oder Formulardaten nach Fehler. */
function rr_view_trip_form(?array $t, array $errors = []): string
{
    $isNew = empty($t['id']);
    $t = $t ?? [];
    $t += ['title' => '', 'category' => '', 'destination' => '', 'short_desc' => '', 'description' => '', 'notes' => '',
        'price_mode' => 'surcharge', 'base_price' => null, 'room_types' => [], 'extras' => [], 'boarding' => [],
        'dates' => [], 'deposit_percent' => 20, 'balance_days' => 20, 'itinerary' => [], 'included' => [], 'excluded' => [],
        'accommodation' => [], 'image' => '', 'active' => 1];
    $stats = [];
    if (!$isNew) {
        foreach (rr_trip_dates((int) $t['id']) as $d) {
            $stats[$d['id']] = $d;
        }
    }
    $cats = array_unique(array_merge(rr_lines(rr_setting('categories')),
        array_filter(array_map(fn($x) => $x['category'], rr_trips(false)))));

    $h = '<div class="ad-head"><h1>' . ($isNew ? 'Neue Reise' : 'Reise bearbeiten') . '</h1><a href="' . rr_admin_url(['p' => 'reisen']) . '">← Zur Liste</a></div>';
    if ($errors) {
        $h .= '<div class="ad-flash ad-flash--err" role="alert"><strong>Bitte korrigieren:</strong><ul>';
        foreach ($errors as $e) {
            $h .= '<li>' . h($e) . '</li>';
        }
        $h .= '</ul></div>';
    }
    $h .= '<form method="post" enctype="multipart/form-data" class="ad-form">' . rr_csrf_field()
        . '<input type="hidden" name="action" value="save_trip"><input type="hidden" name="id" value="' . (int) ($t['id'] ?? 0) . '">';

    // Grunddaten
    $h .= '<section class="ad-card"><h2>Grunddaten</h2><div class="ad-grid">'
        . '<label class="ad-span2">Titel *<input name="title" required value="' . h($t['title']) . '"></label>'
        . '<label>Kategorie<input name="category" list="cats" value="' . h($t['category']) . '"></label><datalist id="cats">';
    foreach ($cats as $c) {
        $h .= '<option value="' . h($c) . '">';
    }
    $h .= '</datalist><label>Reiseziel<input name="destination" value="' . h($t['destination']) . '"></label>'
        . '<label class="ad-span2">Kurzbeschreibung <span class="ad-muted">(für die Übersicht, 1–2 Sätze)</span><textarea name="short_desc" rows="2">' . h($t['short_desc']) . '</textarea></label>'
        . '<label class="ad-span2">Beschreibung <span class="ad-muted">(Leerzeile = neuer Absatz)</span><textarea name="description" rows="7">' . h($t['description']) . '</textarea></label>'
        . '<div class="ad-span2"><span class="ad-label">Bild</span>'
        . ($t['image'] ? '<img class="ad-thumb" src="../' . h(rr_image_url($t['image'])) . '" alt=""><label class="ad-check"><input type="checkbox" name="image_remove" value="1"> Bild entfernen</label>' : '')
        . '<input type="file" name="image" accept="image/jpeg,image/png,image/webp"><span class="ad-muted">JPG, PNG oder WebP, max. 6 MB, am besten Querformat.</span></div>'
        . '<label class="ad-check ad-span2 ad-online"><input type="checkbox" name="active" value="1"' . ($t['active'] ? ' checked' : '') . '> <strong>Online</strong> – Reise ist auf der Website sichtbar und buchbar</label>'
        . '</div></section>';

    // Termine
    $h .= '<section class="ad-card"><h2>Termine &amp; Plätze *</h2><p class="ad-muted">Plätze werden erst belegt, wenn Sie eine Buchung bestätigen. „Buchbar bis“ leer = bis zum Vortag.</p>'
        . '<div class="ad-rows" data-rows="dates">';
    $dates = $t['dates'] ?: [[]];
    foreach ($dates as $i => $d) {
        $h .= rr_row_date((string) $i, $d, $stats[(int) ($d['id'] ?? 0)] ?? null);
    }
    $h .= '</div><template id="tpl-dates">' . rr_row_date('__i__', [], null) . '</template>'
        . '<button type="button" class="ad-btn ad-btn--ghost ad-btn--sm" data-add="dates">+ Termin</button></section>';

    // Preise
    $base = $t['base_price'] === null ? '' : rr_money_input((int) $t['base_price']);
    $h .= '<section class="ad-card"><h2>Preise (pro Person, Endpreise in €)</h2>'
        . '<fieldset class="ad-mode"><legend>Wie geben Sie die Zimmerpreise ein?</legend>'
        . '<label class="ad-check"><input type="radio" name="price_mode" value="surcharge"' . ($t['price_mode'] !== 'per_room' ? ' checked' : '') . '> '
        . '<span><strong>Grundpreis + Aufschlag</strong> <span class="ad-muted">z. B. Grundpreis 989,00 · Doppelzimmer 0,00 · Einzelzimmer 288,00</span></span></label>'
        . '<label class="ad-check"><input type="radio" name="price_mode" value="per_room"' . ($t['price_mode'] === 'per_room' ? ' checked' : '') . '> '
        . '<span><strong>Eigener Preis je Zimmerart</strong> <span class="ad-muted">z. B. Doppelzimmer 989,00 · Einzelzimmer 1.277,00</span></span></label>'
        . '</fieldset>'
        . '<div class="ad-grid"><label data-show-mode="surcharge">Grundpreis p. P. *<input name="base_price" inputmode="decimal" value="' . h($base) . '" placeholder="0,00"></label></div>'
        . '<h3>Zimmerarten <span class="ad-muted">(leer lassen bei Tagesfahrten)</span></h3><div class="ad-rows" data-rows="room_types">';
    foreach ($t['room_types'] ?: [] as $i => $r) {
        $h .= rr_row_room((string) $i, $r);
    }
    $h .= '</div><template id="tpl-room_types">' . rr_row_room('__i__', []) . '</template>'
        . '<button type="button" class="ad-btn ad-btn--ghost ad-btn--sm" data-add="room_types">+ Zimmerart</button>'
        . '<h3>Zusatzleistungen <span class="ad-muted">(optional, z. B. Reiserücktrittsversicherung, Eintritt)</span></h3><div class="ad-rows" data-rows="extras">';
    foreach ($t['extras'] as $i => $x) {
        $h .= rr_row_extra((string) $i, $x);
    }
    $h .= '</div><template id="tpl-extras">' . rr_row_extra('__i__', []) . '</template>'
        . '<button type="button" class="ad-btn ad-btn--ghost ad-btn--sm" data-add="extras">+ Zusatzleistung</button></section>';

    // Zustieg
    $h .= '<section class="ad-card"><h2>Zustiegsstellen *</h2><p class="ad-muted">Reihenfolge = Reihenfolge auf der Teilnehmerliste.</p><div class="ad-rows" data-rows="boarding">';
    foreach ($t['boarding'] ?: [[]] as $i => $b) {
        $h .= rr_row_boarding((string) $i, $b);
    }
    $h .= '</div><template id="tpl-boarding">' . rr_row_boarding('__i__', []) . '</template>'
        . '<button type="button" class="ad-btn ad-btn--ghost ad-btn--sm" data-add="boarding">+ Zustiegsstelle</button></section>';

    // Zahlung
    $pct = $t['deposit_percent'] === null ? '' : rtrim(rtrim(number_format((float) $t['deposit_percent'], 2, ',', ''), '0'), ',');
    $h .= '<section class="ad-card"><h2>Zahlungsbedingungen</h2><div class="ad-grid">'
        . '<label>Anzahlung in %<input name="deposit_percent" inputmode="decimal" value="' . h($pct) . '"><span class="ad-muted">100 = „zahlbar nach Rechnung“, leer = keine Angabe</span></label>'
        . '<label>Restzahlung Tage vor Reisebeginn<input name="balance_days" inputmode="numeric" value="' . h((string) ($t['balance_days'] ?? '')) . '"></label>'
        . '</div></section>';

    // Inhalte
    $h .= '<section class="ad-card"><h2>Reiseverlauf</h2><div class="ad-rows" data-rows="itinerary">';
    foreach ($t['itinerary'] as $i => $it) {
        $h .= rr_row_itin((string) $i, $it);
    }
    $h .= '</div><template id="tpl-itinerary">' . rr_row_itin('__i__', []) . '</template>'
        . '<button type="button" class="ad-btn ad-btn--ghost ad-btn--sm" data-add="itinerary">+ Tag</button></section>';
    $h .= '<section class="ad-card"><h2>Leistungen</h2><div class="ad-grid">'
        . '<label>Inklusive <span class="ad-muted">(eine Leistung pro Zeile)</span><textarea name="included" rows="7">' . h(implode("\n", $t['included'])) . '</textarea></label>'
        . '<label>Nicht inkludiert <span class="ad-muted">(eine pro Zeile)</span><textarea name="excluded" rows="7">' . h(implode("\n", $t['excluded'])) . '</textarea></label>'
        . '</div></section>';
    $h .= '<section class="ad-card"><h2>Unterkunft <span class="ad-muted">(leer bei Tagesfahrten)</span></h2><div class="ad-rows" data-rows="accommodation">';
    foreach ($t['accommodation'] as $i => $a) {
        $h .= rr_row_hotel((string) $i, $a);
    }
    $h .= '</div><template id="tpl-accommodation">' . rr_row_hotel('__i__', []) . '</template>'
        . '<button type="button" class="ad-btn ad-btn--ghost ad-btn--sm" data-add="accommodation">+ Hotel</button></section>';
    $h .= '<section class="ad-card"><h2>Hinweise &amp; Stornobedingungen</h2><textarea name="notes" rows="6">' . h($t['notes']) . '</textarea></section>';

    $h .= '<div class="ad-savebar"><button class="ad-btn ad-btn--lg">Speichern' . ($t['active'] ? ' &amp; veröffentlichen' : '') . '</button>'
        . '<span class="ad-muted">Änderungen sind nach dem Speichern sofort auf der Website sichtbar.</span></div></form>';
    return $h;
}

function rr_rm(): string
{
    return '<button type="button" class="ad-rm" data-remove aria-label="Zeile entfernen" title="Entfernen">✕</button>';
}

function rr_row_date(string $i, array $d, ?array $s): string
{
    $info = $s ? '<div class="ad-rowinfo">' . $s['confirmed'] . ' bestätigt · ' . $s['requested'] . ' angefragt · <strong>' . $s['free'] . ' frei</strong>'
        . ($s['requested'] > $s['free'] ? ' <span class="ad-pill ad-pill--warn">mehr angefragt als frei</span>' : '') . '</div>' : '';
    return '<div class="ad-row ad-row--5"><input type="hidden" name="dates[' . $i . '][id]" value="' . (int) ($d['id'] ?? 0) . '">'
        . '<label>von<input type="date" name="dates[' . $i . '][start_date]" value="' . h($d['start_date'] ?? '') . '"></label>'
        . '<label>bis<input type="date" name="dates[' . $i . '][end_date]" value="' . h($d['end_date'] ?? '') . '"></label>'
        . '<label>buchbar bis<input type="date" name="dates[' . $i . '][book_until]" value="' . h($d['book_until'] ?? '') . '"></label>'
        . '<label>Plätze<input type="number" min="1" name="dates[' . $i . '][seats]" value="' . h((string) ($d['seats'] ?? '')) . '"></label>'
        . (($s['booking_count'] ?? 0) > 0 ? '<span class="ad-rm-placeholder" title="Termin hat Buchungen">🔒</span>' : rr_rm()) . $info . '</div>';
}

function rr_row_room(string $i, array $r): string
{
    return '<div class="ad-row ad-row--3"><label>Zimmerart<input name="room_types[' . $i . '][name]" value="' . h($r['name'] ?? '') . '" placeholder="z. B. Doppelzimmer"></label>'
        . '<label><span data-show-mode="surcharge">Aufschlag p. P.</span><span data-show-mode="per_room">Preis p. P.</span><input name="room_types[' . $i . '][price]" inputmode="decimal" value="'
        . h(isset($r['price']) ? rr_money_input((int) $r['price']) : '') . '" placeholder="0,00"></label>' . rr_rm() . '</div>';
}

function rr_row_extra(string $i, array $x): string
{
    $per = $x['per'] ?? 'person';
    return '<div class="ad-row ad-row--4"><label>Bezeichnung<input name="extras[' . $i . '][name]" value="' . h($x['name'] ?? '') . '"></label>'
        . '<label>Preis<input name="extras[' . $i . '][price]" inputmode="decimal" value="' . h(isset($x['price']) ? rr_money_input((int) $x['price']) : '') . '" placeholder="0,00"></label>'
        . '<label>Berechnung<select name="extras[' . $i . '][per]"><option value="person"' . ($per === 'person' ? ' selected' : '') . '>pro Person</option>'
        . '<option value="flat"' . ($per === 'flat' ? ' selected' : '') . '>pauschal je Buchung</option></select></label>' . rr_rm() . '</div>';
}

function rr_row_boarding(string $i, array $b): string
{
    return '<div class="ad-row ad-row--4"><label>Ort<input name="boarding[' . $i . '][ort]" value="' . h($b['ort'] ?? '') . '" placeholder="z. B. Wiener Neustadt, Hauptbahnhof"></label>'
        . '<label>Abfahrt<input type="time" name="boarding[' . $i . '][zeit]" value="' . h($b['zeit'] ?? '') . '"></label>'
        . '<label>Aufpreis p. P.<input name="boarding[' . $i . '][aufpreis]" inputmode="decimal" value="' . h(!empty($b['aufpreis']) ? rr_money_input((int) $b['aufpreis']) : '') . '" placeholder="0,00"></label>'
        . rr_rm() . '</div>';
}

function rr_row_itin(string $i, array $it): string
{
    return '<div class="ad-row ad-row--itin"><label>Tag / Titel<input name="itinerary[' . $i . '][title]" value="' . h($it['title'] ?? '') . '" placeholder="z. B. 1. Tag: Anreise nach Innsbruck"></label>'
        . '<label>Text<textarea name="itinerary[' . $i . '][text]" rows="3">' . h($it['text'] ?? '') . '</textarea></label>' . rr_rm() . '</div>';
}

function rr_row_hotel(string $i, array $a): string
{
    $s = (int) ($a['sterne'] ?? 0);
    $opts = '';
    for ($n = 0; $n <= 5; $n++) {
        $opts .= '<option value="' . $n . '"' . ($s === $n ? ' selected' : '') . '>' . ($n ? str_repeat('★', $n) : '–') . '</option>';
    }
    return '<div class="ad-row ad-row--4"><label>Hotel<input name="accommodation[' . $i . '][hotel]" value="' . h($a['hotel'] ?? '') . '"></label>'
        . '<label>Ort<input name="accommodation[' . $i . '][ort]" value="' . h($a['ort'] ?? '') . '"></label>'
        . '<label>Sterne<select name="accommodation[' . $i . '][sterne]">' . $opts . '</select></label>' . rr_rm() . '</div>';
}

/* --------------------------------------------------------------- Buchungen */

function rr_status_pill(string $s): string
{
    $cls = ['neu' => 'ad-pill--new', 'bestaetigt' => 'ad-pill--ok', 'storniert' => 'ad-pill--off'][$s] ?? '';
    return '<span class="ad-pill ' . $cls . '">' . h(RR_STATUS[$s] ?? $s) . '</span>';
}

function rr_view_bookings(array $q): string
{
    $status = isset(RR_STATUS[$q['status'] ?? '']) ? $q['status'] : '';
    $tripId = (int) ($q['trip_id'] ?? 0);
    $dateId = (int) ($q['date_id'] ?? 0);
    $list = rr_bookings(['status' => $status, 'trip_id' => $tripId, 'date_id' => $dateId]);
    $h = '<div class="ad-head"><h1>Buchungen</h1></div><form class="ad-filter" method="get"><input type="hidden" name="p" value="buchungen">'
        . '<label>Status<select name="status" onchange="this.form.submit()"><option value="">alle</option>';
    foreach (RR_STATUS as $k => $l) {
        $h .= '<option value="' . $k . '"' . ($status === $k ? ' selected' : '') . '>' . $l . '</option>';
    }
    $h .= '</select></label><label>Reise<select name="trip_id" onchange="this.form.submit()"><option value="">alle</option>';
    foreach (rr_trips(false) as $t) {
        $h .= '<option value="' . $t['id'] . '"' . ($tripId === $t['id'] ? ' selected' : '') . '>' . h($t['title']) . '</option>';
    }
    $h .= '</select></label>' . ($dateId ? '<input type="hidden" name="date_id" value="' . $dateId . '"><a href="' . rr_admin_url(['p' => 'buchungen']) . '">Terminfilter aufheben</a>' : '')
        . '<noscript><button class="ad-btn ad-btn--sm">Filtern</button></noscript></form>';
    if (!$list) {
        return $h . '<p class="ad-card">Keine Buchungen gefunden.</p>';
    }
    $h .= '<div class="ad-tablewrap"><table class="ad-table"><thead><tr><th>Nr.</th><th>Eingang</th><th>Reise / Termin</th><th>Kontakt</th><th>Pers.</th><th>Gesamt</th><th>Status</th></tr></thead><tbody>';
    foreach ($list as $b) {
        $first = $b['travellers'][0] ?? ['vorname' => '', 'nachname' => ''];
        $url = rr_admin_url(['p' => 'buchung', 'id' => $b['id']]);
        $h .= '<tr><td data-label="Nr."><a href="' . $url . '">#' . $b['id'] . '</a></td>'
            . '<td data-label="Eingang">' . h(date('d.m.Y H:i', strtotime($b['created_at']))) . '</td>'
            . '<td data-label="Reise"><a href="' . $url . '"><strong>' . h($b['trip_title']) . '</strong></a><br><span class="ad-muted">' . h(rr_date_range($b['start_date'], $b['end_date'])) . '</span></td>'
            . '<td data-label="Kontakt">' . h($first['vorname'] . ' ' . $first['nachname']) . '<br><span class="ad-muted">' . h((string) $b['phone']) . '</span></td>'
            . '<td data-label="Personen">' . $b['persons'] . '</td><td data-label="Gesamt">' . rr_money($b['total']) . '</td>'
            . '<td data-label="Status">' . rr_status_pill($b['status']) . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
}

function rr_view_booking(int $id): string
{
    $b = rr_booking($id);
    if (!$b) {
        return '<p class="ad-card">Buchung nicht gefunden.</p>';
    }
    $trip = rr_trip($b['trip_id']);
    $d = rr_date_by_id($b['date_id']);
    $h = '<div class="ad-head"><h1>Buchung #' . $b['id'] . ' ' . rr_status_pill($b['status']) . '</h1><a href="' . rr_admin_url(['p' => 'buchungen']) . '">← Alle Buchungen</a></div>';

    // Aktionen
    $h .= '<section class="ad-card ad-statusbox"><div><strong>' . h($trip['title']) . '</strong><br>' . h(rr_weekday($d['start_date']) . ', ' . rr_date_range($d['start_date'], $d['end_date']))
        . '<br><span class="ad-muted">Termin: ' . $d['seats'] . ' Plätze · ' . $d['confirmed'] . ' bestätigt · ' . $d['requested'] . ' angefragt · <strong>' . $d['free'] . ' frei</strong></span></div><div class="ad-actions">';
    if ($b['status'] === 'neu') {
        if ($b['persons'] > $d['free']) {
            $h .= '<p class="ad-err">Bestätigen nicht möglich: nur ' . $d['free'] . ' Plätze frei, Anfrage über ' . $b['persons'] . ' Personen. '
                . 'Erhöhen Sie die Plätze des Termins oder stornieren Sie die Anfrage.</p>';
        } else {
            $h .= rr_status_button($b['id'], 'bestaetigt', 'Bestätigen (' . $b['persons'] . ' Plätze belegen)', 'ad-btn--ok');
        }
        $h .= rr_status_button($b['id'], 'storniert', 'Stornieren / Ablehnen', 'ad-btn--danger', 'Anfrage wirklich stornieren?');
    } elseif ($b['status'] === 'bestaetigt') {
        $h .= rr_status_button($b['id'], 'storniert', 'Stornieren (Plätze freigeben)', 'ad-btn--danger', 'Bestätigte Buchung wirklich stornieren? Die Plätze werden wieder frei.');
    } else {
        $h .= rr_status_button($b['id'], 'neu', 'Wieder auf „Neu“ setzen', 'ad-btn--ghost');
    }
    $h .= '</div></section>';
    if ($b['status'] === 'bestaetigt' || $b['status'] === 'neu') {
        $h .= '<p class="ad-muted">Hinweis: Die Bestätigung an die Kundin bzw. den Kunden versenden Sie wie gewohnt selbst (Mail/Telefon). Das Tool verschickt beim Bestätigen keine Mail.</p>';
    }

    $h .= '<div class="ad-grid ad-grid--top"><section class="ad-card"><h2>Mitreisende</h2><ol>';
    foreach ($b['travellers'] as $t) {
        $h .= '<li>' . h($t['vorname'] . ' ' . $t['nachname']) . ($t['zimmer'] ? ' <span class="ad-muted">– ' . h($t['zimmer']) . '</span>' : '') . '</li>';
    }
    $h .= '</ol>' . (!empty($b['boarding']) ? '<p><strong>Zustieg:</strong> ' . h($b['boarding']['ort']) . ($b['boarding']['zeit'] ? ', ' . h($b['boarding']['zeit']) . ' Uhr' : '') . '</p>' : '')
        . ($b['extras'] ? '<p><strong>Zusatzleistungen:</strong> ' . h(implode(', ', array_map(fn($e) => $e['name'], $b['extras']))) . '</p>' : '')
        . '</section><section class="ad-card"><h2>Kontakt</h2>';
    if ($b['anonymized_at']) {
        $h .= '<p class="ad-muted">Personenbezogene Daten wurden am ' . h(date('d.m.Y', strtotime($b['anonymized_at']))) . ' gelöscht (Speicherdauer).</p>';
    } else {
        $h .= '<p><a href="mailto:' . h($b['email']) . '">' . h($b['email']) . '</a><br><a href="tel:' . h(preg_replace('/[^0-9+]/', '', (string) $b['phone'])) . '">' . h($b['phone']) . '</a><br>'
            . h($b['street']) . '<br>' . h($b['zip'] . ' ' . $b['city']) . '</p>'
            . ($b['note'] ? '<p><strong>Anmerkung:</strong><br>' . nl2br(h($b['note'])) . '</p>' : '');
    }
    $h .= '</section></div><section class="ad-card"><h2>Preisaufstellung <span class="ad-muted">(Stand bei Anfrage)</span></h2>' . rr_price_html_admin($b['price']) . '</section>'
        . '<p class="ad-muted">Eingegangen am ' . h(date('d.m.Y, H:i', strtotime($b['created_at']))) . ' Uhr'
        . ($b['confirmed_at'] ? ' · bestätigt am ' . h(date('d.m.Y, H:i', strtotime($b['confirmed_at']))) : '')
        . ($b['cancelled_at'] ? ' · storniert am ' . h(date('d.m.Y, H:i', strtotime($b['cancelled_at']))) : '') . '</p>';
    return $h;
}

function rr_price_html_admin(array $p): string
{
    $h = '<table class="ad-ptable">';
    foreach ($p['lines'] ?? [] as $l) {
        $h .= '<tr><th>' . h($l['label']) . '</th><td>' . ($l['flat'] ? 'pauschal' : $l['qty'] . ' × ' . rr_money($l['unit'])) . '</td><td>' . rr_money($l['sum']) . '</td></tr>';
    }
    $h .= '<tr class="ad-total"><th colspan="2">Gesamtpreis</th><td>' . rr_money((int) ($p['total'] ?? 0)) . '</td></tr></table>';
    return $h . '<p>' . nl2br(h(rr_payment_text($p))) . '</p>';
}

function rr_status_button(int $id, string $status, string $label, string $cls, string $confirm = ''): string
{
    return '<form method="post" class="ad-inline"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . rr_csrf_field()
        . '<input type="hidden" name="action" value="status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="' . $status . '">'
        . '<button class="ad-btn ' . $cls . '">' . h($label) . '</button></form>';
}

/* ----------------------------------------------------------------- Termine */

function rr_view_dates(bool $showPast): string
{
    $h = '<div class="ad-head"><h1>Termine &amp; Plätze</h1>'
        . '<a href="' . rr_admin_url(['p' => 'termine', 'vergangene' => $showPast ? null : 1]) . '">' . ($showPast ? 'Nur künftige Termine' : 'Auch vergangene Termine zeigen') . '</a></div>'
        . '<p class="ad-muted">Offene Anfragen belegen keine Plätze. Erst mit „Bestätigen“ wird ein Platz vergeben.</p>'
        . '<div class="ad-tablewrap"><table class="ad-table"><thead><tr><th>Termin</th><th>Reise</th><th>Plätze</th><th>bestätigt</th><th>angefragt</th><th>frei</th><th>Teilnehmerliste</th></tr></thead><tbody>';
    $rows = [];
    foreach (rr_trips(false) as $t) {
        foreach ($t['dates'] as $d) {
            if (!$showPast && $d['end_date'] < rr_today()) {
                continue;
            }
            $rows[] = [$d, $t];
        }
    }
    usort($rows, fn($a, $b) => $a[0]['start_date'] <=> $b[0]['start_date']);
    if (!$rows) {
        return $h . '<tr><td colspan="7">Keine Termine.</td></tr></tbody></table></div>';
    }
    foreach ($rows as [$d, $t]) {
        $h .= '<tr><td data-label="Termin"><strong>' . h(rr_date_range($d['start_date'], $d['end_date'])) . '</strong>'
            . (!$d['bookable'] ? '<br><span class="ad-muted">' . h($d['reason']) . '</span>' : '') . '</td>'
            . '<td data-label="Reise">' . h($t['title']) . (!$t['active'] ? ' <span class="ad-pill">offline</span>' : '') . '</td>'
            . '<td data-label="Plätze">' . $d['seats'] . '</td><td data-label="bestätigt">' . $d['confirmed'] . '</td>'
            . '<td data-label="angefragt">' . ($d['requested'] ? '<a href="' . rr_admin_url(['p' => 'buchungen', 'date_id' => $d['id'], 'status' => 'neu']) . '">' . $d['requested'] . '</a>' : '0')
            . ($d['requested'] > $d['free'] ? ' <span class="ad-pill ad-pill--warn">mehr als frei</span>' : '') . '</td>'
            . '<td data-label="frei"><strong>' . $d['free'] . '</strong>' . ($d['free'] === 0 ? ' <span class="ad-pill ad-pill--off">ausgebucht</span>' : '') . '</td>'
            . '<td data-label="Liste" class="ad-actions"><a class="ad-btn ad-btn--sm ad-btn--ghost" href="' . rr_admin_url(['p' => 'export', 'date_id' => $d['id']]) . '">Excel (bestätigt)</a>'
            . '<a class="ad-btn ad-btn--sm ad-btn--ghost" href="' . rr_admin_url(['p' => 'export', 'date_id' => $d['id'], 'alle' => 1]) . '">inkl. Anfragen</a>'
            . '<a class="ad-btn ad-btn--sm ad-btn--ghost" href="' . rr_admin_url(['p' => 'buchungen', 'date_id' => $d['id']]) . '">Buchungen</a></td></tr>';
    }
    return $h . '</tbody></table></div>';
}

/* ----------------------------------------------------------- Einstellungen */

function rr_view_settings(): string
{
    $s = rr_settings();
    $f = fn($k, $label, $type = 'text', $hint = '') => '<label>' . $label . '<input type="' . $type . '" name="' . $k . '" value="' . h($s[$k]) . '">'
        . ($hint ? '<span class="ad-muted">' . $hint . '</span>' : '') . '</label>';
    return '<div class="ad-head"><h1>Einstellungen</h1></div>'
        . '<form method="post" class="ad-card">' . rr_csrf_field() . '<input type="hidden" name="action" value="settings"><h2>E-Mails</h2><div class="ad-grid">'
        . $f('notify_email', 'Empfänger für Buchungsanfragen *', 'email', 'An diese Adresse geht jede neue Anfrage.')
        . $f('from_email', 'Absenderadresse', 'email', 'Muss beim Hosting erlaubt sein; leer = Empfängeradresse.')
        . $f('from_name', 'Absendername')
        . $f('phones', 'Telefonnummern für Texte und Mails')
        . '<label class="ad-check ad-span2"><input type="checkbox" name="send_confirmation" value="1"' . ($s['send_confirmation'] === '1' ? ' checked' : '') . '> Eingangsbestätigung an die buchende Person senden</label>'
        . '</div><h2>Rechtliche Seiten (Links im Formular)</h2><div class="ad-grid">'
        . $f('agb_url', 'AGB / Reisebedingungen (URL)', 'url')
        . $f('privacy_url', 'Datenschutzerklärung (URL)', 'url')
        . $f('package_info_url', 'Pflichtinformationen Pauschalreise (URL)', 'url')
        . '</div><h2>Datenschutz</h2><div class="ad-grid">'
        . $f('retention_days', 'Personendaten löschen … Tage nach Reiseende', 'number', 'Namen, Kontaktdaten und Anmerkungen werden danach automatisch entfernt. 0 = nie (nicht empfohlen).')
        . '</div><h2>Kategorien-Vorschläge</h2><label>Eine Kategorie pro Zeile<textarea name="categories" rows="4">' . h($s['categories']) . '</textarea></label>'
        . '<p><button class="ad-btn">Einstellungen speichern</button></p></form>'
        . '<form method="post" class="ad-card">' . rr_csrf_field() . '<input type="hidden" name="action" value="password"><h2>Passwort ändern</h2><div class="ad-grid">'
        . '<label>Aktuelles Passwort<input type="password" name="current" required autocomplete="current-password"></label><span></span>'
        . '<label>Neues Passwort (mind. 10 Zeichen)<input type="password" name="password" minlength="10" required autocomplete="new-password"></label>'
        . '<label>Neues Passwort wiederholen<input type="password" name="password2" minlength="10" required autocomplete="new-password"></label>'
        . '</div><p><button class="ad-btn">Passwort ändern</button></p></form>';
}
