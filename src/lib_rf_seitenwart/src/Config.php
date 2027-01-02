<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Settings of the package. They live in the options of the plugin "System - RF Seitenwart".
 */
final class Config
{
    public const VERSION = '2.0.0';

    private static ?Registry $params = null;

    public static function params(): Registry
    {
        if (self::$params === null) {
            $db    = State::db();
            $query = $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('rf_seitenwart'));

            self::$params = new Registry((string) $db->setQuery($query)->loadResult());
        }

        return self::$params;
    }

    public static function reset(): void
    {
        self::$params = null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::params()->get($key, $default);

        return ($value === '' || $value === null) ? $default : $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        return (bool) (int) self::get($key, $default ? 1 : 0);
    }

    public static function int(string $key, int $default = 0): int
    {
        return (int) self::get($key, $default);
    }

    /** Name used for the Drive sub folder and in every file name, e.g. "us-cars-koserow.de". */
    public static function siteName(): string
    {
        $name = trim((string) self::get('site_name', ''));

        if ($name === '') {
            $name = self::host();
        }

        // Only characters that are safe in file names on Windows, macOS and Drive.
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);

        return trim((string) $name, '-.') ?: 'joomla-seite';
    }

    /**
     * Public address of the site's front end, e.g. "https://www.example.de/".
     * Works the same in the backend, the front end and the command line (last web value is remembered).
     */
    public static function siteRoot(): string
    {
        static $root = null;

        if ($root !== null) {
            return $root;
        }

        if (\in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            try {
                $stored = State::get('site.root');
            } catch (\Throwable) {
                $stored = null;
            }

            return $root = \is_string($stored) && $stored !== '' ? $stored : rtrim(Uri::root(), '/') . '/';
        }

        $value = rtrim(Uri::root(), '/');

        if (preg_match('#/(administrator|api)$#i', $value)) {
            $value = preg_replace('#/(administrator|api)$#i', '', $value);
        }

        $root = $value . '/';

        try {
            if (State::get('site.root') !== $root) {
                State::set('site.root', $root);
            }
        } catch (\Throwable) {
        }

        return $root;
    }

    public static function host(): string
    {
        $host = (string) Uri::getInstance(self::siteRoot())->getHost();
        $host = preg_replace('/^www\./i', '', $host);

        return $host !== '' ? $host : 'joomla-seite';
    }

    /** Redirect URI that has to be entered in the Google Cloud Console. */
    public static function redirectUri(): string
    {
        return self::siteRoot()
            . 'administrator/index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&action=callback';
    }

    public static function tmpDir(): string
    {
        $app = \Joomla\CMS\Factory::getApplication();
        $tmp = rtrim((string) $app->get('tmp_path', JPATH_ROOT . '/tmp'), '/\\');
        $dir = $tmp . '/seitenwart';

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($dir . '/index.html', '<!DOCTYPE html><title></title>');
        }

        return $dir;
    }
}
