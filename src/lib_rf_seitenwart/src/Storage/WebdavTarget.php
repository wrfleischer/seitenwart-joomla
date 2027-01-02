<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Storage;

use Rfleischer\RfSeitenwart\Config;

\defined('_JEXEC') or die;

/**
 * Nextcloud, ownCloud or any other WebDAV storage.
 *
 * With Nextcloud the upload uses its chunked upload (v2): every chunk is a separate request,
 * so large backups continue over several runs. Plain WebDAV servers get the whole file in one
 * request (PUT), which needs enough PHP time for big files.
 */
final class WebdavTarget implements Target
{
    private bool $foldersReady = false;

    /** Includes the address, so a different WebDAV storage gets its own copies. */
    public function key(): string
    {
        return 'webdav-' . substr(sha1($this->base()), 0, 8);
    }

    public function label(): string
    {
        return $this->isNextcloud() ? 'Nextcloud' : 'WebDAV';
    }

    public function ready(): bool
    {
        return $this->problem() === '';
    }

    public function problem(): string
    {
        if ($this->base() === '') {
            return 'Die WebDAV-Adresse fehlt.';
        }

        if (!\function_exists('curl_init')) {
            return 'Die PHP-Erweiterung curl fehlt.';
        }

        if (trim((string) Config::get('webdav_user', '')) === '') {
            return 'Der Benutzername für WebDAV fehlt.';
        }

        return '';
    }

    public function chunkSize(int $wanted): int
    {
        // Nextcloud chunking v2 needs at least 5 MiB per chunk (except the last).
        return $this->isNextcloud() ? max(5 * 1048576, $wanted) : $wanted;
    }

    /* ------------------------------------------------------------------ addresses */

    private function base(): string
    {
        $url = trim((string) Config::get('webdav_url', ''));

        return $url === '' ? '' : rtrim($url, '/') . '/';
    }

    public function isNextcloud(): bool
    {
        $mode = (string) Config::get('webdav_mode', 'auto');

        if ($mode === 'nextcloud') {
            return true;
        }

        if ($mode === 'einfach') {
            return false;
        }

        return (bool) preg_match('#/remote\.php/dav/files/[^/]+/#', $this->base());
    }

    private function folderUrl(bool $site = true): string
    {
        $root = trim((string) Config::get('root_folder_name', 'Website-Backups'), '/') ?: 'Website-Backups';
        $url  = $this->base() . implode('/', array_map('rawurlencode', explode('/', $root))) . '/';

        return $site ? $url . rawurlencode(Config::siteName()) . '/' : $url;
    }

    private function uploadsBase(): string
    {
        // https://host/remote.php/dav/files/USER/... → https://host/remote.php/dav/uploads/USER/
        if (!preg_match('#^(.*?/remote\.php/dav/)files/([^/]+)/#', $this->base(), $m)) {
            throw new \RuntimeException('Für Nextcloud muss die Adresse so aussehen: https://cloud.example.de/remote.php/dav/files/BENUTZER/');
        }

        return $m[1] . 'uploads/' . $m[2] . '/';
    }

    /* ------------------------------------------------------------------ http */

    /**
     * @return array{code:int, body:string}
     */
    private function request(string $method, string $url, array $headers = [], ?string $body = null, $infile = null, int $infileSize = 0, int $timeout = 120): array
    {
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => trim((string) Config::get('webdav_user', '')) . ':' . (string) Config::get('webdav_password', ''),
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => 'Seitenwart/' . Config::VERSION,
        ]);

        $flat = [];

        foreach ($headers as $name => $value) {
            $flat[] = $name . ': ' . $value;
        }

        if ($infile !== null) {
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_INFILE, $infile);
            curl_setopt($ch, CURLOPT_INFILESIZE, $infileSize);
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $flat);

        $response = curl_exec($ch);
        $code     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new \RuntimeException('WebDAV nicht erreichbar: ' . $error);
        }

        return ['code' => $code, 'body' => (string) $response];
    }

    private function fail(string $what, array $result): \RuntimeException
    {
        $hint = match (true) {
            $result['code'] === 401 => ' (Benutzername oder Passwort falsch – bei Nextcloud ein App-Passwort verwenden)',
            $result['code'] === 404 => ' (Adresse nicht gefunden)',
            $result['code'] === 507 => ' (kein Speicherplatz mehr frei)',
            default                 => '',
        };

        return new \RuntimeException($what . ': WebDAV antwortet mit HTTP ' . $result['code'] . $hint);
    }

    public function ensureFolders(): void
    {
        if ($this->foldersReady) {
            return;
        }

        $root  = trim((string) Config::get('root_folder_name', 'Website-Backups'), '/') ?: 'Website-Backups';
        $url   = $this->base();

        foreach (array_merge(explode('/', $root), [Config::siteName()]) as $segment) {
            $url   .= rawurlencode($segment) . '/';
            $result = $this->request('MKCOL', $url);

            // 201 = created, 405 = exists already
            if (!\in_array($result['code'], [201, 405], true)) {
                throw $this->fail('Ordner anlegen', $result);
            }
        }

        $this->foldersReady = true;
    }

    /** "Verbindung testen" in the settings. */
    public function test(): string
    {
        if (!$this->ready()) {
            throw new \RuntimeException($this->problem());
        }

        $this->ensureFolders();
        $files = $this->listBackups();

        return 'Verbindung zu ' . $this->label() . ' klappt. Ordner: ' . rawurldecode(parse_url($this->folderUrl(), PHP_URL_PATH) ?: '') . ' (' . \count($files) . ' Backup(s) von dieser Seite vorhanden).';
    }

    /* ------------------------------------------------------------------ uploads */

    public function start(string $name, int $size, array $meta): array
    {
        $this->ensureFolders();
        $target = $this->folderUrl() . rawurlencode($name);

        if (!$this->isNextcloud()) {
            return ['target' => $target, 'mode' => 'einfach'];
        }

        $upload = $this->uploadsBase() . 'seitenwart-' . bin2hex(random_bytes(8));
        $result = $this->request('MKCOL', $upload, ['Destination' => $target]);

        if ($result['code'] !== 201) {
            throw $this->fail('Upload vorbereiten', $result);
        }

        return ['target' => $target, 'mode' => 'nextcloud', 'upload' => $upload, 'chunk' => 0, 'offset' => 0];
    }

    public function resumeAt(array &$state, int $total): int
    {
        if (($state['mode'] ?? '') !== 'nextcloud') {
            throw new UploadRestart('Einfaches WebDAV kann nicht fortsetzen.');
        }

        return (int) ($state['offset'] ?? 0);
    }

    public function put(array &$state, string $data, int $offset, int $total): bool
    {
        $headers = ['Destination' => $state['target'], 'OC-Total-Length' => (string) $total];
        $index   = (int) $state['chunk'] + 1;
        $result  = $this->request('PUT', $state['upload'] . '/' . str_pad((string) $index, 5, '0', STR_PAD_LEFT), $headers, $data, null, 0, 300);

        if ($result['code'] === 404) {
            throw new UploadRestart('Nextcloud hat den unfertigen Upload verworfen, er startet neu.');
        }

        if (!\in_array($result['code'], [201, 204], true)) {
            throw $this->fail('Stück hochladen', $result);
        }

        $state['chunk']  = $index;
        $state['offset'] = $offset + \strlen($data);

        if ($state['offset'] < $total) {
            return false;
        }

        $result = $this->request('MOVE', $state['upload'] . '/.file', $headers + ['Overwrite' => 'T'], null, null, 0, 600);

        if (!\in_array($result['code'], [201, 204], true)) {
            throw $this->fail('Upload abschließen', $result);
        }

        return true;
    }

    /** Plain WebDAV: the whole file in one request. */
    public function putFile(array $state, string $path): void
    {
        $size   = filesize($path);
        $handle = fopen($path, 'rb');

        @set_time_limit(max(300, (int) ($size / 1048576) * 4));

        try {
            $result = $this->request('PUT', $state['target'], ['Content-Type' => 'application/octet-stream'], null, $handle, $size, max(300, (int) ($size / 1048576) * 4));
        } finally {
            fclose($handle);
        }

        if (!\in_array($result['code'], [200, 201, 204], true)) {
            throw $this->fail('Datei hochladen', $result);
        }
    }

    public function abort(array $state): void
    {
        if (($state['mode'] ?? '') === 'nextcloud' && !empty($state['upload'])) {
            try {
                $this->request('DELETE', $state['upload'], [], null, null, 0, 30);
            } catch (\Throwable) {
            }
        }
    }

    /* ------------------------------------------------------------------ listing */

    public function listBackups(): array
    {
        $result = $this->request('PROPFIND', $this->folderUrl(), ['Depth' => '1', 'Content-Type' => 'application/xml'], '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getlastmodified/><d:resourcetype/></d:prop></d:propfind>');

        if ($result['code'] === 404) {
            return [];
        }

        if ($result['code'] !== 207) {
            throw $this->fail('Ordner lesen', $result);
        }

        $site    = preg_quote(Config::siteName(), '/');
        $groups  = [];
        $doc     = new \DOMDocument();

        if (!@$doc->loadXML($result['body'])) {
            return [];
        }

        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('d', 'DAV:');

        foreach ($xpath->query('//d:response') as $response) {
            $href = (string) $xpath->evaluate('string(d:href)', $response);
            $name = rawurldecode(basename(rtrim($href, '/')));

            if ($xpath->query('.//d:resourcetype/d:collection', $response)->length > 0) {
                continue;
            }

            // Only files that Seitenwart named for this site: <site>_JJJJ-MM-TT_HHMM.<ext>[.enc]
            if (!preg_match('/^' . $site . '_(\d{4}-\d{2}-\d{2}_\d{4})\.[A-Za-z0-9]+(\.enc)?$/', $name, $m)) {
                continue;
            }

            $groups[$m[1]]['time']    = $m[1];
            $groups[$m[1]]['files'][] = ['id' => $this->folderUrl() . rawurlencode($name), 'name' => $name];
        }

        uasort($groups, fn($a, $b) => strcmp($b['time'], $a['time']));

        return $groups;
    }

    public function delete(string $id): void
    {
        if (!str_starts_with($id, $this->folderUrl())) {
            throw new \RuntimeException('Löschen außerhalb des Ordners dieser Seite verweigert.');
        }

        $result = $this->request('DELETE', $id, [], null, null, 0, 60);

        if (!\in_array($result['code'], [200, 204, 404], true)) {
            throw $this->fail('Datei löschen', $result);
        }
    }

    public function link(): ?string
    {
        if (!$this->isNextcloud() || !preg_match('#^(https?://[^/]+)(.*?)/remote\.php/dav/files/[^/]+/(.*)$#', $this->folderUrl(), $m)) {
            return null;
        }

        return $m[1] . $m[2] . '/apps/files/?dir=/' . rawurldecode(rtrim($m[3], '/'));
    }
}
