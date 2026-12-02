<?php
declare(strict_types=1);

/**
 * Website-Modul "Reisen": Übersicht, Detailseite, Buchungsformular, Bestätigungsseite.
 *
 * Einbindung in eine beliebige Seite (z. B. später im wwwe-CMS auf der Unterseite "Reisen"):
 *
 *   require 'pfad/zu/src/bootstrap.php';
 *   require 'pfad/zu/src/frontend.php';
 *   rr_frontend_handle_post();          // VOR jeder Ausgabe (leitet nach dem Absenden weiter)
 *   ... Seitenkopf des CMS, <link rel="stylesheet" href=".../assets/rostek.css"> ...
 *   echo rr_frontend_render();
 *   <script src=".../assets/booking.js" defer></script>
 *
 * Alle Links sind relativ zur aktuellen Seite (?reise=…), daher unabhängig vom Pfad.
 */

/** Basis-URL der Seite, auf der das Modul läuft (ohne Query). */
function rr_self(array $params = []): string
{
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '';
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    return h($path . ($params ? '?' . http_build_query($params) : ''));
}

/** POST-Verarbeitung des Buchungsformulars. Bei Erfolg Weiterleitung auf die Bestätigungsseite. */
function rr_frontend_handle_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || ($_POST['rr_action'] ?? '') !== 'book') {
        return;
    }
    $GLOBALS['rr_form_errors'] = [];
    $trip = rr_trip((int) ($_POST['trip_id'] ?? 0));
    if (!$trip) {
        $GLOBALS['rr_form_errors']['_'] = 'Die Reise wurde nicht gefunden.';
        return;
    }
    // Spamschutz ohne Cookies (iframe-tauglich): Honeypot + signierter Zeitstempel
    $ts = (string) ($_POST['rr_ts'] ?? '');
    [$time, $sig] = array_pad(explode('.', $ts, 2), 2, '');
    $age = time() - (int) $time;
    if (($_POST['website'] ?? '') !== '' || !hash_equals(rr_sign($time), $sig) || $age < 3 || $age > 86400) {
        $GLOBALS['rr_form_errors']['_'] = 'Das Formular konnte nicht gesendet werden. Bitte laden Sie die Seite neu und versuchen Sie es noch einmal.';
        return;
    }

    rr_anonymize_old();
    $res = rr_create_booking($trip, $_POST);
    if (!$res['ok']) {
        $GLOBALS['rr_form_errors'] = $res['errors'];
        return;
    }
    $b = $res['booking'];
    rr_mail_operator($trip, $b);
    rr_mail_customer($trip, $b);
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '';
    rr_redirect($path . '?' . http_build_query(['danke' => $b['token']]) . '#rr-top');
}

function rr_frontend_render(): string
{
    $html = '<div class="rr" id="rr-top">';
    if (!empty($_GET['danke'])) {
        $b = rr_booking_by_token((string) $_GET['danke']);
        $html .= $b ? rr_view_thanks($b) : rr_view_notice('Diese Seite ist nicht mehr verfügbar.');
    } elseif (!empty($_GET['reise']) || !empty($_POST['trip_id'])) {
        $trip = rr_trip((int) ($_GET['reise'] ?? $_POST['trip_id']));
        if (!$trip || !$trip['active']) {
            $html .= rr_view_notice('Diese Reise ist derzeit nicht verfügbar.');
        } elseif (!empty($_GET['buchen']) || isset($GLOBALS['rr_form_errors'])) {
            $html .= rr_view_form($trip, $_POST, $GLOBALS['rr_form_errors'] ?? []);
        } else {
            $html .= rr_view_detail($trip);
        }
    } else {
        $html .= rr_view_list(rr_trips(true), (string) ($_GET['kategorie'] ?? ''));
    }
    return $html . '</div>';
}

function rr_view_notice(string $text): string
{
    return '<div class="rr-notice"><p>' . h($text) . '</p><p><a class="rr-btn rr-btn--ghost" href="' . rr_self() . '">Zur Reiseübersicht</a></p></div>';
}

function rr_image_url(string $file): string
{
    return $file === '' ? '' : rtrim((string) rr_config('upload_url'), '/') . '/' . rawurlencode($file);
}

function rr_seats_badge(array $d): string
{
    if (!$d['bookable']) {
        $cls = $d['reason'] === 'Ausgebucht' ? 'rr-badge--full' : 'rr-badge--off';
        return '<span class="rr-badge ' . $cls . '">' . h($d['reason']) . '</span>';
    }
    $cls = $d['free'] <= 5 ? 'rr-badge--few' : 'rr-badge--ok';
    $txt = $d['free'] === 1 ? 'Noch 1 Platz frei' : ($d['free'] <= 5 ? 'Nur noch ' . $d['free'] . ' Plätze frei' : $d['free'] . ' Plätze frei');
    return '<span class="rr-badge ' . $cls . '">' . h($txt) . '</span>';
}

/* --------------------------------------------------------------- Übersicht */

function rr_view_list(array $trips, string $cat): string
{
    // nur Reisen mit zukünftigen Terminen
    $trips = array_values(array_filter($trips, fn($t) => rr_next_date($t) !== null));
    $cats = array_values(array_unique(array_filter(array_map(fn($t) => $t['category'], $trips))));
    sort($cats);

    $h = '<header class="rr-hero"><p class="rr-eyebrow">Mit Herz unterwegs seit Generationen</p>'
        . '<h1 class="rr-h1">Unsere Reisen</h1>'
        . '<p class="rr-lead">Wählen Sie Ihre Reise – den Rest übernehmen wir. Sie fragen bequem online an, wir melden uns persönlich bei Ihnen.</p></header>';

    if ($cats) {
        $h .= '<nav class="rr-filter" aria-label="Kategorien"><a class="rr-chip' . ($cat === '' ? ' is-active' : '') . '" href="' . rr_self() . '">Alle Reisen</a>';
        foreach ($cats as $c) {
            $h .= '<a class="rr-chip' . ($cat === $c ? ' is-active' : '') . '" href="' . rr_self(['kategorie' => $c]) . '">' . h($c) . '</a>';
        }
        $h .= '</nav>';
    }
    if ($cat !== '') {
        $trips = array_values(array_filter($trips, fn($t) => $t['category'] === $cat));
    }
    if (!$trips) {
        return $h . '<p class="rr-empty">Derzeit sind hier keine Reisen ausgeschrieben. Rufen Sie uns gerne an: ' . h(rr_setting('phones')) . '</p>';
    }

    $h .= '<div class="rr-grid">';
    foreach ($trips as $t) {
        $next = rr_next_date($t);
        $more = count(array_filter($t['dates'], fn($d) => $d['start_date'] >= rr_today())) - 1;
        $url = rr_self(['reise' => $t['id']]);
        $img = rr_image_url($t['image']);
        $h .= '<article class="rr-card">'
            . '<a class="rr-card__media" href="' . $url . '" tabindex="-1" aria-hidden="true">'
            . ($img ? '<img src="' . h($img) . '" alt="" loading="lazy">' : '<span class="rr-card__placeholder" aria-hidden="true">✦</span>')
            . ($t['category'] ? '<span class="rr-card__cat">' . h($t['category']) . '</span>' : '')
            . '</a><div class="rr-card__body">'
            . '<h2 class="rr-card__title"><a href="' . $url . '">' . h($t['title']) . '</a></h2>'
            . '<p class="rr-card__date"><span aria-hidden="true">📅</span> ' . h(rr_weekday($next['start_date']) . ', ' . rr_date_range($next['start_date'], $next['end_date']))
            . ($more > 0 ? ' <span class="rr-muted">+ ' . $more . ($more === 1 ? ' weiterer Termin' : ' weitere Termine') . '</span>' : '') . '</p>'
            . ($t['short_desc'] ? '<p class="rr-card__text">' . h($t['short_desc']) . '</p>' : '')
            . '<div class="rr-card__foot"><p class="rr-price"><span class="rr-price__from">ab</span> ' . rr_money(rr_from_price($t)) . ' <span class="rr-price__pp">p. P.</span></p>'
            . rr_seats_badge($next) . '</div>'
            . '<a class="rr-btn rr-btn--block" href="' . $url . '">Zur Reise</a>'
            . '</div></article>';
    }
    return $h . '</div>';
}

/* ------------------------------------------------------------- Detailseite */

function rr_view_detail(array $t): string
{
    $img = rr_image_url($t['image']);
    $bookUrl = rr_self(['reise' => $t['id'], 'buchen' => 1]);
    $anyBookable = (bool) array_filter($t['dates'], fn($d) => $d['bookable']);

    $h = '<p class="rr-back"><a href="' . rr_self() . '">← Alle Reisen</a></p>';
    $h .= '<article class="rr-detail">';
    $h .= '<header class="rr-detail__head' . ($img ? ' has-img' : '') . '">'
        . ($img ? '<img class="rr-detail__img" src="' . h($img) . '" alt="">' : '')
        . '<div class="rr-detail__headtext">'
        . ($t['category'] ? '<p class="rr-eyebrow">' . h($t['category']) . '</p>' : '')
        . '<h1 class="rr-h1">' . h($t['title']) . '</h1>'
        . ($t['destination'] ? '<p class="rr-lead">' . h($t['destination']) . '</p>' : '')
        . '<p class="rr-price rr-price--lg"><span class="rr-price__from">ab</span> ' . rr_money(rr_from_price($t)) . ' <span class="rr-price__pp">pro Person</span></p>'
        . ($anyBookable ? '<a class="rr-btn rr-btn--gold" href="' . $bookUrl . '">Jetzt unverbindlich anfragen</a>' : '')
        . '</div></header>';

    $h .= '<div class="rr-detail__cols"><div class="rr-detail__main">';
    if ($t['description']) {
        $h .= '<section class="rr-sec"><h2 class="rr-h2">Ihre Reise</h2>' . rr_paragraphs($t['description']) . '</section>';
    }
    if ($t['itinerary']) {
        $h .= '<section class="rr-sec"><h2 class="rr-h2">Reiseverlauf</h2><ol class="rr-timeline">';
        foreach ($t['itinerary'] as $i => $day) {
            $h .= '<li><h3 class="rr-h3">' . h($day['title'] ?: ('Tag ' . ($i + 1))) . '</h3>' . rr_paragraphs($day['text']) . '</li>';
        }
        $h .= '</ol></section>';
    }
    if ($t['included'] || $t['excluded']) {
        $h .= '<section class="rr-sec"><h2 class="rr-h2">Leistungen</h2><div class="rr-two">';
        if ($t['included']) {
            $h .= '<div><h3 class="rr-h3">Inklusive</h3><ul class="rr-list rr-list--yes">';
            foreach ($t['included'] as $l) {
                $h .= '<li>' . h($l) . '</li>';
            }
            $h .= '</ul></div>';
        }
        if ($t['excluded']) {
            $h .= '<div><h3 class="rr-h3">Nicht inkludiert</h3><ul class="rr-list rr-list--no">';
            foreach ($t['excluded'] as $l) {
                $h .= '<li>' . h($l) . '</li>';
            }
            $h .= '</ul></div>';
        }
        $h .= '</div></section>';
    }
    if ($t['accommodation']) {
        $h .= '<section class="rr-sec"><h2 class="rr-h2">Unterkunft</h2><ul class="rr-hotels">';
        foreach ($t['accommodation'] as $a) {
            $stars = (int) ($a['sterne'] ?? 0);
            $h .= '<li><strong>' . h($a['hotel']) . '</strong>'
                . ($stars ? ' <span class="rr-stars" aria-label="' . $stars . ' Sterne">' . str_repeat('★', $stars) . '</span>' : '')
                . ($a['ort'] ? '<br><span class="rr-muted">' . h($a['ort']) . '</span>' : '') . '</li>';
        }
        $h .= '</ul></section>';
    }
    if ($t['notes']) {
        $h .= '<section class="rr-sec"><h2 class="rr-h2">Hinweise &amp; Stornobedingungen</h2>' . rr_paragraphs($t['notes']) . '</section>';
    }
    $h .= '</div><aside class="rr-detail__side">';

    // Termine
    $h .= '<section class="rr-box"><h2 class="rr-h2">Termine</h2><ul class="rr-dates">';
    foreach ($t['dates'] as $d) {
        if ($d['start_date'] < rr_today()) {
            continue;
        }
        $h .= '<li><span>' . h(rr_weekday($d['start_date']) . ', ' . rr_date_range($d['start_date'], $d['end_date'])) . '</span>' . rr_seats_badge($d)
            . ($d['bookable'] ? '<a class="rr-link" href="' . rr_self(['reise' => $t['id'], 'buchen' => 1, 'termin' => $d['id']]) . '">anfragen</a>' : '') . '</li>';
    }
    $h .= '</ul></section>';

    // Preise
    $h .= '<section class="rr-box"><h2 class="rr-h2">Preise pro Person</h2><table class="rr-ptable">';
    if (!$t['room_types']) {
        $h .= '<tr><th>Reisepreis</th><td>' . rr_money($t['base_price']) . '</td></tr>';
    } elseif ($t['price_mode'] === 'per_room') {
        foreach ($t['room_types'] as $r) {
            $h .= '<tr><th>' . h($r['name']) . '</th><td>' . rr_money((int) $r['price']) . '</td></tr>';
        }
    } else {
        $h .= '<tr><th>Grundpreis</th><td>' . rr_money($t['base_price']) . '</td></tr>';
        foreach ($t['room_types'] as $r) {
            $h .= '<tr><th>' . h($r['name']) . '</th><td>' . ((int) $r['price'] === 0 ? 'inklusive' : '+ ' . rr_money((int) $r['price'])) . '</td></tr>';
        }
    }
    foreach ($t['extras'] as $e) {
        $h .= '<tr><th>' . h($e['name']) . ' <span class="rr-muted">(optional)</span></th><td>' . rr_money((int) $e['price']) . ($e['per'] === 'flat' ? ' pauschal' : '') . '</td></tr>';
    }
    $h .= '</table>';
    $pay = rr_payment_info($t);
    if ($pay) {
        $h .= '<p class="rr-small">' . h($pay) . '</p>';
    }
    $h .= '</section>';

    // Zustieg
    if ($t['boarding']) {
        $h .= '<section class="rr-box"><h2 class="rr-h2">Zustiegsstellen</h2><ul class="rr-boarding">';
        foreach ($t['boarding'] as $b) {
            $h .= '<li><span>' . h($b['ort']) . '</span><span class="rr-muted">' . ($b['zeit'] ? h($b['zeit']) . ' Uhr' : '')
                . ((int) $b['aufpreis'] ? ' · + ' . rr_money((int) $b['aufpreis']) : '') . '</span></li>';
        }
        $h .= '</ul></section>';
    }
    if ($anyBookable) {
        $h .= '<a class="rr-btn rr-btn--gold rr-btn--block" href="' . $bookUrl . '">Jetzt unverbindlich anfragen</a>';
    }
    $h .= '<p class="rr-small rr-center">Fragen? Wir sind persönlich für Sie da:<br><strong>' . h(rr_setting('phones')) . '</strong></p>';
    $h .= '</aside></div></article>';
    return $h;
}

function rr_payment_info(array $t): string
{
    $pct = $t['deposit_percent'];
    if ($pct === null) {
        return '';
    }
    if ($pct >= 100) {
        return 'Zahlbar nach Rechnung.';
    }
    $s = 'Anzahlung ' . rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . ' % nach Bestätigung';
    if ($t['balance_days'] !== null) {
        $s .= ', Restzahlung ' . $t['balance_days'] . ' Tage vor Reisebeginn';
    }
    return $s . '.';
}

/* --------------------------------------------------------- Buchungsformular */

function rr_err(array $errors, string $key): string
{
    return isset($errors[$key]) ? '<p class="rr-error" id="err-' . h(str_replace('.', '-', $key)) . '">' . h($errors[$key]) . '</p>' : '';
}

function rr_view_form(array $t, array $v, array $errors): string
{
    $dates = array_values(array_filter($t['dates'], fn($d) => $d['start_date'] >= rr_today()));
    $bookable = array_values(array_filter($dates, fn($d) => $d['bookable']));
    $selDate = (int) ($v['date_id'] ?? ($_GET['termin'] ?? 0));
    if (!$selDate && count($bookable) === 1) {
        $selDate = $bookable[0]['id'];
    }
    $persons = max(1, (int) ($v['persons'] ?? 1));
    $travellers = array_values($v['travellers'] ?? []);

    $config = [
        'price_mode' => $t['price_mode'], 'base_price' => $t['base_price'], 'room_types' => $t['room_types'],
        'boarding' => $t['boarding'], 'extras' => $t['extras'], 'deposit_percent' => $t['deposit_percent'],
        'balance_days' => $t['balance_days'],
        'dates' => array_map(fn($d) => ['id' => $d['id'], 'start_date' => $d['start_date'], 'free' => $d['free'], 'bookable' => $d['bookable']], $dates),
    ];

    $h = '<p class="rr-back"><a href="' . rr_self(['reise' => $t['id']]) . '">← Zurück zur Reise</a></p>';
    $h .= '<header class="rr-formhead"><p class="rr-eyebrow">Buchungsanfrage</p><h1 class="rr-h1">' . h($t['title']) . '</h1>'
        . '<p class="rr-lead">Füllen Sie das Formular in Ruhe aus. Sie sehen den Reisepreis laufend unten. '
        . 'Die Anfrage ist für Sie kostenlos – verbindlich wird die Buchung erst nach unserer Bestätigung.</p></header>';

    if (!$bookable) {
        return $h . rr_view_notice('Für diese Reise ist derzeit kein Termin buchbar. Bitte rufen Sie uns an: ' . rr_setting('phones'));
    }
    if ($errors) {
        $h .= '<div class="rr-alert" role="alert" tabindex="-1" id="rr-errors"><strong>Bitte prüfen Sie Ihre Angaben:</strong><ul>';
        foreach ($errors as $e) {
            $h .= '<li>' . h($e) . '</li>';
        }
        $h .= '</ul></div>';
    }

    $ts = (string) time();
    $h .= '<form class="rr-form" method="post" action="' . rr_self(['reise' => $t['id'], 'buchen' => 1]) . '#rr-top" novalidate '
        . 'data-trip="' . h(rr_json($config)) . '">'
        . '<input type="hidden" name="rr_action" value="book"><input type="hidden" name="trip_id" value="' . $t['id'] . '">'
        . '<input type="hidden" name="rr_ts" value="' . h($ts . '.' . rr_sign($ts)) . '">'
        . '<div class="rr-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';

    // 1 Termin
    $h .= '<fieldset class="rr-step"><legend><span class="rr-step__no">1</span> Termin wählen</legend><div class="rr-options">';
    foreach ($dates as $d) {
        $dis = !$d['bookable'];
        $h .= '<label class="rr-option' . ($dis ? ' is-disabled' : '') . '"><input type="radio" name="date_id" value="' . $d['id'] . '"'
            . ($selDate === $d['id'] && !$dis ? ' checked' : '') . ($dis ? ' disabled' : '') . ' required>'
            . '<span class="rr-option__main">' . h(rr_weekday($d['start_date']) . ', ' . rr_date_range($d['start_date'], $d['end_date'])) . '</span>'
            . rr_seats_badge($d) . '</label>';
    }
    $h .= '</div>' . rr_err($errors, 'date_id') . '</fieldset>';

    // 2 Personen
    $h .= '<fieldset class="rr-step"><legend><span class="rr-step__no">2</span> Anzahl Personen</legend>'
        . '<div class="rr-stepper"><button type="button" class="rr-stepper__btn" data-step="-1" aria-label="Eine Person weniger">−</button>'
        . '<input type="number" name="persons" id="rr-persons" min="1" max="99" value="' . $persons . '" inputmode="numeric" aria-describedby="rr-persons-hint">'
        . '<button type="button" class="rr-stepper__btn" data-step="1" aria-label="Eine Person mehr">+</button></div>'
        . '<p class="rr-hint" id="rr-persons-hint" aria-live="polite"></p>' . rr_err($errors, 'persons') . '</fieldset>';

    // 3 Mitreisende
    $h .= '<fieldset class="rr-step"><legend><span class="rr-step__no">3</span> Mitreisende' . ($t['room_types'] ? ' &amp; Zimmer' : '') . '</legend>'
        . '<p class="rr-hint">Bitte geben Sie alle Reisenden an, auch sich selbst.</p><div id="rr-travellers">';
    for ($i = 0; $i < $persons; $i++) {
        $h .= rr_traveller_row($t, $i, $travellers[$i] ?? [], $errors);
    }
    $h .= '</div><template id="rr-traveller-tpl">' . rr_traveller_row($t, -1, [], []) . '</template></fieldset>';

    // 4 Zustieg
    if ($t['boarding']) {
        $selB = (string) ($v['boarding'] ?? (count($t['boarding']) === 1 ? '0' : ''));
        $h .= '<fieldset class="rr-step"><legend><span class="rr-step__no">4</span> Zustiegsstelle</legend><div class="rr-options">';
        foreach ($t['boarding'] as $i => $b) {
            $h .= '<label class="rr-option"><input type="radio" name="boarding" value="' . $i . '"' . ($selB === (string) $i ? ' checked' : '') . ' required>'
                . '<span class="rr-option__main">' . h($b['ort']) . '</span><span class="rr-muted">' . ($b['zeit'] ? h($b['zeit']) . ' Uhr' : '')
                . ((int) $b['aufpreis'] ? ' · + ' . rr_money((int) $b['aufpreis']) . ' p. P.' : '') . '</span></label>';
        }
        $h .= '</div>' . rr_err($errors, 'boarding') . '</fieldset>';
    }

    // 5 Zusatzleistungen
    $no = $t['boarding'] ? 5 : 4;
    if ($t['extras']) {
        $selE = array_map('intval', (array) ($v['extras'] ?? []));
        $h .= '<fieldset class="rr-step"><legend><span class="rr-step__no">' . $no++ . '</span> Zusatzleistungen <span class="rr-muted">(optional)</span></legend><div class="rr-options">';
        foreach ($t['extras'] as $i => $e) {
            $h .= '<label class="rr-option"><input type="checkbox" name="extras[]" value="' . $i . '"' . (in_array($i, $selE, true) ? ' checked' : '') . '>'
                . '<span class="rr-option__main">' . h($e['name']) . '</span><span class="rr-muted">' . rr_money((int) $e['price'])
                . ($e['per'] === 'flat' ? ' pauschal' : ' p. P.') . '</span></label>';
        }
        $h .= '</div></fieldset>';
    }

    // Kontakt
    $f = fn($name, $label, $type = 'text', $ac = '', $extra = '') =>
        '<div class="rr-field' . (isset($errors[$name]) ? ' has-error' : '') . '"><label for="rr-' . $name . '">' . $label . ' <span class="rr-req" aria-hidden="true">*</span></label>'
        . '<input type="' . $type . '" id="rr-' . $name . '" name="' . $name . '" value="' . h($v[$name] ?? '') . '" required'
        . ($ac ? ' autocomplete="' . $ac . '"' : '') . $extra . (isset($errors[$name]) ? ' aria-invalid="true"' : '') . '>' . rr_err($errors, $name) . '</div>';
    $h .= '<fieldset class="rr-step"><legend><span class="rr-step__no">' . $no++ . '</span> Ihre Kontaktdaten</legend><div class="rr-fields">'
        . $f('email', 'E-Mail', 'email', 'email')
        . $f('phone', 'Telefon', 'tel', 'tel')
        . '<div class="rr-span2">' . $f('street', 'Straße und Hausnummer', 'text', 'street-address') . '</div>'
        . $f('zip', 'PLZ', 'text', 'postal-code', ' inputmode="numeric"')
        . $f('city', 'Ort', 'text', 'address-level2')
        . '<div class="rr-field rr-span2"><label for="rr-note">Anmerkung <span class="rr-muted">(optional)</span></label>'
        . '<textarea id="rr-note" name="note" rows="3" placeholder="z. B. Sitzplatzwunsch, Allergien, gemeinsames Zimmer mit …">' . h($v['note'] ?? '') . '</textarea></div>'
        . '</div></fieldset>';

    // Preis + Zustimmung
    $agb = rr_setting('agb_url');
    $ds = rr_setting('privacy_url');
    $pi = rr_setting('package_info_url');
    $link = fn($url, $txt) => $url ? '<a href="' . h($url) . '" target="_blank" rel="noopener">' . $txt . '</a>' : $txt;
    $h .= '<section class="rr-summary" aria-live="polite" aria-label="Preisübersicht"><h2 class="rr-h2">Ihr Reisepreis</h2>'
        . '<div id="rr-price"><p class="rr-muted">Bitte wählen Sie Termin, Personen' . ($t['room_types'] ? ' und Zimmer' : '') . '.</p></div></section>';
    $h .= '<div class="rr-step rr-consent' . (isset($errors['consent']) ? ' has-error' : '') . '"><label class="rr-check">'
        . '<input type="checkbox" name="consent" value="1"' . (!empty($v['consent']) ? ' checked' : '') . ' required>'
        . '<span>Ich habe die ' . $link($agb, 'AGB und Reisebedingungen') . ', die ' . $link($pi, 'Pflichtinformationen für Pauschalreisen')
        . ' und die ' . $link($ds, 'Datenschutzerklärung') . ' gelesen und stimme ihnen zu. Ich bin berechtigt, die Daten meiner Mitreisenden anzugeben.'
        . ' <span class="rr-req" aria-hidden="true">*</span></span></label>' . rr_err($errors, 'consent') . '</div>';
    $h .= '<p class="rr-binding">Dies ist eine <strong>Buchungsanfrage</strong>. Sie wird verbindlich nach Bestätigung durch Valentin Rostek Reisen. '
        . 'Plätze werden erst mit unserer Bestätigung reserviert.</p>';
    $h .= '<button type="submit" class="rr-btn rr-btn--gold rr-btn--block rr-btn--lg">Buchungsanfrage absenden</button>';
    $h .= '<p class="rr-small rr-center">Felder mit * sind Pflichtfelder.</p></form>';
    return $h;
}

function rr_traveller_row(array $t, int $i, array $v, array $errors): string
{
    $idx = $i < 0 ? '__i__' : (string) $i;
    $n = $i < 0 ? '__n__' : (string) ($i + 1);
    $err = fn($k) => $i >= 0 ? rr_err($errors, "travellers.$i.$k") : '';
    $inv = fn($k) => ($i >= 0 && isset($errors["travellers.$i.$k"])) ? ' aria-invalid="true"' : '';
    $h = '<div class="rr-traveller" data-index="' . $idx . '"><p class="rr-traveller__title">Person ' . $n . '</p><div class="rr-fields' . ($t['room_types'] ? ' rr-fields--3' : '') . '">'
        . '<div class="rr-field"><label for="rr-t' . $idx . '-vn">Vorname <span class="rr-req" aria-hidden="true">*</span></label>'
        . '<input type="text" id="rr-t' . $idx . '-vn" name="travellers[' . $idx . '][vorname]" value="' . h($v['vorname'] ?? '') . '" required autocomplete="' . ($i === 0 ? 'given-name' : 'off') . '"' . $inv('vorname') . '>' . $err('vorname') . '</div>'
        . '<div class="rr-field"><label for="rr-t' . $idx . '-nn">Nachname <span class="rr-req" aria-hidden="true">*</span></label>'
        . '<input type="text" id="rr-t' . $idx . '-nn" name="travellers[' . $idx . '][nachname]" value="' . h($v['nachname'] ?? '') . '" required autocomplete="' . ($i === 0 ? 'family-name' : 'off') . '"' . $inv('nachname') . '>' . $err('nachname') . '</div>';
    if ($t['room_types']) {
        $sel = (string) ($v['zimmer'] ?? '');
        $h .= '<div class="rr-field"><label for="rr-t' . $idx . '-z">Zimmerart <span class="rr-req" aria-hidden="true">*</span></label>'
            . '<select id="rr-t' . $idx . '-z" name="travellers[' . $idx . '][zimmer]" required' . $inv('zimmer') . '><option value="">Bitte wählen</option>';
        foreach ($t['room_types'] as $ri => $r) {
            $lbl = $t['price_mode'] === 'per_room' ? rr_money((int) $r['price'])
                : ((int) $r['price'] === 0 ? 'inklusive' : '+ ' . rr_money((int) $r['price']));
            $h .= '<option value="' . $ri . '"' . ($sel === (string) $ri ? ' selected' : '') . '>' . h($r['name']) . ' (' . h($lbl) . ')</option>';
        }
        $h .= '</select>' . $err('zimmer') . '</div>';
    }
    return $h . '</div></div>';
}

/* --------------------------------------------------------- Bestätigungsseite */

function rr_view_thanks(array $b): string
{
    $trip = rr_trip($b['trip_id']);
    $date = rr_date_by_id($b['date_id']);
    $p = $b['price'];
    $h = '<section class="rr-thanks"><div class="rr-thanks__icon" aria-hidden="true">✦</div>'
        . '<h1 class="rr-h1">Herzlichen Dank für Ihre Anfrage!</h1>'
        . '<p class="rr-lead">Wir haben Ihre Buchungsanfrage erhalten und melden uns so bald wie möglich persönlich bei Ihnen.'
        . ($b['email'] && rr_setting('send_confirmation') === '1' ? ' Eine Zusammenfassung haben wir an <strong>' . h($b['email']) . '</strong> gesendet.' : '') . '</p>'
        . '<p class="rr-binding">Bitte beachten Sie: Verbindlich wird die Buchung erst nach Bestätigung durch Valentin Rostek Reisen.</p>'
        . '<div class="rr-box rr-box--left"><h2 class="rr-h2">' . h($trip['title'] ?? '') . '</h2>'
        . '<p>' . h(rr_weekday($date['start_date']) . ', ' . rr_date_range($date['start_date'], $date['end_date'])) . ' · ' . $b['persons'] . ($b['persons'] === 1 ? ' Person' : ' Personen') . '</p>'
        . '<ul class="rr-list">';
    foreach ($b['travellers'] as $tv) {
        $h .= '<li>' . h($tv['vorname'] . ' ' . $tv['nachname']) . ($tv['zimmer'] ? ' <span class="rr-muted">– ' . h($tv['zimmer']) . '</span>' : '') . '</li>';
    }
    $h .= '</ul>' . (!empty($b['boarding']) ? '<p>Zustieg: ' . h($b['boarding']['ort']) . ($b['boarding']['zeit'] ? ', ' . h($b['boarding']['zeit']) . ' Uhr' : '') . '</p>' : '')
        . rr_price_html($p) . '</div>'
        . '<p class="rr-small rr-center">Fragen? Rufen Sie uns an: <strong>' . h(rr_setting('phones')) . '</strong></p>'
        . '<p class="rr-center"><a class="rr-btn rr-btn--ghost" href="' . rr_self() . '">Weitere Reisen ansehen</a></p></section>';
    return $h;
}

function rr_price_html(array $p): string
{
    $h = '<table class="rr-ptable rr-ptable--sum">';
    foreach ($p['lines'] as $l) {
        $h .= '<tr><th>' . h($l['label']) . ' <span class="rr-muted">' . ($l['flat'] ? 'pauschal' : $l['qty'] . ' × ' . rr_money($l['unit'])) . '</span></th><td>' . rr_money($l['sum']) . '</td></tr>';
    }
    $h .= '<tr class="rr-total"><th>Gesamtpreis</th><td>' . rr_money($p['total']) . '</td></tr></table>';
    $h .= '<p class="rr-small">' . nl2br(h(rr_payment_text($p))) . '</p>';
    return $h;
}
