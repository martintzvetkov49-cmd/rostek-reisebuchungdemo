<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require dirname(__DIR__, 2) . '/src/auth.php';
require dirname(__DIR__, 2) . '/src/frontend.php';
require dirname(__DIR__, 2) . '/src/admin.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
rr_session_start();

$page = (string) ($_GET['p'] ?? 'reisen');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$action = (string) ($_POST['action'] ?? '');

// Erstes Einrichten: Passwort festlegen
if (rr_setting('admin_password_hash') === '') {
    $err = '';
    if ($isPost && $action === 'setup' && rr_csrf_check()) {
        $pw = (string) ($_POST['password'] ?? '');
        if (mb_strlen($pw) < 10) {
            $err = 'Das Passwort muss mindestens 10 Zeichen haben.';
        } elseif ($pw !== ($_POST['password2'] ?? '')) {
            $err = 'Die Passwörter stimmen nicht überein.';
        } else {
            rr_set_setting('admin_password_hash', password_hash($pw, PASSWORD_DEFAULT));
            rr_login($pw);
            rr_flash('Passwort gespeichert. Bitte tragen Sie jetzt die Empfängeradresse für Buchungsmails ein.');
            rr_redirect(rr_admin_url(['p' => 'einstellungen']));
        }
    }
    echo rr_admin_layout('Einrichten', rr_view_setup($err));
    exit;
}

if (!rr_is_logged_in()) {
    $err = '';
    if ($isPost && $action === 'login') {
        if (!rr_csrf_check()) {
            $err = 'Sitzung abgelaufen, bitte erneut versuchen.';
        } elseif (rr_login((string) ($_POST['password'] ?? ''))) {
            rr_redirect(rr_admin_url(['p' => $page === 'logout' ? 'reisen' : $page] + array_diff_key($_GET, ['p' => 1])));
        } else {
            $err = 'Passwort falsch oder zu viele Versuche. Bitte warten Sie einige Minuten.';
        }
    }
    echo rr_admin_layout('Anmelden', rr_view_login($err));
    exit;
}
$_SESSION['rr_last'] = time();
rr_anonymize_old();

/* ------------------------------------------------------------------ Aktionen */
if ($isPost) {
    if (!rr_csrf_check()) {
        rr_flash('Sitzung abgelaufen – bitte noch einmal versuchen.', 'err');
        rr_redirect(rr_admin_url(['p' => $page]));
    }
    $id = (int) ($_POST['id'] ?? 0);
    switch ($page === 'logout' ? 'logout' : $action) {
        case 'logout':
            rr_logout();
            rr_redirect(rr_admin_url());
        case 'save_trip':
            $old = $id ? rr_trip($id) : null;
            [$data, $errors] = rr_trip_from_post($_POST, $_FILES, $old);
            if ($errors) {
                $data['id'] = $id;
                echo rr_admin_layout('Reise bearbeiten', rr_view_trip_form($data, $errors), 'reisen');
                exit;
            }
            [$newId, $warnings] = rr_save_trip($id ?: null, $data);
            foreach ($warnings as $w) {
                rr_flash($w, 'warn');
            }
            rr_flash('Reise gespeichert.' . ($data['active'] ? ' Sie ist jetzt auf der Website sichtbar.' : ' Sie ist offline.'));
            rr_redirect(rr_admin_url(['p' => 'reise', 'id' => $newId]));
        case 'toggle':
            $t = rr_trip($id);
            if ($t) {
                rr_set_trip_active($id, !$t['active']);
                rr_flash('„' . $t['title'] . '“ ist jetzt ' . ($t['active'] ? 'offline.' : 'online.'));
            }
            rr_redirect(rr_admin_url(['p' => 'reisen']));
        case 'duplicate':
            $newId = rr_duplicate_trip($id);
            rr_flash('Reise dupliziert. Die Kopie ist offline – bitte Termine prüfen und dann online stellen.');
            rr_redirect(rr_admin_url(['p' => 'reise', 'id' => $newId]));
        case 'delete':
            rr_delete_trip($id);
            rr_flash('Reise gelöscht.');
            rr_redirect(rr_admin_url(['p' => 'reisen']));
        case 'status':
            [$ok, $msg] = rr_set_booking_status($id, (string) ($_POST['status'] ?? ''));
            rr_flash($msg, $ok ? 'ok' : 'err');
            rr_redirect(rr_admin_url(['p' => 'buchung', 'id' => $id]));
        case 'settings':
            foreach (['notify_email', 'from_email', 'from_name', 'phones', 'agb_url', 'privacy_url', 'package_info_url', 'categories'] as $k) {
                rr_set_setting($k, rr_str($_POST[$k] ?? '', 2000));
            }
            foreach (['notify_email', 'from_email'] as $k) {
                $v = rr_setting($k);
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    rr_set_setting($k, '');
                    rr_flash('Ungültige E-Mail-Adresse „' . $v . '“ wurde nicht gespeichert.', 'err');
                }
            }
            rr_set_setting('send_confirmation', !empty($_POST['send_confirmation']) ? '1' : '0');
            rr_set_setting('retention_days', (string) max(0, (int) ($_POST['retention_days'] ?? 365)));
            rr_flash('Einstellungen gespeichert.');
            rr_redirect(rr_admin_url(['p' => 'einstellungen']));
        case 'password':
            if (!password_verify((string) ($_POST['current'] ?? ''), rr_setting('admin_password_hash'))) {
                rr_flash('Das aktuelle Passwort ist falsch.', 'err');
            } elseif (mb_strlen((string) ($_POST['password'] ?? '')) < 10 || $_POST['password'] !== ($_POST['password2'] ?? '')) {
                rr_flash('Neues Passwort zu kurz oder Wiederholung stimmt nicht.', 'err');
            } else {
                rr_set_setting('admin_password_hash', password_hash((string) $_POST['password'], PASSWORD_DEFAULT));
                rr_flash('Passwort geändert.');
            }
            rr_redirect(rr_admin_url(['p' => 'einstellungen']));
    }
    rr_redirect(rr_admin_url());
}

/* ------------------------------------------------------------------ Seiten */
switch ($page) {
    case 'reise':
        $id = (int) ($_GET['id'] ?? 0);
        $trip = $id ? rr_trip($id) : null;
        echo rr_admin_layout($trip['title'] ?? 'Neue Reise', ($id && !$trip) ? '<p class="ad-card">Reise nicht gefunden.</p>' : rr_view_trip_form($trip), 'reisen');
        break;
    case 'buchungen':
        echo rr_admin_layout('Buchungen', rr_view_bookings($_GET), 'buchungen');
        break;
    case 'buchung':
        echo rr_admin_layout('Buchung', rr_view_booking((int) ($_GET['id'] ?? 0)), 'buchungen');
        break;
    case 'termine':
        echo rr_admin_layout('Termine', rr_view_dates(!empty($_GET['vergangene'])), 'termine');
        break;
    case 'export':
        $dateId = (int) ($_GET['date_id'] ?? 0);
        $d = rr_date_by_id($dateId);
        if (!$d) {
            http_response_code(404);
            exit('Termin nicht gefunden.');
        }
        $trip = rr_trip($d['trip_id']);
        $name = 'Teilnehmer_' . preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', $trip['title']) ?: 'Reise') . '_' . $d['start_date'] . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        echo rr_participants_csv($dateId, !empty($_GET['alle']));
        break;
    case 'einstellungen':
        echo rr_admin_layout('Einstellungen', rr_view_settings(), 'einstellungen');
        break;
    default:
        echo rr_admin_layout('Reisen', rr_view_trips(), 'reisen');
}
