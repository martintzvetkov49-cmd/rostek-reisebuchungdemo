<?php
declare(strict_types=1);

/** HTML-escapen. */
function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Cent-Betrag im Format de-AT: "€ 1.277,00". */
function rr_money(int $cents): string
{
    $sign = $cents < 0 ? '- ' : '';
    return $sign . '€ ' . number_format(abs($cents) / 100, 2, ',', '.');
}

/** Eingabe wie "1.277,00", "1277", "1277.5" oder "€ 989,00" in Cent umwandeln. Null bei ungültig. */
function rr_parse_money($input): ?int
{
    $s = trim(str_replace(['€', ' ', "\u{00A0}"], '', (string) $input));
    if ($s === '') {
        return null;
    }
    if (strpos($s, ',') !== false) {
        // deutsches Format: Punkte = Tausender, Komma = Dezimal
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
        // "1.277" = 1277
        $s = str_replace('.', '', $s);
    }
    if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $s)) {
        return null;
    }
    return (int) round(((float) $s) * 100);
}

/** Cent als Eingabewert für Formulare ("989,00"). */
function rr_money_input(?int $cents): string
{
    return $cents === null ? '' : number_format($cents / 100, 2, ',', '');
}

/** ISO-Datum "2026-11-15" -> "15.11.2026". */
function rr_date(?string $iso): string
{
    if (!$iso) {
        return '';
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
    return $d ? $d->format('d.m.Y') : $iso;
}

/** Zeitraum kompakt: "15.11.–18.11.2026", "29.11.2026", "28.12.2026–02.01.2027". */
function rr_date_range(string $from, ?string $to): string
{
    if (!$to || $to === $from) {
        return rr_date($from);
    }
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
    if (!$a || !$b) {
        return rr_date($from) . '–' . rr_date($to);
    }
    if ($a->format('Y') === $b->format('Y')) {
        return $a->format('d.m.') . '–' . $b->format('d.m.Y');
    }
    return $a->format('d.m.Y') . '–' . $b->format('d.m.Y');
}

function rr_weekday(string $iso): string
{
    $days = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
    return $d ? $days[(int) $d->format('w')] : '';
}

function rr_valid_date($s): bool
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return false;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}

function rr_today(): string
{
    return (new DateTimeImmutable('today'))->format('Y-m-d');
}

/** Mehrzeiligen Text sicher als Absätze ausgeben. */
function rr_paragraphs(?string $text): string
{
    $text = trim((string) $text);
    if ($text === '') {
        return '';
    }
    $out = '';
    foreach (preg_split('/\R{2,}/', $text) as $p) {
        $out .= '<p>' . nl2br(h(trim($p))) . '</p>';
    }
    return $out;
}

/** Zeilen einer Textarea als Liste (leere Zeilen entfernt). */
function rr_lines(?string $text): array
{
    $lines = array_map('trim', preg_split('/\R/', (string) $text));
    return array_values(array_filter($lines, fn($l) => $l !== ''));
}

function rr_json_decode(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $v = json_decode($json, true);
    return is_array($v) ? $v : [];
}

function rr_json(array $v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function rr_random_token(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

/** Einfaches Signieren (Spam-Zeitstempel im Buchungsformular, ohne Session/Cookie – iframe-tauglich). */
function rr_sign(string $data): string
{
    return hash_hmac('sha256', $data, (string) rr_config('secret'));
}

function rr_redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function rr_post(string $key, $default = '')
{
    return $_POST[$key] ?? $default;
}

function rr_str($v, int $max = 2000): string
{
    $s = is_string($v) ? trim($v) : '';
    return mb_substr($s, 0, $max);
}
