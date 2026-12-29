<?php
// Einstellungen für den Formularversand (senden.php). Nach Änderungen nur diese Datei neu hochladen.
// Hinweis: Diese Datei gibt beim direkten Aufruf nichts aus. Geheimnisse stehen hier bewusst nicht –
// der Schlüssel für den Spamschutz wird auf dem Server automatisch erzeugt (_daten/schluessel.php).
return [
    // Wohin die Nachrichten gehen
    'empfaenger_kontakt' => 'info@leiblein-und-kollegen.de',
    'empfaenger_anfrage' => 'info@leiblein-und-kollegen.de',

    // Absender der Benachrichtigung: eine Adresse der Website-Domain (Strato), damit die Mail nicht als Spam gilt.
    // Antworten gehen automatisch an die anfragende Person (Reply-To).
    'absender' => 'website@steuerberatung-aschaffenburg.de',
    'absender_name' => 'Website Leiblein + Kollegen',

    // Spamschutz: höchstens so viele Nachrichten pro Stunde und Anschluss bzw. insgesamt
    'max_pro_stunde' => 5,
    'max_gesamt_pro_stunde' => 60,

    // Mindestzeit zwischen Seitenaufruf und Absenden (Sekunden) – schneller schafft das nur ein Bot
    'min_sekunden' => 3,
];
