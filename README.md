# rostek – Reise- und Buchungsanfragetool (Prototyp)

Busreisen anlegen, online anfragen lassen, im Backend bestätigen. Für Valentin Rostek Reisen e.U.
Keine Online-Zahlung, keine Schnittstelle zu Busreisebox.

**Stand:** Prototyp auf Basis von Annahmen. Offene Punkte stehen in [`RUECKFRAGEN.md`](RUECKFRAGEN.md).

## Technik

- PHP 8.1+ mit `pdo_sqlite` und `mbstring`. Keine Frameworks, kein Composer, kein npm.
- Datenbank: SQLite-Datei (`data/rostek.sqlite`), Tabellen werden beim ersten Aufruf angelegt.
- Mailversand: PHP `mail()` des Hostings, im Entwicklungsmodus als `.eml`-Datei in `data/mails/`.
- Frontend: Vanilla-JS (`booking.js` für Live-Preis), kein externes CDN, keine Webfonts.

```
src/            Logik (nicht öffentlich)
  pricing.php   Rechenlogik Gesamtpreis/Anzahlung (reine Funktion)
  repo.php      Reisen, Termine, Buchungen, Platzlogik, CSV, Anonymisierung
  frontend.php  Website-Modul (Übersicht, Detail, Formular, Bestätigung)
  admin.php     Backend-Ansichten
  mail.php      Mails an Betreiberin und Kunde
public/         Webroot
  index.php     Demo-Seite "Reisen" (bindet das Modul ein)
  admin/        Backend mit Login
  assets/       CSS/JS
tests/          Testfälle aus dem Auftrag (PHP + JS)
scripts/        Demo-Daten
```

## Lokal starten

```bash
php scripts/demo-daten.php demo-passwort-123
```

```bash
php -S 127.0.0.1:8080 -t public
```

Website: http://127.0.0.1:8080 · Backend: http://127.0.0.1:8080/admin (Passwort siehe oben).
Ohne Demo-Daten fragt das Backend beim ersten Aufruf nach einem Passwort.

## Tests

```bash
php tests/run.php
```

```bash
node tests/pricing.test.js
```

Geprüft: alle Rechen- und Platzbeispiele aus dem Auftrag (Variante A **und** B), Pflichtfelder,
Überbuchungsschutz, Duplizieren, Termine mit Buchungen.

## Installation beim Hosting

1. Webroot auf `public/` zeigen lassen (oder `src/`, `data/` per `.htaccess` sperren – liegt bei).
2. `config.sample.php` nach `config.php` kopieren, `base_url`, `secret` (langer Zufallswert) und
   `mail_transport => 'mail'` setzen.
3. `data/` und `public/uploads/` für PHP beschreibbar machen.
4. `/admin` aufrufen, Passwort festlegen, unter *Einstellungen* die Empfängeradresse eintragen.

## Einbindung ins CMS (Unterseite „Reisen“)

Das Modul ist unabhängig vom Seitenrahmen; alle CSS-Regeln hängen an `.rr`:

```php
require '/pfad/src/bootstrap.php';
require '/pfad/src/frontend.php';
rr_frontend_handle_post();   // vor jeder Ausgabe
// ... CMS-Kopf, <link rel="stylesheet" href="/pfad/assets/rostek.css">
echo rr_frontend_render();
// <script src="/pfad/assets/booking.js" defer></script>
```

Alternativ per iframe auf `public/index.php` (Formular nutzt keine Cookies, daher iframe-tauglich).
Die konkrete Anbindung folgt den wwwe-CMS-Vorgaben, sobald sie vorliegen.

## Wichtige Regeln im Code

- **Plätze werden erst bei „Bestätigt“ belegt** (Kundenvorgabe). Frei = Plätze − bestätigte Personen.
- Bestätigen ist gesperrt, wenn nicht genug Plätze frei sind (Transaktion gegen Doppelklick).
- Storno einer bestätigten Buchung gibt die Plätze frei.
- Preise werden in Cent gespeichert; die Preisaufstellung wird je Buchung eingefroren (spätere
  Preisänderungen verändern alte Buchungen nicht).
- Personendaten werden X Tage nach Reiseende automatisch anonymisiert (Einstellung, Standard 365).
- Zimmerpreis-Logik ist pro Reise umschaltbar: *Grundpreis + Aufschlag* (A) oder *Preis je Zimmerart* (B).
- Preislogik existiert doppelt (PHP für Speicherung/Mail, JS für Live-Anzeige) – beide Tests laufen lassen.
