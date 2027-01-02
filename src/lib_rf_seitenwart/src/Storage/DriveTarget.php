<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Storage;

use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Drive\GoogleDrive;
use Rfleischer\RfSeitenwart\Drive\UploadSessionExpired;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

final class DriveTarget implements Target
{
    private ?GoogleDrive $drive = null;

    private function drive(): GoogleDrive
    {
        return $this->drive ??= new GoogleDrive();
    }

    public function key(): string
    {
        return 'drive';
    }

    public function label(): string
    {
        return 'Google Drive';
    }

    public function ready(): bool
    {
        return GoogleDrive::isConfigured() && GoogleDrive::isConnected();
    }

    public function problem(): string
    {
        if (!GoogleDrive::isConfigured()) {
            return 'Client-ID und Clientschlüssel für Google fehlen.';
        }

        return GoogleDrive::isConnected() ? '' : 'Noch nicht mit Google Drive verbunden (Knopf in den Einstellungen).';
    }

    public function chunkSize(int $wanted): int
    {
        // Google wants multiples of 256 KiB.
        return max(262144, intdiv($wanted, 262144) * 262144);
    }

    public function start(string $name, int $size, array $meta): array
    {
        $folder  = $this->drive()->ensureSiteFolder();
        $session = $this->drive()->startResumable($folder['id'], $name, $size, [
            GoogleDrive::APP_KEY => 'backup',
            'site'               => Config::siteName(),
            'backup'             => (string) $meta['backup'],
            'backup_time'        => (string) $meta['time'],
            'part'               => (string) $meta['part'],
            'encrypted'          => !empty($meta['encrypted']) ? '1' : '0',
        ]);

        return ['session' => $session];
    }

    public function resumeAt(array &$state, int $total): int
    {
        try {
            $status = $this->drive()->uploadStatus($state['session'], $total);
        } catch (UploadSessionExpired $e) {
            throw new UploadRestart($e->getMessage());
        }

        if ($status['done']) {
            $state['file'] = $status['file']['id'] ?? '';

            return -1;
        }

        return $status['next'];
    }

    public function put(array &$state, string $data, int $offset, int $total): bool
    {
        try {
            $result = $this->drive()->uploadChunk($state['session'], $data, $offset, $total);
        } catch (UploadSessionExpired $e) {
            throw new UploadRestart($e->getMessage());
        }

        if ($result['done']) {
            $state['file'] = $result['file']['id'] ?? '';
        }

        return $result['done'];
    }

    public function abort(array $state): void
    {
    }

    public function listBackups(): array
    {
        $groups = [];

        foreach ($this->drive()->listSiteBackups() as $file) {
            $ref = $file['appProperties']['backup'] ?? '';

            if ($ref === '' || ($file['appProperties']['site'] ?? '') !== Config::siteName()) {
                continue;
            }

            $groups[$ref]['time']    = $file['appProperties']['backup_time'] ?? ($file['createdTime'] ?? '');
            $groups[$ref]['files'][] = ['id' => $file['id'], 'name' => $file['name']];
        }

        uasort($groups, fn($a, $b) => strcmp($b['time'], $a['time']));

        return $groups;
    }

    public function delete(string $id): void
    {
        $this->drive()->deleteFile($id);
    }

    public function link(): ?string
    {
        $site = State::get('drive.site');

        return \is_array($site) && !empty($site['id']) ? 'https://drive.google.com/drive/folders/' . rawurlencode($site['id']) : null;
    }
}
