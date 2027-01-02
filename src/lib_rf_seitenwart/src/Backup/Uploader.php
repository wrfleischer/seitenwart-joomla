<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Backup;

use Joomla\CMS\Factory;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Crypto\StreamEncryptor;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;
use Rfleischer\RfSeitenwart\Storage\Target;
use Rfleischer\RfSeitenwart\Storage\Targets;
use Rfleischer\RfSeitenwart\Storage\UploadRestart;
use Rfleischer\RfSeitenwart\Storage\WebdavTarget;

\defined('_JEXEC') or die;

/**
 * Copies finished backups to the chosen storage target (Google Drive, Nextcloud/WebDAV),
 * step by step so that no single request runs too long.
 *
 * Every archive part goes through: neu → verschluesseln → hochladen → fertig.
 * Progress is stored in #__rf_seitenwart_files after every step, so an interrupted run simply continues.
 */
final class Uploader
{
    public const TABLE = '#__rf_seitenwart_files';

    private const MAX_ATTEMPTS = 6;

    private ?Target $target;

    public function __construct(?Target $target = null)
    {
        $this->target = $target ?? Targets::active();
    }

    /**
     * @return array{status:string, message:string}  status: idle|working|done|error
     */
    public function run(float $deadline): array
    {
        if ($this->target === null) {
            return ['status' => 'idle', 'message' => ''];
        }

        if (!$this->target->ready()) {
            return ['status' => 'idle', 'message' => $this->target->label() . ': ' . $this->target->problem()];
        }

        $this->abandonOtherTargets();
        $this->discover();

        $worked   = false;
        $finished = 0;

        foreach ($this->pendingRows() as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $worked = true;

            try {
                if ($this->process($row, $deadline)) {
                    $finished++;
                }
            } catch (\Throwable $e) {
                $this->fail($row, $e->getMessage());
            }
        }

        if ($finished > 0) {
            try {
                $this->applyRetention();
            } catch (\Throwable $e) {
                Log::warning('Aufräumen in ' . $this->target->label() . ' fehlgeschlagen: ' . $e->getMessage());
            }
        }

        if (!$worked) {
            return ['status' => 'idle', 'message' => 'Alle Backups sind in ' . $this->target->label() . '.'];
        }

        return $this->pendingRows() === []
            ? ['status' => 'done', 'message' => 'Upload abgeschlossen.']
            : ['status' => 'working', 'message' => 'Upload läuft, geht beim nächsten Durchgang weiter.'];
    }

    /* ------------------------------------------------------------------ discovery */

    private function discover(): void
    {
        $keep    = max(1, Config::int('keep_count', 5));
        $backups = \array_slice(BackupTool::available(), 0, $keep);
        $since   = (string) State::get('upload.since', '');

        foreach ($backups as $backup) {
            if ($backup['files'] === []) {
                continue;
            }

            // Backups older than the first connection are only uploaded when the user asks for it (setting).
            if ($since !== '' && !Config::bool('upload_old', true) && $backup['end'] < $since) {
                continue;
            }

            foreach ($backup['files'] as $index => $path) {
                $key = $this->target->key() . ':' . $backup['ref'] . ':' . basename($path);

                if ($this->rowByKey($key)) {
                    continue;
                }

                $this->insertRow([
                    'source_key'  => $key,
                    'backup_ref'  => $backup['ref'],
                    'backup_time' => $backup['start'] ?: gmdate('Y-m-d H:i:s'),
                    'local_path'  => $path,
                    'remote_name' => $this->remoteName($backup, $path),
                    'part'        => $index + 1,
                    'parts'       => \count($backup['files']),
                    'size'        => (int) @filesize($path),
                    'status'      => 'neu',
                    'target'      => $this->target->key(),
                ]);
            }
        }
    }

    private function remoteName(array $backup, string $path): string
    {
        $tz   = new \DateTimeZone((string) Factory::getApplication()->get('offset', 'UTC'));
        $time = Factory::getDate($backup['start'] ?: 'now', 'UTC')->setTimezone($tz)->format('Y-m-d_Hi', true);
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $name = Config::siteName() . '_' . $time . '.' . $ext;

        return Config::bool('encrypt', true) ? $name . '.enc' : $name;
    }

    /* ------------------------------------------------------------------ processing */

    /** @return bool  true when this part finished uploading in this call */
    private function process(array $row, float $deadline): bool
    {
        if (!is_file($row['local_path']) && $row['status'] !== 'hochladen') {
            $this->cleanupTmp($row);
            $this->update($row['id'], ['status' => 'weg', 'error' => 'Die Backup-Datei existiert auf dem Server nicht mehr.']);

            return false;
        }

        if ($row['status'] === 'neu') {
            if (Config::bool('encrypt', true)) {
                $row['job']    = json_encode([
                    'src'  => $row['local_path'],
                    'dst'  => Config::tmpDir() . '/' . $row['remote_name'] . '.part',
                    'size' => (int) filesize($row['local_path']),
                ]);
                $row['status'] = 'verschluesseln';
            } else {
                $row['upload_path'] = $row['local_path'];
                $row['upload_size'] = (int) filesize($row['local_path']);
                $row['status']      = 'hochladen';
            }

            $this->update($row['id'], array_intersect_key($row, array_flip(['job', 'status', 'upload_path', 'upload_size'])));
        }

        if ($row['status'] === 'verschluesseln') {
            $job  = json_decode((string) $row['job'], true) ?: [];
            $done = StreamEncryptor::step($job, (string) Config::get('encrypt_password', ''), $deadline);

            $fields = ['job' => json_encode($job)];

            if ($done) {
                $fields['status']      = 'hochladen';
                $fields['upload_path'] = $job['dst'];
                $fields['upload_size'] = (int) filesize($job['dst']);
                $fields['upload_offset'] = 0;
                $fields['upload_session'] = '';
            }

            $this->update($row['id'], $fields);

            if (!$done) {
                return false;
            }

            $row = array_merge($row, $fields);
        }

        if ($row['status'] === 'hochladen') {
            return $this->uploadStep($row, $deadline);
        }

        return false;
    }

    private function uploadStep(array $row, float $deadline): bool
    {
        $path   = (string) $row['upload_path'];
        $total  = (int) $row['upload_size'];
        $target = $this->target;

        if (!is_file($path) || filesize($path) !== $total) {
            // Temporary file lost (tmp cleaned up): start this part again.
            $this->update($row['id'], ['status' => 'neu', 'job' => '', 'upload_session' => '', 'upload_offset' => 0]);

            return false;
        }

        $state  = json_decode((string) $row['upload_session'], true);
        $offset = (int) $row['upload_offset'];
        $meta   = [
            'backup'    => $row['backup_ref'],
            'time'      => (string) $row['backup_time'],
            'part'      => $row['part'] . '/' . $row['parts'],
            'encrypted' => str_ends_with($row['remote_name'], '.enc'),
        ];

        // Plain WebDAV cannot upload in pieces: send the whole file at once.
        if ($target instanceof WebdavTarget && !$target->isNextcloud()) {
            $state = $target->start($row['remote_name'], $total, $meta);
            $target->putFile($state, $path);

            return $this->complete($row, $state);
        }

        if (!\is_array($state) || $state === []) {
            $state  = $target->start($row['remote_name'], $total, $meta);
            $offset = 0;
            $this->update($row['id'], ['upload_session' => json_encode($state), 'upload_offset' => 0]);
        } elseif ($offset > 0) {
            try {
                $offset = $target->resumeAt($state, $total);
            } catch (UploadRestart $e) {
                $target->abort($state);
                $this->update($row['id'], ['upload_session' => '', 'upload_offset' => 0]);
                Log::warning($e->getMessage());

                return false;
            }

            if ($offset < 0) {
                return $this->complete($row, $state);
            }
        }

        $chunkSize = $target->chunkSize(max(1, min(64, Config::int('chunk_mb', 8))) * 1048576);
        $handle    = fopen($path, 'rb');

        if (!$handle) {
            throw new \RuntimeException('Kann die Datei zum Hochladen nicht öffnen: ' . basename($path));
        }

        try {
            while (microtime(true) < $deadline) {
                fseek($handle, $offset);
                $data = fread($handle, $chunkSize);

                if ($data === false || ($data === '' && $total > 0)) {
                    throw new \RuntimeException('Lesefehler bei ' . basename($path));
                }

                try {
                    $done = $target->put($state, $data, $offset, $total);
                } catch (UploadRestart $e) {
                    $target->abort($state);
                    $this->update($row['id'], ['upload_session' => '', 'upload_offset' => 0]);
                    Log::warning($e->getMessage());

                    return false;
                }

                if ($done) {
                    return $this->complete($row, $state);
                }

                $offset += \strlen($data);
                $this->update($row['id'], ['upload_session' => json_encode($state), 'upload_offset' => $offset, 'attempts' => 0, 'error' => '']);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    private function complete(array $row, array $state): bool
    {
        $this->cleanupTmp($row);
        $this->update($row['id'], [
            'status'         => 'fertig',
            'drive_file_id'  => mb_substr((string) ($state['file'] ?? $state['target'] ?? ''), 0, 128),
            'upload_session' => '',
            'job'            => '',
            'error'          => '',
            'uploaded'       => Factory::getDate()->toSql(),
        ]);

        Log::info('In ' . $this->target->label() . ' gesichert: ' . $row['remote_name']);
        State::set('upload.last', ['zeit' => gmdate('c'), 'datei' => $row['remote_name']]);

        return true;
    }

    private function fail(array $row, string $message): void
    {
        $attempts = (int) $row['attempts'] + 1;
        $fields   = ['attempts' => $attempts, 'error' => mb_substr($message, 0, 1000)];

        if ($attempts >= self::MAX_ATTEMPTS) {
            $fields['status'] = 'fehler';
            $this->cleanupTmp($row);
            Log::error('Upload von ' . $row['remote_name'] . ' nach ' . $attempts . ' Versuchen aufgegeben: ' . $message);
        } else {
            Log::warning('Upload von ' . $row['remote_name'] . ' (Versuch ' . $attempts . '): ' . $message);
        }

        $this->update($row['id'], $fields);
    }

    private function cleanupTmp(array $row): void
    {
        $job = json_decode((string) ($row['job'] ?? ''), true);
        $tmp = \is_array($job) ? ($job['dst'] ?? '') : '';

        foreach ([$tmp, (string) ($row['upload_path'] ?? '')] as $file) {
            if ($file !== '' && $file !== $row['local_path'] && str_starts_with($file, Config::tmpDir()) && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /* ------------------------------------------------------------------ retention */

    /** Keeps the newest N backups of this site in the target and deletes older ones (only this site's files). */
    public function applyRetention(): void
    {
        $keep  = max(1, Config::int('keep_count', 5));
        $index = 0;

        foreach ($this->target->listBackups() as $ref => $group) {
            if (++$index <= $keep) {
                continue;
            }

            foreach ($group['files'] as $file) {
                $this->target->delete($file['id']);
            }

            Log::info('Altes Backup in ' . $this->target->label() . ' gelöscht: ' . ($group['files'][0]['name'] ?? $ref));
        }
    }

    /** Pending parts of another target (the setting was changed) are not uploaded any more. */
    private function abandonOtherTargets(): void
    {
        $db  = State::db();
        $key = $this->target->key();

        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName(self::TABLE))
                ->set($db->quoteName('status') . ' = ' . $db->quote('abgebrochen'))
                ->whereIn($db->quoteName('status'), ['neu', 'verschluesseln', 'hochladen'], \Joomla\Database\ParameterType::STRING)
                ->where($db->quoteName('target') . ' <> :key')
                ->bind(':key', $key)
        )->execute();
    }

    /* ------------------------------------------------------------------ status */

    public function summary(): array
    {
        $db   = State::db();
        $rows = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['remote_name', 'status', 'size', 'upload_offset', 'upload_size', 'error', 'uploaded', 'backup_ref', 'target']))
                ->from($db->quoteName(self::TABLE))
                ->order($db->quoteName('id') . ' DESC'),
            0,
            30
        )->loadAssocList();

        $out = ['ausstehend' => [], 'fehler' => [], 'zuletzt_hochgeladen' => State::get('upload.last')];
        $key = $this->target?->key();

        foreach ($rows as $row) {
            if ($row['target'] !== $key) {
                continue;
            }

            if (\in_array($row['status'], ['neu', 'verschluesseln', 'hochladen'], true)) {
                $percent = (int) $row['upload_size'] > 0 ? (int) floor(100 * (int) $row['upload_offset'] / (int) $row['upload_size']) : 0;

                $out['ausstehend'][] = [
                    'datei'   => $row['remote_name'],
                    'schritt' => $row['status'],
                    'prozent' => $row['status'] === 'hochladen' ? $percent : 0,
                    'hinweis' => $row['error'] ?: null,
                ];
            } elseif ($row['status'] === 'fehler') {
                $out['fehler'][] = ['datei' => $row['remote_name'], 'fehler' => $row['error']];
            }
        }

        return $out;
    }

    /** Puts failed parts back into the queue (order "backups_hochladen"). */
    public function retryFailed(): int
    {
        $db = State::db();
        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName(self::TABLE))
                ->set($db->quoteName('status') . ' = ' . $db->quote('neu'))
                ->set($db->quoteName('attempts') . ' = 0')
                ->set($db->quoteName('upload_session') . ' = ' . $db->quote(''))
                ->set($db->quoteName('upload_offset') . ' = 0')
                ->set($db->quoteName('job') . ' = ' . $db->quote(''))
                ->where($db->quoteName('status') . ' = ' . $db->quote('fehler'))
        )->execute();

        return (int) $db->getAffectedRows();
    }

    public function hasPending(): bool
    {
        return $this->target !== null && $this->target->ready() && $this->pendingRows() !== [];
    }

    /* ------------------------------------------------------------------ table helpers */

    private function pendingRows(): array
    {
        $db = State::db();

        return $db->setQuery(
            $db->createQuery()
                ->select('*')
                ->from($db->quoteName(self::TABLE))
                ->whereIn($db->quoteName('status'), ['neu', 'verschluesseln', 'hochladen'], \Joomla\Database\ParameterType::STRING)
                ->where($db->quoteName('target') . ' = ' . $db->quote($this->target?->key() ?? ''))
                ->order($db->quoteName('id') . ' ASC')
        )->loadAssocList();
    }

    private function rowByKey(string $key): ?array
    {
        $db = State::db();

        return $db->setQuery(
            $db->createQuery()
                ->select('*')
                ->from($db->quoteName(self::TABLE))
                ->where($db->quoteName('source_key') . ' = :key')
                ->bind(':key', $key)
        )->loadAssoc() ?: null;
    }

    private function insertRow(array $fields): void
    {
        $now                = Factory::getDate()->toSql();
        $fields['created']  = $now;
        $fields['modified'] = $now;
        $object             = (object) $fields;

        State::db()->insertObject(self::TABLE, $object);
    }

    private function update(int|string $id, array $fields): void
    {
        $fields['id']       = (int) $id;
        $fields['modified'] = Factory::getDate()->toSql();
        $object             = (object) $fields;

        State::db()->updateObject(self::TABLE, $object, 'id');
    }
}
