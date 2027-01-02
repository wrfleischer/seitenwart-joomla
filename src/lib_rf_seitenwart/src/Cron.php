<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;

\defined('_JEXEC') or die;

/**
 * How Seitenwart is started ("Wie wird Seitenwart angestoßen?"): visitors (Joomla's lazy scheduler),
 * a cron job at the host or an external cron service. For cron jobs Seitenwart has its own address with a
 * key; it works in maintenance mode too, like the orders article.
 */
final class Cron
{
    /** Minimum seconds between two runs started through the cron address. */
    public const MIN_INTERVAL = 60;

    public static function mode(): string
    {
        $mode = (string) Config::get('trigger_mode', 'besucher');

        return \in_array($mode, ['besucher', 'cronjob', 'dienst'], true) ? $mode : 'besucher';
    }

    /** Secret part of the cron address; created on first use. Never written to the status. */
    public static function key(): string
    {
        $key = (string) State::get('cron.key', '');

        if (\strlen($key) < 24) {
            $key = bin2hex(random_bytes(16));
            State::set('cron.key', $key);
        }

        return $key;
    }

    public static function url(): string
    {
        return Config::siteRoot() . 'index.php?seitenwart=cron&key=' . self::key();
    }

    public static function checkKey(string $given): bool
    {
        $key = (string) State::get('cron.key', '');

        return \strlen($key) >= 24 && hash_equals($key, $given);
    }

    /** Joomla's own webcron address (starts one scheduled task per call), or null when it is switched off. */
    public static function joomlaWebcron(): ?string
    {
        try {
            $params = ComponentHelper::getParams('com_scheduler');

            if (!$params->get('webcron.enabled', false) || !$params->get('webcron.key')) {
                return null;
            }

            return Config::siteRoot() . 'index.php?option=com_ajax&plugin=RunSchedulerWebcron&group=system&format=json&hash=' . $params->get('webcron.key');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function lastCall(): ?int
    {
        $last = (int) State::get('cron.last', 0);

        return $last ?: null;
    }

    /** Warning when the chosen way cannot work, or the cron address has not been called for a day. */
    public static function warning(): ?string
    {
        $offline = (bool) Factory::getApplication()->get('offline');
        $last    = self::lastCall();

        if (self::mode() === 'besucher' && $offline && (!$last || time() - $last > 86400)) {
            return 'Die Seite ist im Wartungsmodus, es kommen keine Besucher. Geplante Aufgaben und der Sicherheits-Scan laufen dann nicht von selbst. '
                . 'Bitte unter „Wie wird Seitenwart angestoßen?“ einen Cronjob oder Cron-Dienst einrichten.';
        }

        if (self::mode() === 'besucher') {
            return Taskplan::problem();
        }

        if (!$last || time() - $last > 86400) {
            return $last
                ? 'Die Cron-Adresse von Seitenwart wurde seit ' . gmdate('d.m.Y H:i', $last) . ' UTC nicht mehr aufgerufen. Bitte den Cronjob prüfen.'
                : 'Die Cron-Adresse von Seitenwart wurde noch nie aufgerufen. Bitte den Cronjob einrichten.';
        }

        return null;
    }

    /** For the status article (without the key). */
    public static function status(): array
    {
        $last = self::lastCall();

        $task = null;

        try {
            $task = Taskplan::find();
        } catch (\Throwable) {
        }

        return [
            'art'              => self::mode(),
            'aufgabe'          => $task === null ? 'fehlt' : ($task['state'] === 1 ? 'aktiv' : 'aus'),
            'letzter_cron'     => $last ? gmdate('c', $last) : null,
            'joomla_webcron'   => self::joomlaWebcron() !== null,
            'warnung'          => self::warning(),
        ];
    }

    /** PHP script that starts several sites with one cron job ("Verteiler"). */
    public static function distributorScript(array $urls): string
    {
        $secret = bin2hex(random_bytes(12));
        $list   = implode("\n", array_map(fn($u) => '    ' . var_export($u, true) . ',', $urls));

        return <<<PHP
<?php
/**
 * Seitenwart-Verteiler: ein Cronjob stößt mehrere Seiten an.
 *
 * 1. Unten bei \$SEITEN die Cron-Adressen aller Seiten eintragen (stehen jeweils in den
 *    Seitenwart-Einstellungen unter „Wie wird Seitenwart angestoßen?“).
 * 2. Datei auf einen Webspace mit PHP legen, z. B. in einen eigenen Ordner.
 * 3. Beim Hoster einen Cronjob anlegen, der alle 15 Minuten diese Adresse aufruft:
 *       https://IHRE-DOMAIN/ORDNER/seitenwart-verteiler.php?k={$secret}
 *    Auf der Kommandozeile geht auch:  php seitenwart-verteiler.php
 *
 * Die Seiten werden gleichzeitig angestoßen; jede arbeitet ihre Aufgaben selbst ab.
 * Diese Datei enthält geheime Adressen: nicht weitergeben, nicht öffentlich ablegen.
 */

\$SCHLUESSEL = '{$secret}';

\$SEITEN = [
{$list}
];

if (PHP_SAPI !== 'cli' && !hash_equals(\$SCHLUESSEL, (string) (\$_GET['k'] ?? ''))) {
    http_response_code(403);
    exit('Kein Zugriff');
}

header('Content-Type: text/plain; charset=utf-8');
\$multi   = curl_multi_init();
\$handles = [];

foreach (\$SEITEN as \$url) {
    \$ch = curl_init(\$url);
    curl_setopt_array(\$ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 55,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT      => 'Seitenwart-Verteiler',
    ]);
    curl_multi_add_handle(\$multi, \$ch);
    \$handles[\$url] = \$ch;
}

do {
    \$status = curl_multi_exec(\$multi, \$running);

    if (\$running) {
        curl_multi_select(\$multi, 1.0);
    }
} while (\$running && \$status === CURLM_OK);

foreach (\$handles as \$url => \$ch) {
    \$host = parse_url(\$url, PHP_URL_HOST);
    \$code = curl_getinfo(\$ch, CURLINFO_HTTP_CODE);
    echo \$host . ': ' . (\$code ?: 'keine Antwort') . ' ' . trim((string) curl_multi_getcontent(\$ch)) . "\\n";
    curl_multi_remove_handle(\$multi, \$ch);
    curl_close(\$ch);
}

curl_multi_close(\$multi);

PHP;
    }
}
