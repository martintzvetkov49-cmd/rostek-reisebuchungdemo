<?php
declare(strict_types=1);

/** Backend-Login: ein Passwort für die Betreiberin (bcrypt), Session-Cookie, CSRF-Schutz, Login-Bremse. */

function rr_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('rr_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Strict',
    ]);
    session_start();
}

function rr_is_logged_in(): bool
{
    return !empty($_SESSION['rr_admin']) && ($_SESSION['rr_last'] ?? 0) > time() - 4 * 3600;
}

function rr_csrf(): string
{
    if (empty($_SESSION['rr_csrf'])) {
        $_SESSION['rr_csrf'] = rr_random_token();
    }
    return $_SESSION['rr_csrf'];
}

function rr_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(rr_csrf()) . '">';
}

function rr_csrf_check(): bool
{
    return is_string($_POST['csrf'] ?? null) && hash_equals(rr_csrf(), $_POST['csrf']);
}

function rr_login_blocked(string $ip): bool
{
    $db = rr_db();
    $db->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $st->execute([$ip]);
    return (int) $st->fetchColumn() >= 8;
}

function rr_login(string $password): bool
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (rr_login_blocked($ip)) {
        return false;
    }
    $hash = rr_setting('admin_password_hash');
    if ($hash !== '' && password_verify($password, $hash)) {
        session_regenerate_id(true);
        $_SESSION['rr_admin'] = true;
        $_SESSION['rr_last'] = time();
        rr_db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
        return true;
    }
    rr_db()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
    usleep(400000);
    return false;
}

function rr_logout(): void
{
    $_SESSION = [];
    session_destroy();
}
