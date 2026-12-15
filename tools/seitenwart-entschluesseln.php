<?php

/**
 * Seitenwart – Backup entschlüsseln (PHP, Kommandozeile)
 *
 * Aufruf:
 *   php seitenwart-entschluesseln.php DATEI.enc [ZIELDATEI]
 *
 * Fragt nach dem Passwort (oder nimmt es aus der Umgebungsvariable SEITENWART_PASSWORT).
 * Ohne ZIELDATEI wird ".enc" am Ende entfernt. Mehrteilige Backups: jede Datei
 * (.j01.enc, .j02.enc, ..., .jpa.enc) einzeln entschlüsseln, danach wie gewohnt mit Kickstart wiederherstellen.
 *
 * Braucht PHP 7.2+ mit der Erweiterung "sodium" (bei aktuellen PHP-Versionen dabei).
 *
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Nur auf der Kommandozeile verwenden.');
}

const MAGIC = "SEITENWART-ENC1\n";

function fail(string $message): void
{
    fwrite(STDERR, "Fehler: $message\n");
    exit(1);
}

if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_pull')) {
    fail('Die PHP-Erweiterung "sodium" fehlt.');
}

$src = $argv[1] ?? '';

if ($src === '' || !is_file($src)) {
    fwrite(STDERR, "Aufruf: php " . basename(__FILE__) . " DATEI.enc [ZIELDATEI]\n");
    exit(1);
}

$dst = $argv[2] ?? (str_ends_with($src, '.enc') ? substr($src, 0, -4) : $src . '.entschluesselt');

if (file_exists($dst)) {
    fail("Die Zieldatei $dst existiert schon.");
}

$password = getenv('SEITENWART_PASSWORT');

if ($password === false || $password === '') {
    fwrite(STDOUT, 'Passwort: ');
    if (DIRECTORY_SEPARATOR === '/') {
        system('stty -echo');
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if (DIRECTORY_SEPARATOR === '/') {
        system('stty echo');
    }
    fwrite(STDOUT, "\n");
}

$in = fopen($src, 'rb');

if (fread($in, strlen(MAGIC)) !== MAGIC) {
    fail('Das ist keine von Seitenwart verschlüsselte Datei.');
}

$salt   = fread($in, SODIUM_CRYPTO_PWHASH_SALTBYTES);
$ops    = unpack('V', fread($in, 4))[1];
$mem    = unpack('P', fread($in, 8))[1];
$header = fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
$key    = sodium_crypto_pwhash(32, $password, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
$state  = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
$out    = fopen($dst, 'wb');
$final  = false;
$first  = true;

while (!feof($in)) {
    $lenRaw = fread($in, 4);

    if ($lenRaw === '' || $lenRaw === false) {
        break;
    }

    $len    = unpack('N', $lenRaw)[1];
    $cipher = fread($in, $len);
    $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher);

    if ($result === false) {
        fclose($out);
        unlink($dst);
        fail($first ? 'Falsches Passwort (oder Datei beschädigt).' : 'Die Datei ist beschädigt.');
    }

    $first = false;
    [$plain, $tag] = $result;
    fwrite($out, $plain);

    if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
        $final = true;
        break;
    }
}

fclose($out);

if (!$final) {
    unlink($dst);
    fail('Die Datei ist unvollständig (Ende fehlt).');
}

echo "Fertig: $dst\n";
