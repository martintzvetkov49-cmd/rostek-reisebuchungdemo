<?php
declare(strict_types=1);

function rr_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $path = (string) rr_config('db_path');
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        rr_migrate($pdo);
    }
    return $pdo;
}

function rr_migrate(PDO $pdo): void
{
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS trips (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    category TEXT NOT NULL DEFAULT '',
    destination TEXT NOT NULL DEFAULT '',
    short_desc TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    itinerary TEXT NOT NULL DEFAULT '[]',      -- [{title, text}]
    included TEXT NOT NULL DEFAULT '[]',       -- [string]
    excluded TEXT NOT NULL DEFAULT '[]',       -- [string]
    accommodation TEXT NOT NULL DEFAULT '[]',  -- [{hotel, ort, sterne}]
    image TEXT NOT NULL DEFAULT '',
    price_mode TEXT NOT NULL DEFAULT 'surcharge', -- 'surcharge' (Variante A) | 'per_room' (Variante B)
    base_price INTEGER NOT NULL DEFAULT 0,     -- Cent
    room_types TEXT NOT NULL DEFAULT '[]',     -- [{name, price}] price = Aufschlag (A) bzw. Preis p. P. (B), Cent
    boarding TEXT NOT NULL DEFAULT '[]',       -- [{ort, zeit, aufpreis}] Cent
    extras TEXT NOT NULL DEFAULT '[]',         -- [{name, price, per: 'person'|'flat'}] Cent
    deposit_percent REAL,                      -- null = keine Angabe
    balance_days INTEGER,                      -- Restzahlung X Tage vor Reisebeginn
    notes TEXT NOT NULL DEFAULT '',            -- Hinweise / Storno
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS trip_dates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    trip_id INTEGER NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    book_until TEXT,                           -- null = bis Tag vor Reisebeginn
    seats INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_dates_trip ON trip_dates(trip_id);
CREATE TABLE IF NOT EXISTS bookings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    trip_id INTEGER NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
    date_id INTEGER NOT NULL REFERENCES trip_dates(id) ON DELETE CASCADE,
    status TEXT NOT NULL DEFAULT 'neu',        -- neu | bestaetigt | storniert
    persons INTEGER NOT NULL,
    travellers TEXT NOT NULL DEFAULT '[]',     -- [{vorname, nachname, zimmer}]
    boarding TEXT NOT NULL DEFAULT '{}',       -- Snapshot {ort, zeit, aufpreis}
    boarding_index INTEGER,
    extras TEXT NOT NULL DEFAULT '[]',         -- Snapshot [{name, price, per}]
    email TEXT, phone TEXT, street TEXT, zip TEXT, city TEXT,
    note TEXT,
    price TEXT NOT NULL DEFAULT '{}',          -- Snapshot der Preisaufstellung
    total INTEGER NOT NULL DEFAULT 0,
    token TEXT NOT NULL,
    created_at TEXT NOT NULL,
    confirmed_at TEXT,
    cancelled_at TEXT,
    anonymized_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_bookings_date ON bookings(date_id, status);
CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS login_attempts (
    ip TEXT NOT NULL,
    at INTEGER NOT NULL
);
SQL);
}

/** Einstellungen der Betreiberin (Backend) mit Standardwerten. */
function rr_setting_defaults(): array
{
    return [
        'notify_email' => '',
        'from_email' => '',
        'from_name' => 'Valentin Rostek Reisen',
        'send_confirmation' => '1',
        'retention_days' => '365',
        'agb_url' => '',
        'privacy_url' => '',
        'package_info_url' => '',
        'phones' => '0660/8033352, 0676/5611189',
        'categories' => "Tagesfahrten\nAdventreisen\nWellnessreisen",
        'admin_password_hash' => '',
    ];
}

function rr_setting(string $key): string
{
    $all = rr_settings();
    return $all[$key] ?? '';
}

function rr_settings(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = rr_setting_defaults();
        foreach (rr_db()->query('SELECT key, value FROM settings') as $row) {
            $cache[$row['key']] = $row['value'];
        }
    }
    return $cache;
}

function rr_set_setting(string $key, string $value): void
{
    $st = rr_db()->prepare('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    $st->execute([$key, $value]);
    rr_settings(true);
}
