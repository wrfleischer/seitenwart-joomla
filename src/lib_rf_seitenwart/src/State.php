<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * Small key/value store in #__rf_seitenwart_state (tokens, folder IDs, run state, lock).
 */
final class State
{
    private const TABLE = '#__rf_seitenwart_state';

    public static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    public static function get(string $name, mixed $default = null): mixed
    {
        $db    = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('value'))
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('name') . ' = :name')
            ->bind(':name', $name);

        $raw = $db->setQuery($query)->loadResult();

        if ($raw === null) {
            return $default;
        }

        $value = json_decode((string) $raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $value : $default;
    }

    public static function set(string $name, mixed $value): void
    {
        $db      = self::db();
        $json    = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now     = Factory::getDate()->toSql();
        $exists  = $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName(self::TABLE))
                ->where($db->quoteName('name') . ' = :name')
                ->bind(':name', $name)
        )->loadResult();

        if ($exists) {
            $query = $db->createQuery()
                ->update($db->quoteName(self::TABLE))
                ->set($db->quoteName('value') . ' = :value')
                ->set($db->quoteName('updated') . ' = :updated')
                ->where($db->quoteName('name') . ' = :name')
                ->bind(':value', $json)
                ->bind(':updated', $now)
                ->bind(':name', $name);
        } else {
            $query = $db->createQuery()
                ->insert($db->quoteName(self::TABLE))
                ->columns($db->quoteName(['name', 'value', 'updated']))
                ->values(':name, :value, :updated')
                ->bind(':name', $name)
                ->bind(':value', $json)
                ->bind(':updated', $now);
        }

        $db->setQuery($query)->execute();
    }

    public static function delete(string $name): void
    {
        $db = self::db();
        $db->setQuery(
            $db->createQuery()
                ->delete($db->quoteName(self::TABLE))
                ->where($db->quoteName('name') . ' = :name')
                ->bind(':name', $name)
        )->execute();
    }

    /**
     * Acquire a simple lock so that the scheduler, the trigger page and a manual run never overlap.
     * A lock older than $staleAfter seconds is considered abandoned (e.g. PHP was killed).
     */
    public static function lock(string $name, int $staleAfter = 300): bool
    {
        $db    = self::db();
        $key   = 'lock.' . $name;
        $now   = time();
        $token = bin2hex(random_bytes(8));

        $current = self::get($key);

        if (\is_array($current) && ($now - (int) ($current['time'] ?? 0)) < $staleAfter) {
            return false;
        }

        self::set($key, ['time' => $now, 'token' => $token]);

        // Re-read: if two processes raced, only the one whose token survived wins.
        $check = self::get($key);

        if (!\is_array($check) || ($check['token'] ?? '') !== $token) {
            return false;
        }

        $GLOBALS['seitenwart_lock_' . $name] = $token;

        return true;
    }

    public static function unlock(string $name): void
    {
        $key     = 'lock.' . $name;
        $current = self::get($key);

        if (\is_array($current) && ($current['token'] ?? '') === ($GLOBALS['seitenwart_lock_' . $name] ?? null)) {
            self::delete($key);
        }

        unset($GLOBALS['seitenwart_lock_' . $name]);
    }
}
