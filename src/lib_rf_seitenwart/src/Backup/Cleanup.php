<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Backup;

use Joomla\Database\ParameterType;
use Rfleischer\RfSeitenwart\Akeeba\AkeebaBridge;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Deletes the archive files of older Akeeba backups on the server and keeps the newest ones.
 *
 * Only the archive files go; the entry in Akeeba's list stays (marked as "files deleted", the same as Akeeba's
 * own quota). Akeeba itself, its profiles and settings are never touched. Off unless switched on in the settings.
 */
final class Cleanup
{
    public static function enabled(): bool
    {
        return Config::bool('cleanup_enabled', false);
    }

    public static function keep(): int
    {
        return max(1, Config::int('cleanup_keep', 3));
    }

    /**
     * @param   int|null  $keep  Number of newest backups to keep (at least 1); null = setting.
     *
     * @return array{ok:bool, text:string, geloescht:array<int,int>, behalten:int, frei_mb:float}
     */
    public static function run(?int $keep = null): array
    {
        $keep = max(1, $keep ?? self::keep());

        if (BackupTool::key() !== 'akeeba' || !AkeebaBridge::installed()) {
            return ['ok' => false, 'text' => 'Aufräumen geht nur mit Akeeba Backup.', 'geloescht' => [], 'behalten' => $keep, 'frei_mb' => 0.0];
        }

        $withFiles = array_values(array_filter(AkeebaBridge::finishedBackups(500), fn($b) => $b['files'] !== []));
        $old       = \array_slice($withFiles, $keep);
        $deleted   = [];
        $skipped   = [];
        $freed     = 0;

        foreach ($old as $backup) {
            if (self::uploadPending($backup['ref'])) {
                $skipped[] = '#' . $backup['id'] . ' (wird noch in die Ablage kopiert)';

                continue;
            }

            $size   = 0;
            $failed = false;

            foreach ($backup['files'] as $file) {
                $bytes = (int) @filesize($file);

                if (@unlink($file) || !is_file($file)) {
                    $size += $bytes;
                } else {
                    $failed = true;
                }
            }

            if ($failed) {
                $skipped[] = '#' . $backup['id'] . ' (Datei konnte nicht gelöscht werden)';

                continue;
            }

            self::markFilesDeleted($backup['id']);
            $deleted[] = $backup['id'];
            $freed    += $size;
        }

        $mb   = round($freed / 1048576, 1);
        $text = $deleted
            ? \count($deleted) . ' alte(s) Backup(s) gelöscht (#' . implode(', #', $deleted) . '), ' . $mb . ' MB frei. Behalten: ' . ($keep === 1 ? 'das neueste Backup' : 'die neuesten ' . $keep) . '.'
            : 'Nichts zu löschen, auf dem Server liegen nicht mehr als ' . $keep . ' Backup(s) mit Dateien.';

        if ($skipped) {
            $text .= ' Übersprungen: ' . implode(', ', $skipped) . '.';
        }

        if ($deleted || $skipped) {
            Log::info('Aufräumen: ' . $text);
        }

        return ['ok' => true, 'text' => $text, 'geloescht' => $deleted, 'behalten' => $keep, 'frei_mb' => $mb];
    }

    /** Runs after a new backup when the setting is on; never throws. */
    public static function afterBackup(): ?string
    {
        if (!self::enabled()) {
            return null;
        }

        try {
            $result = self::run();

            return $result['geloescht'] ? $result['text'] : null;
        } catch (\Throwable $e) {
            Log::warning('Aufräumen nach dem Backup fehlgeschlagen: ' . $e->getMessage());

            return null;
        }
    }

    private static function uploadPending(string $ref): bool
    {
        $db = State::db();

        if (!\in_array($db->getPrefix() . 'rf_seitenwart_files', $db->getTableList(), true)) {
            return false;
        }

        return (int) $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName(Uploader::TABLE))
                ->where($db->quoteName('backup_ref') . ' = :ref')
                ->whereIn($db->quoteName('status'), ['neu', 'verschluesseln', 'hochladen'], ParameterType::STRING)
                ->bind(':ref', $ref)
        )->loadResult() > 0;
    }

    /** Same as Akeeba's "delete files only": the record stays, marked as having no files. */
    private static function markFilesDeleted(int $id): void
    {
        $db = State::db();

        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName(AkeebaBridge::TABLE))
                ->set($db->quoteName('filesexist') . ' = 0')
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->execute();
    }
}
