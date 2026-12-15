"""
Seitenwart - Backup entschluesseln (Python, Windows/Mac/Linux)

Einmalig:   pip install pynacl
Aufruf:     python seitenwart_entschluesseln.py DATEI.enc [ZIELDATEI]
            python seitenwart_entschluesseln.py ORDNER        (alle .enc-Dateien darin)

Fragt nach dem Passwort. Ohne ZIELDATEI wird ".enc" am Ende entfernt.
Mehrteilige Backups (.j01.enc, .j02.enc, ..., .jpa.enc): alle entschluesseln, danach wie gewohnt
mit Akeeba Kickstart wiederherstellen.

(C) 2026 Ralf Fleischer - GNU General Public License version 2 or later
"""

import getpass
import os
import struct
import sys

try:
    from nacl import bindings as b
except ImportError:
    sys.exit("Bitte zuerst installieren:  pip install pynacl")

MAGIC = b"SEITENWART-ENC1\n"


def decrypt(src, dst, password):
    if os.path.exists(dst):
        raise SystemExit("Die Zieldatei existiert schon: " + dst)
    with open(src, "rb") as f:
        if f.read(len(MAGIC)) != MAGIC:
            raise SystemExit("Keine von Seitenwart verschluesselte Datei: " + src)
        salt = f.read(16)
        ops = struct.unpack("<I", f.read(4))[0]
        mem = struct.unpack("<Q", f.read(8))[0]
        header = f.read(b.crypto_secretstream_xchacha20poly1305_HEADERBYTES)
        key = b.crypto_pwhash_alg(32, password, salt, ops, mem, b.crypto_pwhash_ALG_ARGON2ID13)
        state = b.crypto_secretstream_xchacha20poly1305_state()
        b.crypto_secretstream_xchacha20poly1305_init_pull(state, header, key)
        final = False
        first = True
        with open(dst, "wb") as out:
            while True:
                raw = f.read(4)
                if not raw:
                    break
                (length,) = struct.unpack(">I", raw)
                cipher = f.read(length)
                try:
                    plain, tag = b.crypto_secretstream_xchacha20poly1305_pull(state, cipher, None)
                except Exception:
                    out.close()
                    os.remove(dst)
                    raise SystemExit("Falsches Passwort (oder Datei beschaedigt)." if first else "Die Datei ist beschaedigt: " + src)
                first = False
                out.write(plain)
                if tag == b.crypto_secretstream_xchacha20poly1305_TAG_FINAL:
                    final = True
                    break
        if not final:
            os.remove(dst)
            raise SystemExit("Die Datei ist unvollstaendig (Ende fehlt): " + src)
    print("Fertig:", dst)


def main():
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    target = sys.argv[1]
    password = os.environ.get("SEITENWART_PASSWORT") or getpass.getpass("Passwort: ")
    password = password.encode("utf-8")
    if os.path.isdir(target):
        files = sorted(os.path.join(target, n) for n in os.listdir(target) if n.endswith(".enc"))
        if not files:
            sys.exit("Keine .enc-Dateien im Ordner.")
        for src in files:
            decrypt(src, src[:-4], password)
    else:
        dst = sys.argv[2] if len(sys.argv) > 2 else (target[:-4] if target.endswith(".enc") else target + ".entschluesselt")
        decrypt(target, dst, password)


if __name__ == "__main__":
    main()
