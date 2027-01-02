<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Security;

use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Version;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;

\defined('_JEXEC') or die;

/**
 * Known vulnerabilities of the installed extensions ("Bekannte Sicherheitslücken").
 *
 * Seitenwart loads one public list (all known vulnerabilities, rebuilt twice a day in the GitHub project from the
 * CVE records of the Joomla project) and compares it here with the installed extensions and their versions.
 * Nothing about this site is sent anywhere, and only installed extensions are ever reported.
 */
final class Vulnerabilities
{
    private const LIST_URL = 'https://raw.githubusercontent.com/wrfleischer/rf-seitenwart-joomla/main/sicherheit/schwachstellen.json';

    private const MAX_BYTES = 8 * 1048576;

    /** Ask for a new list this often, and after a failure. */
    private const REFRESH = 20 * 3600;
    private const RETRY   = 3600;

    /** A list older than this is reported as outdated. */
    private const STALE_AFTER = 5 * 86400;

    /** The extension that carries the product's version number: component before package before library … */
    private const RANK = ['component' => 1, 'package' => 2, 'library' => 3, 'plugin' => 4, 'template' => 5, 'module' => 6, 'file' => 7];

    /** Without a matching vendor only these types count as a possible match (plugins are often add-ons for other products). */
    private const UNSURE_TYPES = ['component', 'package'];

    /* ------------------------------------------------------------------ public API */

    public static function enabled(): bool
    {
        return Config::bool('vuln_enabled', true);
    }

    /** Asks for a fresh list in the next run (order or button). */
    public static function request(): void
    {
        State::set('luecken.requested', time());
    }

    /** Called in every Seitenwart run; does real work only when the list, the extensions or the updates changed. */
    public static function tick(): void
    {
        if (!self::enabled()) {
            return;
        }

        self::refresh();
        self::evaluate();
    }

    /** @return array<string,mixed> */
    public static function status(): array
    {
        $result = State::get('luecken.ergebnis');
        $list   = State::get('luecken.info');
        $found  = \is_array($result) ? $result['funde'] : [];

        return [
            'an'             => self::enabled(),
            'geprueft'       => \is_array($result) ? $result['zeit'] : null,
            'erweiterungen'  => \is_array($result) ? $result['erweiterungen'] : 0,
            'liste'          => \is_array($list) ? ['stand' => $list['stand'], 'eintraege' => $list['anzahl'], 'geladen' => $list['geladen']] : null,
            'liste_veraltet' => \is_array($list) && strtotime((string) $list['stand']) < time() - self::STALE_AFTER,
            'fehler'         => State::get('luecken.fehler'),
            'anzahl'         => \count(array_filter($found, fn($f) => $f['sicher'])),
            'unsicher'       => \count(array_filter($found, fn($f) => !$f['sicher'])),
            'ausgeblendet'   => \is_array($result) ? $result['ausgeblendet'] : 0,
            'funde'          => $found,
        ];
    }

    /**
     * Hides vulnerabilities for the versions installed now, e.g. after a wrong match. They come back
     * as soon as another version of the extension is installed that is affected too.
     *
     * @param   string[]  $ids  CVE numbers
     *
     * @return int  number of hidden entries
     */
    public static function hide(array $ids): int
    {
        $ids    = array_map(fn($id) => strtoupper(trim((string) $id)), $ids);
        $result = State::get('luecken.ergebnis');
        $hidden = State::get('luecken.ausgeblendet', []);
        $n      = 0;

        foreach (\is_array($result) ? $result['funde'] : [] as $found) {
            foreach ($found['luecken'] as $v) {
                if (\in_array($v['id'], $ids, true)) {
                    $hidden[self::hideKey($v['id'], $found['element'], $found['installiert'])] = gmdate('c');
                    $n++;
                }
            }
        }

        if ($n) {
            State::set('luecken.ausgeblendet', \array_slice($hidden, -500, null, true));
            Log::info('Sicherheitslücken ausgeblendet: ' . implode(', ', $ids) . '.');
            self::evaluate(true);
        }

        return $n;
    }

    public static function showAll(): int
    {
        $n = \count(State::get('luecken.ausgeblendet', []));
        State::delete('luecken.ausgeblendet');
        self::evaluate(true);

        return $n;
    }

    public static function levelText(string $level): string
    {
        return ['kritisch' => 'kritisch', 'hoch' => 'hoch', 'mittel' => 'mittel', 'niedrig' => 'niedrig'][$level] ?? 'ohne Bewertung';
    }

    /* ------------------------------------------------------------------ the list */

    private static function refresh(): void
    {
        $next      = (int) State::get('luecken.naechster', 0);
        $requested = (bool) State::get('luecken.requested');

        if (!$requested && time() < $next) {
            return;
        }

        State::delete('luecken.requested');
        // Set first, so that a hanging server does not slow down every run.
        State::set('luecken.naechster', time() + self::RETRY);

        try {
            $info    = State::get('luecken.info');
            $headers = ['User-Agent' => 'Seitenwart/' . Config::VERSION];

            if (\is_array($info) && !empty($info['etag'])) {
                $headers['If-None-Match'] = $info['etag'];
            }

            $response = HttpFactory::getHttp([], ['curl', 'stream'])->get(self::LIST_URL, $headers, 20);
            $code     = (int) $response->getStatusCode();

            if ($code === 304 && \is_array($info)) {
                $info['geladen'] = gmdate('c');
                State::set('luecken.info', $info);
            } elseif ($code === 200) {
                self::store((string) $response->getBody(), (string) $response->getHeaderLine('ETag'));
            } else {
                throw new \RuntimeException('GitHub antwortet mit ' . $code);
            }

            State::set('luecken.naechster', time() + self::REFRESH);
            State::delete('luecken.fehler');
        } catch (\Throwable $e) {
            $text = 'Die Liste der Sicherheitslücken konnte nicht geladen werden: ' . $e->getMessage();

            if (State::get('luecken.fehler') !== $text) {
                State::set('luecken.fehler', $text);
                Log::warning($text);
            }
        }
    }

    /** Checks and saves a downloaded list. Keeps the old one when the new one makes no sense. */
    public static function store(string $json, string $etag = ''): void
    {
        if (\strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('die Liste ist zu groß');
        }

        $data = json_decode($json, true);

        if (
            !\is_array($data) || ($data['format'] ?? 0) !== 1 || !\is_array($data['eintraege'] ?? null)
            || \count($data['eintraege']) < 100 || !strtotime((string) ($data['stand'] ?? ''))
        ) {
            throw new \RuntimeException('die Liste hat ein unbekanntes Format');
        }

        $old = State::get('luecken.info');

        if (\is_array($old) && strtotime($data['stand']) < strtotime((string) $old['stand'])) {
            // An older copy from a cache; what we have is better.
            return;
        }

        $entries = [];

        foreach ($data['eintraege'] as $entry) {
            if (
                \is_array($entry) && preg_match('/^CVE-\d{4}-\d{4,}$/', (string) ($entry['id'] ?? ''))
                && \is_array($entry['namen'] ?? null) && \is_array($entry['versionen'] ?? null)
            ) {
                $entries[] = $entry;
            }
        }

        State::set('luecken.liste', $entries);
        State::set('luecken.info', [
            'stand'   => $data['stand'],
            'anzahl'  => \count($entries),
            'geladen' => gmdate('c'),
            'etag'    => mb_substr($etag, 0, 200),
            'summe'   => hash('sha256', $json),
        ]);
    }

    /* ------------------------------------------------------------------ comparing */

    private static function evaluate(bool $force = false): void
    {
        $info = State::get('luecken.info');

        if (!\is_array($info)) {
            return;
        }

        $installed = self::installed();
        $updates   = self::updates();
        $hidden    = State::get('luecken.ausgeblendet', []);
        $signature = hash('sha256', json_encode([Config::VERSION, $info['summe'], $installed, $updates, JVERSION], JSON_THROW_ON_ERROR));
        $before    = State::get('luecken.ergebnis');

        if (!$force && \is_array($before) && ($before['signatur'] ?? '') === $signature) {
            return;
        }

        $list  = State::get('luecken.liste', []);
        $found = self::match($list, $installed, JVERSION);
        $count = 0;

        foreach ($found as $k => $f) {
            $f['luecken'] = array_values(array_filter($f['luecken'], function ($v) use ($f, $hidden, &$count) {
                $isHidden = isset($hidden[self::hideKey($v['id'], $f['element'], $f['installiert'])]);
                $count   += (int) $isHidden;

                return !$isHidden;
            }));

            if ($f['luecken'] === []) {
                unset($found[$k]);

                continue;
            }

            $f          = self::rate($f);
            $f['rat']   = self::advice($f, $updates);
            unset($f['ids']);
            $found[$k]  = $f;
        }

        usort($found, fn($a, $b) => [$b['sicher'], $b['wert']] <=> [$a['sicher'], $a['wert']]);

        State::set('luecken.ergebnis', [
            'zeit'          => gmdate('c'),
            'signatur'      => $signature,
            'erweiterungen' => \count($installed),
            'ausgeblendet'  => $count,
            'funde'         => $found,
        ]);

        self::notify($found);
    }

    /**
     * Compares the list with the installed extensions. No database, no network: easy to test.
     *
     * @param   array  $list       entries of the list
     * @param   array  $installed  result of installed()
     *
     * @return array<string, array>
     */
    public static function match(array $list, array $installed, string $joomla): array
    {
        $byName = $byElement = [];

        foreach ($installed as $i => $ext) {
            $byElement[$ext['schluessel']][] = $i;

            foreach ($ext['namen'] as $name) {
                $byName[$name][] = $i;
            }
        }

        $found = [];

        foreach ($list as $entry) {
            if ($entry['namen'] === ['joomla']) {
                if (self::affected($joomla, $entry['versionen'])) {
                    $found['joomla'] ??= [
                        'name' => 'Joomla', 'element' => 'joomla', 'typ' => 'kern', 'installiert' => $joomla,
                        'aktiv' => true, 'sicher' => true, 'ids' => [], 'luecken' => [],
                    ];
                    $found['joomla']['luecken'][$entry['id']] = self::shorten($entry);
                }

                continue;
            }

            $sure = $unsure = [];

            foreach ((array) ($entry['elemente'] ?? []) as $element) {
                $sure = array_merge($sure, $byElement[$element] ?? []);
            }

            foreach ($entry['namen'] as $name) {
                foreach ($byName[(string) $name] ?? [] as $i) {
                    if (self::sameVendor((string) ($entry['hersteller'] ?? ''), $installed[$i]['autor'])) {
                        $sure[] = $i;
                    } elseif (\in_array($installed[$i]['typ'], self::UNSURE_TYPES, true)) {
                        $unsure[] = $i;
                    }
                }
            }

            $isSure = $sure !== [];
            $ext    = self::best($installed, $isSure ? $sure : $unsure);

            if ($ext === null || !self::affected($ext['version'], $entry['versionen'])) {
                continue;
            }

            $key = $ext['schluessel'] . ($isSure ? '' : '?');
            $found[$key] ??= [
                'name' => $ext['name'], 'element' => $ext['schluessel'], 'typ' => $ext['typ'], 'installiert' => $ext['version'],
                'aktiv' => $ext['aktiv'], 'sicher' => $isSure, 'ids' => $ext['ids'], 'luecken' => [],
            ];
            // One CVE can be listed for the free and the pro edition.
            $found[$key]['luecken'][$entry['id']] = self::shorten($entry);
        }

        foreach ($found as &$f) {
            $f['luecken'] = array_values($f['luecken']);
        }

        return $found;
    }

    /** The extension whose version counts for the product; with equal types the highest version. */
    private static function best(array $installed, array $candidates): ?array
    {
        $best = null;

        foreach (array_unique($candidates) as $i) {
            $ext = $installed[$i];

            if ($ext['version'] === '') {
                continue;
            }

            if (
                $best === null
                || self::RANK[$ext['typ']] < self::RANK[$best['typ']]
                || (self::RANK[$ext['typ']] === self::RANK[$best['typ']] && version_compare($ext['version'], $best['version'], '>'))
            ) {
                $best = $ext;
            }
        }

        return $best;
    }

    /** @param  array<int, array{0:string, 1:string, 2:int}>  $ranges  from, to, 1 = "to" itself is safe */
    public static function affected(string $version, array $ranges): bool
    {
        $version = self::plainVersion($version);

        if ($version === '') {
            return false;
        }

        foreach ($ranges as $range) {
            $from = self::plainVersion((string) ($range[0] ?? ''));
            $to   = self::plainVersion((string) ($range[1] ?? ''));

            if ($to !== '' && version_compare($version, $from, '>=') && version_compare($version, $to, !empty($range[2]) ? '<' : '<=')) {
                return true;
            }
        }

        return false;
    }

    /** "12.3.4PRO" → "12.3.4"; "1.0" and "1.0.0" are the same version. Suffixes such as beta or rc stay. */
    private static function plainVersion(string $version): string
    {
        $version = preg_replace('/^v(?=\d)/i', '', trim($version));
        $version = preg_replace('/[\s._-]*(?:free|pro|core|lite)$/i', '', $version);

        return preg_match('/^\d/', $version) ? preg_replace('/^(\d+(?:\.\d+)*?)(?:\.0)*(?=$|[^\d.])/', '$1', $version) : '';
    }

    /** "joomshaper.net" fits to an author who names JoomShaper or joomshaper.com. */
    private static function sameVendor(string $vendor, string $author): bool
    {
        $vendor = strtolower(trim(preg_replace('#^(?:https?://)?(?:www\.)?#i', '', $vendor)));
        $label  = self::key(preg_replace('/\.[a-z]{2,10}$/', '', preg_split('#[/ ]#', $vendor)[0]));

        return \strlen($label) >= 3 && str_contains($author, $label);
    }

    private static function shorten(array $entry): array
    {
        $value = (float) ($entry['wert'] ?? 0);

        return [
            'id'         => $entry['id'],
            'titel'      => mb_substr((string) ($entry['titel'] ?? ''), 0, 220),
            'datum'      => mb_substr((string) ($entry['datum'] ?? ''), 0, 10),
            'stufe'      => $value >= 9 ? 'kritisch' : ($value >= 7 ? 'hoch' : ($value >= 4 ? 'mittel' : ($value > 0 ? 'niedrig' : 'unbekannt'))),
            'wert'       => $value,
            'versionen'  => $entry['versionen'],
            'ausgenutzt' => !empty($entry['ausgenutzt']),
        ];
    }

    /** Sorts the vulnerabilities of one extension and copies the worst rating to the extension. */
    private static function rate(array $found): array
    {
        usort($found['luecken'], fn($a, $b) => [$b['ausgenutzt'], $b['wert'], $b['datum']] <=> [$a['ausgenutzt'], $a['wert'], $a['datum']]);
        $worst               = array_reduce($found['luecken'], fn($c, $v) => $c === null || $v['wert'] > $c['wert'] ? $v : $c);
        $found['wert']       = $worst['wert'];
        $found['stufe']      = $worst['stufe'];
        $found['ausgenutzt'] = (bool) array_filter($found['luecken'], fn($v) => $v['ausgenutzt']);

        return $found;
    }

    /** What to do about it, in one sentence. */
    private static function advice(array $found, array $updates): string
    {
        $new = '';

        foreach ($updates as $id => $version) {
            if (\in_array((int) $id, $found['ids'], true) || ($found['typ'] === 'kern' && $id === 'joomla')) {
                $new = $version;
            }
        }

        $extra = $found['aktiv'] ? '' : ' Die Erweiterung ist deaktiviert, ihre Dateien liegen aber weiter auf dem Server.';
        $check = $found['sicher'] ? '' : 'Der Name passt, der Hersteller ließ sich nicht bestätigen: bitte prüfen, ob es dieselbe Erweiterung ist. ';

        if ($new !== '') {
            $left = array_filter($found['luecken'], fn($v) => self::affected($new, $v['versionen']));

            return $check . ($left === []
                ? 'Update auf ' . $new . ' einspielen, das schließt alle genannten Lücken.'
                : 'Update auf ' . $new . ' einspielen; danach bleiben noch ' . \count($left) . ' Lücke(n) offen.') . $extra;
        }

        return $check . 'Joomla findet kein Update. Beim Hersteller nach einer neueren Version sehen'
            . ($found['typ'] === 'kern' ? '.' : ', sonst die Erweiterung deinstallieren.') . $extra;
    }

    private static function hideKey(string $id, string $element, string $version): string
    {
        return $id . '|' . $element . '|' . $version;
    }

    public static function key(string $text): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(str_replace('+', 'plus', $text)));
    }

    /* ------------------------------------------------------------------ this site */

    /**
     * Installed extensions that do not belong to Joomla itself (switched off ones too).
     *
     * @return array<int, array{schluessel:string, name:string, typ:string, version:string, autor:string, aktiv:bool, namen:string[], ids:int[]}>
     */
    private static function installed(): array
    {
        $db   = State::db();
        $rows = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['extension_id', 'package_id', 'name', 'type', 'element', 'folder', 'enabled', 'manifest_cache']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('locked') . ' = 0')
                ->where($db->quoteName('type') . ' <> ' . $db->quote('language'))
                ->where($db->quoteName('state') . ' >= 0')
                ->order($db->quoteName('extension_id'))
        )->loadAssocList();

        $list = [];

        foreach ($rows as $row) {
            if (!isset(self::RANK[$row['type']]) || $row['element'] === '') {
                continue;
            }

            $manifest = json_decode((string) $row['manifest_cache'], true) ?: [];
            $element  = strtolower($row['element']);
            $plain    = preg_replace('/^(?:com|mod|pkg|lib|tpl)_/', '', $element);
            $titles   = [$row['name'], (string) ($manifest['name'] ?? '')];
            $names    = [self::key($plain)];

            foreach ($titles as $title) {
                // Language keys such as PLG_SYSTEM_X say nothing beyond the element.
                if (!preg_match('/^(?:com|mod|pkg|lib|tpl|plg)_/i', $title)) {
                    $names[] = self::key($title);
                }
            }

            $label  = preg_match('/^(?:com|mod|pkg|lib|tpl|plg)_/i', $row['name']) ? $plain : $row['name'];
            $list[] = [
                'schluessel' => $row['type'] . ':' . ($row['type'] === 'plugin' ? strtolower($row['folder']) . '/' : '') . $element,
                'name'       => $label,
                'typ'        => $row['type'],
                'version'    => trim((string) ($manifest['version'] ?? '')),
                'autor'      => self::key(($manifest['author'] ?? '') . ' ' . ($manifest['authorUrl'] ?? '') . ' ' . ($manifest['authorEmail'] ?? '')),
                'aktiv'      => (bool) $row['enabled'],
                'namen'      => array_values(array_filter(array_unique($names), fn($n) => \strlen($n) >= 2)),
                'ids'        => array_values(array_filter([(int) $row['extension_id'], (int) $row['package_id']])),
            ];
        }

        return $list;
    }

    /** Updates Joomla knows about: extension ID (or "joomla") => version. */
    private static function updates(): array
    {
        $db   = State::db();
        $rows = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['extension_id', 'element', 'type', 'version']))
                ->from($db->quoteName('#__updates'))
                ->where($db->quoteName('extension_id') . ' > 0')
                ->order($db->quoteName('update_id'))
        )->loadAssocList();

        $list = [];

        foreach ($rows as $row) {
            $id        = $row['element'] === 'joomla' && $row['type'] === 'file' ? 'joomla' : (int) $row['extension_id'];
            $list[$id] = $row['version'];
        }

        // Entries for a version that is installed already (Joomla cleans them up late).
        if (isset($list['joomla']) && version_compare($list['joomla'], (new Version())->getShortVersion(), '<=')) {
            unset($list['joomla']);
        }

        return $list;
    }

    /* ------------------------------------------------------------------ notification */

    /** Mail and log entry, once per vulnerability and installed version. */
    private static function notify(array $found): void
    {
        $known = State::get('luecken.gemeldet', []);
        $now   = [];
        $new   = [];

        foreach ($found as $f) {
            foreach ($f['luecken'] as $v) {
                $key       = self::hideKey($v['id'], $f['element'], $f['installiert']);
                $now[$key] = 1;

                if (!isset($known[$key])) {
                    $new[$f['element']]['f']   = $f;
                    $new[$f['element']]['v'][] = $v;
                }
            }
        }

        State::set('luecken.gemeldet', \array_slice($now + $known, 0, 1000, true));

        if ($new === []) {
            return;
        }

        $lines = [];

        foreach ($new as $item) {
            $f       = $item['f'];
            $lines[] = $f['name'] . ' ' . $f['installiert'] . ($f['sicher'] ? '' : ' (Zuordnung unsicher)') . ($f['ausgenutzt'] ? ' – wird aktiv ausgenutzt!' : '');

            foreach (\array_slice($item['v'], 0, 10) as $v) {
                $lines[] = '  - ' . self::levelText($v['stufe']) . ': ' . $v['titel'] . ' (' . $v['id'] . ')';
            }

            if (\count($item['v']) > 10) {
                $lines[] = '  … und ' . (\count($item['v']) - 10) . ' weitere';
            }

            $lines[] = '  → ' . $f['rat'];
            $lines[] = '';
        }

        $names = implode(', ', array_map(fn($i) => $i['f']['name'] . ' ' . $i['f']['installiert'], $new));
        Log::warning('Bekannte Sicherheitslücken in: ' . $names . '.');

        Notifier::send(
            'Seitenwart: Sicherheitslücke in ' . \count($new) . ' Erweiterung(en) auf ' . Config::siteName(),
            'Auf ' . Config::siteName() . ' sind Erweiterungen mit bekannten Sicherheitslücken installiert:' . "\n\n" . implode("\n", $lines)
        );
    }
}
