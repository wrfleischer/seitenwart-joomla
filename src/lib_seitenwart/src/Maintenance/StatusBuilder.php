<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Seitenwart\Maintenance;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Version;
use Rfleischer\Seitenwart\Akeeba\AkeebaBridge;
use Rfleischer\Seitenwart\Backup\Uploader;
use Rfleischer\Seitenwart\Config;
use Rfleischer\Seitenwart\Drive\GoogleDrive;
use Rfleischer\Seitenwart\Log;
use Rfleischer\Seitenwart\State;

\defined('_JEXEC') or die;

/**
 * Builds status.json and writes it to the site's Drive folder.
 */
final class StatusBuilder
{
    public const FILE = 'status.json';

    public static function build(): array
    {
        $db      = State::db();
        $updates = UpdateService::available();
        $last    = AkeebaBridge::lastRecord();
        $backups = [];

        foreach (\array_slice(AkeebaBridge::availableBackups(), 0, 5) as $b) {
            $backups[] = [
                'zeit'         => $b['start'] ? $b['start'] . ' UTC' : null,
                'beschreibung' => $b['description'],
                'groesse_mb'   => round(($b['size'] ?: array_sum(array_map(fn($f) => (int) @filesize($f), $b['files']))) / 1048576, 1),
                'teile'        => \count($b['files']),
            ];
        }

        return [
            'seite'          => Config::siteName(),
            'url'            => Config::siteRoot(),
            'stand'          => gmdate('c'),
            'seitenwart'     => Config::VERSION,
            'system'         => [
                'joomla'    => (new Version())->getShortVersion(),
                'php'       => PHP_VERSION,
                'datenbank' => $db->getServerType() . ' ' . $db->getVersion(),
                'offline'   => (bool) Factory::getApplication()->get('offline'),
                'debug'     => (bool) Factory::getApplication()->get('debug'),
            ],
            'updates'        => $updates,
            'backups'        => [
                'akeeba_installiert' => AkeebaBridge::installed(),
                'letzter_versuch'    => $last ? [
                    'zeit'   => ($last['backupstart'] ?? '') . ' UTC',
                    'status' => $last['status'] ?? '',
                ] : null,
                'auf_dem_server'     => $backups,
                'backup_laeuft'      => AkeebaBridge::backupRunning(),
                'google_drive'       => array_merge(
                    ['verbunden' => GoogleDrive::isConnected(), 'aufbewahren' => Config::int('keep_count', 5), 'verschluesselt' => Config::bool('encrypt', true)],
                    (new Uploader())->summary()
                ),
            ],
            'wartung'        => [
                'auftraege_erlaubt' => Config::bool('allow_orders', true),
                'updates_erlaubt'   => Config::bool('allow_updates', false),
                'backup_vor_update' => Config::bool('backup_before_update', true),
                'laufender_auftrag' => Orders::current(),
                'letzte_auftraege'  => array_reverse(State::get('orders.results', [])),
            ],
            'meldungen'      => array_reverse(array_values(array_filter(Log::recent(30), fn($e) => $e['stufe'] !== 'info' && strtotime($e['zeit']) > time() - 3 * 86400))),
            'letzte_aktivitaet' => array_reverse(Log::recent(10)),
        ];
    }

    public static function write(GoogleDrive $drive): void
    {
        $json   = json_encode(self::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stored = State::get('drive.status_file');

        if (\is_array($stored) && !empty($stored['id']) && $drive->updateContent($stored['id'], $json, 'application/json')) {
            State::set('status.written', time());

            return;
        }

        $folder = $drive->ensureSiteFolder();
        $found  = $drive->search(
            "'" . $folder['id'] . "' in parents and appProperties has { key='" . GoogleDrive::APP_KEY . "' and value='status' }",
            'createdTime'
        );

        if ($found && $drive->updateContent($found[0]['id'], $json, 'application/json')) {
            $id = $found[0]['id'];
        } else {
            $id = $drive->createSmallFile($folder['id'], self::FILE, $json, 'application/json', [
                GoogleDrive::APP_KEY => 'status',
                'site'               => Config::siteName(),
            ])['id'];
        }

        State::set('drive.status_file', ['id' => $id]);
        State::set('status.written', time());
    }
}
