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
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Cron;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/** Cron address of this site, examples for common hosts and the distributor script for several sites. */
final class SeitenwartcronField extends FormField
{
    protected $type = 'Seitenwartcron';

    protected function getInput(): string
    {
        if (!class_exists(Cron::class) || !Worker::ready()) {
            return '';
        }

        $e    = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $url  = Cron::url();
        $last = Cron::lastCall();
        $id   = 'sw-cron-' . substr(md5($url), 0, 6);
        $dl   = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&' . Session::getFormToken() . '=1&action=verteiler';
        $web  = Cron::joomlaWebcron();
        $html = [];

        $html[] = '<div class="card card-body">';
        $html[] = '<p class="mb-1"><strong>' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_URL') . '</strong></p>';
        $html[] = '<div class="input-group mb-1"><input type="text" class="form-control" readonly id="' . $id . '" value="' . $e($url) . '" onclick="this.select()">'
            . '<button type="button" class="btn btn-secondary" onclick="navigator.clipboard.writeText(document.getElementById(\'' . $id . '\').value)">' . Text::_('PLG_SYSTEM_RF_SEITENWART_COPY') . '</button></div>';
        $html[] = '<p class="small text-muted">' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_URL_DESC') . '</p>';
        $html[] = '<p class="mb-1">' . ($last
            ? Text::sprintf('PLG_SYSTEM_RF_SEITENWART_CRON_LAST', $e(gmdate('d.m.Y H:i', $last)))
            : '<span class="text-warning">' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_NEVER') . '</span>') . '</p>';

        $html[] = '<p class="mb-1 mt-2"><strong>' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_EXAMPLES') . '</strong></p><ul class="small">';
        $html[] = '<li>' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_EX_KAS') . '</li>';
        $html[] = '<li>' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_EX_SHELL') . '<br><code>*/15 * * * * curl -s "' . $e($url) . '" &gt;/dev/null</code></li>';
        $html[] = '<li>' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_EX_SERVICE') . '</li>';
        $html[] = '</ul>';

        $html[] = '<details class="mt-2"><summary><strong>' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_MULTI') . '</strong></summary>';
        $html[] = '<p class="small mt-2">' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_MULTI_DESC') . '</p>';
        $html[] = '<a class="btn btn-secondary btn-sm" href="' . $e($dl) . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_DOWNLOAD') . '</a>';
        $html[] = '</details>';

        $html[] = '<p class="small text-muted mt-2 mb-0">' . ($web
            ? Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_JOOMLA_ON')
            : Text::_('PLG_SYSTEM_RF_SEITENWART_CRON_JOOMLA_OFF')) . '</p>';
        $html[] = '</div>';

        return implode("\n", $html);
    }
}
