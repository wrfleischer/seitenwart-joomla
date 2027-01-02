<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026-2027 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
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
            Factory::getApplication()->enqueueMessage('RF Seitenwart braucht PHP ' . $this->minimumPhp . ' oder neuer.', 'error');

            return false;
        }

        if (version_compare(JVERSION, $this->minimumJoomla, '<')) {
            Factory::getApplication()->enqueueMessage('RF Seitenwart braucht Joomla ' . $this->minimumJoomla . ' oder neuer.', 'error');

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

        // Seitenwart 1.x is a different extension for Joomla. Also tried on updates, in case it failed the first time.
        if ($this->needsTakeover($db, $type)) {
            try {
                $this->takeOver($db, (string) $adapter->getManifest()->version);
                Factory::getApplication()->enqueueMessage(
                    'Alles aus Seitenwart 1.x wurde übernommen: Einstellungen, Ablage, geplante Aufgaben, Aufträge, Cron-Adresse und der Stand des Sicherheits-Scans. '
                    . 'Die alte Fassung ist jetzt ausgeschaltet. Bitte kurz prüfen und danach das Paket „Seitenwart“ deinstallieren.',
                    'success'
                );
            } catch (\Throwable $e) {
                // The old version stays on, so orders, backups and scans go on as before.
                Factory::getApplication()->enqueueMessage(
                    'Die Daten aus Seitenwart 1.x konnten nicht übernommen werden, die alte Fassung bleibt eingeschaltet. ' . $e->getMessage()
                    . ' Zum Wiederholen dieses Paket einfach noch einmal installieren.',
                    'error'
                );
            }

            return true;
        }

        // Both plugins are needed; switch them on after the first installation.
        if ($type === 'install' || $type === 'discover_install') {
            $query = $db->createQuery()
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('enabled') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('rf_seitenwart'))
                ->whereIn($db->quoteName('folder'), ['system', 'task'], \Joomla\Database\ParameterType::STRING);
            $db->setQuery($query)->execute();
        }

        if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            Factory::getApplication()->enqueueMessage('Hinweis: Die PHP-Erweiterung "sodium" fehlt. Ohne sie kann Seitenwart Backups nicht verschlüsseln.', 'warning');
        }

        $id = (int) $db->setQuery(
            $db->createQuery()->select('extension_id')->from('#__extensions')
                ->where('type = ' . $db->quote('plugin'))->where('folder = ' . $db->quote('system'))->where('element = ' . $db->quote('rf_seitenwart'))
        )->loadResult();

        if ($type === 'update') {
            Factory::getApplication()->enqueueMessage('RF Seitenwart wurde aktualisiert. Die Einstellungen bleiben erhalten, es ist nichts weiter zu tun.', 'message');
        } else {
            Factory::getApplication()->enqueueMessage(
                'RF Seitenwart ist installiert. Nächste Schritte: <a href="index.php?option=com_plugins&task=plugin.edit&extension_id=' . $id . '">Einstellungen öffnen</a> '
                . '(Backup-Programm wählen, optional Ablage wie Google Drive oder Nextcloud einrichten). Die geplante Aufgabe „Seitenwart: Wartung“ legt Seitenwart beim nächsten Seitenaufruf selbst an. '
                . 'Die Beiträge „Seitenwart – Status“ und „Seitenwart – Aufträge“ werden beim ersten Seitenaufruf automatisch angelegt.',
                'message'
            );
        }

        return true;
    }

    /** The old version is installed (also when it is switched off) and the new one has not worked yet. */
    private function needsTakeover(DatabaseInterface $db, string $type): bool
    {
        $find = fn (string $element) => $db->setQuery(
            $db->createQuery()->select($db->quoteName('enabled'))->from($db->quoteName('#__extensions'))->where($this->plugin($db, $element, 'system'))
        )->loadResult();

        if ($find('seitenwart') === null || (int) $find('rf_seitenwart') !== 0) {
            return false;
        }

        // New to Joomla but with data in its tables: they were left behind when a backup with Seitenwart 1.x was restored.
        // The old version is the one in use then, takeOver() replaces the left-over data.
        if ($type !== 'update') {
            return true;
        }

        return (int) $db->setQuery($db->createQuery()->select('COUNT(*)')->from($db->quoteName('#__rf_seitenwart_state')))->loadResult() === 0;
    }

    /** All or nothing: copies everything and only then switches from the old to the new version. */
    private function takeOver(DatabaseInterface $db, string $version): void
    {
        $name = [$db, 'quoteName'];

        // A run that is writing right now would be copied half.
        $lock = json_decode((string) $db->setQuery(
            $db->createQuery()->select($name('value'))->from($name('#__seitenwart_state'))->where($name('name') . ' = ' . $db->quote('lock.worker'))
        )->loadResult(), true);

        if (\is_array($lock) && time() - (int) ($lock['time'] ?? 0) < 300) {
            throw new \RuntimeException('Seitenwart arbeitet gerade, bitte fünf Minuten warten.');
        }

        $db->transactionStart();

        try {
            foreach (['state', 'files', 'scan'] as $table) {
                $old = '#__seitenwart_' . $table;
                $new = '#__rf_seitenwart_' . $table;

                // Tables that grew over several versions can have their columns in another order.
                $columns = implode(', ', array_map($name, array_intersect(array_keys($db->getTableColumns($new)), array_keys($db->getTableColumns($old)))));
                $db->setQuery('DELETE FROM ' . $name($new))->execute();
                $db->setQuery(
                    'INSERT INTO ' . $name($new) . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $name($old)
                    . ($table === 'state' ? ' WHERE ' . $name('name') . ' NOT LIKE ' . $db->quote('lock.%') : '')
                )->execute();
            }

            // The next security scan takes the new files over instead of reporting them.
            $installs   = json_decode((string) $db->setQuery(
                $db->createQuery()->select($name('value'))->from($name('#__rf_seitenwart_state'))->where($name('name') . ' = ' . $db->quote('scan.installs'))
            )->loadResult(), true) ?: [];
            $installs[] = ['was' => 'RF Seitenwart ' . $version . ' installiert', 'zeit' => gmdate('c')];
            $db->setQuery($db->createQuery()->delete($name('#__rf_seitenwart_state'))->where($name('name') . ' = ' . $db->quote('scan.installs')))->execute();
            $row = (object) ['name' => 'scan.installs', 'value' => json_encode($installs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated' => Factory::getDate()->toSql()];
            $db->insertObject('#__rf_seitenwart_state', $row);

            foreach (['wartung', 'backup'] as $task) {
                $db->setQuery(
                    $db->createQuery()->update($name('#__scheduler_tasks'))
                        ->set($name('type') . ' = ' . $db->quote('rf_seitenwart.' . $task))
                        ->where($name('type') . ' = ' . $db->quote('seitenwart.' . $task))
                )->execute();
            }

            foreach (['system', 'task'] as $group) {
                $row = $db->setQuery(
                    $db->createQuery()->select($name(['params', 'access', 'ordering', 'enabled']))->from($name('#__extensions'))->where($this->plugin($db, 'seitenwart', $group))
                )->loadObject();

                if (!$row) {
                    continue;
                }

                $db->setQuery(
                    $db->createQuery()->update($name('#__extensions'))
                        ->set($name('params') . ' = ' . $db->quote($row->params))
                        ->set($name('access') . ' = ' . (int) $row->access)
                        ->set($name('ordering') . ' = ' . (int) $row->ordering)
                        ->set($name('enabled') . ' = ' . (int) $row->enabled)
                        ->where($this->plugin($db, 'rf_seitenwart', $group))
                )->execute();
                $db->setQuery(
                    $db->createQuery()->update($name('#__extensions'))->set($name('enabled') . ' = 0')->where($this->plugin($db, 'seitenwart', $group))
                )->execute();
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }

        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_plugins'])->clean();
        } catch (\Throwable) {
            // A full cache only delays the change.
        }
    }

    private function plugin(DatabaseInterface $db, string $element, string $group): array
    {
        return [
            $db->quoteName('type') . ' = ' . $db->quote('plugin'),
            $db->quoteName('element') . ' = ' . $db->quote($element),
            $db->quoteName('folder') . ' = ' . $db->quote($group),
        ];
    }
};
