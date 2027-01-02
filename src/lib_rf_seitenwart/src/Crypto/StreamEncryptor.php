<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Crypto;

\defined('_JEXEC') or die;

/**
 * Resumable file encryption with libsodium (XChaCha20-Poly1305 secretstream, key from password via Argon2id).
 *
 * File format "SEITENWART-ENC1":
 *   16 bytes  magic "SEITENWART-ENC1\n"
 *   16 bytes  salt
 *    4 bytes  Argon2id opslimit (uint32 little endian)
 *    8 bytes  Argon2id memlimit (uint64 little endian)
 *   24 bytes  secretstream header
 *   then blocks: 4 bytes length (uint32 big endian) + ciphertext of up to 1 MiB plaintext.
 *   The last block carries the FINAL tag, so a cut-off file is detected when decrypting.
 *
 * tools/seitenwart-entschluesseln.php and tools/seitenwart_entschluesseln.py decrypt it.
 */
final class StreamEncryptor
{
    public const MAGIC = "SEITENWART-ENC1\n";
    public const CHUNK = 1048576;

    public static function available(): bool
    {
        return \function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')
            && \function_exists('sodium_crypto_pwhash');
    }

    /** Size of the encrypted file for a given plaintext size (needed before the upload starts). */
    public static function encryptedSize(int $plainSize): int
    {
        $blocks = max(1, (int) ceil($plainSize / self::CHUNK));

        return \strlen(self::MAGIC) + 16 + 4 + 8 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
            + $blocks * (4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)
            + $plainSize;
    }

    /**
     * Encrypts as much of $job['src'] into $job['dst'] as fits before $deadline.
     * $job is updated in place and can be stored (JSON) between runs.
     *
     * @return bool  true when the file is completely encrypted
     */
    public static function step(array &$job, string $password, float $deadline): bool
    {
        if (!self::available()) {
            throw new \RuntimeException('Die PHP-Erweiterung "sodium" fehlt, Verschlüsselung ist nicht möglich.');
        }

        if ($password === '') {
            throw new \RuntimeException('Für die Verschlüsselung ist kein Passwort eingestellt.');
        }

        $size = (int) $job['size'];

        if (empty($job['salt'])) {
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $ops  = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
            $mem  = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
            $key  = sodium_crypto_pwhash(32, $password, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);

            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            sodium_memzero($key);

            $out = fopen($job['dst'], 'wb');

            if (!$out) {
                throw new \RuntimeException('Kann die verschlüsselte Datei nicht anlegen: ' . $job['dst']);
            }

            fwrite($out, self::MAGIC . $salt . pack('V', $ops) . pack('P', $mem) . $header);
            fclose($out);

            $job['salt']   = base64_encode($salt);
            $job['state']  = base64_encode($state);
            $job['offset'] = 0;
        }

        $state = base64_decode($job['state']);
        $in    = fopen($job['src'], 'rb');
        $out   = fopen($job['dst'], 'r+b');

        if (!$in || !$out) {
            throw new \RuntimeException('Kann die Backup-Datei nicht lesen oder die verschlüsselte Datei nicht schreiben.');
        }

        // Bring the output back to the exact position of the last finished block (protects against half-written blocks).
        $written = (int) ($job['written'] ?? (\strlen(self::MAGIC) + 16 + 4 + 8 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES));
        ftruncate($out, $written);
        fseek($out, $written);
        fseek($in, (int) $job['offset']);

        $done = false;

        do {
            $chunk  = $size - (int) $job['offset'] > 0 ? fread($in, self::CHUNK) : '';
            $chunk  = $chunk === false ? '' : $chunk;
            $offset = (int) $job['offset'] + \strlen($chunk);
            $final  = $offset >= $size;

            if (!$final && $chunk === '') {
                throw new \RuntimeException('Die Backup-Datei ist kürzer als erwartet (wurde sie während des Hochladens verändert?).');
            }

            $tag    = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);

            fwrite($out, pack('N', \strlen($cipher)) . $cipher);

            $job['offset']  = $offset;
            $job['written'] = $written += 4 + \strlen($cipher);
            $job['state']   = base64_encode($state);

            if ($final) {
                $done = true;
                break;
            }
        } while (microtime(true) < $deadline);

        fclose($in);
        fflush($out);
        fclose($out);

        if ($done) {
            unset($job['state']);
        }

        return $done;
    }
}
