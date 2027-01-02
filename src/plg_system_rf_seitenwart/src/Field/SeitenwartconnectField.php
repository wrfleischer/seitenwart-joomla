<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Plugin\System\RfSeitenwart\Field;

use Joomla\CMS\Form\FormField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Drive\GoogleDrive;
use Rfleischer\RfSeitenwart\State;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/**
 * Google Drive: redirect URI, connection status and the buttons Verbinden / Trennen.
 */
final class SeitenwartconnectField extends FormField
{
    protected $type = 'Seitenwartconnect';

    protected function getInput(): string
    {
        if (!class_exists(Config::class)) {
            return '<div class="alert alert-danger">' . Text::_('PLG_SYSTEM_RF_SEITENWART_LIB_MISSING') . '</div>';
        }

        $e      = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $base   = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&' . Session::getFormToken() . '=1&action=';
        $html   = [];

        $html[] = '<div class="card card-body mb-2">';
        $html[] = '<p class="mb-1"><strong>' . Text::_('PLG_SYSTEM_RF_SEITENWART_REDIRECT_URI') . '</strong></p>';
        $html[] = '<input type="text" class="form-control mb-1" readonly onclick="this.select()" value="' . $e(Config::redirectUri()) . '">';
        $html[] = '<p class="small text-muted">' . Text::_('PLG_SYSTEM_RF_SEITENWART_REDIRECT_URI_DESC') . '</p>';

        if (!Worker::ready()) {
            $html[] = '<div class="alert alert-danger">' . Text::_('PLG_SYSTEM_RF_SEITENWART_TABLES_MISSING') . '</div></div>';

            return implode("\n", $html);
        }


        if (GoogleDrive::isConnected()) {
            $tokens = State::get('drive.tokens', []);
            $site   = State::get('drive.site');
            $link   = \is_array($site) && !empty($site['id']) ? 'https://drive.google.com/drive/folders/' . rawurlencode($site['id']) : '';

            $html[] = '<div class="alert alert-success mb-2">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_STATUS_CONNECTED', $e(HTMLHelper::_('date', $tokens['connected'] ?? 'now', Text::_('DATE_FORMAT_LC5'))))
                . ($link ? ' <a href="' . $e($link) . '" target="_blank" rel="noopener">' . Text::_('PLG_SYSTEM_RF_SEITENWART_OPEN_FOLDER') . '</a>' : '') . '</div>';
            $html[] = '<div class="d-flex gap-2 flex-wrap">';
            $html[] = '<a class="btn btn-outline-danger" href="' . $e($base . 'disconnect') . '" onclick="return confirm(\'' . $e(Text::_('PLG_SYSTEM_RF_SEITENWART_CONFIRM_DISCONNECT')) . '\')">' . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_DISCONNECT') . '</a>';
            $html[] = '</div>';

        } elseif (GoogleDrive::isConfigured()) {
            $html[] = '<div class="alert alert-warning mb-2">' . Text::_('PLG_SYSTEM_RF_SEITENWART_STATUS_NOT_CONNECTED') . '</div>';
            $html[] = '<a class="btn btn-success" href="' . $e($base . 'connect') . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_CONNECT') . '</a>';
        } else {
            $html[] = '<div class="alert alert-info mb-0">' . Text::_('PLG_SYSTEM_RF_SEITENWART_STATUS_NEED_CLIENT') . '</div>';
        }

        $html[] = '</div>';

        return implode("\n", $html);
    }

    protected function getLabel(): string
    {
        return '';
    }
}
