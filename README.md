# RF Seitenwart

Joomla-Paket für Wartung und Backups, das sich auch von KI-Assistenten steuern lässt (z. B. Claude, ChatGPT, Gemini oder andere), ebenso von eigenen Skripten.

Version 2.0.0 · für Joomla 5.2 und 6 · PHP 8.2+ · Lizenz GPL-2.0-or-later

> **Stand:** Im Einsatz auf sechs Joomla-6.2-Seiten (PHP 8.5, MySQL 8.4): Status, Update-Prüfung, Akeeba-Backups und Updates per Auftrag laufen. Die Ablagen (Google Drive, Nextcloud) sind bisher nur lokal getestet. Bitte zuerst auf einer Testseite ausprobieren. Rückmeldungen sind sehr willkommen.

## Was Seitenwart macht

| Funktion | Braucht | Was passiert |
|---|---|---|
| **Status** | nichts | Nach jedem Durchgang schreibt Seitenwart Joomla- und PHP-Version, offene Updates, Backups und Fehler in den Beitrag „Seitenwart – Status“. |
| **Update-Prüfung** | nichts | Fragt die Update-Server aller Erweiterungen (wie System → Update → Erweiterungen) und meldet, was von welcher auf welche Version aktualisiert werden kann. |
| **Aufträge** | nichts | Im Beitrag „Seitenwart – Aufträge“ stehen Aufträge, z. B. „Updates einspielen“. Seitenwart führt sie aus und meldet das Ergebnis im Status. |
| **Updates einspielen** | Freigabe in den Einstellungen | Erst Backup, dann die Erweiterungs-Updates, danach Prüfung der Startseite. |
| **Bekannte Sicherheitslücken** | nichts | Vergleicht Joomla und die installierten Erweiterungen samt Version mit den gemeldeten Sicherheitslücken und warnt nur bei dem, was wirklich installiert ist. |
| **Sicherheits-Scan** | Einschalten in den Einstellungen | Meldet veränderte Code-Dateien, Spuren von Hackern, neue Super User und neue fremde Adressen. |
| **Backups** | optional: Akeeba Backup oder ein anderes Backup-Programm | Mit Akeeba kann Seitenwart Backups selbst starten. Bei anderen Programmen findet es deren Archive in einem Ordner. |
| **Ablage** | optional: Google Drive oder Nextcloud/WebDAV | Kopiert fertige Backups verschlüsselt in die Ablage, ein Unterordner pro Seite, alte Kopien werden aufgeräumt. |

Status, Update-Prüfung, Aufträge und Updates funktionieren also auf jeder Joomla-Seite, auch ganz ohne Cloud-Speicher und ohne Backup-Programm.

### So steuert ein KI-Assistent die Seite

Seitenwart braucht keine eigene Schnittstelle. Die beiden Beiträge sind normale, unveröffentlichte Joomla-Beiträge. Jeder Zugang, der Beiträge lesen und schreiben kann, reicht aus. Seitenwart ist an keine bestimmte KI gebunden:

- **KI-Assistenten mit MCP-Unterstützung** (z. B. Claude, ChatGPT, Gemini, Cursor, VS Code mit Copilot oder lokale Modelle über einen MCP-Client), verbunden über einen MCP-Server für Joomla.
- **Alles, was die Joomla-Web-Services-API nutzen kann** (`/api/index.php/v1/content/articles` mit API-Token), z. B. ein eigenes Skript, n8n oder Make.
- **Von Hand:** Auftrag im Backend in den Beitrag schreiben, speichern, Ergebnis im Status-Beitrag lesen.

Im Einsatz getestet ist bisher die Steuerung mit Claude über „MCP Server for Joomla“. Andere Assistenten funktionieren auf demselben Weg, sofern sie Beiträge lesen, schreiben und eine Seite aufrufen können.

Noch keine Verbindung? Unten steht, [wie man sie einrichtet](#verbindung-zur-ki-einrichten-schritt-für-schritt).

Der Ablauf:

1. **Auftrag eintragen:** Der Assistent schreibt in den Beitrag „Seitenwart – Aufträge“, z. B.
   ```json
   {"auftraege": [{"id": "2026-12-15-1", "aktion": "updates_einspielen", "backup_vorher": true}]}
   ```
2. **Sofort starten:** Wird dieser Beitrag im Frontend aufgerufen, läuft Seitenwart sofort. Das funktioniert auch, wenn er unveröffentlicht ist und die Seite im Wartungsmodus steht (die Seite antwortet trotzdem mit 404 bzw. der Wartungsseite). Bei MCP-Servern geht das z. B. mit einem Werkzeug wie `get_rendered_page`.
3. **Ergebnis lesen:** Im Beitrag „Seitenwart – Status“ steht oben eine kurze Zusammenfassung und darunter alles als JSON. (Seitenwart leert danach den Antwort-Cache von „MCP Server for Joomla“, damit der neue Stand sofort lesbar ist. Andere Zugänge mit eigenem Cache zeigen ihn eventuell erst etwas später.)

So kann man mit einer Frage wie „Wie ist der Stand meiner Seiten?“ oder „Spiel überall die Updates ein“ mehrere Seiten auf einmal warten, ohne sich einzuloggen.

Sicherheitsregeln:
- Aufträge zählen nur, wenn **ein Super User den Beitrag zuletzt gespeichert hat**.
- Seitenwart führt nur die Aktionen aus der Tabelle unten aus, keine beliebigen Befehle.
- „Updates einspielen“ geht nur, wenn es in den Einstellungen freigegeben ist.
- Schlägt das Backup vor einem Update fehl, werden **keine** Updates eingespielt.
- **Joomla selbst** (z. B. 6.2 → 6.3) wird nie automatisch aktualisiert, nur gemeldet.
- In der Ablage löscht jede Seite nur ihre eigenen alten Backups.

### Verbindung zur KI einrichten (Schritt für Schritt)

Diese Einrichtung ist pro Joomla-Seite einmal nötig. Seitenwart selbst läuft auch ohne sie; dann schreibt man Aufträge von Hand in den Beitrag. Beschrieben ist die Verbindung mit der kostenlosen Erweiterung [**MCP Server for Joomla**](https://github.com/OnepointConsultingLtd/joomla-mcp-server) (Onepoint, Joomla 4 bis 6, PHP 8.1+). Sie gehört nicht zu Seitenwart. Mit Claude ist dieser Weg auf sechs Seiten im Einsatz (Erweiterung 1.12). Am besten zuerst auf einer Testseite einrichten und vorher ein Backup machen.

> **MCP** ist eine Schnittstelle, über die ein KI-Assistent Programme bedienen kann, hier also Joomla. Der Assistent bekommt dabei kein Passwort, sondern einen eigenen Zugang, den man jederzeit widerrufen kann.

**A. In Joomla**

1. **Erweiterung installieren:** `pkg_mcpserver-<Version>.zip` von der [Download-Seite](https://github.com/OnepointConsultingLtd/joomla-mcp-server/releases) laden und unter **System → Installieren → Erweiterungen** hochladen.
2. **Adressen umschreiben lassen:** Die Seite muss über `https://` erreichbar sein. Auf Apache-Servern muss im Joomla-Hauptordner die Datei `.htaccess` liegen. Fehlt sie, `htaccess.txt` per FTP oder Dateimanager in `.htaccess` umbenennen. Danach **System → Konfiguration → Site → „URL-Rewrite nutzen“ = Ja**.
   Ohne diesen Schritt scheitert später die Anmeldung („Registrierung beim Anmeldedienst fehlgeschlagen“).
3. **Sicherheit einstellen:** **Komponenten → MCP Server → Optionen → „Security Settings“**:

   | Einstellung | Wert |
   |---|---|
   | Require Authentication | Ja |
   | Governed Mode | Ja (danach erscheint „OAuth Sign-in“) |
   | OAuth Sign-in | Ja |
   | Allow Client Registration | Ja |
   | Allowed Redirect Hosts | `claude.ai` (für ChatGPT `chatgpt.com`) |
   | Read-Only Mode | Nein, sonst kann der Assistent keine Aufträge eintragen |

4. **Plugins prüfen** (System → Plugins), diese müssen aktiv sein: „System - MCP Server“, „API Authentication - Token“, „User - Joomla API Token“ und die „Web Services“-Plugins.
5. **Zugang freigeben:** **Komponenten → MCP Server → Manage Credentials** → Zugang anfragen (z. B. „Claude“), Ablaufdatum wählen, **Approve**. Der Joomla-Benutzer muss **Super User** sein, weil Seitenwart nur Aufträge annimmt, die ein Super User gespeichert hat.

**B. Im KI-Assistenten (Beispiel Claude)**

6. **Einstellungen → Connectors → Eigenen Connector hinzufügen**. Als Adresse eintragen (die eigene Domain einsetzen, mit `www`, falls die Seite mit `www` läuft):
   ```
   https://www.deine-seite.de/index.php?option=com_mcpserver&task=rpc.handle
   ```
7. **Verbinden** → im Fenster der eigenen Joomla-Seite anmelden → den freigegebenen Zugang auswählen und bestätigen.
8. **Testen:** neuen Chat öffnen und fragen: *„Lies den Beitrag ‚Seitenwart – Status‘ auf meiner Joomla-Seite und sag mir, wie der Stand ist.“* Dazu muss Seitenwart installiert sein (Abschnitt 1).

ChatGPT lässt sich laut Anleitung der Erweiterung auf demselben Weg verbinden, Claude Desktop über eine fertige Datei (`.mcpb`). Beides ist mit Seitenwart noch nicht getestet. Wer mehrere Seiten hat, wiederholt die Schritte für jede Seite.

**Wenn es nicht klappt**

| Problem | Ursache und Lösung |
|---|---|
| „Registrierung beim Anmeldedienst fehlgeschlagen“ | Schritt 2 fehlt. Zur Probe `https://deine-seite.de/.well-known/oauth-authorization-server` im Browser öffnen: Es muss Text mit `issuer` erscheinen, keine Fehlerseite. Danach den Connector löschen und neu anlegen. |
| Verbindung klappt nur mit oder nur ohne `www` | In Schritt 6 genau die Adresse nehmen, auf der die Seite am Ende landet. |
| Connector ist verbunden, im Chat aber nicht da | Neuen Chat öffnen. |
| Verbindung geht plötzlich nicht mehr | Zugang abgelaufen oder widerrufen, 30 Tage nicht genutzt oder der Geheimschlüssel (`$secret`) von Joomla wurde geändert: unter „Manage Credentials“ neuen Zugang freigeben und neu verbinden. |
| Aufträge werden nicht ausgeführt | Der Zugang gehört keinem Super User, oder in Seitenwart ist „Aufträge annehmen“ bzw. „Updates per Auftrag erlauben“ aus. |

**Sicherheit:** Der Zugang darf alles, was sein Joomla-Benutzer darf. Deshalb für diesen Benutzer die **Mehr-Faktor-Authentifizierung** einschalten, die Erweiterung aktuell halten und nicht mehr gebrauchte Zugänge unter „Manage Credentials“ widerrufen. Zugangsschlüssel nie weitergeben oder veröffentlichen.

### Aufträge

| Aktion | Was passiert |
|---|---|
| `status_aktualisieren` | Status sofort neu schreiben |
| `updates_suchen` | Alle Update-Server sofort fragen (sonst alle 12 Stunden) |
| `backup_erstellen` | Backup erstellen (nur mit Akeeba Backup), danach in die Ablage kopieren |
| `backups_hochladen` | Fehlgeschlagene Uploads neu versuchen |
| `updates_einspielen` | Erweiterungs-Updates einspielen. Optional `"nur": ["Name oder Element"]` und `"backup_vorher": true/false` |
| `luecken_pruefen` | Liste der bekannten Sicherheitslücken neu laden und sofort vergleichen |
| `luecke_ausblenden` | Gemeldete Lücken ausblenden, z. B. bei falscher Zuordnung: `"nur": ["CVE-2026-12345"]`. Gilt nur für die installierte Version. `"wieder_anzeigen": true` holt alle zurück |
| `sicherheit_scannen` | Sicherheits-Scan sofort starten (nur wenn im Reiter „Sicherheit“ eingeschaltet) |
| `stand_uebernehmen` | Offene Meldungen des Sicherheits-Scans als in Ordnung übernehmen. Optional `"nur": "plugins/system/meinplugin"` oder `"nur": "datenbank"` |
| `freigeben` | Gesperrte Einträge freigeben wie „Globales Freigeben“. Optional `"nur": ["#__content"]`. Seitenwart meldet Sperren im Status, gibt aber nie von selbst frei |
| `backups_aufraeumen` | Archivdateien alter Akeeba-Backups auf dem Server löschen, die neuesten bleiben. Optional `"behalten": Zahl`. Nur wenn „Alte Backups auf dem Server löschen“ eingeschaltet ist |

Jeder Auftrag braucht eine eigene `id`. Seitenwart merkt sich erledigte IDs und ändert den Auftrags-Beitrag nie selbst. Erledigte Einträge darf man stehen lassen oder löschen. Lange Aufträge (Backup, mehrere Updates) laufen über mehrere Durchgänge; der Fortschritt steht im Status unter `wartung.laufender_auftrag`.

---

## 1. Installieren

1. Joomla-Backend → **System → Installieren → Erweiterungen** → `pkg_rf_seitenwart_2.0.0.zip` hochladen (aus dem Ordner [`releases`](https://github.com/wrfleischer/rf-seitenwart-joomla/tree/main/releases) oder selbst gebaut mit `./build.sh`).
   Das installiert die Bibliothek, „System - RF Seitenwart“ und „Aufgabe - RF Seitenwart“ und schaltet beide Plugins ein. Ein Update von 1.0 auf 1.1 geht einfach durch Drüberinstallieren.
2. **System → Plugins → „System - RF Seitenwart“** öffnen und einstellen. Die beiden Beiträge legt Seitenwart beim ersten Seitenaufruf (oder beim Öffnen der Einstellungen) selbst an; ihre IDs stehen oben im Reiter „Allgemein“.
3. Die geplante Aufgabe **„Seitenwart: Wartung“** (alle 15 Minuten) legt Seitenwart ab 1.2.4 beim ersten Seitenaufruf selbst an. Wer sie ausschaltet oder löscht, bekommt sie nicht erneut, sondern einen Hinweis im Status.
   Ohne Cron-Job: Unter **Geplante Aufgaben → Optionen** den **Lazy Scheduler** eingeschaltet lassen, dann stoßen die Besucher die Aufgaben im Hintergrund an. Auf Seiten im Wartungsmodus kommen keine Besucher; dort läuft Seitenwart über den Aufruf des Auftrags-Beitrags.


### Umstieg von Seitenwart 1.x

Seit 2.0.0 heißt die Erweiterung **RF Seitenwart**, auch technisch. Für Joomla ist das eine neue Erweiterung, deshalb wird sie einmal von Hand installiert:

1. Ein Backup machen.
2. `pkg_rf_seitenwart_2.0.0.zip` installieren. Die alte Fassung vorher **nicht** löschen, sonst gehen Einstellungen und Verlauf verloren.
3. Joomla meldet, dass alles übernommen wurde. Die alte Fassung ist dann ausgeschaltet. Arbeitet Seitenwart gerade, kommt stattdessen ein Hinweis: fünf Minuten warten und dasselbe Paket noch einmal installieren.
4. In den Einstellungen **„Jetzt ausführen“** klicken und den Status ansehen.
5. Unter **System → Erweiterungen verwalten** das alte Paket **„Seitenwart“** deinstallieren.

Übernommen werden Einstellungen, Zugang zur Ablage, geplante Aufgaben, erledigte Aufträge, der Stand des Sicherheits-Scans und der Cron-Schlüssel. **Cron-Adressen und ein vorhandenes Verteiler-Skript funktionieren unverändert weiter.** Auch die beiden Beiträge, die Aufgabe „Seitenwart: Wartung“ und das Format verschlüsselter Backups bleiben gleich.

Nur bei Google Drive ändert sich die Weiterleitungs-URI. Die bestehende Verbindung läuft weiter; vor einer neuen Anmeldung muss die Adresse aus den Einstellungen in der Google Cloud Console eingetragen werden.

## 2. Einstellungen

### Reiter „Allgemein“
- **Aufträge annehmen:** Ja.
- **Updates per Auftrag erlauben:** erst einschalten, wenn Updates über Aufträge eingespielt werden sollen.
- **Name dieser Seite:** leer = Domain. Erscheint im Status und in den Dateinamen der Backup-Kopien.

- Reiter **„Anstoß (Cronjob)“** – **Wie wird Seitenwart angestoßen?** *Über Besucher* reicht für Live-Seiten mit Besuchern. Im Wartungsmodus oder bei wenig Besuchern *Eigener Cronjob* oder *Cron-Dienst* wählen: Seitenwart zeigt dann seine Cron-Adresse (mit geheimem Schlüssel, funktioniert auch im Wartungsmodus) und Beispiele. Wer mehrere Seiten betreut, lädt dort das **Verteiler-Skript** herunter: ein Cronjob stößt damit alle Seiten an. Schritt für Schritt: [Abschnitt 3](#3-cronjob-einrichten-eigener-oder-externer).

### Reiter „Sicherheit“
- **Auf bekannte Sicherheitslücken prüfen** (ab 1.3.0, Standard Ja): Etwa einmal am Tag lädt Seitenwart eine öffentliche Liste aus diesem Projekt und vergleicht sie auf der Seite mit den installierten Erweiterungen. **Welche Erweiterungen installiert sind, wird nirgendwohin übertragen.**
  - *Rot:* Die installierte Version ist betroffen. Seitenwart zeigt Stufe, Einzelheiten und ob ein Update die Lücken schließt.
  - *Gelb:* Der Name passt, der Hersteller ließ sich aber nicht bestätigen. Bitte prüfen; trifft es nicht zu, „ausblenden“.
  - *Grün:* Keine **gemeldete** Lücke. Lücken, die noch niemand gemeldet hat, kann Seitenwart nicht kennen.
  - Auch deaktivierte Erweiterungen werden geprüft, weil ihre Dateien weiter auf dem Server liegen.
- **Sicherheits-Scan:** einschalten und speichern. Der erste Scan legt den sauberen Stand an und zeigt gefundene Warnzeichen. Danach täglich ab der eingestellten Stunde.
- Gemeldet werden neue, geänderte und gelöschte Code-Dateien, Warnzeichen (z. B. PHP-Dateien in `images/`, verschleierter Code), neue Super User, neue geplante Aufgaben und neue fremde Adressen in Inhalten.
- Eigene Änderungen: prüfen und mit **Alle Meldungen übernehmen** (oder Auftrag `stand_uebernehmen`) bestätigen. Ordner, an denen man gerade arbeitet, unter **Ordner ausnehmen** eintragen (einer pro Zeile, z. B. `plugins/system/meinplugin`). Dort werden Änderungen nicht gemeldet, Warnzeichen aber weiter geprüft. Installationen über Joomla übernimmt Seitenwart selbst.
- **Mail bei Auffälligkeiten:** nur bei neuen Funden.
- **Dashboard:** Im Bereich „System“ zeigt eine Kachel den Stand: grün = sauber (mit Zeit des letzten Scans), gelb = überfällig oder noch kein Scan, rot = offene Meldungen. Ein Klick öffnet das Ergebnis, ohne das Plugin zu sperren.

### Reiter „Backups“
- **Backup-Programm:**
  - *Automatisch:* Akeeba Backup, wenn es installiert ist, sonst keins.
  - *Akeeba Backup* (Core reicht): Seitenwart findet die Backups und kann vor Updates selbst eins starten. Für regelmäßige Backups zusätzlich die Aufgabe **„Seitenwart: Akeeba-Backup erstellen“** anlegen, z. B. täglich um 3 Uhr.
  - *Anderes Programm:* Seitenwart findet die Archive (`.jpa`, `.jps`, `.zip`, auch mehrteilig) im **Backup-Ordner**, kann aber selbst keine Backups starten. Vor Updates muss dann ein Backup vorhanden sein, das jünger ist als die eingestellte Stundenzahl (Standard 24).
  - *Keins:* keine Backups. Updates nur mit `"backup_vorher": false`.
- **Vor Updates immer Backup:** Ja (empfohlen).
- **Alte Backups auf dem Server löschen:** Standard Nein, dann löscht Seitenwart nie etwas. Bei Ja: **Anzahl behalten** eintragen (z. B. 3). Nach jedem neuen Backup werden die Archivdateien älterer Akeeba-Backups gelöscht; der Eintrag in Akeebas Liste bleibt. Das neueste Backup bleibt immer.

### Reiter „Ablage“ (optional)
- **Backups zusätzlich kopieren nach:** *Keine Ablage*, *Google Drive* oder *Nextcloud / WebDAV*.
- **Passwort für die Verschlüsselung:** setzen und **gut aufbewahren**. Ohne dieses Passwort lässt sich kein Backup aus der Ablage wiederherstellen.
- **Aufbewahren:** so viele neueste Backups dieser Seite bleiben in der Ablage.

So sieht die Ablage aus:
```
Website-Backups/
├── meine-seite.de/
│   ├── meine-seite.de_2026-12-15_0300.jpa.enc
│   └── …
└── andere-seite.de/
    └── …
```

#### Nextcloud / WebDAV
- **WebDAV-Adresse:** bei Nextcloud `https://cloud.example.de/remote.php/dav/files/BENUTZER/` (steht in Nextcloud unter Dateien → Einstellungen → WebDAV). Bei anderen WebDAV-Speichern die Adresse des Ordners.
- **Benutzername** und **Passwort**, bei Nextcloud am besten ein eigenes App-Passwort (Einstellungen → Sicherheit).
- **Hochladen:** *Automatisch* erkennt Nextcloud an der Adresse. Nextcloud lädt große Dateien in Stücken über mehrere Durchgänge. Einfaches WebDAV schickt jede Datei in einem Stück und braucht bei großen Backups genug PHP-Laufzeit.
- Speichern, dann **Verbindung testen**.

#### Google Drive (einmal einrichten, gilt für alle Seiten)
1. <https://console.cloud.google.com> öffnen, ein **neues Projekt** anlegen, z. B. „Seitenwart“.
2. **APIs & Dienste → Bibliothek** → „Google Drive API“ → **Aktivieren**.
3. **Google Auth Platform** öffnen: App-Name „Seitenwart“, deine E-Mail, Zielgruppe **Extern**. Unter **Branding** die Startseite deiner Website, den Link zur Datenschutzerklärung und deine Domain eintragen. Dann unter **Zielgruppe** auf **App veröffentlichen**.
   Im Status „Test“ läuft die Verbindung nach 7 Tagen ab. Seitenwart braucht nur das Recht `drive.file` (nur selbst angelegte Dateien), das Google als unkritisch einstuft. Ist „App veröffentlichen“ ausgegraut, geht es vorerst auch im Status „Test“ mit dir als Testnutzer; dann alle 7 Tage neu verbinden.
4. **Clients → Client erstellen:** Typ **Webanwendung**. Unter **Autorisierte Weiterleitungs-URIs** pro Seite die Adresse eintragen, die in den Seitenwart-Einstellungen angezeigt wird:
   `https://www.deine-seite.de/administrator/index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&action=callback`
5. **Client-ID** und **Clientschlüssel** in Seitenwart eintragen, speichern, **Mit Google Drive verbinden**.

---

## 3. Cronjob einrichten (eigener oder externer)

**Wann nötig?** Mit *Über Besucher* läuft Seitenwart nur, wenn jemand die Seite aufruft. Ein Cronjob ruft Seitenwart dagegen nach Uhr auf. Das ist nötig bei Seiten im **Wartungsmodus** und sinnvoll bei Seiten mit wenig Besuchern, sonst fallen z. B. nächtliche Sicherheits-Scans aus. Für normale Live-Seiten mit Besuchern braucht man keinen.

### Schritt 1: Cron-Adresse holen (immer)

1. **System → Plugins → „System - RF Seitenwart“ → Reiter „Anstoß (Cronjob)“** öffnen.
2. Bei **„Wie wird Seitenwart angestoßen?“** *Eigener Cronjob beim Hoster* oder *Externer Cron-Dienst* wählen und **speichern**.
3. Die angezeigte **Cron-Adresse** kopieren. Sie sieht so aus:
   ```
   https://www.deine-seite.de/index.php?seitenwart=cron&key=GEHEIMER-SCHLUESSEL
   ```
4. Mit **„Schließen“** (oder „Speichern & Schließen“) verlassen, sonst bleibt das Plugin gesperrt und erscheint unter „Globales Freigeben“.

Die Adresse enthält einen geheimen Schlüssel. Nicht veröffentlichen und nicht weitergeben.

### Schritt 2: Eine Variante wählen

**A. Cronjob beim Hoster (Beispiel ALL-INKL)**
1. Im KAS anmelden → **Tools → Cronjobs** → neuen Cronjob anlegen.
2. Als Ziel die Cron-Adresse eintragen, Intervall **alle 15 Minuten**, speichern.

Bei anderen Hostern mit Cronjob-Menü geht es genauso: Adresse eintragen, Intervall wählen. Nicht jeder Tarif enthält Cronjobs.

**B. Externer Cron-Dienst (Beispiel [cron-job.org](https://cron-job.org))**, wenn der Hoster keine Cronjobs anbietet
1. Kostenloses Konto anlegen → neuen Cronjob erstellen.
2. Als URL die Cron-Adresse eintragen, Zeitplan **alle 15 Minuten**, speichern.
3. cron-job.org bricht nach **30 Sekunden** ab und meldet dann einen Fehler. Deshalb in Seitenwart im Reiter „Allgemein“ **„Arbeitszeit pro Durchgang (Sekunden)“ auf 10** stellen. Lange Arbeiten wie Backups verteilen sich dann auf mehr Durchgänge.

Der Dienst kennt damit die geheime Adresse. Wer das nicht möchte, nimmt Variante A oder C.

**C. Eigener Server mit Kommandozeile (crontab)**
```
*/15 * * * * curl -s "https://www.deine-seite.de/index.php?seitenwart=cron&key=GEHEIMER-SCHLUESSEL" >/dev/null
```

### Mehrere Seiten mit einem einzigen Cronjob

1. Auf **jeder** Seite Schritt 1 ausführen und die Cron-Adresse notieren.
2. Auf einer der Seiten im Reiter „Anstoß (Cronjob)“ unter **„Mehrere Seiten betreuen?“** das **Verteiler-Skript** herunterladen. Die Adresse dieser Seite steht schon darin.
3. Die Datei `seitenwart-verteiler.php` in einem Texteditor öffnen und bei `$SEITEN` die übrigen Adressen ergänzen, eine pro Zeile:
   ```php
   $SEITEN = [
       'https://www.seite-1.de/index.php?seitenwart=cron&key=…',
       'https://www.seite-2.de/index.php?seitenwart=cron&key=…',
   ];
   ```
4. Die Datei per FTP in einen Ordner auf einem Webspace mit PHP legen.
5. **Einen** Cronjob nach Variante A, B oder C für diese Adresse anlegen. `SCHLUESSEL` ist der Wert, der im Skript bei `$SCHLUESSEL` steht:
   ```
   https://www.deine-seite.de/ORDNER/seitenwart-verteiler.php?k=SCHLUESSEL
   ```

Das Skript stößt alle Seiten gleichzeitig an, auch Seiten bei anderen Hostern. Es enthält alle geheimen Adressen, gehört also nicht in ein öffentliches Git-Projekt.

### Prüfen, ob es läuft

- **Sofort testen:** die Cron-Adresse im Browser öffnen.

  | Antwort | Bedeutung |
  |---|---|
  | `Seitenwart: ok` | Alles in Ordnung. Steht „geht beim nächsten Aufruf weiter“ dabei, ist noch Arbeit übrig. |
  | `Seitenwart: zu früh …` | Der letzte Aufruf ist weniger als 60 Sekunden her. Kurz warten. |
  | `Seitenwart: Kein Zugriff` | Der Schlüssel stimmt nicht. Adresse neu kopieren. |

- **Nach 15 Minuten:** Im Reiter „Anstoß (Cronjob)“ steht „Zuletzt aufgerufen“ (Uhrzeit in UTC).
- **Dauerhaft:** Wird die Cron-Adresse einen Tag lang nicht aufgerufen, warnt Seitenwart im Status. Ein überfälliger Scan erscheint gelb in der Dashboard-Kachel.

Der Cronjob startet nur Seitenwart. Andere geplante Aufgaben von Joomla laufen damit nicht; dafür bei Bedarf unter **System → Geplante Aufgaben → Optionen** den Webcron einschalten.

---

## 4. Backup aus der Ablage wiederherstellen

1. Die Dateien des gewünschten Backups herunterladen. Mehrteilige Backups bestehen aus mehreren Dateien (`.j01.enc`, `.j02.enc`, …, `.jpa.enc`), dann alle.
2. Entschlüsseln (nur bei `.enc`-Dateien), am PC mit Python:
   ```
   pip install pynacl
   python seitenwart_entschluesseln.py ORDNER
   ```
   oder auf dem Server per SSH mit PHP:
   ```
   php seitenwart-entschluesseln.php datei.jpa.enc
   ```
   Beide Programme liegen im Ordner `tools`, fragen nach dem Passwort und prüfen, ob die Datei vollständig und unverändert ist.
3. Wie gewohnt wiederherstellen, bei Akeeba-Archiven mit **Akeeba Kickstart**.

---

## 5. Hinweise und Grenzen

- **Updates von Seitenwart:** Ab 1.1.4 fragt Joomla bei GitHub nach neuen Seitenwart-Versionen (`updates.xml`). Sie erscheinen unter **System → Updates** und lassen sich per Auftrag `updates_einspielen` einspielen (z. B. `"nur": ["pkg_rf_seitenwart"]`). Das eigene Update kommt immer zuletzt; der Auftrag wird im Durchgang danach abgeschlossen.
- **Umzug auf einen anderen Server:** Seitenwart merkt ab 1.1.3, wenn sich Ordner oder Datenbank der Seite geändert haben, und verwirft einen halbfertigen Auftrag vom alten Standort. Der erste Durchgang nach dem Umzug räumt nur auf, neue Aufträge starten ab dem zweiten. Ab 1.1.4 stellt Seitenwart außerdem einen Akeeba-Backup-Ordner, den es auf dem neuen Server nicht gibt, auf den Standard-Ordner zurück.
- **Akeeba-Backup automatisch erstellen** nutzt intern das Backup-Modell von Akeeba Backup 10 (getestet mit Core 10.4 und 10.5). Klappt es mit einer anderen Version nicht, steht im Status eine klare Meldung, und Updates mit „Backup vorher“ werden abgelehnt.
- **Platz auf dem Webspace:** Beim Verschlüsseln entsteht kurz eine Kopie des Backups im `tmp`-Ordner; sie wird nach dem Hochladen gelöscht.
- **Datenschutz:** Backups enthalten personenbezogene Daten. Mit Verschlüsselung sieht der Speicheranbieter nur unlesbare Dateien. Ob das ohne Auftragsverarbeitungsvertrag reicht, muss jeder selbst prüfen; eine eigene Nextcloud vermeidet die Frage.
- **Protokoll:** `administrator/logs/rf_seitenwart.php`.
- **Ein verseuchtes Backup bleibt verseucht.** Die Kopie in der Ablage schützt vor Datenverlust, nicht vor einer Hintertür, die schon im Backup steckt.

## Technik

- Lückenliste: `sicherheit/schwachstellen.json`, gebaut mit `tools/schwachstellen_liste.py` aus den CVE-Meldungen des Joomla-Projekts ([cvelistV5](https://github.com/CVEProject/cvelistV5)). Eine GitHub Action aktualisiert sie zweimal am Tag; dafür ist keine neue Seitenwart-Version nötig. Heißt eine Erweiterung in Joomla anders als in der Meldung, steht die Zuordnung in `sicherheit/zuordnung.json`.
- Bibliothek `lib_rf_seitenwart` (Namespace `Rfleischer\RfSeitenwart`), Plugins „System - RF Seitenwart“ (Einstellungen, Google-Anmeldung, Sofort-Lauf) und „Aufgabe - RF Seitenwart“ (Aufgaben für den Joomla-Aufgabenplaner).
- Verschlüsselung mit libsodium (XChaCha20-Poly1305 secretstream, Schlüssel aus dem Passwort über Argon2id), Format `SEITENWART-ENC1`. Verschlüsseln und Hochladen lassen sich unterbrechen und laufen beim nächsten Durchgang weiter.
- Updates werden mit Joomlas eigenem Installer eingespielt (dieselbe Funktion wie System → Update → Erweiterungen).
- Ablagen sind austauschbar (`Storage\Target`); Google Drive über die Drive-API v3 mit Resumable Upload, Nextcloud über Chunked Upload v2, sonst WebDAV-PUT.

## Selbst bauen

```
./build.sh
```
erzeugt `dist/pkg_rf_seitenwart_<version>.zip`.

## Änderungen

Siehe [CHANGELOG.md](CHANGELOG.md).
