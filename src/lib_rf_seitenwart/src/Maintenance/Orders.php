<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Maintenance;

use Rfleischer\RfSeitenwart\Akeeba\AkeebaBridge;
use Rfleischer\RfSeitenwart\Backup\BackupTool;
use Rfleischer\RfSeitenwart\Backup\Cleanup;
use Rfleischer\RfSeitenwart\Backup\Uploader;
use Rfleischer\RfSeitenwart\Channel\ArticleChannel;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\Security\Vulnerabilities;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Orders ("Aufträge") arrive through the article "Seitenwart – Aufträge" on the site itself.
 *
 * Seitenwart never rewrites that article (so it never overwrites a new order that was added at the
 * same moment). It remembers which order IDs it handled and reports results in the status article.
 *
 * Long orders (backup, updates) run as a job over several runs; only one job runs at a time.
 */
final class Orders
{
    public const ACTIONS = [
        'status_aktualisieren' => 'Status sofort neu schreiben',
        'updates_suchen'       => 'Alle Update-Server jetzt fragen',
        'backup_erstellen'     => 'Backup erstellen (nur mit Akeeba Backup), danach in die Ablage kopieren',
        'backups_hochladen'    => 'Fehlgeschlagene Uploads neu versuchen und Upload anstoßen',
        'updates_einspielen'   => 'Erweiterungs-Updates einspielen (optional "nur": [...], "backup_vorher": true/false)',
        'backups_aufraeumen'   => 'Alte Backups auf dem Server löschen, die neuesten bleiben (optional "behalten": Zahl)',
        'sicherheit_scannen'   => 'Sicherheits-Scan jetzt starten (läuft über mehrere Durchgänge)',
        'stand_uebernehmen'    => 'Offene Meldungen des Sicherheits-Scans als in Ordnung übernehmen (optional "nur": "Ordner" oder "datenbank")',
        'luecken_pruefen'      => 'Liste der bekannten Sicherheitslücken neu laden und mit den installierten Erweiterungen vergleichen',
        'luecke_ausblenden'    => 'Gemeldete Lücken ausblenden, z. B. bei falscher Zuordnung ("nur": ["CVE-…"]; "wieder_anzeigen": true zeigt alle wieder)',
        'freigeben'            => 'Gesperrte Einträge freigeben wie „Globales Freigeben“ (optional "nur": ["#__content", …])',
    ];

    private const UPDATE_ACTIONS = ['updates_einspielen'];

    /** True after Seitenwart replaced its own files in this PHP process: nothing else may run now. */
    public static bool $selfUpdated = false;


    /** Reads new orders, runs quick ones, starts long ones, continues a running job. */
    public function run(float $deadline): void
    {
        $this->continueJob($deadline);

        if (self::$selfUpdated || !Config::bool('allow_orders', true)) {
            return;
        }

        $read = ArticleChannel::readOrders();

        if ($read['fehler'] !== null) {
            if (State::get('orders.read_error') !== $read['fehler']) {
                Log::warning($read['fehler']);
                State::set('orders.read_error', $read['fehler']);
            }

            return;
        }

        State::delete('orders.read_error');
        $done = State::get('orders.done', []);

        foreach ($read['auftraege'] as $order) {
            if (!\is_array($order) || empty($order['id']) || empty($order['aktion'])) {
                continue;
            }

            $order['id'] = mb_substr((string) $order['id'], 0, 80);

            if (\in_array($order['id'], $done, true)) {
                continue;
            }

            // A long job is running: the next orders wait for it.
            if (\is_array(State::get('orders.job'))) {
                break;
            }

            $this->handle($order);

            if (self::$selfUpdated) {
                break;
            }

            $done   = State::get('orders.done', []);
            $done[] = $order['id'];
            State::set('orders.done', \array_slice($done, -200));

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        if (!self::$selfUpdated) {
            $this->continueJob($deadline);
        }
    }

    private function handle(array $order): void
    {
        $action = (string) $order['aktion'];

        if (!isset(self::ACTIONS[$action])) {
            if ($action === 'joomla_update') {
                $this->result($order, 'abgelehnt', 'Joomla-Kern-Updates spielt Seitenwart nicht ein. Bitte im Backend unter System → Joomla aktualisieren (vorher Backup).');
            } else {
                $this->result($order, 'abgelehnt', 'Unbekannte Aktion "' . $action . '". Erlaubt: ' . implode(', ', array_keys(self::ACTIONS)));
            }

            return;
        }

        if (\in_array($action, self::UPDATE_ACTIONS, true) && !Config::bool('allow_updates', false)) {
            $this->result($order, 'abgelehnt', 'Updates per Auftrag sind auf dieser Seite nicht freigegeben (Seitenwart-Einstellungen → "Updates per Auftrag erlauben").');

            return;
        }

        switch ($action) {
            case 'status_aktualisieren':
                $this->result($order, 'erledigt', 'Status wurde neu geschrieben.');
                break;

            case 'updates_suchen':
                UpdateService::check(true);
                $list = UpdateService::available();
                $this->result($order, 'erledigt', \count($list['erweiterungen']) . ' Erweiterungs-Update(s) gefunden' . ($list['joomla'] ? ', Joomla ' . $list['joomla']['neu'] . ' verfügbar' : '') . '.');
                break;

            case 'backups_hochladen':
                $uploader = new Uploader();
                $count    = $uploader->retryFailed();
                $this->result($order, 'erledigt', \Rfleischer\RfSeitenwart\Storage\Targets::active() === null
                    ? 'Es ist keine Ablage eingestellt, die Backups bleiben auf dem Server.'
                    : ($count ? $count . ' fehlgeschlagene Datei(en) neu eingereiht.' : 'Upload angestoßen.'));
                break;

            case 'backup_erstellen':
                $this->startJob($order, ['phase' => 'backup', 'backup_vorher' => true]);
                break;

            case 'sicherheit_scannen':
                if (!\Rfleischer\RfSeitenwart\Security\Scanner::enabled()) {
                    $this->result($order, 'abgelehnt', 'Der Sicherheits-Scan ist auf dieser Seite ausgeschaltet (Seitenwart-Einstellungen → Sicherheit).');
                    break;
                }

                \Rfleischer\RfSeitenwart\Security\Scanner::request();
                $this->result($order, 'erledigt', 'Sicherheits-Scan angefordert, er läuft in den nächsten Durchgängen. Ergebnis im Status unter „sicherheit“.');
                break;

            case 'stand_uebernehmen':
                if (\Rfleischer\RfSeitenwart\Security\Scanner::running()) {
                    $this->result($order, 'abgelehnt', 'Gerade läuft ein Sicherheits-Scan. Bitte danach erneut stellen.');
                    break;
                }

                $n = \Rfleischer\RfSeitenwart\Security\Scanner::accept((string) ($order['nur'] ?? ''));
                $this->result($order, 'erledigt', $n . ' Meldung(en) als in Ordnung übernommen' . (!empty($order['nur']) ? ' (' . $order['nur'] . ')' : '') . '.');
                break;

            case 'luecken_pruefen':
                if (!Vulnerabilities::enabled()) {
                    $this->result($order, 'abgelehnt', 'Die Prüfung auf bekannte Sicherheitslücken ist auf dieser Seite ausgeschaltet (Seitenwart-Einstellungen → Sicherheit).');
                    break;
                }

                Vulnerabilities::request();
                Vulnerabilities::tick();
                $vuln = Vulnerabilities::status();
                $this->result(
                    $order,
                    $vuln['fehler'] ? 'fehler' : 'erledigt',
                    $vuln['fehler'] ?: $vuln['erweiterungen'] . ' Erweiterungen und Joomla geprüft: ' . $vuln['anzahl'] . ' mit bekannten Lücken, ' . $vuln['unsicher'] . ' unsicher. Einzelheiten im Status unter „luecken“.'
                );
                break;

            case 'luecke_ausblenden':
                if (!empty($order['wieder_anzeigen'])) {
                    $this->result($order, 'erledigt', Vulnerabilities::showAll() . ' ausgeblendete Lücke(n) werden wieder angezeigt.');
                    break;
                }

                $n = Vulnerabilities::hide(array_values((array) ($order['nur'] ?? [])));
                $this->result($order, $n ? 'erledigt' : 'abgelehnt', $n ? $n . ' Lücke(n) ausgeblendet, bis eine andere Version installiert wird.' : 'Keine der genannten Lücken ist gemeldet. Bitte "nur": ["CVE-…"] angeben.');
                break;

            case 'freigeben':
                $before = Housekeeping::checkouts(0);

                if ($before['anzahl'] === 0) {
                    $this->result($order, 'erledigt', 'Es ist nichts gesperrt.');
                    break;
                }

                $done = Housekeeping::checkin(array_values((array) ($order['nur'] ?? [])));
                $this->result($order, 'erledigt', $done['anzahl']
                    ? $done['anzahl'] . ' Eintrag/Einträge freigegeben (' . implode(', ', array_map(fn($t, $n) => $t . ': ' . $n, array_keys($done['tabellen']), $done['tabellen'])) . ').'
                    : 'Nichts freigegeben' . (($order['nur'] ?? []) ? ' (in den genannten Tabellen ist nichts gesperrt).' : '.'), $done['anzahl'] ? ['tabellen' => $done['tabellen']] : []);
                break;

            case 'backups_aufraeumen':
                if (!Cleanup::enabled()) {
                    $this->result($order, 'abgelehnt', 'Löschen alter Backups ist auf dieser Seite nicht freigegeben (Seitenwart-Einstellungen → Backups → „Alte Backups auf dem Server löschen“).');
                    break;
                }

                if (BackupTool::running() || \is_array(State::get('orders.job'))) {
                    $this->result($order, 'abgelehnt', 'Gerade läuft ein Backup oder Auftrag. Bitte danach erneut stellen.');
                    break;
                }

                $keep   = isset($order['behalten']) ? max(1, (int) $order['behalten']) : null;
                $result = Cleanup::run($keep);
                $this->result($order, $result['ok'] ? 'erledigt' : 'abgelehnt', $result['text'], $result['geloescht'] ? ['geloescht' => $result['geloescht'], 'frei_mb' => $result['frei_mb']] : []);
                break;

            case 'updates_einspielen':
                $this->startJob($order, [
                    'phase'         => 'pruefen',
                    'nur'           => array_values((array) ($order['nur'] ?? [])),
                    'backup_vorher' => (bool) ($order['backup_vorher'] ?? Config::bool('backup_before_update', true)),
                ]);
                break;
        }
    }

    private function startJob(array $order, array $job): void
    {
        $job += ['id' => $order['id'], 'aktion' => $order['aktion'], 'start' => gmdate('c'), 'offen' => [], 'ergebnisse' => []];
        State::set('orders.job', $job);
        $this->result($order, 'laeuft', 'Gestartet.');
        Log::info('Auftrag ' . $order['id'] . ' (' . $order['aktion'] . ') gestartet.');
    }

    /* ------------------------------------------------------------------ jobs */

    public function continueJob(float $deadline): void
    {
        $job = State::get('orders.job');

        if (!\is_array($job)) {
            return;
        }

        try {
            while (microtime(true) < $deadline && \is_array($job)) {
                $before = $job['phase'];
                $job    = $this->stepJob($job, $deadline);

                if (\is_array($job) && !empty($job['_halt'])) {
                    unset($job['_halt'], $job['_progress']);
                    State::set('orders.job', $job);
                    $job = null;

                    break;
                }

                if ($job === null || $job['phase'] === $before && empty($job['_progress'])) {
                    break;
                }

                unset($job['_progress']);
                State::set('orders.job', $job);
            }

            if (\is_array($job)) {
                unset($job['_progress']);
                State::set('orders.job', $job);
            }
        } catch (\Throwable $e) {
            State::delete('orders.job');
            $this->result($job ?? [], 'fehler', 'Abgebrochen: ' . $e->getMessage());
            Log::error('Auftrag ' . ($job['id'] ?? '?') . ' abgebrochen: ' . $e->getMessage());
        }
    }

    /** One step of the running job. Returns the updated job, or null when it is finished. */
    private function stepJob(array $job, float $deadline): ?array
    {
        switch ($job['phase']) {
            case 'pruefen':
                UpdateService::check(true);
                $job['offen'] = UpdateService::select($job['nur'] ?? []);

                if ($job['offen'] === []) {
                    return $this->finish($job, 'erledigt', 'Keine Erweiterungs-Updates vorhanden' . (($job['nur'] ?? []) ? ' für die genannten Erweiterungen' : '') . '.');
                }

                $job['phase'] = $job['backup_vorher'] ? 'backup' : 'updates';

                return $job;

            case 'backup':
                if (!BackupTool::canCreate()) {
                    return $this->backupWithoutCreating($job);
                }

                $step = BackupTool::createStep('Seitenwart: ' . $job['aktion'] . ' ' . $job['id'], $deadline);

                if ($step['error'] !== '' && empty($job['wiederholt']) && AkeebaBridge::isPathError($step['error'])) {
                    // Start over once; AkeebaBridge begins the new backup in the next run (fresh PHP process).
                    $job['wiederholt'] = true;
                    unset($job['backup_fortschritt']);
                    Log::warning('Backup für Auftrag ' . $job['id'] . ' wird einmal neu gestartet. ' . $step['error']);

                    return $job;
                }

                if ($step['error'] !== '') {
                    $suffix = $job['aktion'] === 'backup_erstellen' ? '' : ' Updates wurden deshalb nicht eingespielt.';

                    return $this->finish($job, 'fehler', $step['error'] . $suffix);
                }

                if (!$step['done']) {
                    $job['backup_fortschritt'] = $step['progress'];

                    return $job;
                }

                $job['backup_id'] = $step['id'];
                Log::info('Backup für Auftrag ' . $job['id'] . ' fertig (Akeeba #' . $step['id'] . ').');

                $cleaned = Cleanup::afterBackup();

                if ($job['aktion'] === 'backup_erstellen') {
                    return $this->finish($job, 'erledigt', 'Backup erstellt (Akeeba #' . $step['id'] . ').'
                        . (\Rfleischer\RfSeitenwart\Storage\Targets::active() ? ' Es wird jetzt in die Ablage kopiert.' : '')
                        . ($cleaned ? ' Aufgeräumt: ' . $cleaned : ''));
                }

                $job['phase']     = 'updates';
                $job['_progress'] = true;

                return $job;

            case 'updates':
                $id = array_shift($job['offen']);

                if ($id === null) {
                    $job['phase'] = 'seite_pruefen';

                    return $job;
                }

                $own = UpdateService::isOwn((int) $id);

                if ($own && $job['offen'] !== []) {
                    // Should not happen (select() sorts it last); install the others first anyway.
                    $job['offen'][] = $id;
                    $job['_progress'] = true;

                    return $job;
                }

                if ($own) {
                    // Save the job before the code underneath us is replaced.
                    $job['phase'] = 'seite_pruefen';
                    State::set('orders.job', $job);
                }

                $job['ergebnisse'][] = UpdateService::install((int) $id);
                $job['_progress']    = true;

                if ($own) {
                    // The new Seitenwart code is on disk now. Stop this run; the next run (new code) checks the site
                    // and reports the result.
                    $job['phase'] = 'seite_pruefen';
                    $job['_halt'] = true;
                    self::$selfUpdated = true;
                    Log::info('Seitenwart hat sich selbst aktualisiert. Der Auftrag wird im nächsten Durchgang abgeschlossen.');
                }

                return $job;

            case 'seite_pruefen':
                $check = UpdateService::checkSite();
                UpdateService::check(true);

                $ok     = array_filter($job['ergebnisse'], fn($r) => $r['ok']);
                $failed = array_filter($job['ergebnisse'], fn($r) => !$r['ok']);
                $text   = \count($ok) . ' Update(s) eingespielt';

                if ($failed) {
                    $text .= ', ' . \count($failed) . ' fehlgeschlagen (' . implode(', ', array_column($failed, 'name')) . ')';
                }

                $text .= '. ' . $check['hinweis'];

                if (!$check['ok']) {
                    $text .= ' ⚠ Bitte die Seite prüfen! Backup vor dem Update: ' . ($job['backup_id'] ?? 'keins') . '.';
                    Log::error('Nach Updates: ' . $check['hinweis']);
                }

                return $this->finish($job, ($failed || !$check['ok']) ? 'fehler' : 'erledigt', $text, [
                    'updates'     => $job['ergebnisse'],
                    'seite'       => $check,
                    'backup_id'   => $job['backup_id'] ?? null,
                ]);
        }

        return $this->finish($job, 'fehler', 'Unbekannter Schritt ' . $job['phase']);
    }

    /**
     * Backup tools that Seitenwart cannot start ("ordner", "keins"): accept a recent backup made by the
     * other program, otherwise refuse the updates.
     */
    private function backupWithoutCreating(array $job): ?array
    {
        $tool  = BackupTool::key();
        $hours = max(1, Config::int('backup_max_age', 24));

        if ($job['aktion'] === 'backup_erstellen') {
            return $this->finish($job, 'abgelehnt', $tool === 'keins'
                ? 'Auf dieser Seite ist kein Backup-Programm eingestellt.'
                : 'Mit „' . BackupTool::label() . '“ kann Seitenwart kein Backup selbst starten. Bitte das Backup im anderen Programm erstellen.');
        }

        if ($tool === 'ordner' && ($recent = BackupTool::recent($hours))) {
            $job['backup_id'] = $recent['description'];
            $job['phase']     = 'updates';
            $job['_progress'] = true;
            Log::info('Vorhandenes Backup „' . $recent['description'] . '“ ist jünger als ' . $hours . ' Stunden, Updates werden eingespielt.');

            return $job;
        }

        $why = $tool === 'keins'
            ? 'Auf dieser Seite ist kein Backup-Programm eingestellt.'
            : 'Es gibt kein Backup, das jünger als ' . $hours . ' Stunden ist.';

        return $this->finish($job, 'abgelehnt', $why . ' Updates wurden deshalb nicht eingespielt. Ohne Backup: Auftrag mit "backup_vorher": false neu stellen.');
    }

    private function finish(array $job, string $status, string $text, array $details = []): ?array
    {
        State::delete('orders.job');
        $this->result($job, $status, $text, $details);
        ($status === 'fehler' ? [Log::class, 'error'] : [Log::class, 'info'])('Auftrag ' . ($job['id'] ?? '?') . ': ' . $status . ' – ' . $text);

        return null;
    }

    /* ------------------------------------------------------------------ results */

    private function result(array $order, string $status, string $text, array $details = []): void
    {
        $results = State::get('orders.results', []);
        $id      = (string) ($order['id'] ?? '?');

        // Replace the "läuft" entry of the same order.
        $results = array_values(array_filter($results, fn($r) => ($r['id'] ?? '') !== $id || $id === '?'));

        $results[] = array_filter([
            'id'      => $id,
            'aktion'  => (string) ($order['aktion'] ?? '?'),
            'status'  => $status,
            'zeit'    => gmdate('c'),
            'ergebnis' => $text,
            'details' => $details ?: null,
        ], fn($v) => $v !== null);

        State::set('orders.results', \array_slice($results, -20));
    }

    /** Ends the running job without continuing it (after a move). Returns its order ID, or null. */
    public static function dropJob(string $reason): ?string
    {
        $job = State::get('orders.job');

        if (!\is_array($job)) {
            return null;
        }

        State::delete('orders.job');

        // The backup may have been taken before the order was noted as handled; it must not start again.
        $id     = (string) ($job['id'] ?? '?');
        $done   = State::get('orders.done', []);
        $done[] = $id;
        State::set('orders.done', \array_slice(array_values(array_unique($done)), -200));

        (new self())->result($job, 'verworfen', $reason);

        return $id;
    }

    public static function current(): ?array
    {
        $job = State::get('orders.job');

        if (!\is_array($job)) {
            return null;
        }

        return [
            'id'      => $job['id'],
            'aktion'  => $job['aktion'],
            'schritt' => $job['phase'],
            'start'   => $job['start'],
            'offene_updates' => \count($job['offen'] ?? []),
            'backup_fortschritt' => $job['backup_fortschritt'] ?? null,
        ];
    }
}
