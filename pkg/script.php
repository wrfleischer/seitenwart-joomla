<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

return new class () implements InstallerScriptInterface {
    private string $minimumPhp    = '8.2.0';
    private string $minimumJoomla = '5.2.0';

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        if (version_compare(PHP_VERSION, $this->minimumPhp, '<')) {
            Factory::getApplication()->enqueueMessage('Seitenwart braucht PHP ' . $this->minimumPhp . ' oder neuer.', 'error');

            return false;
        }

        if (version_compare(JVERSION, $this->minimumJoomla, '<')) {
            Factory::getApplication()->enqueueMessage('Seitenwart braucht Joomla ' . $this->minimumJoomla . ' oder neuer.', 'error');

            return false;
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // The version now called 1.2.4 was numbered 1.3.0 for a short time. Remove that trace, otherwise
        // Joomla would skip the database updates of 1.2.5 and later on such a site.
        $stray = JPATH_PLUGINS . '/system/seitenwart/sql/updates/mysql/1.3.0.sql';

        if (is_file($stray)) {
            @unlink($stray);
            $db->setQuery(
                $db->createQuery()->update($db->quoteName('#__schemas'))
                    ->set($db->quoteName('version_id') . ' = ' . $db->quote('1.2.4'))
                    ->where($db->quoteName('version_id') . ' = ' . $db->quote('1.3.0'))
                    ->where($db->quoteName('extension_id') . ' = (SELECT ' . $db->quoteName('extension_id') . ' FROM ' . $db->quoteName('#__extensions')
                        . ' WHERE type = ' . $db->quote('plugin') . ' AND folder = ' . $db->quote('system') . ' AND element = ' . $db->quote('seitenwart') . ')')
            )->execute();
        }

        // Both plugins are needed; switch them on after the first installation.
        if ($type === 'install' || $type === 'discover_install') {
            $query = $db->createQuery()
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('enabled') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('seitenwart'))
                ->whereIn($db->quoteName('folder'), ['system', 'task'], \Joomla\Database\ParameterType::STRING);
            $db->setQuery($query)->execute();
        }

        if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            Factory::getApplication()->enqueueMessage('Hinweis: Die PHP-Erweiterung "sodium" fehlt. Ohne sie kann Seitenwart Backups nicht verschlüsseln.', 'warning');
        }

        $id = (int) $db->setQuery(
            $db->createQuery()->select('extension_id')->from('#__extensions')
                ->where('type = ' . $db->quote('plugin'))->where('folder = ' . $db->quote('system'))->where('element = ' . $db->quote('seitenwart'))
        )->loadResult();

        if ($type === 'update') {
            Factory::getApplication()->enqueueMessage('Seitenwart wurde aktualisiert. Die Einstellungen bleiben erhalten, es ist nichts weiter zu tun.', 'message');
        } else {
            Factory::getApplication()->enqueueMessage(
                'Seitenwart ist installiert. Nächste Schritte: <a href="index.php?option=com_plugins&task=plugin.edit&extension_id=' . $id . '">Einstellungen öffnen</a> '
                . '(Backup-Programm wählen, optional Ablage wie Google Drive oder Nextcloud einrichten). Die geplante Aufgabe „Seitenwart: Wartung“ legt Seitenwart beim nächsten Seitenaufruf selbst an. '
                . 'Die Beiträge „Seitenwart – Status“ und „Seitenwart – Aufträge“ werden beim ersten Seitenaufruf automatisch angelegt.',
                'message'
            );
        }

        return true;
    }
};
