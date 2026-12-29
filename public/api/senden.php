<?php
// Formularversand für „Kontakt“ und „Erstgespräch anfragen“ (Aufruf aus main.js).
//   GET  → Zeitstempel mit Signatur (Spamschutz: Formular muss vorher geladen worden sein)
//   POST → prüft die Angaben und schickt sie per E-Mail an die Kanzlei (Einstellungen: config.php)
// Spamschutz in Schichten: Honeypot-Feld, signierter Zeitstempel (Mindest-/Höchstalter), Herkunftsprüfung,
// Begrenzung pro Stunde (je Anschluss als nicht rückrechenbarer Hash, nach 1 Stunde gelöscht), Link-Filter.
// Erkannte Bots bekommen eine „Erfolg“-Antwort, damit sie nicht lernen, was sie verraten hat.
// Bewusst kompatibel ab PHP 5.6 (Strato-Paket läuft mit 5.6; andere Websites im Paket hängen an dieser Version).

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$cfg = require __DIR__ . '/config.php';
$dir = __DIR__ . '/_daten';
define('FEHLER_ALLGEMEIN', 'Ihre Nachricht konnte leider nicht gesendet werden. Bitte versuchen Sie es erneut oder rufen Sie uns an.');
define('FEHLER_ALT', 'Die Seite war zu lange geöffnet. Bitte laden Sie sie neu und senden Sie das Formular erneut.');

function antwort($code, $daten)
{
    http_response_code($code);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}
function fehler($text, $code = 400) { antwort($code, array('ok' => false, 'fehler' => $text)); }
function bot() { antwort(200, array('ok' => true)); } // still verwerfen
function post($name) { return isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : ''; }
function server($name) { return isset($_SERVER[$name]) ? (string) $_SERVER[$name] : ''; }
// Text säubern: Steuerzeichen raus (verhindert u. a. eingeschleuste Mail-Kopfzeilen), Länge in Zeichen begrenzen
function feld($name, $max = 200, $mehrzeilig = false)
{
    $v = post($name);
    if (!preg_match('//u', $v)) { return ''; } // kein gültiges UTF-8
    $v = $mehrzeilig ? preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", $v)) : preg_replace('/\p{C}/u', ' ', $v);
    $v = trim((string) $v);
    preg_match('/^.{0,' . (int) $max . '}/us', $v, $m);
    return isset($m[0]) ? $m[0] : '';
}
// Betreff/Name in Mail-Kopfzeilen: UTF-8 als Base64-„encoded word“ (ohne mbstring)
function kopfText($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; }

// Schlüssel für die Signatur: wird beim ersten Aufruf auf dem Server erzeugt, steht in keinem Repository.
// Als PHP-Datei gespeichert: auch ohne .htaccess-Schutz gibt ein direkter Aufruf nichts preis.
$schluesselDatei = $dir . '/schluessel.php';
if (!is_file($schluesselDatei)) {
    if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
    $zufall = function_exists('random_bytes') ? random_bytes(32) : openssl_random_pseudo_bytes(32);
    $neu = "<?php\nreturn '" . bin2hex($zufall) . "';\n";
    if (@file_put_contents($schluesselDatei, $neu, LOCK_EX) === false) { fehler(FEHLER_ALLGEMEIN, 500); }
    @chmod($schluesselDatei, 0640);
}
$schluessel = (string) (include $schluesselDatei);
if (strlen($schluessel) < 32) { fehler(FEHLER_ALLGEMEIN, 500); }
function signiere($wert) { global $schluessel; return hash_hmac('sha256', $wert, $schluessel); }

$methode = server('REQUEST_METHOD') ?: 'GET';
if ($methode === 'GET') {
    $t = (string) time();
    antwort(200, array('t' => $t . '.' . signiere($t)));
}
if ($methode !== 'POST') { header('Allow: GET, POST'); fehler('Methode nicht erlaubt.', 405); }

// Herkunft: nur Anfragen von dieser Website selbst
$host = strtolower(preg_replace('/:\d+$/', '', server('HTTP_HOST')));
foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $kopf) {
    $wert = server($kopf);
    if ($wert !== '' && strtolower((string) parse_url($wert, PHP_URL_HOST)) !== $host) { fehler(FEHLER_ALLGEMEIN, 403); }
}

$formular = post('formular');
if (!in_array($formular, array('kontakt', 'anfrage'), true)) { fehler(FEHLER_ALLGEMEIN); }

// 1) Honeypot: für Menschen unsichtbares Feld
if (trim(post('website')) !== '') { bot(); }

// 2) Signierter Zeitstempel: Seite wirklich geladen, nicht zu schnell, nicht uralt
$teile = array_pad(explode('.', post('t'), 2), 2, '');
$ts = $teile[0];
$sig = $teile[1];
if ($ts === '' || !ctype_digit($ts) || !hash_equals(signiere($ts), $sig)) { fehler(FEHLER_ALT); }
$alter = time() - (int) $ts;
if ($alter < (int) $cfg['min_sekunden']) { bot(); }
if ($alter > 86400) { fehler(FEHLER_ALT); }

$email = feld('email', 200);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fehler('Bitte geben Sie eine gültige E-Mail-Adresse ein.'); }
$telefon = feld('telefon', 40);
if ($telefon !== '' && !preg_match('/^[0-9 +()\/.\-]{5,40}$/', $telefon)) { fehler('Bitte prüfen Sie die Telefonnummer.'); }
if (post('datenschutz') === '') { fehler('Bitte stimmen Sie der Datenschutzerklärung zu.'); }

// Inhalt als Paare (Bezeichnung, Wert) – daraus entstehen Text- und HTML-Fassung der E-Mail
$zeilen = array();
$block = null; // längerer Text (Nachricht) unter der Tabelle
if ($formular === 'kontakt') {
    $vorname = feld('vorname', 100);
    $name = feld('name', 100);
    $nachricht = feld('nachricht', 5000, true);
    if ($vorname === '' || $name === '' || $nachricht === '') { fehler('Bitte füllen Sie alle Pflichtfelder aus.'); }
    // Link-Filter: echte Anfragen enthalten selten mehr als zwei Links, Spam fast immer
    if (preg_match_all('~https?://|www\.~i', $nachricht, $treffer) > 2 || preg_match('~<a\s|\[url~i', $nachricht)) { bot(); }
    $betreff = 'Kontaktformular: ' . $vorname . ' ' . $name;
    $titel = 'Neue Nachricht über das Kontaktformular';
    $empfaenger = $cfg['empfaenger_kontakt'];
    $zeilen = array(array('Vorname', $vorname), array('Name', $name), array('E-Mail', $email), array('Telefon', $telefon !== '' ? $telefon : '–'));
    $block = array('Nachricht', $nachricht);
} else {
    // Antworten nur aus der Liste der Website (felder.json, beim Build aus data/anfrage.ts erzeugt)
    $felder = json_decode((string) @file_get_contents(__DIR__ . '/felder.json'), true);
    if (!is_array($felder)) { fehler(FEHLER_ALLGEMEIN, 500); }
    $name = feld('name', 100);
    $firma = feld('firma', 150);
    if ($name === '' || $firma === '' || $telefon === '') { fehler('Bitte füllen Sie alle Pflichtfelder aus.'); }
    foreach ($felder['schritte'] as $s) {
        $wert = post($s['name']);
        if ($wert === '') {
            if (!$s['optional']) { fehler('Bitte beantworten Sie alle Fragen.'); }
            $zeilen[] = array($s['frage'], '–');
            continue;
        }
        if (!isset($s['optionen'][$wert]) || $s['optionen'][$wert]['absage']) { fehler(FEHLER_ALLGEMEIN); }
        $zeilen[] = array($s['frage'], $s['optionen'][$wert]['text']);
    }
    $zeit = feld('erreichbar', 40);
    if ($zeit !== '' && !in_array($zeit, $felder['erreichbar'], true)) { fehler(FEHLER_ALLGEMEIN); }
    $betreff = 'Anfrage Erstgespräch: ' . $firma;
    $titel = 'Neue Anfrage zum Erstgespräch';
    $empfaenger = $cfg['empfaenger_anfrage'];
    $zeilen = array_merge(array(array('Name', $name), array('Unternehmen', $firma), array('E-Mail', $email), array('Telefon', $telefon), array('Erreichbar', $zeit !== '' ? $zeit : '–'), null), $zeilen); // null = Trennlinie vor den Antworten
}

// 3) Begrenzung pro Stunde: Zähler mit gehashter IP (nicht rückrechenbar), Einträge älter als 1 Stunde werden gelöscht.
// Zähler ebenfalls als PHP-Datei: die erste Zeile beendet einen direkten Aufruf sofort.
$zaehler = $dir . '/zaehler.php';
$sperre = "<?php exit; ?>\n";
$fp = @fopen($zaehler, 'c+');
if ($fp && flock($fp, LOCK_EX)) {
    $jetzt = time();
    $inhalt = (string) stream_get_contents($fp);
    $daten = strpos($inhalt, $sperre) === 0 ? json_decode(substr($inhalt, strlen($sperre)), true) : null;
    if (!is_array($daten)) { $daten = array(); }
    foreach ($daten as $k => $liste) {
        $frisch = array();
        foreach ((array) $liste as $z) { if ($z > $jetzt - 3600) { $frisch[] = $z; } }
        if ($frisch) { $daten[$k] = $frisch; } else { unset($daten[$k]); }
    }
    $wer = substr(signiere('ip:' . server('REMOTE_ADDR')), 0, 24);
    $gesamt = 0;
    foreach ($daten as $liste) { $gesamt += count($liste); }
    $meine = isset($daten[$wer]) ? count($daten[$wer]) : 0;
    $zuViel = $meine >= (int) $cfg['max_pro_stunde'] || $gesamt >= (int) $cfg['max_gesamt_pro_stunde'];
    if (!$zuViel) { $daten[$wer][] = $jetzt; }
    ftruncate($fp, 0); rewind($fp); fwrite($fp, $sperre . json_encode($daten)); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
    if ($zuViel) { fehler('Es wurden gerade sehr viele Nachrichten gesendet. Bitte versuchen Sie es später erneut oder rufen Sie uns an.', 429); }
}

// Versand: multipart/alternative – HTML (einheitliche serifenlose Schrift in jedem Mailprogramm) + Textfassung als Rückfall
$jetztBerlin = new DateTime('now', new DateTimeZone('Europe/Berlin'));
$fuss = 'Gesendet über das Formular auf ' . $host . ' am ' . $jetztBerlin->format('d.m.Y \u\m H:i') . ' Uhr.';
$fuss2 = 'Mit „Antworten“ schreiben Sie direkt an ' . $email . '.';

// Textfassung
$text = array($titel, '');
foreach ($zeilen as $z) { $text[] = $z === null ? '' : $z[0] . (substr($z[0], -1) === '?' ? ' ' : ': ') . $z[1]; }
if ($block) { $text[] = ''; $text[] = $block[0] . ':'; $text[] = $block[1]; }
$text[] = ''; $text[] = '—'; $text[] = $fuss; $text[] = $fuss2;
$text = implode("\n", $text);

// HTML-Fassung: schlichte Tabelle, Inline-Styles (Mailprogramme ignorieren <style>), keine Bilder
function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
$schrift = "font-family: Arial, Helvetica, sans-serif;";
$zellen = '';
foreach ($zeilen as $z) {
    if ($z === null) { $zellen .= '<tr><td colspan="2" style="padding: 8px 0 0; border-bottom: 1px solid #dcdae3;"></td></tr><tr><td colspan="2" style="padding: 8px 0 0;"></td></tr>'; continue; }
    $wert = h($z[1]);
    if ($z[0] === 'E-Mail') { $wert = '<a href="mailto:' . h($z[1]) . '" style="color: #231e3c;">' . $wert . '</a>'; }
    if ($z[0] === 'Telefon' && $z[1] !== '–') { $wert = '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $z[1])) . '" style="color: #231e3c;">' . $wert . '</a>'; }
    $zellen .= '<tr><td style="' . $schrift . ' padding: 6px 24px 6px 0; vertical-align: top; font-weight: bold; color: #231e3c;">' . h($z[0]) . '</td>'
        . '<td style="' . $schrift . ' padding: 6px 0; vertical-align: top; color: #231e3c;">' . $wert . '</td></tr>';
}
$html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($titel) . '</title></head>'
    . '<body style="margin: 0; padding: 24px 16px; background: #ffffff; ' . $schrift . ' font-size: 15px; line-height: 1.5; color: #231e3c;">'
    . '<div style="max-width: 640px;">'
    . '<h1 style="' . $schrift . ' font-size: 20px; line-height: 1.3; margin: 0 0 16px; color: #231e3c;">' . h($titel) . '</h1>'
    . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse: collapse; font-size: 15px; line-height: 1.5;">' . $zellen . '</table>';
if ($block) {
    $html .= '<p style="' . $schrift . ' margin: 20px 0 6px; font-weight: bold;">' . h($block[0]) . '</p>'
        . '<div style="' . $schrift . ' padding: 12px 16px; background: #f4f3f7;">' . nl2br(h($block[1])) . '</div>';
}
$html .= '<p style="' . $schrift . ' margin: 24px 0 0; padding-top: 12px; border-top: 1px solid #dcdae3; font-size: 13px; color: #6b6780;">' . h($fuss) . '<br>' . h($fuss2) . '</p>'
    . '</div></body></html>';

$grenze = '=_' . bin2hex(function_exists('random_bytes') ? random_bytes(12) : openssl_random_pseudo_bytes(12));
$inhalt = "This is a multi-part message in MIME format.\r\n\r\n"
    . "--$grenze\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
    . "--$grenze\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n"
    . "--$grenze--\r\n";

$absender = $cfg['absender'];
$kopf = implode("\r\n", array(
    'From: ' . kopfText($cfg['absender_name']) . ' <' . $absender . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: multipart/alternative; boundary="' . $grenze . '"',
    'X-Mailer: Website-Formular',
));
$ok = mail($empfaenger, kopfText($betreff), $inhalt, $kopf, '-f' . $absender);
if (!$ok) { fehler(FEHLER_ALLGEMEIN, 500); }
antwort(200, array('ok' => true));
