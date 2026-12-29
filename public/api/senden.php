<?php
// Formularversand für „Kontakt“ und „Erstgespräch anfragen“ (Aufruf aus main.js).
//   GET  → Zeitstempel mit Signatur (Spamschutz: Formular muss vorher geladen worden sein)
//   POST → prüft die Angaben und schickt sie per E-Mail an die Kanzlei (Einstellungen: config.php)
// Spamschutz in Schichten: Honeypot-Feld, signierter Zeitstempel (Mindest-/Höchstalter), Herkunftsprüfung,
// Begrenzung pro Stunde (je Anschluss als nicht rückrechenbarer Hash, nach 1 Stunde gelöscht), Link-Filter.
// Erkannte Bots bekommen eine „Erfolg“-Antwort, damit sie nicht lernen, was sie verraten hat.
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$cfg = require __DIR__ . '/config.php';
$dir = __DIR__ . '/_daten';

function antwort(int $code, array $daten): void
{
    http_response_code($code);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}
function fehler(string $text, int $code = 400): void { antwort($code, ['ok' => false, 'fehler' => $text]); }
function bot(): void { antwort(200, ['ok' => true]); } // still verwerfen

const FEHLER_ALLGEMEIN = 'Ihre Nachricht konnte leider nicht gesendet werden. Bitte versuchen Sie es erneut oder rufen Sie uns an.';

// Schlüssel für die Signatur: wird beim ersten Aufruf auf dem Server erzeugt, steht in keinem Repository
// Als PHP-Datei gespeichert: auch ohne .htaccess-Schutz gibt ein direkter Aufruf nichts preis
$schluesselDatei = $dir . '/schluessel.php';
if (!is_file($schluesselDatei)) {
    if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
    $neu = "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n";
    if (@file_put_contents($schluesselDatei, $neu, LOCK_EX) === false) { fehler(FEHLER_ALLGEMEIN, 500); }
    @chmod($schluesselDatei, 0640);
}
$schluessel = (string) (include $schluesselDatei);
if (strlen($schluessel) < 32) { fehler(FEHLER_ALLGEMEIN, 500); }
$signiere = fn (string $wert): string => hash_hmac('sha256', $wert, $schluessel);

$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($methode === 'GET') {
    $t = (string) time();
    antwort(200, ['t' => $t . '.' . $signiere($t)]);
}
if ($methode !== 'POST') { header('Allow: GET, POST'); fehler('Methode nicht erlaubt.', 405); }

// Herkunft: nur Anfragen von dieser Website selbst
$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $kopf) {
    $wert = $_SERVER[$kopf] ?? '';
    if ($wert !== '' && strtolower((string) parse_url($wert, PHP_URL_HOST)) !== $host) { fehler(FEHLER_ALLGEMEIN, 403); }
}

$formular = $_POST['formular'] ?? '';
if (!in_array($formular, ['kontakt', 'anfrage'], true)) { fehler(FEHLER_ALLGEMEIN); }

// 1) Honeypot: für Menschen unsichtbares Feld
if (trim((string) ($_POST['website'] ?? '')) !== '') { bot(); }

// 2) Signierter Zeitstempel: Seite wirklich geladen, nicht zu schnell, nicht uralt
[$ts, $sig] = array_pad(explode('.', (string) ($_POST['t'] ?? ''), 2), 2, '');
if (!ctype_digit($ts) || !hash_equals($signiere($ts), $sig)) { fehler('Die Seite war zu lange geöffnet. Bitte laden Sie sie neu und senden Sie das Formular erneut.'); }
$alter = time() - (int) $ts;
if ($alter < (int) $cfg['min_sekunden']) { bot(); }
if ($alter > 86400) { fehler('Die Seite war zu lange geöffnet. Bitte laden Sie sie neu und senden Sie das Formular erneut.'); }

// Text säubern: Steuerzeichen raus (verhindert u. a. eingeschleuste Mail-Kopfzeilen), Länge begrenzen
function feld(string $name, int $max = 200, bool $mehrzeilig = false): string
{
    $v = (string) ($_POST[$name] ?? '');
    $v = $mehrzeilig ? preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", $v)) : preg_replace('/\p{C}/u', ' ', $v);
    $v = trim((string) $v);
    return mb_substr($v, 0, $max);
}
$fehlt = fn (string ...$werte): bool => in_array('', $werte, true);

$email = feld('email', 200);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fehler('Bitte geben Sie eine gültige E-Mail-Adresse ein.'); }
$telefon = feld('telefon', 40);
if ($telefon !== '' && !preg_match('/^[0-9 +()\/.\-]{5,40}$/', $telefon)) { fehler('Bitte prüfen Sie die Telefonnummer.'); }
if (($_POST['datenschutz'] ?? '') === '') { fehler('Bitte stimmen Sie der Datenschutzerklärung zu.'); }

$zeilen = [];
if ($formular === 'kontakt') {
    $vorname = feld('vorname', 100);
    $name = feld('name', 100);
    $nachricht = feld('nachricht', 5000, true);
    if ($fehlt($vorname, $name, $nachricht)) { fehler('Bitte füllen Sie alle Pflichtfelder aus.'); }
    // Link-Filter: echte Anfragen enthalten selten mehr als zwei Links, Spam fast immer
    if (preg_match_all('~https?://|www\.~i', $nachricht) > 2 || preg_match('~<a\s|\[url~i', $nachricht)) { bot(); }
    $betreff = 'Kontaktformular: ' . $vorname . ' ' . $name;
    $empfaenger = $cfg['empfaenger_kontakt'];
    $zeilen = ["Vorname: $vorname", "Name: $name", "E-Mail: $email", 'Telefon: ' . ($telefon ?: '–'), '', 'Nachricht:', $nachricht];
} else {
    // Antworten nur aus der Liste der Website (felder.json, beim Build aus data/anfrage.ts erzeugt)
    $felder = json_decode((string) @file_get_contents(__DIR__ . '/felder.json'), true);
    if (!is_array($felder)) { fehler(FEHLER_ALLGEMEIN, 500); }
    $name = feld('name', 100);
    $firma = feld('firma', 150);
    if ($fehlt($name, $firma, $telefon)) { fehler('Bitte füllen Sie alle Pflichtfelder aus.'); }
    foreach ($felder['schritte'] as $s) {
        $wert = (string) ($_POST[$s['name']] ?? '');
        if ($wert === '') {
            if (!$s['optional']) { fehler('Bitte beantworten Sie alle Fragen.'); }
            $zeilen[] = $s['frage'] . ' –';
            continue;
        }
        $opt = $s['optionen'][$wert] ?? null;
        if ($opt === null || $opt['absage']) { fehler(FEHLER_ALLGEMEIN); }
        $zeilen[] = $s['frage'] . ' ' . $opt['text'];
    }
    $zeit = feld('erreichbar', 40);
    if ($zeit !== '' && !in_array($zeit, $felder['erreichbar'], true)) { fehler(FEHLER_ALLGEMEIN); }
    $betreff = 'Anfrage Erstgespräch: ' . $firma;
    $empfaenger = $cfg['empfaenger_anfrage'];
    $zeilen = array_merge(["Name: $name", "Unternehmen: $firma", "E-Mail: $email", "Telefon: $telefon", 'Erreichbar: ' . ($zeit ?: '–'), '', 'Angaben:'], $zeilen);
}

// 3) Begrenzung pro Stunde: Zähler mit gehashter IP (nicht rückrechenbar), Einträge älter als 1 Stunde werden gelöscht
// Zähler ebenfalls als PHP-Datei: die erste Zeile beendet einen direkten Aufruf sofort
$zaehler = $dir . '/zaehler.php';
$sperre = "<?php exit; ?>\n";
$fp = @fopen($zaehler, 'c+');
if ($fp && flock($fp, LOCK_EX)) {
    $jetzt = time();
    $inhalt = (string) stream_get_contents($fp);
    $daten = json_decode(str_starts_with($inhalt, $sperre) ? substr($inhalt, strlen($sperre)) : '', true) ?: [];
    foreach ($daten as $k => $liste) {
        $daten[$k] = array_values(array_filter($liste, fn ($z) => $z > $jetzt - 3600));
        if (!$daten[$k]) { unset($daten[$k]); }
    }
    $wer = substr($signiere('ip:' . ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 24);
    $gesamt = array_sum(array_map('count', $daten));
    $zuViel = count($daten[$wer] ?? []) >= (int) $cfg['max_pro_stunde'] || $gesamt >= (int) $cfg['max_gesamt_pro_stunde'];
    if (!$zuViel) { $daten[$wer][] = $jetzt; }
    ftruncate($fp, 0); rewind($fp); fwrite($fp, $sperre . json_encode($daten)); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
    if ($zuViel) { fehler('Es wurden gerade sehr viele Nachrichten gesendet. Bitte versuchen Sie es später erneut oder rufen Sie uns an.', 429); }
}

// Versand
$zeilen[] = '';
$zeilen[] = '—';
$zeilen[] = 'Gesendet über das Formular auf ' . $host . ' am ' . (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('d.m.Y \u\m H:i') . ' Uhr.';
$zeilen[] = 'Mit „Antworten“ schreiben Sie direkt an ' . $email . '.';
$text = implode("\n", $zeilen);

$absender = $cfg['absender'];
$kopf = implode("\r\n", [
    'From: ' . mb_encode_mimeheader($cfg['absender_name'], 'UTF-8', 'Q') . ' <' . $absender . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: base64',
    'X-Mailer: Website-Formular',
]);
$ok = mail($empfaenger, mb_encode_mimeheader($betreff, 'UTF-8', 'Q'), chunk_split(base64_encode($text)), $kopf, '-f' . $absender);
if (!$ok) { fehler(FEHLER_ALLGEMEIN, 500); }
antwort(200, ['ok' => true]);
