<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Plugin\System\Seitenwart\Extension;

use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Event\SubscriberInterface;
use Rfleischer\Seitenwart\Channel\ArticleChannel;
use Rfleischer\Seitenwart\Config;
use Rfleischer\Seitenwart\Drive\GoogleDrive;
use Rfleischer\Seitenwart\Storage\WebdavTarget;
use Rfleischer\Seitenwart\Log;
use Rfleischer\Seitenwart\State;
use Rfleischer\Seitenwart\Worker;

\defined('_JEXEC') or die;

/**
 * Settings, Google sign-in and the trigger article of Seitenwart.
 */
final class Seitenwart extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAjaxSeitenwart' => 'onAjax',
            'onAfterRoute'     => 'onAfterRoute',
        ];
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

        if (!$app->isClient('site') || !class_exists(Worker::class)) {
            return;
        }

        $input = $app->getInput();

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

        try {
            switch ($action) {
                case 'connect':
                    $this->checkToken();

                    if (!GoogleDrive::isConfigured()) {
                        throw new \RuntimeException(Text::_('PLG_SYSTEM_SEITENWART_MSG_SAVE_CLIENT_FIRST'));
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
                        throw new \RuntimeException(Text::sprintf('PLG_SYSTEM_SEITENWART_MSG_GOOGLE_ERROR', $input->getString('error')));
                    }

                    if (
                        !\is_array($stored)
                        || !hash_equals((string) $stored['value'], $input->getString('state'))
                        || (int) $stored['user'] !== (int) $user->id
                        || time() - (int) $stored['time'] > 900
                    ) {
                        throw new \RuntimeException(Text::_('PLG_SYSTEM_SEITENWART_MSG_STATE_INVALID'));
                    }

                    $drive = new GoogleDrive();
                    $drive->exchangeCode($input->getString('code'));
                    $folder = $drive->ensureSiteFolder();
                    Log::info('Mit Google Drive verbunden, Ordner ' . ($folder['name'] ?? '') . '.');
                    $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_SEITENWART_MSG_CONNECTED', Config::siteName()), 'success');
                    break;

                case 'disconnect':
                    $this->checkToken();
                    (new GoogleDrive())->disconnect();
                    Log::info('Verbindung zu Google Drive getrennt.');
                    $app->enqueueMessage(Text::_('PLG_SYSTEM_SEITENWART_MSG_DISCONNECTED'), 'success');
                    break;

                case 'testwebdav':
                    $this->checkToken();
                    $app->enqueueMessage((new WebdavTarget())->test(), 'success');
                    break;

                case 'run':
                    $this->checkToken();
                    $result = Worker::run(max(5, min(120, (int) $this->params->get('run_seconds', 20))));
                    $app->enqueueMessage(
                        Text::_('PLG_SYSTEM_SEITENWART_MSG_RUN_DONE') . ' ' . $result['message'] . ($result['more'] ? ' ' . Text::_('PLG_SYSTEM_SEITENWART_MSG_RUN_MORE') : ''),
                        $result['ran'] ? 'info' : 'warning'
                    );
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
                ->where($db->quoteName('element') . ' = ' . $db->quote('seitenwart'))
        )->loadResult();
    }
}
