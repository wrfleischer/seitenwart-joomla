<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Seitenwart\Security;

use Joomla\CMS\Factory;
use Joomla\Database\ParameterType;
use Rfleischer\Seitenwart\Config;
use Rfleischer\Seitenwart\Log;
use Rfleischer\Seitenwart\State;

\defined('_JEXEC') or die;

/**
 * Security scan ("Sicherheits-Scan").
 *
 * 1. Compares code files with a stored clean state (one fingerprint per file, no copies).
 * 2. Looks for general warning signs: code in image/tmp folders, obfuscated code, known backdoor names.
 * 3. Checks the database: new super users, new scheduled tasks, new external hosts in content.
 *
 * Findings stay open until somebody accepts them (order "stand_uebernehmen" or the button in the settings).
 * Installs and updates done through Joomla are taken over automatically, but listed as "übernommen".
 * The scan runs in short steps inside the normal Seitenwart runs and never on page views.
 */
final class Scanner
{
    public const TABLE = '#__seitenwart_scan';

    /** Files whose content and changes are tracked. */
    private const CODE_EXT = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'pht', 'inc', 'js'];

    /** Files tracked by name, wherever they are. */
    private const CODE_NAMES = ['.htaccess', '.user.ini', 'php.ini', 'web.config'];

    /** PHP-like extensions (content is checked for warning signs). */
    private const PHP_EXT = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'pht', 'inc'];

    /** Folders that change all the time; never walked. */
    private const ALWAYS_EXCLUDED = ['cache', 'administrator/cache', 'logs', 'administrator/logs', '.git', 'node_modules'];

    /** Folders where code does not belong. */
    private const NO_CODE_FOLDERS = ['images', 'tmp'];

    private const LIST_LIMIT = 200;

    /** A daily scan that is this many seconds late counts as overdue. */
    private const OVERDUE_AFTER = 6 * 3600;

    /* ------------------------------------------------------------------ public API */

    public static function enabled(): bool
    {
        return Config::bool('scan_enabled', false);
    }

    public static function running(): bool
    {
        return \is_array(State::get('scan.job'));
    }

    /** Asks for a scan in the next run (order or button). */
    public static function request(): void
    {
        State::set('scan.requested', time());
    }

    /** Called by the system plugin after Joomla installed, updated or removed an extension. */
    public static function noteInstall(string $what): void
    {
        try {
            $list   = State::get('scan.installs', []);
            $list[] = ['was' => mb_substr($what, 0, 120), 'zeit' => gmdate('c')];
            State::set('scan.installs', \array_slice($list, -50));
        } catch (\Throwable) {
        }
    }

    /**
     * Starts a due scan or continues the running one until $deadline.
     *
     * @return bool  true when a scan is still running afterwards
     */
    public static function tick(float $deadline): bool
    {
        if (!self::enabled() || !self::tableExists()) {
            return false;
        }

        $job = State::get('scan.job');

        if (!\is_array($job)) {
            if (!self::due()) {
                return false;
            }

            if (self::overdue()) {
                Log::warning('Der tägliche Sicherheits-Scan war überfällig (geplant ab ' . gmdate('d.m.Y H:i', self::nextDue()) . ' UTC) und wird jetzt nachgeholt.');
            }

            $job = self::start();
        }

        try {
            while (microtime(true) < $deadline && $job['phase'] !== 'fertig') {
                $job = match ($job['phase']) {
                    'dateien'   => self::walkStep($job, $deadline),
                    'abschluss' => self::finish($job),
                    default     => array_merge($job, ['phase' => 'fertig']),
                };
            }
        } catch (\Throwable $e) {
            State::delete('scan.job');
            Log::error('Sicherheits-Scan abgebrochen: ' . $e->getMessage());

            return false;
        }

        if ($job['phase'] === 'fertig') {
            State::delete('scan.job');

            return false;
        }

        State::set('scan.job', $job);

        return true;
    }

    /**
     * Accepts open findings as "in Ordnung".
     *
     * @param   string  $only  Folder (e.g. "plugins/system/meinplugin") or "datenbank"; empty = everything.
     *
     * @return int  number of findings accepted
     */
    public static function accept(string $only = ''): int
    {
        $only = trim(str_replace('\\', '/', $only), '/ ');
        $open = State::get('scan.offen', []);
        $kept = [];
        $n    = 0;
        $db   = false;
        $ok   = State::get('scan.warn_ok', []);

        foreach ($open as $key => $finding) {
            $isDb = str_starts_with($key, 'db:');
            $path = (string) ($finding['pfad'] ?? '');

            $match = $only === ''
                || ($only === 'datenbank' && $isDb)
                || (!$isDb && ($path === $only || str_starts_with($path, $only . '/')));

            if ($match) {
                $n++;
                $db = $db || $isDb;

                if (str_starts_with($key, 'warn:')) {
                    $ok[$key] = gmdate('c');
                }
            } else {
                $kept[$key] = $finding;
            }
        }

        if ($db) {
            State::set('scan.db_stand', self::databaseState());
        }

        State::set('scan.offen', $kept);
        State::set('scan.warn_ok', \array_slice($ok, -1000, null, true));
        Log::info('Sicherheits-Scan: ' . $n . ' Meldung(en) als in Ordnung übernommen' . ($only !== '' ? ' (' . $only . ')' : '') . '.');

        return $n;
    }

    /** True when the daily scan should have run hours ago (nothing starts Seitenwart, or the scan breaks off). */
    public static function overdue(): bool
    {
        return self::enabled() && \is_array(State::get('scan.last')) && time() > self::nextDue() + self::OVERDUE_AFTER;
    }

    /** Short status for the status article and the settings. */
    public static function status(): array
    {
        $open = State::get('scan.offen', []);
        $job  = State::get('scan.job');

        return [
            'an'           => self::enabled(),
            'laeuft'       => \is_array($job) ? ['seit' => $job['start'], 'dateien' => $job['dateien']] : null,
            'letzter_scan' => State::get('scan.last'),
            'offen_anzahl' => \count($open),
            'offen'        => \array_slice(array_values($open), 0, 30),
            'naechster'    => self::enabled() ? gmdate('c', self::nextDue()) : null,
            'ueberfaellig' => self::overdue(),
        ];
    }

    /* ------------------------------------------------------------------ scheduling */

    private static function due(): bool
    {
        if (State::get('scan.requested')) {
            return true;
        }

        // First scan as soon as the scan is switched on.
        if (!State::get('scan.last')) {
            return true;
        }

        return time() >= self::nextDue();
    }

    /** Next run at the configured hour (site time zone), at least 6 hours after the last scan. */
    private static function nextDue(): int
    {
        $last = State::get('scan.last');
        $from = \is_array($last) ? (int) strtotime($last['ende'] ?? 'now') + 6 * 3600 : time();
        $hour = max(0, min(23, Config::int('scan_hour', 3)));

        try {
            $tz = new \DateTimeZone((string) (Factory::getApplication()->get('offset') ?: 'UTC'));
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }

        $day = (new \DateTimeImmutable('@' . $from))->setTimezone($tz)->setTime($hour, 0);

        while ($day->getTimestamp() < $from) {
            $day = $day->modify('+1 day');
        }

        return $day->getTimestamp();
    }

    private static function start(): array
    {
        State::delete('scan.requested');
        $first = !State::get('scan.last');

        $job = [
            'phase'      => 'dateien',
            'lauf'       => (int) State::get('scan.run', 0) + 1,
            'start'      => gmdate('c'),
            'erst'       => $first,
            'stapel'     => [''],
            'dateien'    => 0,
            'neu'        => [],
            'geaendert'  => [],
            'warn'       => [],
            'zaehler'    => ['neu' => 0, 'geaendert' => 0, 'warn' => 0],
        ];

        State::set('scan.run', $job['lauf']);
        Log::info('Sicherheits-Scan gestartet' . ($first ? ' (erster Scan, sauberer Stand wird angelegt).' : '.'));

        return $job;
    }

    /* ------------------------------------------------------------------ walking the files */

    private static function walkStep(array $job, float $deadline): array
    {
        $root    = rtrim(str_replace('\\', '/', JPATH_ROOT), '/');
        $never   = self::neverWalked();
        $exclude = self::excluded();

        while ($job['stapel'] !== [] && microtime(true) < $deadline) {
            $rel = array_pop($job['stapel']);
            $abs = $rel === '' ? $root : $root . '/' . $rel;

            $entries = @scandir($abs);

            if ($entries === false) {
                continue;
            }

            $files = [];

            foreach ($entries as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }

                $relPath = $rel === '' ? $name : $rel . '/' . $name;
                $absPath = $abs . '/' . $name;

                if (is_link($absPath)) {
                    continue;
                }

                if (is_dir($absPath)) {
                    if (!self::isExcluded($relPath, $never)) {
                        $job['stapel'][] = $relPath;
                    }

                    continue;
                }

                if (!self::isTracked($name)) {
                    continue;
                }

                if (self::isExcluded($rel, $exclude)) {
                    // Excluded by the user: no change tracking, but still checked for warning signs.
                    $job['dateien']++;
                    $job = self::inspect($job, $relPath, $absPath, (string) @hash_file('sha256', $absPath));
                } else {
                    $files[$relPath] = $absPath;
                }
            }

            if ($files) {
                $job = self::checkFiles($job, $files);
            }
        }

        if ($job['stapel'] === []) {
            $job['phase'] = 'abschluss';
        }

        return $job;
    }

    private static function checkFiles(array $job, array $files): array
    {
        $db     = State::db();
        $hashes = [];

        foreach (array_keys($files) as $rel) {
            $hashes[sha1($rel)] = $rel;
        }

        $known = $db->setQuery(
            $db->createQuery()
                ->select('*')
                ->from($db->quoteName(self::TABLE))
                ->whereIn($db->quoteName('path_hash'), array_keys($hashes), ParameterType::STRING)
        )->loadAssocList('path_hash');

        $unchanged = [];

        foreach ($hashes as $ph => $rel) {
            $abs  = $files[$rel];
            $size = (int) @filesize($abs);
            $time = (int) @filemtime($abs);
            $row  = $known[$ph] ?? null;
            $job['dateien']++;

            if ($row && (int) $row['size'] === $size && (int) $row['mtime'] === $time) {
                $unchanged[] = $ph;

                if ($job['erst']) {
                    $job = self::inspect($job, $rel, $abs, (string) $row['hash']);
                }

                continue;
            }

            $hash = (string) @hash_file('sha256', $abs);

            if ($row && $row['hash'] === $hash) {
                // Only the date changed (e.g. copied again): no finding.
                self::saveRow($ph, $rel, $size, $time, $hash, $job['lauf'], true);

                continue;
            }

            self::saveRow($ph, $rel, $size, $time, $hash, $job['lauf'], (bool) $row);

            if (!$job['erst']) {
                $type = $row ? 'geaendert' : 'neu';
                $job['zaehler'][$type]++;

                if (\count($job[$type]) < self::LIST_LIMIT) {
                    $job[$type][] = ['pfad' => $rel, 'zeit' => gmdate('c', $time)];
                }
            }

            $job = self::inspect($job, $rel, $abs, $hash);
        }

        if ($unchanged) {
            $db->setQuery(
                $db->createQuery()
                    ->update($db->quoteName(self::TABLE))
                    ->set($db->quoteName('run') . ' = ' . (int) $job['lauf'])
                    ->whereIn($db->quoteName('path_hash'), $unchanged, ParameterType::STRING)
            )->execute();
        }

        return $job;
    }

    private static function saveRow(string $ph, string $rel, int $size, int $time, string $hash, int $run, bool $exists): void
    {
        $db = State::db();

        if ($exists) {
            $db->setQuery(
                $db->createQuery()
                    ->update($db->quoteName(self::TABLE))
                    ->set($db->quoteName('size') . ' = ' . $size)
                    ->set($db->quoteName('mtime') . ' = ' . $time)
                    ->set($db->quoteName('hash') . ' = ' . $db->quote($hash))
                    ->set($db->quoteName('run') . ' = ' . $run)
                    ->where($db->quoteName('path_hash') . ' = ' . $db->quote($ph))
            )->execute();

            return;
        }

        $db->setQuery(
            $db->createQuery()
                ->insert($db->quoteName(self::TABLE))
                ->columns($db->quoteName(['path_hash', 'path', 'size', 'mtime', 'hash', 'run']))
                ->values(implode(',', [$db->quote($ph), $db->quote($rel), $size, $time, $db->quote($hash), $run]))
        )->execute();
    }

    /** General warning signs for one file. */
    private static function inspect(array $job, string $rel, string $abs, string $hash): array
    {
        $ext     = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        $isPhp   = \in_array($ext, self::PHP_EXT, true);
        $reasons = [];

        if ($isPhp) {
            foreach (self::NO_CODE_FOLDERS as $folder) {
                if (str_starts_with($rel, $folder . '/')) {
                    $reasons[] = 'PHP-Datei im Ordner ' . $folder . '/ (dort gehört kein Code hin)';
                }
            }

            $content = (string) @file_get_contents($abs, false, null, 0, 1048576);

            foreach (self::signs() as $label => $pattern) {
                if (preg_match($pattern, $content)) {
                    $reasons[] = $label;
                }
            }
        }

        if ($reasons) {
            $job['zaehler']['warn']++;

            if (\count($job['warn']) < self::LIST_LIMIT) {
                $job['warn'][] = ['pfad' => $rel, 'hash' => substr($hash, 0, 16), 'grund' => implode('; ', array_unique($reasons))];
            }
        }

        return $job;
    }

    /** Typical traces of backdoors in PHP files; chosen to rarely hit normal code. */
    public static function signs(): array
    {
        return [
            'verschleierter Code (eval mit Dekodierung)'      => '/\beval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|rawurldecode)\s*\(/i',
            'führt Eingaben von außen als Code aus'           => '/\b(?:eval|assert|system|shell_exec|passthru|exec|popen|proc_open)\s*\(\s*(?:@?\$_(?:POST|GET|REQUEST|COOKIE|SERVER)\b|stripslashes\s*\(\s*\$_)/i',
            'ruft eine Funktion aus einer Eingabe auf'        => '/\$_(?:POST|GET|REQUEST|COOKIE)\s*\[[^\]]{1,40}\]\s*\(/',
            'preg_replace mit /e (führt Code aus)'            => '/preg_replace\s*\(\s*([\'"])(.).{0,200}?\2[imsxuADSUXJ]*e[imsxuADSUXJ]*\1\s*,/',
            'sehr langer verschlüsselter Block'               => '/base64_decode\s*\(\s*[\'"][A-Za-z0-9+\/=\s]{1000,}[\'"]/',
            // Written in pieces so that this file does not match its own list.
            'Name einer bekannten Hintertür'                  => '/(?:' . implode('|', ['Files' . 'Man', 'b37' . '4k', 'r5' . '7shell', 'c9' . '9shell', 'WSO' . 'setcookie', 'Web ' . 'Shell by', 'Indo' . 'Xploit', 'alfa' . '_data']) . ')/i',
        ];
    }

    /* ------------------------------------------------------------------ finishing */

    private static function finish(array $job): array
    {
        $db      = State::db();
        $exclude = self::excluded();
        $deleted = [];
        $count   = 0;

        // Files that were not seen in this run are gone (or now excluded).
        $rows = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['path_hash', 'path']))
                ->from($db->quoteName(self::TABLE))
                ->where($db->quoteName('run') . ' <> ' . (int) $job['lauf'])
        )->loadAssocList();

        foreach ($rows as $row) {
            if (!$job['erst'] && !self::isExcluded(\dirname($row['path']) === '.' ? '' : \dirname($row['path']), $exclude)) {
                $count++;

                if (\count($deleted) < self::LIST_LIMIT) {
                    $deleted[] = ['pfad' => $row['path']];
                }
            }
        }

        if ($rows) {
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName(self::TABLE))
                    ->where($db->quoteName('run') . ' <> ' . (int) $job['lauf'])
            )->execute();
        }

        // Database checks.
        $dbNow   = self::databaseState();
        $dbStand = State::get('scan.db_stand');
        $dbFind  = [];

        if (!\is_array($dbStand) || $job['erst']) {
            State::set('scan.db_stand', $dbNow);
        } else {
            $dbFind = self::compareDatabase($dbStand, $dbNow);
        }

        // Installs/updates through Joomla since the last scan: take file changes over, but list them.
        // Sources: Seitenwart's own update orders, Joomla's install events and Joomla's action log (backend).
        $installs = array_merge(State::get('scan.installs', []), self::actionLogInstalls(State::get('scan.last')));
        $taken    = [];

        if ($installs && !$job['erst']) {
            foreach (['neu', 'geaendert'] as $type) {
                foreach ($job[$type] as $f) {
                    $taken[] = $f['pfad'];
                }
            }

            foreach ($deleted as $f) {
                $taken[] = $f['pfad'];
            }

            $job['neu'] = $job['geaendert'] = [];
            $deleted    = [];
        }

        State::delete('scan.installs');

        // Open findings: keep old ones, add new ones.
        $open  = State::get('scan.offen', []);
        $added = [];
        $now   = gmdate('c');

        $add = function (string $key, array $finding) use (&$open, &$added) {
            if (!isset($open[$key])) {
                $open[$key]  = $finding;
                $added[$key] = $finding;
            }
        };

        foreach ($job['neu'] as $f) {
            $add('datei:neu:' . $f['pfad'], ['art' => 'neue Datei', 'pfad' => $f['pfad'], 'zeit' => $f['zeit']]);
        }

        foreach ($job['geaendert'] as $f) {
            $add('datei:geaendert:' . $f['pfad'], ['art' => 'geänderte Datei', 'pfad' => $f['pfad'], 'zeit' => $f['zeit']]);
        }

        foreach ($deleted as $f) {
            $add('datei:geloescht:' . $f['pfad'], ['art' => 'gelöschte Datei', 'pfad' => $f['pfad'], 'zeit' => $now]);
        }

        $warnOk = State::get('scan.warn_ok', []);

        foreach ($job['warn'] as $f) {
            if (isset($warnOk['warn:' . $f['pfad'] . ':' . $f['hash']])) {
                continue;
            }

            $add('warn:' . $f['pfad'] . ':' . $f['hash'], ['art' => 'Warnzeichen', 'pfad' => $f['pfad'], 'grund' => $f['grund'], 'zeit' => $now]);
        }

        foreach ($dbFind as $key => $f) {
            $add($key, $f + ['zeit' => $now]);
        }

        if (\count($open) > 500) {
            $open = \array_slice($open, -500, null, true);
        }

        State::set('scan.offen', $open);

        $summary = [
            'ende'        => $now,
            'start'       => $job['start'],
            'art'         => $job['erst'] ? 'erster Scan (sauberer Stand angelegt)' : 'Vergleich mit sauberem Stand',
            'dateien'     => $job['dateien'],
            'neu'         => $job['erst'] ? 0 : ($installs ? 0 : $job['zaehler']['neu']),
            'geaendert'   => $job['erst'] ? 0 : ($installs ? 0 : $job['zaehler']['geaendert']),
            'geloescht'   => $installs ? 0 : $count,
            'warnzeichen' => $job['zaehler']['warn'],
            'datenbank'   => \count($dbFind),
            'uebernommen' => $taken ? [
                'grund'   => 'Installation/Update über Joomla: ' . implode(', ', array_unique(array_column($installs, 'was'))),
                'anzahl'  => \count($taken),
                'ordner'  => self::folderCounts($taken),
            ] : null,
            'neu_gemeldet' => \count($added),
        ];

        State::set('scan.last', $summary);

        $text = 'Sicherheits-Scan fertig: ' . $job['dateien'] . ' Dateien geprüft, ' . \count($added) . ' neue Meldung(en)'
            . ($taken ? ', ' . \count($taken) . ' Änderung(en) nach Installation übernommen' : '') . '.';

        ($added ? [Log::class, 'warning'] : [Log::class, 'info'])($text);

        if ($added) {
            self::mail($added, $job['erst']);
        }

        $job['phase'] = 'fertig';

        return $job;
    }

    /** Extensions installed, updated or removed in the backend since the last scan (Joomla's action log). */
    private static function actionLogInstalls(?array $lastScan): array
    {
        $since = \is_array($lastScan) && !empty($lastScan['start']) ? gmdate('Y-m-d H:i:s', (int) strtotime($lastScan['start'])) : null;

        if ($since === null) {
            return [];
        }

        $db = State::db();

        if (!\in_array($db->getPrefix() . 'action_logs', $db->getTableList(), true)) {
            return [];
        }

        try {
            $rows = $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName(['message_language_key', 'message', 'log_date']))
                    ->from($db->quoteName('#__action_logs'))
                    ->where($db->quoteName('log_date') . ' >= ' . $db->quote($since))
                    ->where('(' . $db->quoteName('message_language_key') . ' LIKE ' . $db->quote('PLG_ACTIONLOG_JOOMLA_%_INSTALLED')
                        . ' OR ' . $db->quoteName('message_language_key') . ' LIKE ' . $db->quote('PLG_ACTIONLOG_JOOMLA_%_UPDATED')
                        . ' OR ' . $db->quoteName('message_language_key') . ' LIKE ' . $db->quote('PLG_ACTIONLOG_JOOMLA_%_UNINSTALLED') . ')'),
                0,
                50
            )->loadAssocList();
        } catch (\Throwable) {
            return [];
        }

        $list = [];

        foreach ($rows as $row) {
            $msg  = json_decode((string) $row['message'], true) ?: [];
            $verb = str_ends_with($row['message_language_key'], '_UNINSTALLED') ? 'entfernt' : (str_ends_with($row['message_language_key'], '_UPDATED') ? 'aktualisiert' : 'installiert');
            $list[] = ['was' => ($msg['extension_name'] ?? $msg['name'] ?? 'Erweiterung') . ' ' . $verb . ' (Backend)', 'zeit' => $row['log_date']];
        }

        return $list;
    }

    private static function folderCounts(array $paths): array
    {
        $counts = [];

        foreach ($paths as $p) {
            $parts = explode('/', $p);
            $key   = implode('/', \array_slice($parts, 0, min(3, max(1, \count($parts) - 1))));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        arsort($counts);

        return \array_slice($counts, 0, 15, true);
    }

    /* ------------------------------------------------------------------ database checks */

    /** @return array{superuser:array<int,string>, aufgaben:array<int,string>, hosts:array<string,string>} */
    public static function databaseState(): array
    {
        return [
            'superuser' => self::superUsers(),
            'aufgaben'  => self::tasks(),
            'hosts'     => self::externalHosts(),
        ];
    }

    private static function compareDatabase(array $before, array $now): array
    {
        $find = [];

        foreach (array_diff_key($now['superuser'] ?? [], $before['superuser'] ?? []) as $id => $name) {
            $find['db:superuser:' . $id] = ['art' => 'neuer Super User', 'ziel' => $name . ' (#' . $id . ')'];
        }

        foreach (array_diff_key($now['aufgaben'] ?? [], $before['aufgaben'] ?? []) as $id => $name) {
            $find['db:aufgabe:' . $id] = ['art' => 'neue geplante Aufgabe', 'ziel' => $name . ' (#' . $id . ')'];
        }

        foreach (array_diff_key($now['hosts'] ?? [], $before['hosts'] ?? []) as $host => $where) {
            $find['db:host:' . $host] = ['art' => 'neue fremde Adresse in Inhalten', 'ziel' => $host . ' (' . $where . ')'];
        }

        return $find;
    }

    private static function superUsers(): array
    {
        $db = State::db();

        try {
            $rules  = json_decode((string) $db->setQuery(
                $db->createQuery()->select('rules')->from('#__assets')->where('parent_id = 0')
            )->loadResult(), true) ?: [];
            $groups = array_map('intval', array_keys(array_filter((array) ($rules['core.admin'] ?? []), fn($v) => (int) $v === 1)));

            if (!$groups) {
                $groups = [8];
            }

            // Include child groups (they inherit core.admin).
            $all = $db->setQuery($db->createQuery()->select('id, parent_id')->from('#__usergroups'))->loadAssocList('id', 'parent_id');

            do {
                $before = \count($groups);

                foreach ($all as $id => $parent) {
                    if (\in_array((int) $parent, $groups, true) && !\in_array((int) $id, $groups, true)) {
                        $groups[] = (int) $id;
                    }
                }
            } while (\count($groups) !== $before);

            $rows = $db->setQuery(
                $db->createQuery()
                    ->select('DISTINCT u.id, u.username')
                    ->from($db->quoteName('#__users', 'u'))
                    ->join('INNER', $db->quoteName('#__user_usergroup_map', 'm'), 'm.user_id = u.id')
                    ->whereIn('m.group_id', $groups)
            )->loadAssocList('id', 'username');

            return array_map('strval', $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    private static function tasks(): array
    {
        $db = State::db();

        if (!\in_array($db->getPrefix() . 'scheduler_tasks', $db->getTableList(), true)) {
            return [];
        }

        try {
            return array_map('strval', $db->setQuery(
                $db->createQuery()->select('id, title')->from('#__scheduler_tasks')
            )->loadAssocList('id', 'title'));
        } catch (\Throwable) {
            return [];
        }
    }

    /** Hosts of external scripts, style sheets and files referenced in content, modules and page builders. */
    private static function externalHosts(): array
    {
        $db     = State::db();
        $prefix = $db->getPrefix();
        $own    = self::ownHosts();
        $hosts  = [];

        $patterns = [
            '#<script[^>]+src\s*=\s*["\']?(?:https?:)?//([a-z0-9.-]+\.[a-z]{2,})#i',
            '#<link[^>]+href\s*=\s*["\']?(?:https?:)?//([a-z0-9.-]+\.[a-z]{2,})#i',
            '#<iframe[^>]+src\s*=\s*["\']?(?:https?:)?//([a-z0-9.-]+\.[a-z]{2,})#i',
            '#(?:https?:)?\\\\?/\\\\?/([a-z0-9.-]+\.[a-z]{2,})[^"\'\s<>]*\.(?:js|css|svg|php)\b#i',
            '#url\(\s*["\']?(?:https?:)?//([a-z0-9.-]+\.[a-z]{2,})#i',
        ];

        foreach ($db->getTableList() as $table) {
            if (!str_starts_with($table, $prefix)) {
                continue;
            }

            $plain = substr($table, \strlen($prefix));

            if (!\in_array($plain, ['content', 'modules'], true) && !str_starts_with($plain, 'sppagebuilder')) {
                continue;
            }

            try {
                $cols = array_keys(array_filter(
                    $db->getTableColumns($table),
                    fn($type) => (bool) preg_match('/text|char/i', (string) $type)
                ));
            } catch (\Throwable) {
                continue;
            }

            if (!$cols) {
                continue;
            }

            $offset = 0;

            do {
                try {
                    $rows = $db->setQuery(
                        $db->createQuery()->select($db->quoteName($cols))->from($db->quoteName($table)),
                        $offset,
                        500
                    )->loadRowList();
                } catch (\Throwable) {
                    break;
                }

                foreach ($rows as $row) {
                    $text = implode("\n", array_filter($row, 'is_string'));

                    if (stripos($text, '//') === false) {
                        continue;
                    }

                    foreach ($patterns as $pattern) {
                        if (preg_match_all($pattern, $text, $m)) {
                            foreach ($m[1] as $host) {
                                $host = strtolower(rtrim($host, '.'));

                                if (!isset($own[$host]) && !isset($hosts[$host])) {
                                    $hosts[$host] = '#__' . $plain;
                                }
                            }
                        }
                    }
                }

                $offset += 500;
            } while (\count($rows) === 500 && $offset < 20000);
        }

        ksort($hosts);

        return $hosts;
    }

    private static function ownHosts(): array
    {
        $host = strtolower((string) parse_url(Config::siteRoot(), PHP_URL_HOST));
        $bare = preg_replace('/^www\./', '', $host);

        return array_flip(array_filter([$host, $bare, 'www.' . $bare]));
    }

    /* ------------------------------------------------------------------ helpers */

    private static function tableExists(): bool
    {
        static $exists = null;

        if ($exists === null) {
            $db     = State::db();
            $exists = \in_array($db->getPrefix() . 'seitenwart_scan', $db->getTableList(), true);
        }

        return $exists;
    }

    private static function isTracked(string $name): bool
    {
        if (\in_array(strtolower($name), self::CODE_NAMES, true)) {
            return true;
        }

        return \in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::CODE_EXT, true);
    }

    /** Folders that are never walked (Joomla's cache and logs, Akeeba's archives). */
    private static function neverWalked(): array
    {
        return array_merge(self::ALWAYS_EXCLUDED, ['administrator/components/com_akeebabackup/backup']);
    }

    /** @return string[] folders without change tracking (always excluded + the user's list), relative to the site root */
    public static function excluded(): array
    {
        $list = self::ALWAYS_EXCLUDED;

        foreach (preg_split('/[\r\n,]+/', (string) Config::get('scan_exclude', '')) as $line) {
            $line = trim(str_replace('\\', '/', $line), "/ \t");

            if ($line !== '' && !str_contains($line, '..')) {
                $list[] = $line;
            }
        }

        // Akeeba's backup folder holds archives only.
        $list[] = 'administrator/components/com_akeebabackup/backup';

        return array_values(array_unique($list));
    }

    private static function isExcluded(string $rel, array $exclude): bool
    {
        foreach ($exclude as $folder) {
            if ($rel === $folder || str_starts_with($rel, $folder . '/')) {
                return true;
            }
        }

        return false;
    }

    /** Mail about new findings; never throws. */
    private static function mail(array $added, bool $first): void
    {
        if (!Config::bool('scan_mail', true)) {
            return;
        }

        try {
            $app  = Factory::getApplication();
            $to   = trim((string) Config::get('scan_mail_to', '')) ?: (string) $app->get('mailfrom');

            if ($to === '') {
                return;
            }

            $lines = [];

            foreach (\array_slice($added, 0, 50) as $f) {
                $lines[] = '- ' . $f['art'] . ': ' . ($f['pfad'] ?? $f['ziel'] ?? '') . (isset($f['grund']) ? ' (' . $f['grund'] . ')' : '');
            }

            if (\count($added) > 50) {
                $lines[] = '… und ' . (\count($added) - 50) . ' weitere.';
            }

            $body = 'Seitenwart hat auf ' . Config::siteName() . ' ' . ($first ? 'beim ersten Sicherheits-Scan' : 'beim Sicherheits-Scan') . ' '
                . \count($added) . ' Auffälligkeit(en) gefunden:' . "\n\n" . implode("\n", $lines) . "\n\n"
                . 'Bitte prüfen. Wenn alles in Ordnung ist (z. B. eigene Änderungen): in den Seitenwart-Einstellungen → Sicherheit „Alle Meldungen übernehmen“ '
                . 'oder per Auftrag "stand_uebernehmen".' . "\n";

            $mailer = class_exists('Joomla\\CMS\\Mail\\MailerFactoryInterface')
                ? Factory::getContainer()->get('Joomla\\CMS\\Mail\\MailerFactoryInterface')->createMailer()
                : Factory::getMailer();

            $mailer->addRecipient($to);
            $mailer->setSubject('Seitenwart: ' . \count($added) . ' Auffälligkeit(en) auf ' . Config::siteName());
            $mailer->setBody($body);
            $mailer->send();
        } catch (\Throwable $e) {
            Log::warning('Mail zum Sicherheits-Scan konnte nicht gesendet werden: ' . $e->getMessage());
        }
    }
}
