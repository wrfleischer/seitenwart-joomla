<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Maintenance;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Updater\Updater;
use Joomla\CMS\Version;
use Joomla\Database\ParameterType;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Finds and installs extension updates with Joomla's own updater (the same code as System → Update → Extensions).
 * Joomla core updates are only reported; they are installed in the backend (Joomla's own update process).
 */
final class UpdateService
{
    public static function minimumStability(): int
    {
        return (int) ComponentHelper::getParams('com_installer')->get('minimum_stability', Updater::STABILITY_STABLE);
    }

    /** Asks all update servers. With $force = false this happens at most every "update_interval" hours. */
    public static function check(bool $force = false): void
    {
        $hours = max(1, Config::int('update_interval', 12));
        $last  = (int) State::get('updates.checked', 0);

        if (!$force && time() - $last < $hours * 3600) {
            return;
        }

        $app    = Factory::getApplication();
        $before = method_exists($app, 'getMessageQueue') ? $app->getMessageQueue(true) : [];

        try {
            Updater::getInstance()->findUpdates(0, 0, self::minimumStability());
            State::set('updates.checked', time());
        } catch (\Throwable $e) {
            Log::warning('Update-Prüfung fehlgeschlagen: ' . $e->getMessage());
        }

        // Joomla reports unreachable update servers as messages; keep them in our log instead of the visitor's screen.
        if (method_exists($app, 'getMessageQueue')) {
            $problems = [];

            foreach ($app->getMessageQueue(true) as $message) {
                $problems[] = trim(strip_tags((string) $message['message']));
            }

            if ($problems) {
                State::set('updates.problems', \array_slice($problems, 0, 10));
            } else {
                State::delete('updates.problems');
            }

            foreach ($before as $message) {
                $app->enqueueMessage($message['message'], $message['type']);
            }
        }
    }

    /**
     * @return array{joomla:?array, erweiterungen:array<int,array>, geprueft:?string}
     */
    public static function available(): array
    {
        $db    = State::db();
        $query = $db->createQuery()
            ->select('u.update_id, u.extension_id, u.name, u.element, u.type, u.folder, u.client_id, u.version, u.infourl')
            ->select('e.manifest_cache, e.name AS ext_name')
            ->from($db->quoteName('#__updates', 'u'))
            ->join('LEFT', $db->quoteName('#__extensions', 'e'), 'e.extension_id = u.extension_id')
            ->where('u.extension_id > 0')
            ->order('u.name');

        $rows   = $db->setQuery($query)->loadAssocList();
        $core   = null;
        $others = [];

        foreach ($rows as $row) {
            $manifest  = json_decode((string) $row['manifest_cache'], true) ?: [];
            $installed = (string) ($manifest['version'] ?? '');

            if ($installed !== '' && version_compare($row['version'], $installed, '<=')) {
                continue;
            }

            if ($row['element'] === 'joomla' && $row['type'] === 'file') {
                $core = ['installiert' => (new Version())->getShortVersion(), 'neu' => $row['version']];

                continue;
            }

            $others[] = [
                'update_id'   => (int) $row['update_id'],
                'name'        => $row['name'],
                'element'     => $row['element'],
                'typ'         => $row['type'] . ($row['folder'] ? '/' . $row['folder'] : ''),
                'installiert' => $installed,
                'neu'         => $row['version'],
                'info'        => $row['infourl'] ?: null,
            ];
        }

        $checked = (int) State::get('updates.checked', 0);

        return [
            'probleme'      => State::get('updates.problems') ?: null,
            'joomla'        => $core,
            'erweiterungen' => $others,
            'geprueft'      => $checked ? gmdate('c', $checked) : null,
        ];
    }

    /** Update IDs to install, optionally limited to names/elements/IDs listed in $only. */
    public static function select(array $only = []): array
    {
        $list = self::available()['erweiterungen'];

        // Seitenwart's own update goes last: it replaces the code that is running the job.
        usort($list, fn($a, $b) => (int) self::isOwnElement($a['element']) <=> (int) self::isOwnElement($b['element']));

        if ($only === []) {
            return array_column($list, 'update_id');
        }

        $wanted = array_map(fn($v) => mb_strtolower(trim((string) $v)), $only);
        $ids    = [];

        foreach ($list as $item) {
            if (
                \in_array((string) $item['update_id'], $wanted, true)
                || \in_array(mb_strtolower($item['element']), $wanted, true)
                || \in_array(mb_strtolower($item['name']), $wanted, true)
            ) {
                $ids[] = $item['update_id'];
            }
        }

        return $ids;
    }

    /** Package element of Seitenwart itself. */
    public const OWN_ELEMENT = 'pkg_rf_seitenwart';

    public static function isOwnElement(string $element): bool
    {
        return mb_strtolower($element) === self::OWN_ELEMENT;
    }

    /** True when the update with this ID is Seitenwart's own package. */
    public static function isOwn(int $updateId): bool
    {
        $db = State::db();

        $element = (string) $db->setQuery(
            $db->createQuery()
                ->select('element')
                ->from($db->quoteName('#__updates'))
                ->where('update_id = :id')
                ->bind(':id', $updateId, ParameterType::INTEGER)
        )->loadResult();

        return self::isOwnElement($element);
    }

    /**
     * Installs one extension update.
     *
     * @return array{ok:bool, name:string, von:string, nach:string, meldungen:array<int,string>}
     */
    public static function install(int $updateId): array
    {
        $db  = State::db();
        $row = $db->setQuery(
            $db->createQuery()
                ->select('u.*, e.manifest_cache')
                ->from($db->quoteName('#__updates', 'u'))
                ->join('LEFT', $db->quoteName('#__extensions', 'e'), 'e.extension_id = u.extension_id')
                ->where('u.update_id = :id')
                ->bind(':id', $updateId, ParameterType::INTEGER)
        )->loadAssoc();

        if (!$row) {
            return ['ok' => true, 'name' => '#' . $updateId, 'von' => '', 'nach' => '', 'meldungen' => ['Update ist nicht mehr vorhanden (vielleicht schon über ein Paket aktualisiert).']];
        }

        $manifest = json_decode((string) $row['manifest_cache'], true) ?: [];
        $from     = (string) ($manifest['version'] ?? '');
        $app      = Factory::getApplication();

        $app->getLanguage()->load('com_installer', JPATH_ADMINISTRATOR);
        $app->getLanguage()->load('lib_joomla', JPATH_ADMINISTRATOR);

        // Keep messages of the visitor's session separate from ours.
        $before = $app->getMessageQueue(true);

        try {
            self::freshInstaller();
            $model = $app->bootComponent('com_installer')->getMVCFactory()
                ->createModel('Update', 'Administrator', ['ignore_request' => true]);
            $model->update([$updateId], self::minimumStability());
            $ok = (bool) $model->getState('result');
        } catch (\Throwable $e) {
            $ok = false;
            $app->enqueueMessage($e->getMessage(), 'error');
        }

        $messages = [];

        foreach ($app->getMessageQueue(true) as $message) {
            $messages[] = trim(strip_tags((string) $message['message']));
        }

        foreach ($before as $message) {
            $app->enqueueMessage($message['message'], $message['type']);
        }

        // Read the version that is installed now.
        $manifestNow = json_decode((string) $db->setQuery(
            $db->createQuery()
                ->select('manifest_cache')
                ->from('#__extensions')
                ->where('extension_id = :eid')
                ->bind(':eid', $row['extension_id'], ParameterType::INTEGER)
        )->loadResult(), true) ?: [];

        $now = (string) ($manifestNow['version'] ?? '');

        if ($ok && $now !== '' && version_compare($now, $row['version'], '<')) {
            $ok         = false;
            $messages[] = 'Nach dem Update ist noch Version ' . $now . ' installiert.';
        }

        if ($ok) {
            try {
                \Rfleischer\RfSeitenwart\Security\Scanner::noteInstall($row['name'] . ' aktualisiert (Seitenwart-Auftrag)');
            } catch (\Throwable) {
            }
        }

        $entry = ['ok' => $ok, 'name' => $row['name'], 'von' => $from, 'nach' => $ok ? ($now ?: $row['version']) : $row['version'], 'meldungen' => array_values(array_filter($messages))];

        ($ok ? [Log::class, 'info'] : [Log::class, 'error'])(
            'Update ' . $row['name'] . ' ' . $from . ' → ' . $row['version'] . ': ' . ($ok ? 'erfolgreich' : 'fehlgeschlagen ' . implode(' ', $entry['meldungen']))
        );

        return $entry;
    }

    /**
     * Makes Joomla start the next update with a new installer object.
     *
     * Joomla keeps one installer per PHP process, and its package adapter never empties the list of extensions it
     * installed. With several updates in one run a package would therefore also claim (package_id) everything that
     * was updated before it, and uninstalling that package could remove those extensions as well.
     */
    private static function freshInstaller(): void
    {
        \Closure::bind(static function (): void {
            Installer::$instances = [];
        }, null, Installer::class)();
    }

    /**
     * Loads the home page like a visitor and checks that it still works.
     *
     * @return array{ok:bool, http:int, hinweis:string}
     */
    public static function checkSite(): array
    {
        try {
            $http     = HttpFactory::getHttp([], ['curl', 'stream']);
            $response = $http->get(Config::siteRoot() . '?seitenwart_check=' . time(), ['User-Agent' => 'Seitenwart/' . Config::VERSION], 30);
            $code     = $response->getStatusCode();
            $body     = (string) $response->getBody();
        } catch (\Throwable $e) {
            return ['ok' => false, 'http' => 0, 'hinweis' => 'Startseite nicht erreichbar: ' . $e->getMessage()];
        }

        foreach (['Fatal error', 'Parse error', 'Uncaught Error', 'Call to undefined'] as $needle) {
            if (stripos($body, $needle) !== false) {
                return ['ok' => false, 'http' => $code, 'hinweis' => 'Auf der Startseite steht eine PHP-Fehlermeldung ("' . $needle . '").'];
            }
        }

        // In maintenance mode Joomla answers every visitor with 503 and the offline page: that is expected.
        if ($code === 503 && Factory::getApplication()->get('offline')) {
            return ['ok' => true, 'http' => $code, 'hinweis' => 'Seite ist im Wartungsmodus, die Wartungsseite lädt normal (HTTP 503).'];
        }

        if ($code >= 500) {
            return ['ok' => false, 'http' => $code, 'hinweis' => 'Die Startseite antwortet mit Fehler ' . $code . '.'];
        }

        return ['ok' => true, 'http' => $code, 'hinweis' => 'Startseite lädt normal (HTTP ' . $code . ').'];
    }
}
