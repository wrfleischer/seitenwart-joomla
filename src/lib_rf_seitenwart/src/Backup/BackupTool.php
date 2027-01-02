<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Backup;

use Joomla\CMS\Component\ComponentHelper;
use Rfleischer\RfSeitenwart\Akeeba\AkeebaBridge;
use Rfleischer\RfSeitenwart\Config;

\defined('_JEXEC') or die;

/**
 * The backup program chosen in the settings:
 *  - akeeba: Akeeba Backup (Core or Pro); Seitenwart can list and start backups.
 *  - ordner: any other program that writes archives into a folder; Seitenwart only finds them.
 *  - keins:  no backups.
 *  - auto:   Akeeba when installed, otherwise none.
 */
final class BackupTool
{
    public static function key(): string
    {
        $key = (string) Config::get('backup_tool', 'auto');

        // Settings of version 1.0
        if ($key === 'auto' && Config::get('source') === 'ordner') {
            return 'ordner';
        }

        if ($key === 'auto') {
            return ComponentHelper::isInstalled('com_akeebabackup') ? 'akeeba' : 'keins';
        }

        return \in_array($key, ['akeeba', 'ordner', 'keins'], true) ? $key : 'keins';
    }

    public static function label(): string
    {
        return match (self::key()) {
            'akeeba' => 'Akeeba Backup',
            'ordner' => 'Anderes Programm (Ordner)',
            default  => 'Keins',
        };
    }

    /** Finished backups that still exist on the server, newest first. */
    public static function available(): array
    {
        return match (self::key()) {
            'akeeba' => AkeebaBridge::installed() ? AkeebaBridge::finishedBackups() : [],
            'ordner' => AkeebaBridge::backupsInFolder(),
            default  => [],
        };
    }

    public static function canCreate(): bool
    {
        return self::key() === 'akeeba' && ComponentHelper::isInstalled('com_akeebabackup');
    }

    public static function running(): bool
    {
        return self::key() === 'akeeba' && AkeebaBridge::backupRunning();
    }

    /** @see AkeebaBridge::backupStep() */
    public static function createStep(string $description, float $deadline): array
    {
        if (!self::canCreate()) {
            return ['done' => false, 'error' => 'Mit „' . self::label() . '“ kann Seitenwart keine Backups selbst erstellen.', 'progress' => 0, 'id' => 0];
        }

        return AkeebaBridge::backupStep($description, $deadline);
    }

    /** Newest backup that finished within the last $hours hours, or null. */
    public static function recent(int $hours): ?array
    {
        $limit = gmdate('Y-m-d H:i:s', time() - $hours * 3600);

        foreach (self::available() as $backup) {
            if (($backup['end'] ?: $backup['start']) >= $limit) {
                return $backup;
            }
        }

        return null;
    }

    public static function lastRecord(): ?array
    {
        return self::key() === 'akeeba' ? AkeebaBridge::lastRecord() : null;
    }
}
