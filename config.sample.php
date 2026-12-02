<?php
/**
 * Konfiguration – Kopie als config.php ablegen und anpassen.
 * Alles, was die Betreiberin selbst ändern soll (Empfänger-Mail, Texte, Speicherdauer),
 * liegt NICHT hier, sondern in den Einstellungen im Backend.
 */
return [
    // Pfad zur SQLite-Datei. Muss außerhalb des Webroots liegen oder per .htaccess gesperrt sein.
    'db_path' => __DIR__ . '/data/rostek.sqlite',

    // Öffentliche Basis-URL der Website-Seite "Reisen" (für Links in Mails), ohne Slash am Ende.
    'base_url' => 'http://localhost:8080',

    // Verzeichnis + URL für hochgeladene Reisebilder.
    'upload_dir' => __DIR__ . '/public/uploads',
    'upload_url' => 'uploads',

    // Mailversand: 'mail' = PHP mail() des Hostings, 'log' = Mails als .eml in data/mails/ ablegen (Entwicklung).
    'mail_transport' => 'log',
    'mail_log_dir' => __DIR__ . '/data/mails',

    // Geheimer Schlüssel für das Spam-Zeitstempel-Token. Bei Installation durch einen langen Zufallswert ersetzen.
    'secret' => 'BITTE-AENDERN-' . php_uname('n'),

    'timezone' => 'Europe/Vienna',
];
