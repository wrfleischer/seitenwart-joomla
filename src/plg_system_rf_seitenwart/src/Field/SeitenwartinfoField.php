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
use Rfleischer\RfSeitenwart\Channel\ArticleChannel;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\State;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/**
 * Overview at the top of the settings: the two articles, the last run and the button "Jetzt ausführen".
 */
final class SeitenwartinfoField extends FormField
{
    protected $type = 'Seitenwartinfo';

    protected function getInput(): string
    {
        if (!class_exists(Config::class)) {
            return '<div class="alert alert-danger">' . Text::_('PLG_SYSTEM_RF_SEITENWART_LIB_MISSING') . '</div>';
        }

        if (!Worker::ready()) {
            return '<div class="alert alert-danger">' . Text::_('PLG_SYSTEM_RF_SEITENWART_TABLES_MISSING') . '</div>';
        }

        $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        try {
            $ids = ArticleChannel::ids();
        } catch (\Throwable $ex) {
            return '<div class="alert alert-danger">' . $e($ex->getMessage()) . '</div>';
        }

        $edit = fn(int $id) => 'index.php?option=com_content&task=article.edit&id=' . $id;
        $run  = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&' . Session::getFormToken() . '=1&action=run';
        $html = [];

        $html[] = '<div class="card card-body mb-2">';

        try {
            if ($warn = \Rfleischer\RfSeitenwart\Cron::warning()) {
                $html[] = '<div class="alert alert-warning">' . $e($warn) . '</div>';
            }
        } catch (\Throwable) {
        }

        $html[] = '<p class="mb-1">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_INFO_SITE', '<strong>' . $e(Config::siteName()) . '</strong>') . '</p>';
        $html[] = '<ul class="mb-2">';
        $html[] = '<li>' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_INFO_STATUS', '<a href="' . $e($edit($ids[ArticleChannel::STATUS])) . '">' . $ids[ArticleChannel::STATUS] . '</a>') . '</li>';
        $html[] = '<li>' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_INFO_ORDERS', '<a href="' . $e($edit($ids[ArticleChannel::ORDERS])) . '">' . $ids[ArticleChannel::ORDERS] . '</a>') . '</li>';
        $html[] = '</ul>';
        $html[] = '<div><a class="btn btn-primary" href="' . $e($run) . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_RUN') . '</a></div>';

        $last = State::get('worker.last');

        if (\is_array($last)) {
            $html[] = '<p class="small text-muted mt-2 mb-0">' . Text::sprintf(
                'PLG_SYSTEM_RF_SEITENWART_LAST_RUN',
                $e(HTMLHelper::_('date', $last['zeit'], Text::_('DATE_FORMAT_LC5'))),
                $e($last['meldung'] ?? '')
            ) . '</p>';
        }

        $html[] = '</div>';

        return implode("\n", $html);
    }

    protected function getLabel(): string
    {
        return '';
    }
}
