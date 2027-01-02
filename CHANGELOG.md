# Änderungen

## 2.0.1 – 2027-01-02
- **Mehrere Updates in einem Auftrag:** Joomla ordnete dem zuletzt aktualisierten Paket auch die Erweiterungen der Updates davor zu (`package_id`). Beim Deinstallieren dieses Pakets hätten sie mit verschwinden können. Seitenwart beginnt jetzt jedes Update mit einem frischen Joomla-Installer. Bereits falsche Zuordnungen werden nicht verändert. Für Updates von Hand im Backend gilt die Korrektur nicht: dort einzeln anhaken.
- **Übernahme aus 1.x nach einem zurückgespielten Backup:** Lief 2.0.0 schon einmal auf der Seite, blieben deren Tabellen nach dem Zurückspielen eines Backups mit 1.x stehen. Die Installation hielt die Übernahme dann für erledigt, und beide Fassungen waren eingeschaltet. Jetzt wird wieder alles aus 1.x übernommen und die alte Fassung ausgeschaltet.

## 2.0.0 – 2027-01-02
- **Neuer Name RF Seitenwart**, auch technisch (`rf_seitenwart`), damit es keine Verwechslung mit Erweiterungen anderer Anbieter gibt.
- Für Joomla ist das eine neue Erweiterung und wird einmal von Hand installiert. Dabei übernimmt sie alles aus Seitenwart 1.x und schaltet die alte Fassung aus: Einstellungen, Ablage, geplante Aufgaben, Aufträge, Cron-Schlüssel und den Stand des Sicherheits-Scans. Klappt das nicht, bleibt die alte eingeschaltet.
- Unverändert: Cron-Adressen und Verteiler-Skript, die Beiträge „Seitenwart – Status“ und „Seitenwart – Aufträge“, alle Aktionen, verschlüsselte Backups.
- Selbst-Update per Auftrag jetzt mit `"nur": ["pkg_rf_seitenwart"]`.

## 1.3.0 – 2026-12-28
- **Warnung vor bekannten Sicherheitslücken (neu, Reiter „Sicherheit“, standardmäßig an):** Seitenwart vergleicht Joomla und die installierten Erweiterungen (auch deaktivierte) mit den Sicherheitslücken, die das Joomla-Projekt im CVE-Programm veröffentlicht. Gemeldet wird nur, was installiert ist und dessen Version betroffen ist.
  - Die Liste wird in diesem GitHub-Projekt zweimal am Tag erneuert und etwa einmal am Tag geladen. Der Vergleich läuft auf der Seite, die Liste der installierten Erweiterungen wird nicht übertragen.
  - Zu jedem Fund: Stufe, Hinweis „wird aktiv ausgenutzt“, betroffene Versionen, Link zur Meldung und ob ein vorhandenes Update die Lücken schließt.
  - Zweite Kachel im Dashboard, rote Meldung im Backend, Mail bei neuen Funden (gleiche Mail-Einstellung wie der Scan), Status unter `luecken`.
  - Passt der Name, aber nicht der Hersteller, erscheint der Fund gelb als „Zuordnung unsicher“ und lässt sich ausblenden.
  - Neue Aufträge `luecken_pruefen` und `luecke_ausblenden`.
- Installationsskript: Die Bereinigung der kurz vergebenen Nummer 1.3.0 (26.12.) ist entfallen, sie hätte die echte 1.3.0 gestört.

## 1.2.4 – 2026-12-26
- **Geplante Aufgabe wird selbst angelegt:** Fehlt „Seitenwart: Wartung“ und ist „Über Besucher“ eingestellt, legt Seitenwart die Aufgabe beim nächsten Seitenaufruf an (alle 15 Minuten), auch nach einem Update. Vorher lief der tägliche Sicherheits-Scan ohne diese Aufgabe nicht, und niemand wurde gewarnt. Eine ausgeschaltete oder gelöschte Aufgabe wird nicht neu angelegt, nur gemeldet.
- **Kachel im Dashboard** (Bereich „System“): grün = sauber mit Zeit des letzten Scans, gelb = überfällig oder noch kein Scan, rot = offene Meldungen. Der Klick öffnet eine Ergebnisseite, die das Plugin nicht sperrt (kein Eintrag bei „Globales Freigeben“).
- **Überfälliger Scan:** Ist der tägliche Scan mehr als 6 Stunden zu spät, steht das in der Kachel, in den Einstellungen und im Status (`sicherheit.ueberfaellig`); wird er nachgeholt, gibt es eine Meldung.
- Status `anstoss`: neues Feld `aufgabe` (aktiv, aus, fehlt) und Warnung, wenn Besucher Seitenwart nicht anstoßen können (Aufgabe fehlt oder ist aus, Lazy Scheduler aus).

## 1.2.3 – 2026-12-25
- Sicherheits-Scan: Ausgenommene Ordner werden weiter auf Warnzeichen geprüft (z. B. versteckter Schadcode), nur neue und geänderte Dateien werden dort nicht mehr gemeldet. Übernommene Warnzeichen kommen nicht erneut, solange sich die Datei nicht ändert.
- Hinweis bei „Ordner ausnehmen“ deutlicher: ein Ordner pro Zeile (oder mit Kommas), mit Beispielen.
- Die Einstellung „Wie wird Seitenwart angestoßen?“ mit Cron-Adresse und Verteiler-Skript hat jetzt einen eigenen Reiter **„Anstoß (Cronjob)“**.

## 1.2.2 – 2026-12-25
- Sicherheits-Scan: Installationen und Updates werden zuverlässiger erkannt und übernommen. Zusätzlich zu den Joomla-Ereignissen merkt sich Seitenwart jedes Update, das es per Auftrag einspielt, und liest das Joomla-Aktionsprotokoll (Installationen, Updates und Deinstallationen im Backend). Vorher wurde das eigene Update von 1.2.0 auf 1.2.1 als „geänderte Datei“ gemeldet.

## 1.2.1 – 2026-12-25
- Sicherheits-Scan: Der tägliche Scan läuft jetzt schon in der Nacht nach einem Scan am Tag (vorher mussten mindestens 20 Stunden dazwischen liegen, dadurch fiel ein Tag aus). Mindestabstand jetzt 6 Stunden.
- Auf der Testseite geprüft: erster Scan 7.809 Code-Dateien in etwa einer Sekunde ohne Fehlalarm; ein unveröffentlichtes Modul mit fremdem Skript wurde als „neue fremde Adresse in Inhalten“ gemeldet.

## 1.2.0 – 2026-12-25
- **Sicherheits-Scan (neu, Reiter „Sicherheit“, standardmäßig aus):**
  - Vergleicht Code-Dateien (PHP, JavaScript, `.htaccess` u. a.) mit einem sauberen Stand. Gespeichert wird nur ein Fingerabdruck pro Datei in der eigenen Tabelle `#__seitenwart_scan`, keine Kopien. Der erste Scan legt den Stand an.
  - Sucht allgemeine Warnzeichen: PHP-Dateien in `images/` und `tmp/`, verschleierter Code (`eval` mit Dekodierung), Ausführen von Eingaben, sehr lange verschlüsselte Blöcke, Namen bekannter Hintertüren. Gegen den Joomla-Quellcode geprüft: keine Fehlalarme.
  - Prüft die Datenbank: neue Super User (auch über Untergruppen), neue geplante Aufgaben, neue fremde Adressen (Skripte, Stylesheets, iframes) in Beiträgen, Modulen und SP Page Builder.
  - Installationen, Updates und Deinstallationen über Joomla werden automatisch übernommen und als „übernommen“ aufgeführt.
  - Meldungen bleiben offen, bis sie übernommen werden: Knopf „Alle Meldungen übernehmen“ oder Auftrag `stand_uebernehmen` (optional `"nur": "Ordner"` oder `"datenbank"`). Ordner lassen sich ausnehmen.
  - Ergebnis im Status (`sicherheit`), rote Warnung im Backend für Super User (Dashboard, Plugins), Mail nur bei neuen Funden.
  - Läuft täglich ab der eingestellten Stunde in kurzen Abschnitten innerhalb der normalen Seitenwart-Durchgänge; Auftrag `sicherheit_scannen` oder Knopf „Jetzt scannen“ startet sofort.
- **„Wie wird Seitenwart angestoßen?“** (Reiter „Allgemein“): Über Besucher, eigener Cronjob oder Cron-Dienst. Für Cronjobs hat Seitenwart eine eigene Cron-Adresse mit Schlüssel (`index.php?seitenwart=cron&key=…`), die auch im Wartungsmodus funktioniert. Angezeigt werden die Adresse, Beispiele (ALL-INKL, crontab, cron-job.org), der letzte Aufruf und – aufklappbar – „Mehrere Seiten betreuen?“ mit herunterladbarem Verteiler-Skript (ein Cronjob für mehrere Seiten).
- Warnung in den Einstellungen und im Status, wenn die Seite im Wartungsmodus ist und kein Cronjob läuft, oder wenn die Cron-Adresse seit einem Tag nicht aufgerufen wurde.

## 1.1.6 – 2026-12-25
- **Gesperrte Einträge im Status:** Seitenwart meldet unter `aufraeumen_joomla.gesperrt`, was „Globales Freigeben“ anzeigen würde: Anzahl pro Tabelle und bis zu 20 Einträge mit Titel, Benutzer und Zeitpunkt. Seitenwart gibt nie von selbst frei.
- Neuer Auftrag `freigeben` (optional `"nur": ["#__content", …]`): gibt gesperrte Einträge frei, genau wie der Knopf „Freigeben“ unter System → Globales Freigeben.
- **Nachinstallationshinweise im Status:** `aufraeumen_joomla.nachinstallationshinweise` listet die Hinweise, die Joomla im Dashboard zeigen würde. Sie werden nur angezeigt, nicht ausgeblendet.
- Die Zusammenfassung „x auf dem Server“ zählt nur noch Backups, deren Archivdateien noch da sind (vorher auch Einträge ohne Dateien).

## 1.1.5 – 2026-12-25
- **Alte Backups auf dem Server löschen (optional):** Neuer Schalter im Reiter „Backups“: „Alte Backups auf dem Server löschen“ (Standard Nein). Bei Ja erscheint „Anzahl behalten“ (Standard 3). Nach jedem neuen Akeeba-Backup werden dann die Archivdateien älterer Backups gelöscht. Der Eintrag in der Akeeba-Liste bleibt stehen (wie bei Akeebas eigener Quote), Akeeba selbst und seine Einstellungen bleiben unberührt. Das neueste Backup wird nie gelöscht; Backups, die noch in die Ablage kopiert werden, werden übersprungen.
- Neuer Auftrag `backups_aufraeumen` (optional `"behalten": Zahl`). Wird abgelehnt, solange der Schalter auf Nein steht.
- Status zeigt unter `backups.aufraeumen`, ob Aufräumen an ist und wie viele Backups bleiben.

## 1.1.4 – 2026-12-25
- **Updates direkt von GitHub:** Seitenwart bringt einen eigenen Update-Server mit (`updates.xml` in diesem Projekt). Neue Versionen erscheinen in Joomla unter System → Updates und lassen sich per Auftrag `updates_einspielen` einspielen, auf allen Seiten ohne Hochladen von Hand. Nicht im offiziellen Joomla-Verzeichnis (JED).
- **Selbst-Update sicher:** Das eigene Update kommt immer als letztes dran. Danach endet der Durchgang; der nächste Durchgang (schon mit dem neuen Code) prüft die Startseite und schließt den Auftrag ab.
- **Akeeba-Backup-Ordner nach Umzug:** Zeigt das Akeeba-Profil auf einen Backup-Ordner, den es auf diesem Server nicht gibt (z. B. der Pfad des alten Hosters), stellt Seitenwart ihn vor dem Backup auf den Standard-Ordner `[DEFAULT_OUTPUT]` zurück und schreibt das ins Protokoll. Ein vorhandener Ordner wird nie geändert.

## 1.1.3 – 2026-12-24
- **Umzug wird erkannt:** Hat sich der Ordner oder die Datenbank der Seite geändert, verwirft Seitenwart einen halbfertigen Auftrag vom alten Standort (Status „verworfen“). Neue Aufträge starten im nächsten Durchgang. Vorher wurde der alte Auftrag mit den Pfaden des alten Servers fortgesetzt.
- Nach einem beendeten oder fehlgeschlagenen Akeeba-Backup startet das nächste erst im folgenden Durchgang, damit keine alten Einstellungen im Speicher bleiben.
- Meldet Akeeba einen Fehler mit Ausgabeordner oder Zwischendateien, startet Seitenwart das Backup eines Auftrags einmal von selbst neu.
- Meldung nach der Installation passt jetzt zu Version 1.1 (kein Hinweis mehr auf Google-Zugang als Pflicht). Bei einem Update erscheint nur noch „Seitenwart wurde aktualisiert“.
- Anleitung: Seitenwart ist an keine bestimmte KI gebunden; beschrieben sind MCP-fähige Assistenten, die Joomla-Web-Services-API und die Bedienung von Hand.

## 1.1.2 – 2026-12-15
- Die beiden Seitenwart-Beiträge werden beim ersten Seitenaufruf im Frontend automatisch angelegt; das Öffnen der Einstellungen ist nicht mehr nötig.
- Die Beiträge bekommen die Standard-Workflow-Stufe und erscheinen dadurch in der Beitragsliste und in der Web-Services-API (vorher unsichtbar). Bestehende Beiträge werden beim nächsten Durchgang nachgetragen.
- Prüfung nach Updates: Im Wartungsmodus gilt die Antwort 503 (Wartungsseite) nicht mehr als Fehler.
- Im Einsatz auf sechs Seiten getestet: Akeeba-Backup per Auftrag (bis 1,7 GB), Updates per Auftrag mit Backup vorher.

## 1.1.1 – 2026-12-15
- Nach dem Schreiben des Status wird der Antwort-Cache von „MCP Server for Joomla“ geleert, damit ein KI-Assistent sofort den neuen Status liest (vorher bis zu 60 Sekunden alter Stand).
- Beschriftung „Aufträge aus Drive annehmen“ → „Aufträge annehmen“.
- Auf der ersten echten Seite getestet (Joomla 6.2.2, PHP 8.5, MySQL 8.4, Wartungsmodus): Beiträge anlegen, Status schreiben, Auftrag „updates_suchen“ über den Beitrag.

## 1.1.0 – 2026-12-15
- **Status und Aufträge ohne Cloud:** Statt `status.json`/`auftrag.json` in Google Drive nutzt Seitenwart jetzt zwei unveröffentlichte Joomla-Beiträge („Seitenwart – Status“ und „Seitenwart – Aufträge“). Status, Update-Prüfung, Aufträge und Updates funktionieren damit auf jeder Seite, auch ohne Google Drive.
- Aufträge zählen nur, wenn ein Super User den Auftrags-Beitrag zuletzt gespeichert hat.
- Der Aufruf des Auftrags-Beitrags im Frontend startet Seitenwart sofort (auch unveröffentlicht und im Wartungsmodus). Der separate Auslöser-Beitrag entfällt (eine alte Einstellung wird weiter beachtet).
- **Backup-Programm wählbar:** Automatisch, Akeeba Backup, anderes Programm (Archive in einem Ordner) oder keins. Mit einem anderen Programm muss vor Updates ein ausreichend neues Backup vorhanden sein.
- **Ablage wählbar und optional:** keine, Google Drive oder Nextcloud/WebDAV (Nextcloud mit Chunked Upload über mehrere Durchgänge, sonst WebDAV-PUT). Knopf „Verbindung testen“.
- Einstellungen neu gegliedert in „Allgemein“, „Backups“ und „Ablage“.
- Beim Update von 1.0 bleiben bereits hochgeladene Backups erhalten und werden nicht doppelt hochgeladen.

## 1.0.0 – 2026-12-15
- Erste Version: Akeeba-Backups verschlüsselt nach Google Drive, Status und Aufträge über Dateien in Drive, Updates per Auftrag, Entschlüsselungs-Programme.
