<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Seitenwart\Maintenance;

use Joomla\CMS\Factory;
use Joomla\CMS\Version;
use Rfleischer\Seitenwart\Backup\BackupTool;
use Rfleischer\Seitenwart\Backup\Uploader;
use Rfleischer\Seitenwart\Channel\ArticleChannel;
use Rfleischer\Seitenwart\Config;
use Rfleischer\Seitenwart\Log;
use Rfleischer\Seitenwart\State;
use Rfleischer\Seitenwart\Storage\Targets;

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

        foreach (\array_slice(BackupTool::available(), 0, 5) as $b) {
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
                'backup_laeuft'   => BackupTool::running(),
                'aufraeumen'      => \Rfleischer\Seitenwart\Backup\Cleanup::enabled()
                    ? ['an' => true, 'behalten' => \Rfleischer\Seitenwart\Backup\Cleanup::keep()]
                    : ['an' => false],
            ],
            'ablage'     => $storage,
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
        $lines[] = '<p><strong>Backups:</strong> ' . $e($s['backups']['programm']) . ', ' . \count($s['backups']['auf_dem_server']) . ' auf dem Server. Ablage: ' . $e($s['ablage']['ziel'])
            . (!empty($s['ablage']['problem']) ? ' – ' . $e($s['ablage']['problem']) : '') . '</p>';

        if ($s['meldungen']) {
            $lines[] = '<p><strong>Meldungen:</strong> ' . $e($s['meldungen'][0]['text']) . (\count($s['meldungen']) > 1 ? ' (+' . (\count($s['meldungen']) - 1) . ')' : '') . '</p>';
        }

        return implode("\n", $lines);
    }
}
