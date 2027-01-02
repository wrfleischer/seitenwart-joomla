<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Joomla\CMS\Log\Log as JLog;

\defined('_JEXEC') or die;

/**
 * Writes to administrator/logs/rf_seitenwart.php and keeps the last entries for the status file.
 */
final class Log
{
    private static bool $registered = false;

    public static function info(string $message): void
    {
        self::add($message, 'info');
    }

    public static function warning(string $message): void
    {
        self::add($message, 'warnung');
    }

    public static function error(string $message): void
    {
        self::add($message, 'fehler');
    }

    public static function add(string $message, string $level = 'info'): void
    {
        if (!self::$registered) {
            JLog::addLogger(['text_file' => 'rf_seitenwart.php'], JLog::ALL, ['rf_seitenwart']);
            self::$registered = true;
        }

        $priority = match ($level) {
            'fehler'  => JLog::ERROR,
            'warnung' => JLog::WARNING,
            default   => JLog::INFO,
        };

        try {
            JLog::add($message, $priority, 'rf_seitenwart');
        } catch (\Throwable) {
            // Logging must never break a run.
        }

        try {
            $recent   = State::get('log.recent', []);
            $recent[] = ['zeit' => gmdate('c'), 'stufe' => $level, 'text' => mb_substr($message, 0, 500)];
            State::set('log.recent', \array_slice($recent, -40));
        } catch (\Throwable) {
        }
    }

    /** @return array<int, array{zeit:string, stufe:string, text:string}> */
    public static function recent(int $limit = 20): array
    {
        $recent = State::get('log.recent', []);

        return \array_slice(\is_array($recent) ? $recent : [], -$limit);
    }
}
