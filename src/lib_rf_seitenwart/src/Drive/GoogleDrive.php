<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Drive;

use Joomla\CMS\Http\HttpFactory;
use Joomla\Http\Http;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Minimal Google Drive v3 client (OAuth 2.0 with refresh token, scope drive.file).
 *
 * With the drive.file scope the site only sees files and folders that this Google app created.
 * Every site that is connected to the same Google app (client ID) shares those files, so all
 * sites find the same "Website-Backups" folder. Each site only ever deletes files tagged with
 * its own site name.
 */
final class GoogleDrive
{
    public const SCOPE       = 'https://www.googleapis.com/auth/drive.file';
    public const FOLDER_MIME = 'application/vnd.google-apps.folder';
    public const APP_KEY     = 'seitenwart';

    private Http $http;

    public function __construct()
    {
        $this->http = HttpFactory::getHttp([], ['curl', 'stream']);
    }

    /* ------------------------------------------------------------------ endpoints */

    private function endpoint(string $which): string
    {
        $dev = rtrim((string) Config::get('dev_endpoint', ''), '/');

        if ($dev !== '') {
            return match ($which) {
                'auth'   => $dev . '/o/oauth2/v2/auth',
                'token'  => $dev . '/token',
                'revoke' => $dev . '/revoke',
                'api'    => $dev . '/drive/v3',
                'upload' => $dev . '/upload/drive/v3',
            };
        }

        return match ($which) {
            'auth'   => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token'  => 'https://oauth2.googleapis.com/token',
            'revoke' => 'https://oauth2.googleapis.com/revoke',
            'api'    => 'https://www.googleapis.com/drive/v3',
            'upload' => 'https://www.googleapis.com/upload/drive/v3',
        };
    }

    /* ------------------------------------------------------------------ OAuth */

    public static function isConfigured(): bool
    {
        return trim((string) Config::get('client_id', '')) !== '' && trim((string) Config::get('client_secret', '')) !== '';
    }

    public static function isConnected(): bool
    {
        $tokens = State::get('drive.tokens');

        return \is_array($tokens) && !empty($tokens['refresh_token']);
    }

    public function authUrl(string $state): string
    {
        return $this->endpoint('auth') . '?' . http_build_query([
            'client_id'              => trim((string) Config::get('client_id')),
            'redirect_uri'           => Config::redirectUri(),
            'response_type'          => 'code',
            'scope'                  => self::SCOPE,
            'access_type'            => 'offline',
            'prompt'                 => 'consent',
            'include_granted_scopes' => 'true',
            'state'                  => $state,
        ]);
    }

    public function exchangeCode(string $code): void
    {
        $data = $this->tokenRequest([
            'code'          => $code,
            'client_id'     => trim((string) Config::get('client_id')),
            'client_secret' => trim((string) Config::get('client_secret')),
            'redirect_uri'  => Config::redirectUri(),
            'grant_type'    => 'authorization_code',
        ]);

        if (empty($data['refresh_token'])) {
            throw new \RuntimeException('Google hat keinen Refresh-Token geliefert. Bitte die Verbindung trennen und neu verbinden.');
        }

        State::set('drive.tokens', [
            'refresh_token' => $data['refresh_token'],
            'access_token'  => $data['access_token'] ?? '',
            'expires'       => time() + (int) ($data['expires_in'] ?? 3000) - 60,
            'connected'     => gmdate('c'),
        ]);
    }

    public function disconnect(): void
    {
        $tokens = State::get('drive.tokens');

        if (\is_array($tokens) && !empty($tokens['refresh_token'])) {
            try {
                $this->http->post(
                    $this->endpoint('revoke'),
                    http_build_query(['token' => $tokens['refresh_token']]),
                    ['Content-Type' => 'application/x-www-form-urlencoded'],
                    20
                );
            } catch (\Throwable) {
                // Revoking is best effort; the local token is removed anyway.
            }
        }

        State::delete('drive.tokens');
        State::delete('drive.root');
        State::delete('drive.site');
        State::delete('drive.status_file');
        State::delete('drive.order_file');
    }

    private function tokenRequest(array $fields): array
    {
        $response = $this->http->post(
            $this->endpoint('token'),
            http_build_query($fields),
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            30
        );

        $body = (string) $response->getBody();
        $data = json_decode($body, true);

        if ($response->getStatusCode() !== 200 || !\is_array($data) || empty($data['access_token'])) {
            $reason = \is_array($data) ? ($data['error_description'] ?? $data['error'] ?? '') : '';

            if (\is_array($data) && ($data['error'] ?? '') === 'invalid_grant') {
                $reason .= ' – die Verbindung zu Google ist abgelaufen oder wurde widerrufen. Bitte in den Seitenwart-Einstellungen neu verbinden.';
            }

            throw new \RuntimeException('Google-Anmeldung fehlgeschlagen (HTTP ' . $response->getStatusCode() . ') ' . trim($reason));
        }

        return $data;
    }

    public function accessToken(bool $forceRefresh = false): string
    {
        $tokens = State::get('drive.tokens');

        if (!\is_array($tokens) || empty($tokens['refresh_token'])) {
            throw new \RuntimeException('Seitenwart ist nicht mit Google Drive verbunden.');
        }

        if (!$forceRefresh && !empty($tokens['access_token']) && (int) ($tokens['expires'] ?? 0) > time()) {
            return $tokens['access_token'];
        }

        $data = $this->tokenRequest([
            'client_id'     => trim((string) Config::get('client_id')),
            'client_secret' => trim((string) Config::get('client_secret')),
            'refresh_token' => $tokens['refresh_token'],
            'grant_type'    => 'refresh_token',
        ]);

        $tokens['access_token'] = $data['access_token'];
        $tokens['expires']      = time() + (int) ($data['expires_in'] ?? 3000) - 60;

        if (!empty($data['refresh_token'])) {
            $tokens['refresh_token'] = $data['refresh_token'];
        }

        State::set('drive.tokens', $tokens);

        return $tokens['access_token'];
    }

    /* ------------------------------------------------------------------ low level */

    /**
     * @return array{code:int, body:string, headers:array<string,string>}
     */
    private function raw(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 30): array
    {
        $attempt = 0;

        while (true) {
            $attempt++;
            $headers['Authorization'] = 'Bearer ' . $this->accessToken($attempt > 1);

            $response = match ($method) {
                'GET'    => $this->http->get($url, $headers, $timeout),
                'DELETE' => $this->http->delete($url, $headers, $timeout),
                'POST'   => $this->http->post($url, $body ?? '', $headers, $timeout),
                'PUT'    => $this->http->put($url, $body ?? '', $headers, $timeout),
                'PATCH'  => $this->http->patch($url, $body ?? '', $headers, $timeout),
            };

            $code = $response->getStatusCode();

            if ($code === 401 && $attempt === 1) {
                continue;
            }

            $flat = [];

            foreach ($response->getHeaders() as $name => $values) {
                $flat[strtolower($name)] = \is_array($values) ? implode(', ', $values) : (string) $values;
            }

            return ['code' => $code, 'body' => (string) $response->getBody(), 'headers' => $flat];
        }
    }

    private function json(string $method, string $url, ?array $payload = null, array $okCodes = [200]): array
    {
        $headers = ['Accept' => 'application/json'];
        $body    = null;

        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json; charset=UTF-8';
            $body                    = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $result = $this->raw($method, $url, $body, $headers);

        if (!\in_array($result['code'], $okCodes, true)) {
            throw new \RuntimeException($this->errorText($result));
        }

        if ($result['body'] === '') {
            return [];
        }

        $data = json_decode($result['body'], true);

        return \is_array($data) ? $data : [];
    }

    private function errorText(array $result): string
    {
        $data    = json_decode($result['body'], true);
        $message = \is_array($data) ? ($data['error']['message'] ?? $data['error_description'] ?? '') : '';

        if ($message === '') {
            $message = mb_substr(strip_tags($result['body']), 0, 200);
        }

        return 'Google Drive antwortet mit HTTP ' . $result['code'] . ': ' . trim($message);
    }

    private static function q(string $value): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $value) . "'";
    }

    /* ------------------------------------------------------------------ files and folders */

    public function getFile(string $id): ?array
    {
        $result = $this->raw('GET', $this->endpoint('api') . '/files/' . rawurlencode($id) . '?fields=id,name,trashed,parents,appProperties,webViewLink&supportsAllDrives=true', null, ['Accept' => 'application/json']);

        if ($result['code'] === 404) {
            return null;
        }

        if ($result['code'] !== 200) {
            throw new \RuntimeException($this->errorText($result));
        }

        $data = json_decode($result['body'], true);

        return (\is_array($data) && empty($data['trashed'])) ? $data : null;
    }

    /**
     * @param   string  $query  Drive search query, "trashed = false" is added automatically.
     *
     * @return array<int, array>
     */
    public function search(string $query, string $orderBy = 'createdTime desc'): array
    {
        $files = [];
        $token = null;

        do {
            $params = [
                'q'                         => '(' . $query . ') and trashed = false',
                'fields'                    => 'nextPageToken, files(id,name,size,createdTime,modifiedTime,mimeType,parents,appProperties,webViewLink)',
                'pageSize'                  => 200,
                'orderBy'                   => $orderBy,
                'spaces'                    => 'drive',
                'supportsAllDrives'         => 'true',
                'includeItemsFromAllDrives' => 'true',
            ];

            if ($token) {
                $params['pageToken'] = $token;
            }

            $data  = $this->json('GET', $this->endpoint('api') . '/files?' . http_build_query($params));
            $files = array_merge($files, $data['files'] ?? []);
            $token = $data['nextPageToken'] ?? null;
        } while ($token);

        return $files;
    }

    public function createFolder(string $name, ?string $parentId, array $appProperties): array
    {
        $meta = [
            'name'          => $name,
            'mimeType'      => self::FOLDER_MIME,
            'appProperties' => $appProperties,
        ];

        if ($parentId) {
            $meta['parents'] = [$parentId];
        }

        return $this->json('POST', $this->endpoint('api') . '/files?supportsAllDrives=true&fields=id,name,webViewLink', $meta);
    }

    /** The shared parent folder ("Website-Backups"). Created once, found again by its tag even after moving or renaming it. */
    public function ensureRootFolder(): array
    {
        $stored = State::get('drive.root');

        if (\is_array($stored) && !empty($stored['id']) && ($file = $this->getFile($stored['id']))) {
            return $file;
        }

        $found = $this->search('appProperties has { key=' . self::q(self::APP_KEY) . ' and value=' . self::q('root') . ' } and mimeType = ' . self::q(self::FOLDER_MIME), 'createdTime');

        $folder = $found[0] ?? $this->createFolder(
            trim((string) Config::get('root_folder_name', 'Website-Backups')) ?: 'Website-Backups',
            null,
            [self::APP_KEY => 'root']
        );

        State::set('drive.root', ['id' => $folder['id'], 'name' => $folder['name'] ?? '']);

        return $this->getFile($folder['id']) ?? $folder;
    }

    /** Sub folder of this site inside the shared parent folder. */
    public function ensureSiteFolder(): array
    {
        $site   = Config::siteName();
        $stored = State::get('drive.site');

        if (\is_array($stored) && !empty($stored['id']) && ($stored['site'] ?? '') === $site && ($file = $this->getFile($stored['id']))) {
            return $file;
        }

        $root  = $this->ensureRootFolder();
        $found = $this->search(
            'appProperties has { key=' . self::q(self::APP_KEY) . ' and value=' . self::q('site') . ' }'
            . ' and appProperties has { key=' . self::q('site') . ' and value=' . self::q($site) . ' }'
            . ' and mimeType = ' . self::q(self::FOLDER_MIME),
            'createdTime'
        );

        $folder = $found[0] ?? $this->createFolder($site, $root['id'], [self::APP_KEY => 'site', 'site' => $site]);

        State::set('drive.site', ['id' => $folder['id'], 'site' => $site]);
        State::delete('drive.status_file');
        State::delete('drive.order_file');

        return $this->getFile($folder['id']) ?? $folder;
    }

    /** Files of this site that hold backup parts, newest first. */
    public function listSiteBackups(): array
    {
        $site   = Config::siteName();
        $folder = $this->ensureSiteFolder();

        return $this->search(
            self::q($folder['id']) . ' in parents'
            . ' and appProperties has { key=' . self::q(self::APP_KEY) . ' and value=' . self::q('backup') . ' }'
            . ' and appProperties has { key=' . self::q('site') . ' and value=' . self::q($site) . ' }'
        );
    }

    public function deleteFile(string $id): void
    {
        $result = $this->raw('DELETE', $this->endpoint('api') . '/files/' . rawurlencode($id) . '?supportsAllDrives=true');

        if (!\in_array($result['code'], [200, 204, 404], true)) {
            throw new \RuntimeException($this->errorText($result));
        }
    }

    /** Creates a small file (status.json, auftrag.json) in one request. */
    public function createSmallFile(string $parentId, string $name, string $content, string $mime, array $appProperties): array
    {
        $boundary = 'seitenwart' . bin2hex(random_bytes(8));
        $meta     = json_encode([
            'name'          => $name,
            'parents'       => [$parentId],
            'mimeType'      => $mime,
            'appProperties' => $appProperties,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $body = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$meta}\r\n"
            . "--{$boundary}\r\nContent-Type: {$mime}\r\n\r\n{$content}\r\n--{$boundary}--";

        $result = $this->raw(
            'POST',
            $this->endpoint('upload') . '/files?uploadType=multipart&supportsAllDrives=true&fields=id,name,webViewLink',
            $body,
            ['Content-Type' => 'multipart/related; boundary=' . $boundary, 'Accept' => 'application/json']
        );

        if (!\in_array($result['code'], [200, 201], true)) {
            throw new \RuntimeException($this->errorText($result));
        }

        return json_decode($result['body'], true) ?: [];
    }

    /** Replaces the content of an existing file. Returns false when the file no longer exists. */
    public function updateContent(string $id, string $content, string $mime): bool
    {
        $result = $this->raw(
            'PATCH',
            $this->endpoint('upload') . '/files/' . rawurlencode($id) . '?uploadType=media&supportsAllDrives=true&fields=id',
            $content,
            ['Content-Type' => $mime, 'Accept' => 'application/json']
        );

        if ($result['code'] === 404) {
            return false;
        }

        if ($result['code'] !== 200) {
            throw new \RuntimeException($this->errorText($result));
        }

        return true;
    }

    public function download(string $id): ?string
    {
        $result = $this->raw('GET', $this->endpoint('api') . '/files/' . rawurlencode($id) . '?alt=media&supportsAllDrives=true');

        if ($result['code'] === 404) {
            return null;
        }

        if ($result['code'] !== 200) {
            throw new \RuntimeException($this->errorText($result));
        }

        return $result['body'];
    }

    /* ------------------------------------------------------------------ resumable upload */

    public function startResumable(string $parentId, string $name, int $size, array $appProperties): string
    {
        $meta   = json_encode([
            'name'          => $name,
            'parents'       => [$parentId],
            'appProperties' => $appProperties,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $result = $this->raw(
            'POST',
            $this->endpoint('upload') . '/files?uploadType=resumable&supportsAllDrives=true',
            $meta,
            [
                'Content-Type'            => 'application/json; charset=UTF-8',
                'X-Upload-Content-Type'   => 'application/octet-stream',
                'X-Upload-Content-Length' => (string) $size,
            ]
        );

        if ($result['code'] !== 200 || empty($result['headers']['location'])) {
            throw new \RuntimeException($this->errorText($result));
        }

        return $result['headers']['location'];
    }

    /**
     * Sends one chunk. Chunks other than the last must be a multiple of 256 KiB.
     *
     * @return array{done:bool, next:int, file:?array}
     */
    public function uploadChunk(string $session, string $data, int $start, int $total): array
    {
        $end    = $start + \strlen($data) - 1;
        $result = $this->raw('PUT', $session, $data, [
            'Content-Type'  => 'application/octet-stream',
            'Content-Range' => 'bytes ' . $start . '-' . $end . '/' . $total,
        ], 300);

        return $this->interpretUploadResponse($result);
    }

    /** Asks Google how many bytes of an interrupted upload have arrived. */
    public function uploadStatus(string $session, int $total): array
    {
        $result = $this->raw('PUT', $session, '', ['Content-Range' => 'bytes */' . $total, 'Content-Type' => 'application/octet-stream'], 60);

        return $this->interpretUploadResponse($result);
    }

    private function interpretUploadResponse(array $result): array
    {
        if (\in_array($result['code'], [200, 201], true)) {
            return ['done' => true, 'next' => -1, 'file' => json_decode($result['body'], true) ?: []];
        }

        if ($result['code'] === 308) {
            $next = 0;

            if (!empty($result['headers']['range']) && preg_match('/bytes=0-(\d+)/', $result['headers']['range'], $m)) {
                $next = (int) $m[1] + 1;
            }

            return ['done' => false, 'next' => $next, 'file' => null];
        }

        if (\in_array($result['code'], [404, 410], true)) {
            throw new UploadSessionExpired('Die Upload-Sitzung bei Google ist abgelaufen, der Upload startet neu.');
        }

        throw new \RuntimeException($this->errorText($result));
    }
}
