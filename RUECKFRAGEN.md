# Rückfragen und getroffene Annahmen

Der Prototyp wurde vor Klärung der offenen Punkte gebaut. Alles, was nicht von der Kundin bestätigt ist,
ist hier aufgelistet – mit der Stelle, an der es im Prototyp umgesetzt ist.

## Rückfragen an die Kundin

| # | Frage | Wie im Prototyp gelöst |
|---|---|---|
| 1 | **Zimmerpreis-Logik:** Aufschlag auf Grundpreis (A) oder eigener Preis je Zimmerart (B)? | Beides eingebaut, pro Reise umschaltbar. Nach Entscheidung kann die andere Variante ausgeblendet werden. |
| 2 | 2–3 echte Rechenbeispiele, inkl. Einzelzimmer und Zustieg mit Aufpreis? | Tests nutzen die Busreisebox-Beispiele (Innsbruck, Seebenstein). Zustieg mit Aufpreis und Zusatzleistungen mit erfundenen Werten getestet. |
| 3 | Anzahlung/Restzahlung pro Reise einstellbar oder immer gleich? | Pro Reise einstellbar, Vorbelegung 20 % / 20 Tage. |
| 4 | Werden Reisen zusätzlich bei Busreisebox eingestellt? Was passiert mit busreisen-valentin-rostek.at? | Nicht betroffen, keine Schnittstelle. |
| 5 | E-Mail-Adresse für Buchungsmails? | Einstellung im Backend (Pflicht vor Livegang). |
| 6 | Eingangsbestätigung an die buchende Person? Mit welchem Text? | Ja, abschaltbar; Platzhaltertext mit Hinweis „verbindlich erst nach Bestätigung“ in `src/mail.php`. |
| 7 | Einmaliger Import aus Busreisebox? | Nicht umgesetzt. |
| 8 | Wie viele Reisen/Termine pro Jahr, wer pflegt? | Ein gemeinsames Backend-Passwort. Mehrere Benutzer wären eine Erweiterung. |
| 9 | Einzelperson im Doppelzimmer möglich (halbes DZ / DZ zur Alleinbenützung)? Muss die Anzahl DZ-Personen gerade sein? | Keine Prüfung, jede Person wählt frei. Zimmerart kann bei Bedarf als eigene Option angelegt werden („DZ zur Alleinbenützung“). |
| 10 | Soll beim Bestätigen im Backend automatisch eine Mail an den Kunden gehen? | Nein, Betreiberin bestätigt wie gewohnt selbst. |
| 11 | Wie lange sollen Buchungsdaten gespeichert werden? | 365 Tage nach Reiseende, dann automatische Anonymisierung (einstellbar). Mit Kollegen/Datenschutz klären (Aufbewahrungspflichten Buchhaltung!). |
| 12 | Was passiert mit offenen Anfragen, wenn der Termin ausgebucht ist? | Bleiben „Neu“, Bestätigen ist gesperrt, Hinweis an Betreiberin. Stornieren oder Plätze erhöhen manuell. |

## Annahmen im Prototyp

- Aufpreis je Zustiegsstelle (Standard 0) und frei benennbare Zusatzleistungen (pro Person oder pauschal).
- Kategorien als freie Eingabe mit Vorschlägen (Tagesfahrten, Adventreisen, Wellnessreisen).
- Duplizieren übernimmt alle Inhalte, Preise und Termine; die Kopie ist zunächst **offline**.
- „Buchbar bis“ leer = buchbar bis zum Vortag der Reise.
- Plätze eines Termins können nicht unter die bereits bestätigten Personen gesenkt werden;
  Termine mit Buchungen können nicht gelöscht werden.
- Löschen einer Reise löscht auch ihre Buchungen (mit Rückfrage). Empfehlung: lieber offline stellen.
- Teilnehmerliste als CSV (Excel, Semikolon, UTF-8), sortiert nach Reihenfolge der Zustiegsstellen;
  wahlweise nur bestätigte oder inkl. offener Anfragen.
- Spam-Schutz ohne Captcha und ohne Cookies: verstecktes Feld + Mindest-Ausfüllzeit 3 Sekunden.
- Preise sind Endpreise, keine Steuerlogik. Nur Deutsch.

## Für die Kollegen (rechtlich/technisch)

- Wortlaut AGB/Reisebedingungen, Datenschutzerklärung, Pflichtinformationen Pauschalreise: im Backend
  als Links eintragbar, Texte fehlen noch. Checkbox-Text im Formular ist ein Platzhalter.
- Hinweis zur Verbindlichkeit steht im Formular, auf der Danke-Seite und in der Eingangsbestätigung.
- Mailversand über `mail()` – bei Zustellproblemen SMTP ergänzen (Hosting klären).
- Anbindung an das wwwe-CMS, sobald dessen Vorgaben vorliegen (siehe README „Einbindung“).
- Hosting, Backups der SQLite-Datei, Wartung und Support nach Übergabe.
- Das GitHub-Repo ist derzeit **öffentlich**. Es enthält keine Zugangsdaten und keine Kundendaten
  (`config.php` und `data/` sind ausgeschlossen), sollte aber vor der Übergabe auf privat gestellt werden.
