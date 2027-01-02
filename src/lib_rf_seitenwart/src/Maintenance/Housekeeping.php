<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Maintenance;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Things a site owner would see on the dashboard: locked items ("Globales Freigeben") and post-installation
 * messages. Seitenwart only reports them. Locked items are released only on an explicit order, never by itself.
 */
final class Housekeeping
{
    /* ------------------------------------------------------------------ locked items (global check-in) */

    /**
     * Tables with locked items, like System → Global Check-in.
     *
     * @return array{anzahl:int, tabellen:array<string,int>, eintraege:array<int,array>}
     */
    public static function checkouts(int $details = 20): array
    {
        $db      = State::db();
        $prefix  = $db->getPrefix();
        $tables  = [];
        $items   = [];
        $total   = 0;

        foreach (self::checkoutTables() as $table => $fields) {
            $where = $db->quoteName('checked_out') . ' > 0';

            try {
                $count = (int) $db->setQuery(
                    $db->createQuery()->select('COUNT(*)')->from($db->quoteName($table))->where($where)
                )->loadResult();
            } catch (\Throwable) {
                continue;
            }

            if ($count === 0) {
                continue;
            }

            $short          = '#__' . substr($table, \strlen($prefix));
            $tables[$short] = $count;
            $total         += $count;

            if (\count($items) >= $details) {
                continue;
            }

            $key   = self::firstColumn($fields, ['id', 'extension_id', 'user_id']);
            $title = self::firstColumn($fields, ['title', 'name', 'alias', 'element']);

            $query = $db->createQuery()
                ->select($db->quoteName('t.checked_out', 'von'))
                ->select($db->quoteName('t.checked_out_time', 'seit'))
                ->select($db->quoteName('u.name', 'benutzer'))
                ->from($db->quoteName($table, 't'))
                ->join('LEFT', $db->quoteName('#__users', 'u'), 'u.id = t.checked_out')
                ->where(str_replace($db->quoteName('checked_out'), $db->quoteName('t.checked_out'), $where));

            if ($key) {
                $query->select($db->quoteName('t.' . $key, 'id'));
            }

            if ($title) {
                $query->select($db->quoteName('t.' . $title, 'titel'));
            }

            try {
                foreach ($db->setQuery($query, 0, $details - \count($items))->loadAssocList() as $row) {
                    $items[] = array_filter([
                        'tabelle'  => $short,
                        'id'       => isset($row['id']) ? (int) $row['id'] : null,
                        'titel'    => isset($row['titel']) ? mb_substr((string) $row['titel'], 0, 120) : null,
                        'benutzer' => $row['benutzer'] ?: ('#' . (int) $row['von']),
                        'seit'     => $row['seit'] ? $row['seit'] . ' UTC' : null,
                    ], fn($v) => $v !== null);
                }
            } catch (\Throwable) {
            }
        }

        return ['anzahl' => $total, 'tabellen' => $tables, 'eintraege' => $items];
    }

    /**
     * Releases locked items, the same as the "Check-in" button of Global Check-in.
     *
     * @param   string[]  $only  Table names ("#__content" or "content"); empty = all tables with locked items.
     *
     * @return array{anzahl:int, tabellen:array<string,int>}
     */
    public static function checkin(array $only = []): array
    {
        $db     = State::db();
        $prefix = $db->getPrefix();
        $wanted = array_map(fn($t) => mb_strtolower(preg_replace('/^(#__|' . preg_quote($prefix, '/') . ')/', '', trim((string) $t))), $only);
        $done   = [];
        $total  = 0;

        foreach (self::checkoutTables() as $table => $fields) {
            $plain = substr($table, \strlen($prefix));

            if ($wanted !== [] && !\in_array(mb_strtolower($plain), $wanted, true)) {
                continue;
            }

            $query = $db->createQuery()
                ->update($db->quoteName($table))
                ->set($db->quoteName('checked_out') . ' = DEFAULT');

            if (($fields['checked_out_time']->Null ?? 'NO') === 'YES') {
                $query->set($db->quoteName('checked_out_time') . ' = NULL');
            } else {
                $query->set($db->quoteName('checked_out_time') . ' = ' . $db->quote($db->getNullDate()));
            }

            // Only really locked rows (NULL and 0 both mean "not locked").
            $query->where($db->quoteName('checked_out') . ' > 0');

            try {
                $db->setQuery($query)->execute();
                $rows = (int) $db->getAffectedRows();
            } catch (\Throwable $e) {
                Log::warning('Freigeben in ' . $plain . ' fehlgeschlagen: ' . $e->getMessage());

                continue;
            }

            if ($rows > 0) {
                $done['#__' . $plain] = $rows;
                $total               += $rows;
            }
        }

        if ($total > 0) {
            Log::info('Freigegeben: ' . $total . ' Eintrag/Einträge (' . implode(', ', array_map(fn($t, $n) => $t . ': ' . $n, array_keys($done), $done)) . ').');
        }

        return ['anzahl' => $total, 'tabellen' => $done];
    }

    /** @return array<string, array<string, object>>  table name (with prefix) => columns */
    private static function checkoutTables(): array
    {
        static $tables = null;

        if ($tables !== null) {
            return $tables;
        }

        $db     = State::db();
        $prefix = $db->getPrefix();
        $tables = [];

        foreach ($db->getTableList() as $table) {
            if (!str_starts_with($table, $prefix)) {
                continue;
            }

            try {
                $fields = $db->getTableColumns($table, false);
            } catch (\Throwable) {
                continue;
            }

            if (isset($fields['checked_out'], $fields['checked_out_time'])) {
                $tables[$table] = $fields;
            }
        }

        return $tables;
    }

    private static function firstColumn(array $fields, array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (isset($fields[$c])) {
                return $c;
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------ post-installation messages */

    /**
     * Post-installation messages that Joomla would show (enabled, condition met).
     *
     * @return array{anzahl:int, hinweise:array<int,array{titel:string, erweiterung:string}>}
     */
    public static function postinstall(): array
    {
        $db = State::db();

        if (!\in_array($db->getPrefix() . 'postinstall_messages', $db->getTableList(), true)) {
            return ['anzahl' => 0, 'hinweise' => []];
        }

        try {
            $rows = $db->setQuery(
                $db->createQuery()
                    ->select('m.*, e.name AS ext_name')
                    ->from($db->quoteName('#__postinstall_messages', 'm'))
                    ->join('LEFT', $db->quoteName('#__extensions', 'e'), 'e.extension_id = m.extension_id')
                    ->where($db->quoteName('m.enabled') . ' = 1')
                    ->order('m.postinstall_message_id')
            )->loadAssocList();
        } catch (\Throwable) {
            return ['anzahl' => 0, 'hinweise' => []];
        }

        $lang  = Factory::getApplication()->getLanguage();
        $notes = [];

        foreach ($rows as $row) {
            if (!self::conditionMet($row)) {
                continue;
            }

            foreach (array_filter([(string) $row['language_extension'], 'com_postinstall', 'com_cpanel', 'com_admin']) as $ext) {
                $lang->load($ext, JPATH_ADMINISTRATOR);
            }

            $notes[] = [
                'titel'       => strip_tags(Text::_((string) $row['title_key'])),
                'erweiterung' => (string) ($row['ext_name'] ?: '#' . $row['extension_id']),
            ];
        }

        return ['anzahl' => \count($notes), 'hinweise' => $notes];
    }

    /** Joomla shows a message only when its condition (if any) returns true. Unknown conditions count as shown. */
    private static function conditionMet(array $row): bool
    {
        $file   = trim((string) ($row['condition_file'] ?? ''));
        $method = trim((string) ($row['condition_method'] ?? ''));

        if ($method === '') {
            return true;
        }

        try {
            if ($file !== '') {
                $path = preg_replace(['#^admin://#', '#^site://#'], [JPATH_ADMINISTRATOR . '/', JPATH_SITE . '/'], $file);

                if (is_file($path)) {
                    require_once $path;
                }
            }

            if (str_contains($method, '::')) {
                [$class, $function] = explode('::', $method, 2);

                return class_exists($class) && method_exists($class, $function) ? (bool) $class::$function() : true;
            }

            return \function_exists($method) ? (bool) $method() : true;
        } catch (\Throwable) {
            return true;
        }
    }
}
