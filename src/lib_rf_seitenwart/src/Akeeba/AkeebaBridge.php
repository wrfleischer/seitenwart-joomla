<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Akeeba;

use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Everything Seitenwart needs from Akeeba Backup (Core or Pro, version 9/10).
 *
 * Reading the list of finished backups only uses Akeeba's database table and the archive files.
 * Taking a backup uses Akeeba's own backup model; that part depends on Akeeba internals and
 * reports clearly when it does not work with the installed version.
 */
final class AkeebaBridge
{
    public const TABLE = '#__akeebabackup_backups';

    /**
     * True once a backup ended (finished or failed) in this PHP process. Akeeba's engine keeps its settings
     * and paths in memory, so the next backup must start in a fresh process.
     */
    private static bool $engineUsed = false;

    public static function installed(): bool
    {
        return ComponentHelper::isInstalled('com_akeebabackup') && self::tableExists();
    }

    private static function tableExists(): bool
    {
        static $exists = null;

        if ($exists === null) {
            $db     = State::db();
            $prefix = $db->getPrefix();
            $exists = \in_array($prefix . 'akeebabackup_backups', $db->getTableList(), true);
        }

        return $exists;
    }

    /**
     * Finished backups that still have their archive files on the server, newest first.
     *
     * @return array<int, array{ref:string, id:int, start:string, end:string, description:string, origin:string, size:int, files:array<int,string>}>
     */
    public static function finishedBackups(int $limit = 20): array
    {
        if (!self::tableExists()) {
            return [];
        }

        $db    = State::db();
        $query = $db->createQuery()
            ->select('*')
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('status') . ' = ' . $db->quote('complete'))
            ->order($db->quoteName('id') . ' DESC');

        $rows    = $db->setQuery($query, 0, $limit)->loadAssocList();
        $backups = [];

        foreach ($rows as $row) {
            $files = self::partsOf($row);

            $backups[] = [
                'ref'         => 'akeeba-' . (int) $row['id'],
                'id'          => (int) $row['id'],
                'start'       => (string) ($row['backupstart'] ?? ''),
                'end'         => (string) ($row['backupend'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'origin'      => (string) ($row['origin'] ?? ''),
                'size'        => (int) ($row['total_size'] ?? 0),
                'files'       => $files,
            ];
        }

        return $backups;
    }

    /** Last backup of any status (to show failed or running backups in the status). */
    public static function lastRecord(): ?array
    {
        if (!self::tableExists()) {
            return null;
        }

        $db  = State::db();
        $row = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::TABLE))->order($db->quoteName('id') . ' DESC'),
            0,
            1
        )->loadAssoc();

        return $row ?: null;
    }

    /** Archive part files of a backup record that exist on disk (all parts, main archive last). */
    private static function partsOf(array $row): array
    {
        $main = (string) ($row['absolute_path'] ?? '');

        if ($main === '' || (isset($row['filesexist']) && !(int) $row['filesexist'])) {
            return [];
        }

        if (!is_file($main)) {
            // The backup folder may have moved; try the configured folder with the archive name.
            $alt = rtrim(self::outputFolder(), '/\\') . '/' . basename($main);

            if (!is_file($alt)) {
                return [];
            }

            $main = $alt;
        }

        $parts = max(1, (int) ($row['multipart'] ?? 1));
        $files = [];

        if ($parts > 1) {
            $ext  = strtolower(pathinfo($main, PATHINFO_EXTENSION));
            $base = substr($main, 0, -\strlen($ext));
            $lead = $ext === 'zip' ? 'z' : ($ext === 'jps' ? 'j' : 'j');

            for ($i = 1; $i < $parts; $i++) {
                $part = $base . $lead . str_pad((string) $i, 2, '0', STR_PAD_LEFT);

                if (!is_file($part)) {
                    return [];
                }

                $files[] = $part;
            }
        }

        $files[] = $main;

        return $files;
    }

    /** Folder that holds the archives (setting, otherwise Akeeba's default folder). */
    public static function outputFolder(): string
    {
        $folder = trim((string) Config::get('backup_folder', ''));

        if ($folder === '') {
            return JPATH_ADMINISTRATOR . '/components/com_akeebabackup/backup';
        }

        if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $folder)) {
            $folder = JPATH_ROOT . '/' . ltrim($folder, '/\\');
        }

        return $folder;
    }

    /**
     * Backups found by scanning the folder (for setups without Akeeba's table, or another backup tool).
     * A backup counts as finished when its newest part has not changed for the configured minutes.
     */
    public static function backupsInFolder(): array
    {
        $folder = self::outputFolder();

        if (!is_dir($folder)) {
            return [];
        }

        $minAge = max(1, Config::int('min_age', 15)) * 60;
        $groups = [];

        foreach (new \DirectoryIterator($folder) as $file) {
            if (!$file->isFile() || !preg_match('/\.(jpa|jps|zip|j\d{2}|z\d{2})$/i', $file->getFilename())) {
                continue;
            }

            $base              = preg_replace('/\.(jpa|jps|zip|j\d{2}|z\d{2})$/i', '', $file->getFilename());
            $groups[$base][]   = $file->getPathname();
        }

        $backups = [];

        foreach ($groups as $base => $files) {
            sort($files);
            $main = null;

            foreach ($files as $f) {
                if (preg_match('/\.(jpa|jps|zip)$/i', $f)) {
                    $main = $f;
                }
            }

            if ($main === null) {
                continue;
            }

            $newest = max(array_map('filemtime', $files));

            if (time() - $newest < $minAge) {
                continue;
            }

            // Main archive last, like Akeeba writes it.
            $files = array_values(array_filter($files, fn($f) => $f !== $main));
            $files[] = $main;

            $backups[] = [
                'ref'         => 'datei-' . substr(sha1($base), 0, 12),
                'id'          => 0,
                'start'       => gmdate('Y-m-d H:i:s', filemtime($main)),
                'end'         => gmdate('Y-m-d H:i:s', $newest),
                'description' => $base,
                'origin'      => 'ordner',
                'size'        => array_sum(array_map('filesize', $files)),
                'files'       => $files,
            ];
        }

        usort($backups, fn($a, $b) => strcmp($b['start'], $a['start']));

        return $backups;
    }

    /** Backups to look at, depending on the "source" setting. */
    public static function availableBackups(): array
    {
        if (Config::get('source', 'akeeba') === 'ordner' || !self::installed()) {
            return self::backupsInFolder();
        }

        return self::finishedBackups();
    }

    /* ------------------------------------------------------------------ taking a backup (experimental) */

    /**
     * Starts or continues a backup. Returns ['done' => bool, 'error' => string, 'progress' => int, 'id' => int].
     * Call again (in the next run) as long as done is false and error is empty.
     */
    public static function backupStep(string $description, float $deadline): array
    {
        if (!ComponentHelper::isInstalled('com_akeebabackup')) {
            return ['done' => false, 'error' => 'Akeeba Backup ist nicht installiert.', 'progress' => 0, 'id' => 0];
        }

        $job = State::get('akeeba.job');

        if (self::$engineUsed && !\is_array($job)) {
            // Not an error: the caller simply tries again in the next run.
            return ['done' => false, 'error' => '', 'progress' => 0, 'id' => 0];
        }

        try {
            $model = self::backupModel();

            if (!\is_array($job)) {
                $profile = max(1, Config::int('akeeba_profile', 1));
                $tag     = 'backend';
                $backupId = 'id-seitenwart-' . gmdate('YmdHis');

                $model->setState('profile', $profile);
                $model->setState('tag', $tag);
                $model->setState('backupid', $backupId);
                $model->setState('description', $description);
                $model->setState('comment', 'Automatisch erstellt von Seitenwart');

                self::setActiveProfile($profile);
                self::repairOutputFolder($profile);

                $result = $model->startBackup();
                $job    = ['tag' => $tag, 'backupid' => $result['backupid'] ?? $backupId, 'profile' => $profile, 'started' => time()];
                State::set('akeeba.job', $job);
            } else {
                $result = ['HasRun' => 0];
            }

            while (empty($result['Error']) && !self::finished($result) && microtime(true) < $deadline) {
                self::setActiveProfile((int) $job['profile']);
                $model->setState('profile', (int) $job['profile']);
                $model->setState('tag', $job['tag']);
                $model->setState('backupid', $job['backupid']);
                $result = $model->stepBackup();
            }
        } catch (\Throwable $e) {
            self::endJob();

            return [
                'done'     => false,
                'error'    => 'Akeeba-Backup konnte nicht gestartet werden (' . $e->getMessage() . '). Bitte das Backup im Backend von Akeeba starten.',
                'progress' => 0,
                'id'       => 0,
            ];
        }

        if (!empty($result['Error'])) {
            self::endJob();

            return ['done' => false, 'error' => 'Akeeba meldet: ' . strip_tags((string) $result['Error']), 'progress' => 0, 'id' => 0];
        }

        if (self::finished($result)) {
            self::endJob();
            $last = self::lastRecord();

            return ['done' => true, 'error' => '', 'progress' => 100, 'id' => (int) ($last['id'] ?? 0)];
        }

        if (time() - (int) ($job['started'] ?? time()) > 6 * 3600) {
            self::endJob();

            return ['done' => false, 'error' => 'Das Backup läuft seit über 6 Stunden und wurde abgebrochen.', 'progress' => 0, 'id' => 0];
        }

        return ['done' => false, 'error' => '', 'progress' => (int) ($result['Progress'] ?? 0), 'id' => 0];
    }

    private static function endJob(): void
    {
        State::delete('akeeba.job');
        self::$engineUsed = true;
    }

    /** Errors about folders or temporary files of the engine; a fresh start often solves them. */
    public static function isPathError(string $error): bool
    {
        return (bool) preg_match('/output directory|factory state|storage filename|akstorage/i', $error);
    }

    public static function backupRunning(): bool
    {
        return \is_array(State::get('akeeba.job'));
    }

    private static function finished(array $result): bool
    {
        // Akeeba sets HasRun to 1 once the engine has nothing left to do.
        return !empty($result['HasRun']) && empty($result['Error']);
    }

    private static function backupModel(): object
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_akeebabackup', JPATH_ADMINISTRATOR);

        $component = $app->bootComponent('com_akeebabackup');

        // Akeeba loads its backup engine when the component is dispatched. Do the same here.
        $trait = 'Akeeba\\Component\\AkeebaBackup\\Administrator\\Mixin\\AkeebaEngineTrait';

        if (trait_exists($trait) && self::traitIsSelfContained($trait)) {
            $loader = new class () {
                use \Akeeba\Component\AkeebaBackup\Administrator\Mixin\AkeebaEngineTrait;

                public function seitenwartBoot(): void
                {
                    if (method_exists($this, 'loadAkeebaEngine')) {
                        $this->loadAkeebaEngine();
                    }

                    if (method_exists($this, 'loadAkeebaEngineConfiguration')) {
                        $this->loadAkeebaEngineConfiguration();
                    }
                }
            };
            $loader->seitenwartBoot();
        }

        $model = $component->getMVCFactory()->createModel('Backup', 'Administrator', ['ignore_request' => true]);

        if (!\is_object($model) || !method_exists($model, 'startBackup') || !method_exists($model, 'stepBackup')) {
            throw new \RuntimeException('diese Akeeba-Version bietet die erwarteten Backup-Funktionen nicht');
        }

        return $model;
    }

    /** A trait with abstract methods would end PHP with a fatal error when used here, so check first. */
    private static function traitIsSelfContained(string $trait): bool
    {
        try {
            $reflection = new \ReflectionClass($trait);

            foreach ($reflection->getMethods() as $method) {
                if ($method->isAbstract()) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * After a move the profile may still name the backup folder of the old server. When that folder does not
     * exist here, switch the profile back to Akeeba's default folder ([DEFAULT_OUTPUT]) before the backup starts.
     * A folder that exists is never changed, even if it is not writable (that needs a person to look at it).
     */
    private static function repairOutputFolder(int $profile): void
    {
        if (!class_exists('Akeeba\\Engine\\Factory') || !class_exists('Akeeba\\Engine\\Platform')) {
            return;
        }

        try {
            $config  = \Akeeba\Engine\Factory::getConfiguration();
            $current = trim((string) $config->get('akeeba.basic.output_directory', '[DEFAULT_OUTPUT]'));

            if ($current === '' || $current === '[DEFAULT_OUTPUT]') {
                return;
            }

            $resolved = self::translateFolder($current);

            if ($resolved !== '' && is_dir($resolved)) {
                return;
            }

            $default = self::translateFolder('[DEFAULT_OUTPUT]');

            if ($default === '' || str_contains($default, '[')) {
                $default = JPATH_ADMINISTRATOR . '/components/com_akeebabackup/backup';
            }

            if (!is_dir($default) || !is_writable($default)) {
                return;
            }

            $config->set('akeeba.basic.output_directory', '[DEFAULT_OUTPUT]');
            \Akeeba\Engine\Platform::getInstance()->save_configuration($profile);

            \Rfleischer\RfSeitenwart\Log::warning(
                'Akeeba-Profil ' . $profile . ': Backup-Ordner „' . $current . '“ gibt es auf diesem Server nicht. '
                . 'Er wurde auf den Standard-Ordner zurückgestellt ([DEFAULT_OUTPUT] = ' . $default . ').'
            );
        } catch (\Throwable $e) {
            \Rfleischer\RfSeitenwart\Log::warning('Backup-Ordner von Akeeba konnte nicht geprüft werden: ' . $e->getMessage());
        }
    }

    /** Resolves Akeeba placeholders such as [DEFAULT_OUTPUT] or [SITEROOT] to a real path. */
    private static function translateFolder(string $folder): string
    {
        try {
            $tools = \Akeeba\Engine\Factory::getFilesystemTools();

            if (\is_object($tools) && method_exists($tools, 'translateStockDirs')) {
                return rtrim((string) $tools->translateStockDirs($folder, true, true), '/\\');
            }
        } catch (\Throwable) {
        }

        return str_contains($folder, '[') ? '' : rtrim($folder, '/\\');
    }

    private static function setActiveProfile(int $profile): void
    {
        try {
            Factory::getApplication()->getSession()->set('akeebabackup.profile', $profile);
        } catch (\Throwable) {
        }

        if (class_exists('Akeeba\\Engine\\Platform')) {
            try {
                \Akeeba\Engine\Platform::getInstance()->load_configuration($profile);
            } catch (\Throwable) {
            }
        }
    }
}
