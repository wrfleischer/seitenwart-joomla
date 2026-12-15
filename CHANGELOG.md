# Änderungen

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
