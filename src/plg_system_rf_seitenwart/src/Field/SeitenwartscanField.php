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
use Rfleischer\RfSeitenwart\Cron;
use Rfleischer\RfSeitenwart\Security\Scanner;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/** Result of the last security scan, open findings and the buttons "Jetzt scannen" / "Alle übernehmen". */
final class SeitenwartscanField extends FormField
{
    protected $type = 'Seitenwartscan';

    protected function getInput(): string
    {
        return self::resultHtml();
    }

    /** Also used by the result page behind the dashboard tile ($page = true). */
    public static function resultHtml(bool $page = false): string
    {
        if (!class_exists(Scanner::class) || !Worker::ready()) {
            return '';
        }

        $e      = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $token  = Session::getFormToken();
        $base   = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&' . $token . '=1' . ($page ? '&von=ergebnis' : '') . '&action=';
        $status = Scanner::status();
        $last   = $status['letzter_scan'];
        $date   = fn($iso) => $e(HTMLHelper::_('date', $iso, Text::_('DATE_FORMAT_LC5')));
        $html   = [];

        $html[] = '<div class="card card-body">';

        if (!$status['an']) {
            $html[] = '<p class="mb-0">' . Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_INFO_OFF') . '</p></div>';

            return implode("\n", $html);
        }

        if ($status['laeuft']) {
            $html[] = '<p>' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_RUNNING', $date($status['laeuft']['seit']), (int) $status['laeuft']['dateien']) . '</p>';
        }

        if (\is_array($last)) {
            $html[] = '<p class="mb-1">' . Text::sprintf(
                'PLG_SYSTEM_RF_SEITENWART_SCAN_LAST',
                $date($last['ende']),
                $e($last['art']),
                (int) $last['dateien'],
                (int) $last['neu'],
                (int) $last['geaendert'],
                (int) $last['geloescht'],
                (int) $last['warnzeichen'],
                (int) $last['datenbank']
            ) . '</p>';

            if (!empty($last['uebernommen'])) {
                $html[] = '<p class="small text-muted mb-1">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_TAKEN', (int) $last['uebernommen']['anzahl'], $e($last['uebernommen']['grund'])) . '</p>';
            }
        } elseif (!$status['laeuft']) {
            $html[] = '<p>' . Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_NONE') . '</p>';
        }

        if ($status['offen_anzahl'] > 0) {
            $html[] = '<div class="alert alert-warning mt-2 mb-2">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_OPEN', (int) $status['offen_anzahl']) . '</div>';
            $html[] = '<table class="table table-sm small"><thead><tr><th>' . Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_COL_TYPE') . '</th><th>' . Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_COL_WHAT') . '</th></tr></thead><tbody>';

            foreach ($status['offen'] as $f) {
                $html[] = '<tr><td>' . $e($f['art']) . '</td><td><code>' . $e($f['pfad'] ?? $f['ziel'] ?? '') . '</code>'
                    . (isset($f['grund']) ? '<br>' . $e($f['grund']) : '') . '</td></tr>';
            }

            $html[] = '</tbody></table>';

            if ($status['offen_anzahl'] > \count($status['offen'])) {
                $html[] = '<p class="small">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_MORE', $status['offen_anzahl'] - \count($status['offen'])) . '</p>';
            }
        } elseif (\is_array($last) && !$status['ueberfaellig']) {
            $html[] = '<div class="alert alert-success mt-2 mb-2">' . Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_CLEAN') . '</div>';
        }

        if ($status['ueberfaellig']) {
            $why    = Cron::warning();
            $html[] = '<div class="alert alert-warning mt-2 mb-2">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_OVERDUE', $date($status['naechster']))
                . ($why ? '<br>' . $e($why) : '') . '</div>';
        }

        $html[] = '<div><a class="btn btn-primary btn-sm" href="' . $e($base . 'scan') . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_SCAN') . '</a> ';

        if ($status['offen_anzahl'] > 0) {
            $html[] = '<a class="btn btn-secondary btn-sm" href="' . $e($base . 'accept') . '" onclick="return confirm(\'' . $e(Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_ACCEPT_CONFIRM')) . '\')">'
                . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_ACCEPT') . '</a>';
        }

        $html[] = '</div>';

        if ($status['naechster']) {
            $html[] = '<p class="small text-muted mt-2 mb-0">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_NEXT', $date($status['naechster'])) . '</p>';
        }

        $html[] = '</div>';

        return implode("\n", $html);
    }

    protected function getLabel(): string
    {
        return '';
    }
}
