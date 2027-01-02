<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Joomla\CMS\Factory;
use Rfleischer\RfSeitenwart\Maintenance\Orders;

\defined('_JEXEC') or die;

/**
 * Notices when the site was restored somewhere else (new host, new folder, new database).
 *
 * A backup that Seitenwart takes contains Seitenwart's own state in the middle of that backup. After
 * restoring it on another server, the half-finished job would continue there with the paths of the old one.
 */
final class Relocation
{
    private const KEY = 'site.location';

    /** Drops half-finished jobs of the old location. Returns true when the site has moved. */
    public static function handle(): bool
    {
        $now   = self::location();
        $known = State::get(self::KEY);

        if ($known === $now) {
            return false;
        }

        if (!\is_array($known)) {
            // First run with this version: only remember where the site is.
            State::set(self::KEY, $now);

            return false;
        }

        State::delete('akeeba.job');
        $dropped = Orders::dropJob('Die Seite ist umgezogen, der halbfertige Auftrag vom alten Standort wurde verworfen. Bei Bedarf bitte einen neuen Auftrag stellen.');
        State::set(self::KEY, $now);

        Log::info(
            'Umzug erkannt: ' . ($known['pfad'] ?? '?') . ' → ' . $now['pfad'] . '.'
            . ($dropped !== null ? ' Halbfertiger Auftrag ' . $dropped . ' verworfen.' : '')
            . ' Neue Aufträge starten im nächsten Durchgang.'
        );

        return true;
    }

    /** @return array{pfad:string, datenbank:string} */
    private static function location(): array
    {
        $app = Factory::getApplication();

        return [
            'pfad'      => rtrim(str_replace('\\', '/', JPATH_ROOT), '/'),
            'datenbank' => substr(hash('sha256', $app->get('host') . '|' . $app->get('db') . '|' . $app->get('dbprefix')), 0, 16),
        ];
    }
}
