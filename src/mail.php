<?php
declare(strict_types=1);

/**
 * Mails: an die Betreiberin (jede Anfrage) und Eingangsbestätigung an die buchende Person.
 * Nur Text-Mails, damit sie in jedem Programm gleich aussehen.
 */

function rr_booking_summary_text(array $trip, array $date, array $b): string
{
    $L = [];
    $L[] = 'Reise:    ' . $trip['title'];
    $L[] = 'Termin:   ' . rr_weekday($date['start_date']) . ', ' . rr_date_range($date['start_date'], $date['end_date']);
    $L[] = 'Personen: ' . $b['persons'];
    $L[] = '';
    $L[] = 'Mitreisende:';
    foreach ($b['travellers'] as $i => $t) {
        $L[] = sprintf('  %d. %s %s%s', $i + 1, $t['vorname'], $t['nachname'], $t['zimmer'] !== '' ? ' – ' . $t['zimmer'] : '');
    }
    $L[] = '';
    if (!empty($b['boarding'])) {
        $L[] = 'Zustieg:  ' . $b['boarding']['ort'] . ($b['boarding']['zeit'] !== '' ? ', ' . $b['boarding']['zeit'] . ' Uhr' : '');
    }
    if ($b['extras']) {
        $L[] = 'Zusatzleistungen: ' . implode(', ', array_map(fn($e) => $e['name'], $b['extras']));
    }
    $L[] = '';
    $L[] = 'Preisaufstellung';
    $L[] = rr_price_text($b['price']);
    return implode("\n", $L);
}

function rr_contact_text(array $b): string
{
    return implode("\n", [
        'Kontakt:',
        '  E-Mail:  ' . $b['email'],
        '  Telefon: ' . $b['phone'],
        '  Adresse: ' . $b['street'] . ', ' . $b['zip'] . ' ' . $b['city'],
        '',
        'Anmerkung:',
        '  ' . (trim((string) $b['note']) !== '' ? str_replace("\n", "\n  ", trim((string) $b['note'])) : '–'),
    ]);
}

/** Mail an die Betreiberin. Platzangaben werden NACH dem Speichern ermittelt (enthalten diese Anfrage). */
function rr_mail_operator(array $trip, array $b): bool
{
    $to = rr_setting('notify_email');
    if ($to === '') {
        error_log('rostek: keine Empfängeradresse für Buchungsmails eingestellt (Backend > Einstellungen).');
        return false;
    }
    $date = rr_date_by_id($b['date_id']);
    $body = "Neue Buchungsanfrage Nr. {$b['id']} über die Website\n"
        . "==========================================\n\n"
        . rr_booking_summary_text($trip, $date, $b) . "\n\n"
        . rr_contact_text($b) . "\n\n"
        . "Platzsituation für diesen Termin (inkl. dieser Anfrage):\n"
        . "  Plätze gesamt:       {$date['seats']}\n"
        . "  bestätigt:           {$date['confirmed']}\n"
        . "  angefragt (offen):   {$date['requested']}\n"
        . "  frei:                {$date['free']}\n"
        . ($date['requested'] > $date['free'] ? "  ACHTUNG: Es sind mehr Personen angefragt als Plätze frei.\n" : '')
        . "\nDie Plätze werden erst mit der Bestätigung im Backend belegt.\n"
        . rtrim((string) rr_config('base_url'), '/') . '/admin/?p=buchung&id=' . $b['id'] . "\n";
    $subject = 'Buchungsanfrage: ' . $trip['title'] . ', ' . rr_date($date['start_date']) . ', ' . $b['persons']
        . ($b['persons'] === 1 ? ' Person' : ' Personen');
    return rr_send_mail($to, $subject, $body, $b['email']);
}

/** Eingangsbestätigung an die buchende Person (Annahme, abschaltbar in den Einstellungen). */
function rr_mail_customer(array $trip, array $b): bool
{
    if (rr_setting('send_confirmation') !== '1' || !$b['email']) {
        return false;
    }
    $date = rr_date_by_id($b['date_id']);
    $phones = rr_setting('phones');
    $body = "Sehr geehrte Damen und Herren,\n\n"
        . "vielen Dank für Ihre Buchungsanfrage! Wir haben sie erhalten und melden uns so bald wie möglich bei Ihnen.\n\n"
        . "Bitte beachten Sie: Dies ist eine Buchungsanfrage. Verbindlich wird die Buchung erst nach Bestätigung durch\n"
        . "Valentin Rostek Reisen. Bis dahin sind keine Plätze für Sie reserviert.\n\n"
        . "Ihre Angaben im Überblick\n"
        . "-------------------------\n"
        . rr_booking_summary_text($trip, $date, $b) . "\n\n"
        . "Bei Fragen erreichen Sie uns telefonisch unter $phones.\n\n"
        . "Herzliche Grüße\nIhre Familie Rostek\nValentin Rostek Reisen e.U.\n";
    return rr_send_mail($b['email'], 'Ihre Buchungsanfrage: ' . $trip['title'] . ', ' . rr_date($date['start_date']), $body,
        rr_setting('notify_email') ?: null);
}

function rr_send_mail(string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    // Header-Injection verhindern
    foreach ([$to, $replyTo] as $addr) {
        if ($addr !== null && (preg_match('/[\r\n]/', $addr) || !filter_var($addr, FILTER_VALIDATE_EMAIL))) {
            return false;
        }
    }
    $from = rr_setting('from_email') ?: rr_setting('notify_email');
    $fromName = rr_setting('from_name');
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    if ($from && filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $from . '>';
    }
    if ($replyTo) {
        $headers[] = 'Reply-To: ' . $replyTo;
    }
    $encSubject = mb_encode_mimeheader($subject, 'UTF-8');

    if (rr_config('mail_transport') === 'log') {
        $dir = (string) rr_config('mail_log_dir');
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $file = $dir . '/' . date('Ymd-His') . '-' . substr(rr_random_token(4), 0, 8) . '.eml';
        $content = "To: $to\nSubject: $subject\n" . implode("\n", $headers) . "\n\n" . $body;
        return file_put_contents($file, $content) !== false;
    }
    return mail($to, $encSubject, $body, implode("\r\n", $headers));
}
