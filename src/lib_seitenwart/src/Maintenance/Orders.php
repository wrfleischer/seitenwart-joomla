<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Seitenwart\Maintenance;

use Rfleischer\Seitenwart\Akeeba\AkeebaBridge;
use Rfleischer\Seitenwart\Backup\Uploader;
use Rfleischer\Seitenwart\Config;
use Rfleischer\Seitenwart\Drive\GoogleDrive;
use Rfleischer\Seitenwart\Log;
use Rfleischer\Seitenwart\State;

\defined('_JEXEC') or die;

/**
 * Orders ("Aufträge") arrive through the file auftrag.json in the site's Drive folder.
 *
 * The site never rewrites that file after creating it (so it never overwrites a new order that was
 * added at the same moment). It remembers which order IDs it handled and reports results in status.json.
 *
 * Long orders (backup, updates) run as a job over several runs; only one job runs at a time.
 */
final class Orders
{
    public const FILE = 'auftrag.json';

    public const ACTIONS = [
        'status_aktualisieren' => 'Status sofort neu schreiben',
        'updates_suchen'       => 'Alle Update-Server jetzt fragen',
        'backup_erstellen'     => 'Akeeba-Backup erstellen (danach automatisch nach Drive)',
        'backups_hochladen'    => 'Fehlgeschlagene Uploads neu versuchen und Upload anstoßen',
        'updates_einspielen'   => 'Erweiterungs-Updates einspielen (optional "nur": [...], "backup_vorher": true/false)',
    ];

    private const UPDATE_ACTIONS = ['updates_einspielen'];

    public function __construct(private GoogleDrive $drive)
    {
    }

    /** Creates auftrag.json once and returns its Drive ID. */
    public function ensureFile(): string
    {
        $stored = State::get('drive.order_file');

        if (\is_array($stored) && !empty($stored['id']) && $this->drive->getFile($stored['id'])) {
            return $stored['id'];
        }

        $folder = $this->drive->ensureSiteFolder();
        $found  = $this->drive->search(
            "'" . $folder['id'] . "' in parents and appProperties has { key='" . GoogleDrive::APP_KEY . "' and value='auftrag' }",
            'createdTime'
        );

        if ($found) {
            $id = $found[0]['id'];
        } else {
            $content = json_encode([
                'hinweis'           => 'Aufträge an Seitenwart auf ' . Config::siteName() . '. Neuen Auftrag unten in "auftraege" eintragen, jeder mit eigener "id". Ergebnisse stehen in status.json. Erledigte Einträge dürfen gelöscht werden.',
                'beispiel'          => ['id' => '2026-12-15-1', 'aktion' => 'updates_einspielen', 'nur' => [], 'backup_vorher' => true],
                'erlaubte_aktionen' => self::ACTIONS,
                'auftraege'         => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $file = $this->drive->createSmallFile($folder['id'], self::FILE, $content, 'application/json', [
                GoogleDrive::APP_KEY => 'auftrag',
                'site'               => Config::siteName(),
            ]);
            $id = $file['id'];
        }

        State::set('drive.order_file', ['id' => $id]);

        return $id;
    }

    /** Reads new orders, runs quick ones, starts long ones, continues a running job. */
    public function run(float $deadline): void
    {
        $this->continueJob($deadline);

        if (!Config::bool('allow_orders', true)) {
            return;
        }

        $raw = $this->drive->download($this->ensureFile());

        if ($raw === null) {
            State::delete('drive.order_file');

            return;
        }

        $data = json_decode($raw, true);

        if (!\is_array($data)) {
            $this->result(['id' => '?', 'aktion' => '?'], 'fehler', 'auftrag.json ist kein gültiges JSON und wurde ignoriert.');

            return;
        }

        $done = State::get('orders.done', []);

        foreach ((array) ($data['auftraege'] ?? []) as $order) {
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

            $done   = State::get('orders.done', []);
            $done[] = $order['id'];
            State::set('orders.done', \array_slice($done, -200));

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        $this->continueJob($deadline);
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
            $this->result($order, 'abgelehnt', 'Updates per Auftrag sind auf dieser Seite nicht freigegeben (Seitenwart-Einstellungen → Wartung → "Updates per Auftrag erlauben").');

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
                $count = (new Uploader())->retryFailed();
                $this->result($order, 'erledigt', $count ? $count . ' fehlgeschlagene Datei(en) neu eingereiht.' : 'Upload angestoßen.');
                break;

            case 'backup_erstellen':
                $this->startJob($order, ['phase' => 'backup', 'backup_vorher' => true]);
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
                if (!AkeebaBridge::installed() && !\Joomla\CMS\Component\ComponentHelper::isInstalled('com_akeebabackup')) {
                    if ($job['aktion'] === 'backup_erstellen') {
                        return $this->finish($job, 'fehler', 'Akeeba Backup ist auf dieser Seite nicht installiert.');
                    }

                    return $this->finish($job, 'abgelehnt', 'Kein Backup möglich (Akeeba Backup fehlt). Updates wurden deshalb nicht eingespielt. Ohne Backup: Auftrag mit "backup_vorher": false neu stellen.');
                }

                $step = AkeebaBridge::backupStep('Seitenwart: ' . $job['aktion'] . ' ' . $job['id'], $deadline);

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

                if ($job['aktion'] === 'backup_erstellen') {
                    return $this->finish($job, 'erledigt', 'Backup erstellt (Akeeba #' . $step['id'] . '), es wird jetzt nach Google Drive hochgeladen.');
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

                $job['ergebnisse'][] = UpdateService::install((int) $id);
                $job['_progress']    = true;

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
                    $text .= ' ⚠ Bitte die Seite prüfen! Backup vor dem Update: Akeeba #' . ($job['backup_id'] ?? '–') . '.';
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
