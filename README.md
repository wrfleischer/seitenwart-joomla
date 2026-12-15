# Seitenwart

Joomla-Paket für Wartung und Backups, das sich auch von KI-Assistenten wie Claude steuern lässt.

Version 1.0.0 · für Joomla 5.2 und 6 · PHP 8.2+

> **Stand:** Lokal auf Joomla 6.2.2 getestet, noch nicht im Dauerbetrieb auf echten Seiten. Das automatische *Erstellen* von Akeeba-Backups ist noch ungetestet (siehe „Hinweise und Grenzen“). Bitte zuerst auf einer Testseite ausprobieren. Rückmeldungen sind sehr willkommen.

Seitenwart ist ein Joomla-Paket mit drei Aufgaben:

1. **Backups nach Google Drive:** Fertige Akeeba-Backups werden verschlüsselt in einen Drive-Ordner kopiert, mit einem Unterordner pro Seite. Alte Kopien werden automatisch gelöscht.
2. **Status:** Jede Seite schreibt eine Datei `status.json` in ihren Drive-Ordner. Darin stehen Joomla- und PHP-Version, offene Updates, die letzten Backups und eventuelle Fehler.
3. **Aufträge:** In die Datei `auftrag.json` im selben Ordner trägt Claude Aufträge ein, z. B. „Updates einspielen“. Die Seite führt sie aus und meldet das Ergebnis in `status.json`.

So sieht das in Drive aus:

```
Website-Backups/
├── meine-seite.de/
│   ├── status.json
│   ├── auftrag.json
│   ├── meine-seite.de_2026-12-15_0300.jpa.enc
│   └── …
└── andere-seite.de/
    └── …
```

---

## 1. Google einmal einrichten (gilt für alle Seiten)

Das machst du nur einmal. Alle Seiten nutzen danach denselben Google-Zugang.

1. <https://console.cloud.google.com> öffnen, mit deinem Google-Konto anmelden.
2. Oben ein **neues Projekt** anlegen, z. B. „Seitenwart“.
3. **APIs & Dienste → Bibliothek** → „Google Drive API“ suchen → **Aktivieren**.
4. **Google Auth Platform** (früher „OAuth-Zustimmungsbildschirm“) öffnen:
   - App-Name „Seitenwart“, deine E-Mail-Adresse eintragen.
   - Zielgruppe: **Extern**.
   - Unter **Branding** zusätzlich eintragen: die Startseite deiner Website, den Link zu deiner Datenschutzerklärung und unter „Autorisierte Domains“ deine Domain. Ohne diese Angaben lässt Google das Veröffentlichen oft nicht zu.
   - Danach unter **Zielgruppe** auf **App veröffentlichen** klicken (Status „In Produktion“).
     Wichtig: Im Status „Test“ läuft die Verbindung nach 7 Tagen ab. Seitenwart braucht nur das Recht „Dateien, die diese App angelegt hat“ (`drive.file`). Dieses Recht stuft Google als unkritisch ein, eine aufwendige Prüfung ist nicht nötig.
     Ist „App veröffentlichen“ trotzdem ausgegraut, geht es vorerst auch im Status „Test“: Dann dich selbst unter „Testnutzer“ eintragen und die Verbindung alle 7 Tage neu herstellen. Ist die Verbindung abgelaufen, wird `status.json` nicht mehr aktualisiert. Claude sieht das am Datum und sagt es dir, und in den Seitenwart-Einstellungen steht beim letzten Durchgang die Fehlermeldung.
5. **Clients → Client erstellen**:
   - Anwendungstyp: **Webanwendung**, Name „Seitenwart“.
   - Unter **Autorisierte Weiterleitungs-URIs** pro Seite eine Zeile eintragen. Die genaue Adresse steht in den Seitenwart-Einstellungen jeder Seite. Sie sieht so aus:
     `https://www.deine-seite.de/administrator/index.php?option=com_ajax&group=system&plugin=seitenwart&format=raw&action=callback`
   - **Erstellen** → **Client-ID** und **Clientschlüssel** notieren (am besten im Passwortmanager).

Kommt später eine neue Seite dazu, trägst du nur ihre Weiterleitungs-URI beim selben Client nach.

---

## 2. Auf einer Seite installieren

1. Joomla-Backend → **System → Installieren → Erweiterungen** → das Paket hochladen (aus den [Releases](https://github.com/wrfleischer/seitenwart-joomla/releases), sobald verfügbar, oder selbst gebaut mit `./build.sh`, siehe unten).
   Damit werden die Bibliothek, „System - Seitenwart“ und „Aufgabe - Seitenwart“ installiert und eingeschaltet.
2. **System → Plugins → „System - Seitenwart“** öffnen.

### Reiter „Google Drive“
- Die **Weiterleitungs-URI** oben kopieren und in der Google Cloud Console eintragen (siehe Schritt 1.5).
- **Client-ID** und **Clientschlüssel** eintragen → **Speichern**.
- Auf **Mit Google Drive verbinden** klicken → bei Google anmelden → erlauben.
  Danach steht dort „Mit Google Drive verbunden“, und in Drive gibt es den Ordner `Website-Backups/<deine-seite>`.
- *Name dieser Seite:* leer lassen (dann wird die Domain verwendet).

### Reiter „Backups“
- **Passwort für die Verschlüsselung** setzen und **gut aufbewahren**. Ohne dieses Passwort lässt sich kein Backup aus Drive wiederherstellen. Am einfachsten nimmst du für alle Seiten dasselbe Passwort.
- *Backups in Drive aufbewahren:* z. B. 5.
- *Backup-Ordner:* leer = Standardordner von Akeeba.

### Reiter „Wartung“
- *Aufträge aus Drive annehmen:* Ja.
- *Updates per Auftrag erlauben:* erst einschalten, wenn du willst, dass Claude Updates einspielen darf. Auf der Testseite gleich einschalten.
- *Vor Updates immer Backup:* Ja.

### Reiter „Auslöser“
- Einen **eigenen Beitrag** anlegen, z. B. „Seitenwart“. Er darf unveröffentlicht bleiben. Seine **ID** hier eintragen.
  Damit kann Claude Seitenwart sofort laufen lassen (über die Joomla-Verbindung, die es schon gibt), statt auf den nächsten Durchgang zu warten.

3. **System → Geplante Aufgaben → Neu**:
   - **„Seitenwart: Wartung“**, alle **15 Minuten**.
   - **„Seitenwart: Akeeba-Backup erstellen“**, z. B. **täglich um 3 Uhr** (siehe Hinweis unten).
4. **System → Geplante Aufgaben → Optionen**: **Lazy Scheduler** einschalten (Standard). Gibt es bei deinem Hoster keine Cron-Jobs, starten dann die Besucher der Seite die Aufgaben im Hintergrund.

Fertig. Nach dem ersten Durchgang liegen `status.json` und `auftrag.json` im Drive-Ordner der Seite.

---

## 3. So arbeitest du mit Claude (oder einem anderen KI-Assistenten)

Sag einfach zum Beispiel:
- „Wie ist der Stand meiner Seiten?“ → Claude stößt jede Seite an (über eine Joomla-MCP-Verbindung, z. B. „MCP Server for Joomla“, und Google Drive), liest die `status.json`-Dateien und zeigt dir eine Übersicht.
- „Spiel überall die Updates ein.“ → Claude trägt in jede `auftrag.json` einen Auftrag ein. Die Seite macht zuerst ein Backup, spielt dann die Updates ein, prüft die Startseite und meldet das Ergebnis.
- „Mach auf meine-seite.de ein Backup.“

Mögliche Aufträge (`aktion`):

| Aktion | Was passiert |
|---|---|
| `status_aktualisieren` | Status sofort neu schreiben |
| `updates_suchen` | Alle Update-Server sofort fragen |
| `backup_erstellen` | Akeeba-Backup erstellen, danach automatisch nach Drive |
| `backups_hochladen` | Fehlgeschlagene Uploads neu versuchen |
| `updates_einspielen` | Erweiterungs-Updates einspielen. Optional `"nur": ["Name oder Element"]`, `"backup_vorher": true/false` |

**Joomla selbst** (z. B. 6.2 → 6.3) wird nie automatisch aktualisiert. Das meldet Seitenwart nur. Das Update machst du im Backend unter System → Joomla aktualisieren.

Sicherheitsregeln:
- Schlägt das Backup vor einem Update fehl, werden **keine** Updates eingespielt.
- Nach den Updates lädt Seitenwart die Startseite und meldet, ob sie noch funktioniert.
- Seitenwart führt nur die Aktionen aus der Tabelle aus, keine beliebigen Befehle.
- Jede Seite löscht in Drive nur ihre eigenen alten Backups.

---

## 4. Backup aus Drive wiederherstellen

1. Die `.enc`-Dateien des gewünschten Backups aus Drive herunterladen. Bei großen Backups sind es mehrere Teile (`.j01.enc`, `.j02.enc`, …, `.jpa.enc`), dann alle Teile.
2. Entschlüsseln, am PC mit Python:
   ```
   pip install pynacl
   python seitenwart_entschluesseln.py C:\Pfad\zum\Ordner
   ```
   Oder auf dem Server per SSH mit PHP:
   ```
   php seitenwart-entschluesseln.php datei.jpa.enc
   ```
   Beide Programme fragen nach dem Passwort und prüfen, ob die Datei vollständig und unverändert ist.
3. Die entschlüsselten `.jpa`-Dateien wie gewohnt mit **Akeeba Kickstart** wiederherstellen.

Beide Programme liegen im Ordner [`tools`](tools).

---

## 5. Hinweise und Grenzen

- **Backup automatisch erstellen** nutzt intern Akeeba Backup. Das konnte ohne den Quellcode von Akeeba nicht vorab getestet werden und muss auf einer Testseite geprüft werden. Klappt es nicht, steht in `status.json` eine klare Meldung, und Updates mit „Backup vorher“ werden dann abgelehnt. Das Hochladen fertiger Backups (auch von Hand in Akeeba erstellter) funktioniert unabhängig davon.
- **Platz auf dem Webspace:** Beim Verschlüsseln entsteht kurz eine Kopie des Backups im `tmp`-Ordner. Sie wird nach dem Hochladen gelöscht.
- **Google Drive kostenlos:** 15 GB. Die Aufbewahrungszahl so wählen, dass es passt.
- **Datenschutz:** Die Backups enthalten personenbezogene Daten. Sie sind verschlüsselt, Google sieht nur unlesbare Dateien. Ob das ohne Auftragsverarbeitungsvertrag rechtlich reicht, ist im Einzelfall zu prüfen.
- **Protokoll:** `administrator/logs/seitenwart.php` auf jeder Seite.
- **Ein verseuchtes Backup bleibt verseucht.** Die Kopie in Drive schützt vor Datenverlust, aber nicht vor einer Hintertür, die schon im Backup steckt.

---

## Paket bauen

```bash
./build.sh
```

Erzeugt `dist/pkg_seitenwart_<version>.zip`. Benötigt `bash` und `zip`.

## Mitmachen

Fehler, Fragen und Ideen gern als [Issue](https://github.com/wrfleischer/seitenwart-joomla/issues), besonders Erfahrungen mit Akeeba und verschiedenen Hostern. Pull Requests sind willkommen: Repository forken, Änderung in einem eigenen Branch machen, Pull Request öffnen. Bitte niemals Client-Schlüssel, Passwörter oder Backup-Dateien in Code, Issues oder Screenshots veröffentlichen.

## Lizenz

GNU General Public License Version 2 oder später, siehe [LICENSE](LICENSE). © 2026 Ralf Fleischer
