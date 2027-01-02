<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Channel;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\ParameterType;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Status and orders travel through two unpublished articles on the site itself:
 *
 *  - "Seitenwart – Status":   written by Seitenwart after every run (readable summary + JSON block).
 *  - "Seitenwart – Aufträge": written by an administrator or an AI assistant through Joomla's API.
 *    Requesting this article in the front end (also while unpublished) starts a run immediately.
 *
 * Orders are only accepted when the last person who saved the order article is a Super User.
 * No cloud storage is needed for any of this.
 */
final class ArticleChannel
{
    public const STATUS = 'status';
    public const ORDERS = 'auftraege';

    private const TITLES = [
        self::STATUS => 'Seitenwart – Status',
        self::ORDERS => 'Seitenwart – Aufträge',
    ];

    private const ALIASES = [
        self::STATUS => 'seitenwart-status',
        self::ORDERS => 'seitenwart-auftraege',
    ];

    /** @return array{status:int, auftraege:int} */
    public static function ids(): array
    {
        return [
            self::STATUS => self::ensure(self::STATUS),
            self::ORDERS => self::ensure(self::ORDERS),
        ];
    }

    /** ID of the article, created when missing (also after it was deleted or trashed). */
    public static function ensure(string $which): int
    {
        $db     = State::db();
        $stored = (int) State::get('article.' . $which, 0);

        if ($stored > 0) {
            $state = $db->setQuery(
                $db->createQuery()->select($db->quoteName('state'))->from('#__content')->where('id = :id')->bind(':id', $stored, ParameterType::INTEGER)
            )->loadResult();

            if ($state !== null && (int) $state !== -2) {
                self::ensureWorkflow($stored);

                return $stored;
            }
        }

        // Found again by alias (e.g. state table was reset).
        $alias = self::ALIASES[$which];
        $found = (int) $db->setQuery(
            $db->createQuery()->select('id')->from('#__content')
                ->where($db->quoteName('alias') . ' = :alias')->where($db->quoteName('state') . ' <> -2')
                ->bind(':alias', $alias)
                ->order('id ASC')
        )->loadResult();

        $id = $found ?: self::create($which);
        self::ensureWorkflow($id);
        State::set('article.' . $which, $id);

        return $id;
    }

    private static function create(string $which): int
    {
        $app   = Factory::getApplication();
        $table = $app->bootComponent('com_content')->getMVCFactory()->createTable('Article', 'Administrator');

        $table->bind([
            'title'      => self::TITLES[$which],
            'alias'      => self::ALIASES[$which],
            'catid'      => self::categoryId(),
            'state'      => 0,
            'access'     => 1,
            'language'   => '*',
            'introtext'  => $which === self::ORDERS ? self::ordersTemplate() : '<p>Noch kein Durchgang.</p>',
            'fulltext'   => '',
            'created_by' => self::superUserId(),
            'metadesc'   => '',
            'metakey'    => '',
            'images'     => '{}',
            'urls'       => '{}',
            'attribs'    => '{}',
            'metadata'   => '{"robots":"noindex, nofollow"}',
        ]);

        if (!$table->check() || !$table->store()) {
            throw new \RuntimeException('Konnte den Beitrag "' . self::TITLES[$which] . '" nicht anlegen: ' . $table->getError());
        }

        Log::info('Beitrag "' . self::TITLES[$which] . '" angelegt (ID ' . $table->id . ').');

        return (int) $table->id;
    }

    /**
     * Joomla lists (backend article manager, Web Services API) only show articles that belong to a
     * workflow stage. Articles stored through the table alone have none, so add the default stage.
     */
    private static function ensureWorkflow(int $id): void
    {
        static $checked = [];

        if (isset($checked[$id])) {
            return;
        }

        $checked[$id] = true;

        try {
            $db     = State::db();
            $prefix = $db->getPrefix();

            if (!\in_array($prefix . 'workflow_associations', $db->getTableList(), true)) {
                return;
            }

            $exists = (int) $db->setQuery(
                $db->createQuery()->select('COUNT(*)')->from('#__workflow_associations')
                    ->where('item_id = :id')->where($db->quoteName('extension') . ' = ' . $db->quote('com_content.article'))
                    ->bind(':id', $id, ParameterType::INTEGER)
            )->loadResult();

            if ($exists) {
                return;
            }

            $stage = (int) $db->setQuery(
                $db->createQuery()->select('s.id')
                    ->from($db->quoteName('#__workflow_stages', 's'))
                    ->join('INNER', $db->quoteName('#__workflows', 'w'), 'w.id = s.workflow_id')
                    ->where('w.' . $db->quoteName('default') . ' = 1')
                    ->where('w.' . $db->quoteName('extension') . ' = ' . $db->quote('com_content.article'))
                    ->where('s.' . $db->quoteName('default') . ' = 1'),
                0,
                1
            )->loadResult() ?: 1;

            $row = (object) ['item_id' => $id, 'stage_id' => $stage, 'extension' => 'com_content.article'];
            $db->insertObject('#__workflow_associations', $row);
        } catch (\Throwable $e) {
            Log::warning('Workflow-Zuordnung für Beitrag ' . $id . ' fehlgeschlagen: ' . $e->getMessage());
        }
    }

    private static function categoryId(): int
    {
        $db = State::db();

        $id = (int) $db->setQuery(
            $db->createQuery()->select('id')->from('#__categories')
                ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
                ->where($db->quoteName('alias') . ' = ' . $db->quote('uncategorised'))
                ->where($db->quoteName('published') . ' IN (0,1)')
        )->loadResult();

        if (!$id) {
            $id = (int) $db->setQuery(
                $db->createQuery()->select('id')->from('#__categories')
                    ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
                    ->where($db->quoteName('published') . ' IN (0,1)')
                    ->order('lft ASC'),
                0,
                1
            )->loadResult();
        }

        if (!$id) {
            throw new \RuntimeException('Es gibt keine Beitragskategorie, in der Seitenwart seine Beiträge anlegen kann.');
        }

        return $id;
    }

    private static function superUserId(): int
    {
        $db = State::db();

        return (int) $db->setQuery(
            $db->createQuery()->select('m.user_id')
                ->from($db->quoteName('#__user_usergroup_map', 'm'))
                ->join('INNER', $db->quoteName('#__users', 'u'), 'u.id = m.user_id')
                ->where('m.group_id = 8')->where('u.block = 0')
                ->order('m.user_id ASC'),
            0,
            1
        )->loadResult();
    }

    /* ------------------------------------------------------------------ status */

    /** Writes the status article directly (no content history entry for every run). */
    public static function writeStatus(array $status, string $summaryHtml): void
    {
        $id   = self::ensure(self::STATUS);
        $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $html = $summaryHtml . "\n<pre class=\"seitenwart-status\">" . htmlspecialchars($json, ENT_NOQUOTES, 'UTF-8') . "</pre>";
        $now  = Factory::getDate()->toSql();
        $db   = State::db();

        $db->setQuery(
            $db->createQuery()
                ->update('#__content')
                ->set($db->quoteName('introtext') . ' = :html')
                ->set($db->quoteName('fulltext') . " = ''")
                ->set($db->quoteName('modified') . ' = :now')
                ->where('id = :id')
                ->bind(':html', $html)
                ->bind(':now', $now)
                ->bind(':id', $id, ParameterType::INTEGER)
        )->execute();

        self::clearApiCaches();
    }

    /**
     * The article was changed directly in the database, so caches of API extensions do not notice.
     * "MCP Server for Joomla" keeps answers for a minute in the cache group com_mcpserver; clear it so
     * that the next read of the status article returns the new text.
     */
    private static function clearApiCaches(): void
    {
        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)
                ->createCacheController('callback', ['defaultgroup' => 'com_mcpserver'])
                ->clean('com_mcpserver');
        } catch (\Throwable) {
        }
    }

    /* ------------------------------------------------------------------ orders */

    /**
     * Reads the orders article.
     *
     * @return array{auftraege:array, fehler:?string}
     */
    public static function readOrders(): array
    {
        $id  = self::ensure(self::ORDERS);
        $db  = State::db();
        $row = $db->setQuery(
            $db->createQuery()->select($db->quoteName(['introtext', 'fulltext', 'modified_by', 'created_by']))
                ->from('#__content')->where('id = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadAssoc();

        if (!$row) {
            return ['auftraege' => [], 'fehler' => null];
        }

        $text = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>'], "\n", $row['introtext'] . "\n" . $row['fulltext'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\u{00A0}", '„', '“', '”'], [' ', '"', '"', '"'], $text);
        $data = self::extractJson($text);

        if ($data === null) {
            return ['auftraege' => [], 'fehler' => trim($text) === '' ? null : 'Im Beitrag „Seitenwart – Aufträge“ steht kein gültiges JSON.'];
        }

        $orders = isset($data['auftraege']) ? (array) $data['auftraege'] : (array_is_list($data) ? $data : []);

        if ($orders === []) {
            return ['auftraege' => [], 'fehler' => null];
        }

        $editor = (int) ($row['modified_by'] ?: $row['created_by']);

        if (!self::isSuperUser($editor)) {
            return ['auftraege' => [], 'fehler' => 'Aufträge ignoriert: Der Beitrag wurde zuletzt nicht von einem Super User gespeichert.'];
        }

        return ['auftraege' => $orders, 'fehler' => null];
    }

    /**
     * Finds the JSON object with the orders in the article text. The text may contain other JSON
     * (e.g. an example in the explanation), so the object around the key "auftraege" wins.
     */
    private static function extractJson(string $text): ?array
    {
        $key    = strpos($text, '"auftraege"');
        $starts = [];

        if ($key !== false) {
            $brace = strrpos(substr($text, 0, $key), '{');

            if ($brace !== false) {
                $starts[] = $brace;
            }
        }

        $first = strpos($text, '{');

        if ($first !== false) {
            $starts[] = $first;
        }

        foreach (array_unique($starts) as $start) {
            $end = \strlen($text);

            while (($end = strrpos(substr($text, 0, $end), '}')) !== false && $end > $start) {
                $data = json_decode(substr($text, $start, $end - $start + 1), true);

                if (\is_array($data)) {
                    return $data;
                }
            }
        }

        return null;
    }

    private static function isSuperUser(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        try {
            /** @var User $user */
            $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

            return !$user->block && $user->authorise('core.admin');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function ordersTemplate(): string
    {
        $example = json_encode([
            'auftraege' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        return '<p>Aufträge an Seitenwart. Neue Aufträge in die Liste „auftraege“ eintragen, jeder mit eigener „id“, z. B. '
            . '<code>{"id": "2026-12-15-1", "aktion": "updates_einspielen", "backup_vorher": true}</code>. '
            . 'Mögliche Aktionen: status_aktualisieren, updates_suchen, backup_erstellen, backups_hochladen, updates_einspielen (optional "nur": [Namen]). '
            . 'Ergebnisse stehen im Beitrag „Seitenwart – Status“. Wird dieser Beitrag im Frontend aufgerufen, läuft Seitenwart sofort.</p>'
            . "\n<pre>" . htmlspecialchars($example, ENT_NOQUOTES, 'UTF-8') . '</pre>';
    }
}
