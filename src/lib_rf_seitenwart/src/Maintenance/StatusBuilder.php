<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Maintenance;

use Joomla\CMS\Factory;
use Joomla\CMS\Version;
use Rfleischer\RfSeitenwart\Backup\BackupTool;
use Rfleischer\RfSeitenwart\Backup\Uploader;
use Rfleischer\RfSeitenwart\Channel\ArticleChannel;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;
use Rfleischer\RfSeitenwart\Storage\Targets;

\defined('_JEXEC') or die;

/**
 * Builds the status and writes it into the article "Seitenwart – Status".
 */
final class StatusBuilder
{
    public static function build(): array
    {
        $db      = State::db();
        $updates = UpdateService::available();
        $last    = BackupTool::lastRecord();
        $target  = Targets::active();
        $backups = [];

        // Only backups whose archive files are still on the server (entries without files are history).
        $onServer = array_values(array_filter(BackupTool::available(), fn($b) => $b['files'] !== []));

        foreach (\array_slice($onServer, 0, 5) as $b) {
            $backups[] = [
                'zeit'         => $b['start'] ? $b['start'] . ' UTC' : null,
                'beschreibung' => $b['description'],
                'groesse_mb'   => round(($b['size'] ?: array_sum(array_map(fn($f) => (int) @filesize($f), $b['files']))) / 1048576, 1),
                'teile'        => \count($b['files']),
            ];
        }

        $storage = ['ziel' => 'keine', 'hinweis' => 'Backups bleiben nur auf dem Server.'];

        if ($target !== null) {
            $storage = array_merge(
                [
                    'ziel'           => $target->label(),
                    'bereit'         => $target->ready(),
                    'problem'        => $target->problem() ?: null,
                    'ordner'         => $target->link(),
                    'aufbewahren'    => Config::int('keep_count', 5),
                    'verschluesselt' => Config::bool('encrypt', true),
                ],
                (new Uploader($target))->summary()
            );
        }

        return [
            'seite'      => Config::siteName(),
            'url'        => Config::siteRoot(),
            'stand'      => gmdate('c'),
            'seitenwart' => Config::VERSION,
            'system'     => [
                'joomla'    => (new Version())->getShortVersion(),
                'php'       => PHP_VERSION,
                'datenbank' => $db->getServerType() . ' ' . $db->getVersion(),
                'offline'   => (bool) Factory::getApplication()->get('offline'),
                'debug'     => (bool) Factory::getApplication()->get('debug'),
            ],
            'updates'    => $updates,
            'backups'    => [
                'programm'        => BackupTool::label(),
                'kann_erstellen'  => BackupTool::canCreate(),
                'letzter_versuch' => $last ? ['zeit' => ($last['backupstart'] ?? '') . ' UTC', 'status' => $last['status'] ?? ''] : null,
                'auf_dem_server'  => $backups,
                'anzahl'          => \count($onServer),
                'backup_laeuft'   => BackupTool::running(),
                'aufraeumen'      => \Rfleischer\RfSeitenwart\Backup\Cleanup::enabled()
                    ? ['an' => true, 'behalten' => \Rfleischer\RfSeitenwart\Backup\Cleanup::keep()]
                    : ['an' => false],
            ],
            'ablage'     => $storage,
            'aufraeumen_joomla' => self::housekeeping(),
            'sicherheit' => self::security(),
            'luecken'    => self::vulnerabilities(),
            'anstoss'    => self::trigger(),
            'wartung'    => [
                'auftraege_erlaubt'  => Config::bool('allow_orders', true),
                'updates_erlaubt'    => Config::bool('allow_updates', false),
                'backup_vor_update'  => Config::bool('backup_before_update', true),
                'auftrags_beitrag'   => (int) State::get('article.' . ArticleChannel::ORDERS, 0),
                'laufender_auftrag'  => Orders::current(),
                'letzte_auftraege'   => array_reverse(State::get('orders.results', [])),
            ],
            'meldungen'  => array_reverse(array_values(array_filter(Log::recent(30), fn($e) => $e['stufe'] !== 'info' && strtotime($e['zeit']) > time() - 3 * 86400))),
            'letzte_aktivitaet' => array_reverse(Log::recent(10)),
        ];
    }

    /** Locked items and post-installation messages; reported only, never changed here. */
    private static function housekeeping(): array
    {
        try {
            $checkouts = Housekeeping::checkouts();
        } catch (\Throwable $e) {
            $checkouts = ['anzahl' => 0, 'tabellen' => [], 'eintraege' => [], 'fehler' => $e->getMessage()];
        }

        try {
            $postinstall = Housekeeping::postinstall();
        } catch (\Throwable $e) {
            $postinstall = ['anzahl' => 0, 'hinweise' => [], 'fehler' => $e->getMessage()];
        }

        return ['gesperrt' => $checkouts, 'nachinstallationshinweise' => $postinstall];
    }

    private static function security(): array
    {
        try {
            return \Rfleischer\RfSeitenwart\Security\Scanner::status();
        } catch (\Throwable $e) {
            return ['an' => false, 'fehler' => $e->getMessage()];
        }
    }

    /** Known vulnerabilities of installed extensions; at most 5 per extension, the summary counts all of them. */
    private static function vulnerabilities(): array
    {
        try {
            $status = \Rfleischer\RfSeitenwart\Security\Vulnerabilities::status();

            foreach ($status['funde'] as &$found) {
                $found['luecken_anzahl'] = \count($found['luecken']);
                $found['luecken']        = array_map(
                    fn($v) => $v['id'] . ' (' . $v['stufe'] . '): ' . $v['titel'],
                    \array_slice($found['luecken'], 0, 5)
                );
            }

            return $status;
        } catch (\Throwable $e) {
            return ['an' => false, 'fehler' => $e->getMessage()];
        }
    }

    private static function trigger(): array
    {
        try {
            return \Rfleischer\RfSeitenwart\Cron::status();
        } catch (\Throwable $e) {
            return ['fehler' => $e->getMessage()];
        }
    }

    public static function write(): void
    {
        $status = self::build();
        ArticleChannel::writeStatus($status, self::summary($status));
        State::set('status.written', time());
    }

    /** Short readable summary above the JSON block (for people looking at the article in the backend). */
    private static function summary(array $s): string
    {
        $e     = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $ext   = $s['updates']['erweiterungen'];
        $lines = [];

        $lines[] = '<p><strong>Stand:</strong> ' . $e(Factory::getDate($s['stand'])->format('d.m.Y H:i')) . ' UTC · Joomla ' . $e($s['system']['joomla']) . ' · PHP ' . $e($s['system']['php']) . '</p>';
        $lines[] = '<p><strong>Updates:</strong> '
            . ($s['updates']['joomla'] ? 'Joomla ' . $e($s['updates']['joomla']['neu']) . ' verfügbar. ' : '')
            . ($ext ? \count($ext) . ' Erweiterung(en): ' . $e(implode(', ', array_map(fn($u) => $u['name'] . ' ' . $u['installiert'] . ' → ' . $u['neu'], $ext))) : 'Keine Erweiterungs-Updates.')
            . '</p>';
        $lines[] = '<p><strong>Backups:</strong> ' . $e($s['backups']['programm']) . ', ' . (int) ($s['backups']['anzahl'] ?? \count($s['backups']['auf_dem_server'])) . ' auf dem Server. Ablage: ' . $e($s['ablage']['ziel'])
            . (!empty($s['ablage']['problem']) ? ' – ' . $e($s['ablage']['problem']) : '') . '</p>';

        $lock = $s['aufraeumen_joomla']['gesperrt'] ?? ['anzahl' => 0];
        $post = $s['aufraeumen_joomla']['nachinstallationshinweise'] ?? ['anzahl' => 0];

        if ($lock['anzahl'] > 0) {
            $lines[] = '<p><strong>Gesperrt:</strong> ' . (int) $lock['anzahl'] . ' Eintrag/Einträge ('
                . $e(implode(', ', array_map(fn($t, $n) => $t . ': ' . $n, array_keys($lock['tabellen']), $lock['tabellen']))) . ').</p>';
        }

        if ($post['anzahl'] > 0) {
            $lines[] = '<p><strong>Nachinstallationshinweise:</strong> ' . (int) $post['anzahl'] . ' (' . $e(implode('; ', array_column($post['hinweise'], 'titel'))) . ').</p>';
        }

        $sec = $s['sicherheit'] ?? [];

        if (!empty($sec['an'])) {
            $lastScan = $sec['letzter_scan'] ?? null;
            $lines[]  = '<p><strong>Sicherheit:</strong> '
                . (\is_array($lastScan) ? 'letzter Scan ' . $e(Factory::getDate($lastScan['ende'])->format('d.m.Y H:i')) . ' UTC, ' . (int) $lastScan['dateien'] . ' Dateien. ' : 'noch kein Scan. ')
                . (!empty($sec['laeuft']) ? 'Scan läuft. ' : '')
                . (!empty($sec['ueberfaellig']) ? '⚠ Der tägliche Scan ist überfällig. ' : '')
                . ((int) ($sec['offen_anzahl'] ?? 0) > 0 ? '⚠ ' . (int) $sec['offen_anzahl'] . ' offene Meldung(en).' : 'Keine offenen Meldungen.') . '</p>';
        }

        $vuln = $s['luecken'] ?? [];

        if (!empty($vuln['an'])) {
            $names   = array_map(fn($f) => $f['name'] . ' ' . $f['installiert'] . ' (' . $f['stufe'] . ($f['sicher'] ? '' : ', Zuordnung unsicher') . ')', $vuln['funde']);
            $lines[] = '<p><strong>Bekannte Sicherheitslücken:</strong> '
                . ($vuln['geprueft'] === null
                    ? 'noch nicht geprüft. '
                    : ($names ? '⚠ ' . $e(implode(', ', $names)) . '. ' : 'keine in ' . (int) $vuln['erweiterungen'] . ' installierten Erweiterungen und Joomla. '))
                . ($vuln['liste'] ? 'Liste vom ' . $e(Factory::getDate($vuln['liste']['stand'])->format('d.m.Y')) . '.' : '')
                . ($vuln['liste_veraltet'] ? ' ⚠ Die Liste ist veraltet.' : '')
                . ($vuln['fehler'] ? ' ' . $e($vuln['fehler']) : '') . '</p>';
        }

        if (!empty($s['anstoss']['warnung'])) {
            $lines[] = '<p><strong>Anstoß:</strong> ' . $e($s['anstoss']['warnung']) . '</p>';
        }

        if ($s['meldungen']) {
            $lines[] = '<p><strong>Meldungen:</strong> ' . $e($s['meldungen'][0]['text']) . (\count($s['meldungen']) > 1 ? ' (+' . (\count($s['meldungen']) - 1) . ')' : '') . '</p>';
        }

        return implode("\n", $lines);
    }
}
