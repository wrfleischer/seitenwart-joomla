<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Plugin\System\RfSeitenwart\Extension;

use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Event\SubscriberInterface;
use Rfleischer\Plugin\System\RfSeitenwart\Field\SeitenwartscanField;
use Rfleischer\Plugin\System\RfSeitenwart\Field\SeitenwartvulnField;
use Rfleischer\RfSeitenwart\Channel\ArticleChannel;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Cron;
use Rfleischer\RfSeitenwart\Security\Scanner;
use Rfleischer\RfSeitenwart\Security\Vulnerabilities;
use Rfleischer\RfSeitenwart\Drive\GoogleDrive;
use Rfleischer\RfSeitenwart\Storage\WebdavTarget;
use Rfleischer\RfSeitenwart\Log;
use Rfleischer\RfSeitenwart\State;
use Rfleischer\RfSeitenwart\Taskplan;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/**
 * Settings, Google sign-in and the trigger article of Seitenwart.
 */
final class Seitenwart extends CMSPlugin implements SubscriberInterface
{
    /** Result of the security scan; opening it does not lock the plugin. */
    private const RESULT_PAGE = 'index.php?option=com_ajax&group=system&plugin=rf_seitenwart&format=html&action=ergebnis';

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAjaxRf_seitenwart'          => 'onAjax',
            'onAfterRoute'              => 'onAfterRoute',
            'onGetIcons'                => 'onGetIcons',
            'onExtensionAfterInstall'   => 'onExtensionChange',
            'onExtensionAfterUpdate'    => 'onExtensionChange',
            'onExtensionAfterUninstall' => 'onExtensionChange',
        ];
    }

    /* ------------------------------------------------------------------ installs (security scan) */

    /** Installs, updates and removals through Joomla are taken over by the next security scan (and listed). */
    public function onExtensionChange($event): void
    {
        try {
            if (!class_exists(Scanner::class) || !Worker::ready()) {
                return;
            }

            $eid = 0;

            if (\is_object($event) && method_exists($event, 'getArgument')) {
                $eid = (int) ($event->getArgument('eid') ?? $event->getArgument(1) ?? 0);
            }

            $name = '';

            if ($eid > 0) {
                $db   = State::db();
                $name = (string) $db->setQuery(
                    $db->createQuery()->select('name')->from('#__extensions')->where('extension_id = ' . $eid)
                )->loadResult();
            }

            $type = \is_object($event) && method_exists($event, 'getName') ? $event->getName() : '';
            $verb = str_contains($type, 'Uninstall') ? 'entfernt' : (str_contains($type, 'Update') ? 'aktualisiert' : 'installiert');

            Scanner::noteInstall(($name ?: 'Erweiterung' . ($eid ? ' #' . $eid : '')) . ' ' . $verb);
        } catch (\Throwable $e) {
            try {
                Log::warning('Installation konnte für den Sicherheits-Scan nicht vermerkt werden: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    /* ------------------------------------------------------------------ trigger article */

    /**
     * When the orders article (or the optional extra trigger article) is requested in the front end,
     * Seitenwart runs once – also when the article is unpublished or the site is offline, because
     * this check happens before Joomla answers with 404 or the offline page.
     */
    public function onAfterRoute(): void
    {
        $app = $this->getApplication();

        if ($app->isClient('administrator')) {
            $this->ensureTask();
            $this->scanWarning();

            return;
        }

        if (!$app->isClient('site') || !class_exists(Worker::class)) {
            return;
        }

        $input = $app->getInput();

        // Cron address of Seitenwart: index.php?seitenwart=cron&key=… (works in maintenance mode too).
        if ($input->getCmd('seitenwart') === 'cron') {
            $this->cronCall($input->getString('key'));

            return;
        }

        $this->ensureTask();

        // First front-end request after installing: create the two articles, so that the orders
        // article exists (and can trigger runs) without anybody opening the settings.
        try {
            if (Worker::ready() && !State::get('article.' . ArticleChannel::ORDERS)) {
                ArticleChannel::ids();
            }
        } catch (\Throwable $e) {
            try {
                Log::error('Beiträge anlegen: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }

        if ($input->getCmd('option') !== 'com_content' || $input->getCmd('view') !== 'article' || $input->getInt('id') <= 0) {
            return;
        }

        try {
            if (!Worker::ready()) {
                return;
            }

            $triggers = array_filter([
                (int) State::get('article.' . ArticleChannel::ORDERS, 0),
                (int) $this->params->get('trigger_article_id', 0),
            ]);

            if (!\in_array($input->getInt('id'), $triggers, true)) {
                return;
            }

            $interval = max(10, (int) $this->params->get('trigger_interval', 30));
            $last     = (int) State::get('trigger.last', 0);

            if (time() - $last < $interval) {
                return;
            }

            State::set('trigger.last', time());
            Worker::run(max(5, min(120, (int) $this->params->get('run_seconds', 20))));
        } catch (\Throwable $e) {
            try {
                Log::error('Auslöser: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    /** Once per version: make sure that the scheduled task exists, otherwise visitors start nothing. */
    private function ensureTask(): void
    {
        try {
            if (class_exists(Taskplan::class) && Worker::ready()) {
                Taskplan::ensureOnce();
            }
        } catch (\Throwable $e) {
            try {
                Log::error('Geplante Aufgabe prüfen: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    private function cronCall(string $key): void
    {
        $app = $this->getApplication();

        try {
            if (!Worker::ready() || !Cron::checkKey($key)) {
                $app->setHeader('Status', '403', true);
                echo 'Seitenwart: Kein Zugriff';
                $app->close();
            }

            $last = (int) State::get('cron.last', 0);

            if (time() - $last < Cron::MIN_INTERVAL) {
                echo 'Seitenwart: zu früh, letzter Aufruf vor ' . (time() - $last) . ' s';
                $app->close();
            }

            State::set('cron.last', time());
            $result = Worker::run(max(20, min(50, (int) $this->params->get('run_seconds', 20) * 2)));
            echo 'Seitenwart: ' . ($result['ran'] ? 'ok' : 'nicht gelaufen') . ($result['more'] ? ', geht beim nächsten Aufruf weiter' : '');
        } catch (\Throwable $e) {
            try {
                Log::error('Cron-Aufruf: ' . $e->getMessage());
            } catch (\Throwable) {
            }

            echo 'Seitenwart: Fehler';
        }

        $app->close();
    }

    /** Red notice in the backend for super users while security findings are open. */
    private function scanWarning(): void
    {
        try {
            $app   = $this->getApplication();
            $input = $app->getInput();

            if (!\in_array($input->getCmd('option', 'com_cpanel'), ['com_cpanel', 'com_plugins'], true) || !\in_array($input->getCmd('format', 'html'), ['', 'html'], true)) {
                return;
            }

            $user = $app->getIdentity();

            if (!$user || $user->guest || !$user->authorise('core.admin') || !class_exists(Scanner::class) || !Worker::ready()) {
                return;
            }

            $this->vulnerabilityWarning();

            if (!Scanner::enabled()) {
                return;
            }

            $open = State::get('scan.offen', []);

            if (!$open) {
                return;
            }

            $link = self::RESULT_PAGE;
            $app->enqueueMessage(
                Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_ALERT', \count($open), '<a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '">', '</a>'),
                'warning'
            );
        } catch (\Throwable) {
        }
    }

    private function vulnerabilityWarning(): void
    {
        if (!class_exists(Vulnerabilities::class) || !Vulnerabilities::enabled()) {
            return;
        }

        $names = array_map(
            fn($f) => $f['name'] . ' ' . $f['installiert'],
            array_filter(Vulnerabilities::status()['funde'], fn($f) => $f['sicher'])
        );

        if ($names) {
            $this->getApplication()->enqueueMessage(
                Text::sprintf(
                    'PLG_SYSTEM_RF_SEITENWART_VULN_ALERT',
                    htmlspecialchars(implode(', ', $names), ENT_QUOTES, 'UTF-8'),
                    '<a href="' . htmlspecialchars(self::RESULT_PAGE, ENT_QUOTES, 'UTF-8') . '">',
                    '</a>'
                ),
                'error'
            );
        }
    }

    /** Second tile: known vulnerabilities. Red = confirmed, yellow = to be checked or list outdated. */
    private function vulnerabilityTile(): array
    {
        $status = Vulnerabilities::status();

        if (!$status['an']) {
            [$class, $text] = ['', Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_TILE_OFF')];
        } elseif ($status['anzahl'] > 0) {
            [$class, $text] = ['danger', Text::sprintf('PLG_SYSTEM_RF_SEITENWART_VULN_TILE_FOUND', $status['anzahl'])];
        } elseif ($status['geprueft'] === null) {
            [$class, $text] = ['warning', Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_TILE_NONE')];
        } elseif ($status['unsicher'] > 0) {
            [$class, $text] = ['warning', Text::sprintf('PLG_SYSTEM_RF_SEITENWART_VULN_TILE_UNSURE', $status['unsicher'])];
        } elseif ($status['liste_veraltet']) {
            [$class, $text] = ['warning', Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_TILE_OLD')];
        } else {
            [$class, $text] = ['success', Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_TILE_CLEAN')];
        }

        return [
            'link'  => self::RESULT_PAGE,
            'image' => 'icon-puzzle-piece',
            'text'  => $text,
            'id'    => 'plg_system_rf_seitenwart_vuln',
            'class' => $class,
            'group' => 'MOD_QUICKICON_SYSTEM',
        ];
    }

    /** Tile in the dashboard panel "System": green = clean, yellow = overdue or never run, red = open findings. */
    public function onGetIcons($event): void
    {
        try {
            $user = $this->getApplication()->getIdentity();

            if (
                !method_exists($event, 'getContext') || $event->getContext() !== 'system_quickicon'
                || !$user || !$user->authorise('core.admin') || !class_exists(Scanner::class) || !Worker::ready()
            ) {
                return;
            }

            $status = Scanner::status();
            $last   = $status['letzter_scan'];
            $date   = \is_array($last) ? HTMLHelper::_('date', $last['ende'], Text::_('PLG_SYSTEM_RF_SEITENWART_TILE_DATE')) : '';

            if (!$status['an']) {
                [$class, $text] = ['', Text::_('PLG_SYSTEM_RF_SEITENWART_TILE_OFF')];
            } elseif ($status['offen_anzahl'] > 0) {
                [$class, $text] = ['danger', Text::sprintf('PLG_SYSTEM_RF_SEITENWART_TILE_OPEN', $status['offen_anzahl'])];
            } elseif ($last === null) {
                [$class, $text] = ['warning', Text::_('PLG_SYSTEM_RF_SEITENWART_TILE_NONE')];
            } elseif ($status['ueberfaellig']) {
                [$class, $text] = ['warning', Text::sprintf('PLG_SYSTEM_RF_SEITENWART_TILE_OVERDUE', $date)];
            } else {
                [$class, $text] = ['success', Text::sprintf('PLG_SYSTEM_RF_SEITENWART_TILE_CLEAN', $date)];
            }

            $result   = $event->getArgument('result', []);
            $tiles    = class_exists(Vulnerabilities::class) ? [$this->vulnerabilityTile()] : [];
            $result[] = [[
                'link'  => self::RESULT_PAGE,
                'image' => 'icon-shield-alt',
                'text'  => $text,
                'id'    => 'plg_system_rf_seitenwart_scan',
                'class' => $class,
                'group' => 'MOD_QUICKICON_SYSTEM',
            ], ...$tiles];
            $event->setArgument('result', $result);
        } catch (\Throwable) {
            // The dashboard must never break because of a tile.
        }
    }

    /* ------------------------------------------------------------------ backend actions */

    public function onAjax(AjaxEvent $event): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('administrator')) {
            return;
        }

        $user   = $app->getIdentity();
        $action = $app->getInput()->getCmd('action');
        $back   = Route::_('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $this->extensionId(), false);

        if (!$user || $user->guest || !$user->authorise('core.admin')) {
            $app->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            $app->redirect($back);
        }

        // Buttons on the result page lead back there. Unlike the settings it does not lock the plugin.
        if ($app->getInput()->getCmd('von') === 'ergebnis') {
            $back = self::RESULT_PAGE;
        }

        try {
            switch ($action) {
                case 'ergebnis':
                    ToolbarHelper::title(Text::_('PLG_SYSTEM_RF_SEITENWART_RESULT_TITLE'), 'shield-alt');
                    $settings = 'index.php?option=com_plugins&amp;task=plugin.edit&amp;extension_id=' . $this->extensionId();
                    $event->setArgument('result', [
                        '<h2 class="h4">' . Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_HEADING') . '</h2>' . SeitenwartvulnField::resultHtml(true)
                        . '<h2 class="h4 mt-4">' . Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_ENABLED_LABEL') . '</h2>' . SeitenwartscanField::resultHtml(true)
                        . '<p class="mt-3"><a class="btn btn-secondary btn-sm" href="' . $settings . '">' . Text::_('PLG_SYSTEM_RF_SEITENWART_RESULT_SETTINGS') . '</a></p>',
                    ]);

                    return;

                case 'connect':
                    $this->checkToken();

                    if (!GoogleDrive::isConfigured()) {
                        throw new \RuntimeException(Text::_('PLG_SYSTEM_RF_SEITENWART_MSG_SAVE_CLIENT_FIRST'));
                    }

                    $state = bin2hex(random_bytes(16));
                    State::set('oauth.state', ['value' => $state, 'user' => (int) $user->id, 'time' => time()]);
                    $app->redirect((new GoogleDrive())->authUrl($state));
                    break;

                case 'callback':
                    $stored = State::get('oauth.state');
                    State::delete('oauth.state');
                    $input = $app->getInput();

                    if ($input->getString('error')) {
                        throw new \RuntimeException(Text::sprintf('PLG_SYSTEM_RF_SEITENWART_MSG_GOOGLE_ERROR', $input->getString('error')));
                    }

                    if (
                        !\is_array($stored)
                        || !hash_equals((string) $stored['value'], $input->getString('state'))
                        || (int) $stored['user'] !== (int) $user->id
                        || time() - (int) $stored['time'] > 900
                    ) {
                        throw new \RuntimeException(Text::_('PLG_SYSTEM_RF_SEITENWART_MSG_STATE_INVALID'));
                    }

                    $drive = new GoogleDrive();
                    $drive->exchangeCode($input->getString('code'));
                    $folder = $drive->ensureSiteFolder();
                    Log::info('Mit Google Drive verbunden, Ordner ' . ($folder['name'] ?? '') . '.');
                    $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_RF_SEITENWART_MSG_CONNECTED', Config::siteName()), 'success');
                    break;

                case 'disconnect':
                    $this->checkToken();
                    (new GoogleDrive())->disconnect();
                    Log::info('Verbindung zu Google Drive getrennt.');
                    $app->enqueueMessage(Text::_('PLG_SYSTEM_RF_SEITENWART_MSG_DISCONNECTED'), 'success');
                    break;

                case 'testwebdav':
                    $this->checkToken();
                    $app->enqueueMessage((new WebdavTarget())->test(), 'success');
                    break;

                case 'run':
                    $this->checkToken();
                    $result = Worker::run(max(5, min(120, (int) $this->params->get('run_seconds', 20))));
                    $app->enqueueMessage(
                        Text::_('PLG_SYSTEM_RF_SEITENWART_MSG_RUN_DONE') . ' ' . $result['message'] . ($result['more'] ? ' ' . Text::_('PLG_SYSTEM_RF_SEITENWART_MSG_RUN_MORE') : ''),
                        $result['ran'] ? 'info' : 'warning'
                    );
                    break;

                case 'scan':
                    $this->checkToken();

                    if (!Scanner::enabled()) {
                        throw new \RuntimeException(Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_OFF'));
                    }

                    Scanner::request();
                    $result = Worker::run(max(5, min(120, (int) $this->params->get('run_seconds', 20))));
                    $app->enqueueMessage(Text::_('PLG_SYSTEM_RF_SEITENWART_SCAN_STARTED') . ' ' . $result['message'], 'info');
                    break;

                case 'accept':
                    $this->checkToken();
                    $n = Scanner::accept();
                    $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_RF_SEITENWART_SCAN_ACCEPTED', $n), 'success');
                    break;

                case 'luecken':
                    $this->checkToken();
                    Vulnerabilities::request();
                    Vulnerabilities::tick();
                    $error = Vulnerabilities::status()['fehler'];
                    $app->enqueueMessage($error ?: Text::_('PLG_SYSTEM_RF_SEITENWART_VULN_CHECKED'), $error ? 'error' : 'success');
                    break;

                case 'lueckeaus':
                    $this->checkToken();
                    $n = Vulnerabilities::hide([$app->getInput()->getCmd('cve')]);
                    $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_RF_SEITENWART_VULN_HIDDEN_DONE', $n), $n ? 'success' : 'warning');
                    break;

                case 'lueckenalle':
                    $this->checkToken();
                    Vulnerabilities::showAll();
                    break;

                case 'verteiler':
                    $this->checkToken();
                    $script = Cron::distributorScript([Cron::url()]);
                    $app->setHeader('Content-Type', 'application/octet-stream', true);
                    $app->setHeader('Content-Disposition', 'attachment; filename="seitenwart-verteiler.php"', true);
                    $app->sendHeaders();
                    echo $script;
                    $app->close();
                    break;

                default:
                    return;
            }
        } catch (\Throwable $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
        }

        $app->redirect($back);
    }

    private function checkToken(): void
    {
        if (!Session::checkToken('get')) {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'));
        }
    }

    private function extensionId(): int
    {
        $db = State::db();

        return (int) $db->setQuery(
            $db->createQuery()
                ->select('extension_id')
                ->from('#__extensions')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('rf_seitenwart'))
        )->loadResult();
    }
}
