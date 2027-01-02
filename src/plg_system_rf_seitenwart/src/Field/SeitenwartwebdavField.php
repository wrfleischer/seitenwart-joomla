<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Plugin\System\RfSeitenwart\Field;

use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;

\defined('_JEXEC') or die;

/** Button "Verbindung testen" for Nextcloud/WebDAV (uses the saved settings). */
final class SeitenwartwebdavField extends FormField
{
    protected $type = 'Seitenwartwebdav';

    protected function getInput(): string
    {
        $url = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&' . Session::getFormToken() . '=1&action=testwebdav';

        return '<a class="btn btn-secondary" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_TEST_WEBDAV') . '</a>'
            . '<div class="small text-muted mt-1">' . Text::_('PLG_SYSTEM_RF_SEITENWART_TEST_WEBDAV_DESC') . '</div>';
    }
}
