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
use Rfleischer\RfSeitenwart\Security\Vulnerabilities;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/** Installed extensions with known vulnerabilities and the button "Jetzt prüfen". */
final class SeitenwartvulnField extends FormField
{
    protected $type = 'Seitenwartvuln';

    protected function getInput(): string
    {
        return self::resultHtml();
    }

    protected function getLabel(): string
    {
        return '';
    }

    /** Also used by the result page behind the dashboard tiles ($page = true). */
    public static function resultHtml(bool $page = false): string
    {
        if (!class_exists(Vulnerabilities::class) || !Worker::ready()) {
            return '';
        }

        $e      = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $date   = fn($iso, $format) => $e(HTMLHelper::_('date', $iso, Text::_($format)));
        $base   = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=raw&' . Session::getFormToken() . '=1' . ($page ? '&von=ergebnis' : '') . '&action=';
        $status = Vulnerabilities::status();
        $html   = ['<div class="card card-body mb-3">'];

        if (!$status['an']) {
            return '<div class="card card-body mb-3"><p class="mb-0">' . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_INFO_OFF') . '</p></div>';
        }

        if ($status['geprueft'] === null) {
            $html[] = '<p>' . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_NONE') . '</p>';
        } elseif ($status['funde'] === []) {
            $html[] = '<div class="alert alert-success mt-0 mb-2">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_VULN_CLEAN', (int) $status['erweiterungen']) . '</div>';
        }

        foreach ($status['funde'] as $f) {
            $html[] = '<div class="alert alert-' . ($f['sicher'] ? 'danger' : 'warning') . ' mt-0 mb-2"><div class="w-100">'
                . '<strong>' . $e($f['name'] . ' ' . $f['installiert']) . '</strong> – '
                . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_VULN_FOUND', \count($f['luecken']), $e(Vulnerabilities::levelText($f['stufe'])))
                . ($f['ausgenutzt'] ? ' <span class="badge bg-danger">' . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_EXPLOITED') . '</span>' : '')
                . ($f['aktiv'] ? '' : ' <span class="badge bg-secondary">' . Text::_('JDISABLED') . '</span>')
                . '<br>' . $e($f['rat'])
                . '<details class="mt-2"><summary>' . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_DETAILS') . '</summary><ul class="small mb-0 mt-1">';

            foreach ($f['luecken'] as $v) {
                $upto   = implode(', ', array_map(fn($r) => $r[0] . ' – ' . $r[1], $v['versionen']));
                $html[] = '<li><a href="https://www.cve.org/CVERecord?id=' . $e($v['id']) . '" target="_blank" rel="noopener noreferrer">' . $e($v['id']) . '</a> ('
                    . $e(Vulnerabilities::levelText($v['stufe'])) . '): ' . $e($v['titel']) . ' · ' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_VULN_VERSIONS', $e($upto))
                    . ' · <a href="' . $e($base . 'lueckeaus&cve=' . $v['id']) . '" onclick="return confirm(\'' . $e(Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_HIDE_CONFIRM')) . '\')">'
                    . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_HIDE') . '</a></li>';
            }

            $html[] = '</ul></details></div></div>';
        }

        if ($status['fehler']) {
            $html[] = '<div class="alert alert-warning mt-0 mb-2">' . $e($status['fehler']) . '</div>';
        } elseif ($status['liste_veraltet']) {
            $html[] = '<div class="alert alert-warning mt-0 mb-2">' . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_OLD') . '</div>';
        }

        $html[] = '<div><a class="btn btn-primary btn-sm" href="' . $e($base . 'luecken') . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_BTN_VULN') . '</a>'
            . ($status['ausgeblendet'] > 0
                ? ' <a class="btn btn-secondary btn-sm" href="' . $e($base . 'lueckenalle') . '">' . Text::sprintf('PLG_SYSTEM_RF_SEITENWART_BTN_VULN_SHOW', (int) $status['ausgeblendet']) . '</a>'
                : '') . '</div>';

        if ($status['liste']) {
            $html[] = '<p class="small text-muted mt-2 mb-0">' . Text::sprintf(
                'PLG_SYSTEM_RF_SEITENWART_VULN_LIST',
                $date($status['liste']['stand'], 'DATE_FORMAT_LC5'),
                (int) $status['liste']['eintraege']
            ) . '</p>';
        }

        $html[] = '</div>';

        return implode("\n", $html);
    }
}
