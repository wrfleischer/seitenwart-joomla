<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Storage;

use Rfleischer\RfSeitenwart\Config;

\defined('_JEXEC') or die;

/** Which storage target is chosen in the settings ("keine" = backups stay on the server only). */
final class Targets
{
    public static function key(): string
    {
        $key = (string) Config::get('storage', 'keine');

        return \in_array($key, ['drive', 'webdav'], true) ? $key : 'keine';
    }

    public static function active(): ?Target
    {
        return match (self::key()) {
            'drive'  => new DriveTarget(),
            'webdav' => new WebdavTarget(),
            default  => null,
        };
    }
}
