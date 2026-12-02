<?php
declare(strict_types=1);

/**
 * Einstiegspunkt für Website-Modul, Backend und Tests.
 * Lädt Konfiguration und alle Logik-Dateien. Keine externen Abhängigkeiten.
 */

define('RR_ROOT', dirname(__DIR__));

function rr_config(?string $key = null)
{
    static $config = null;
    if ($config === null) {
        $file = RR_ROOT . '/config.php';
        if (!is_file($file)) {
            $file = RR_ROOT . '/config.sample.php';
        }
        $config = require $file;
        if (getenv('RR_DB_PATH')) {
            $config['db_path'] = getenv('RR_DB_PATH');
        }
    }
    return $key === null ? $config : ($config[$key] ?? null);
}

date_default_timezone_set((string) rr_config('timezone'));
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/mail.php';
