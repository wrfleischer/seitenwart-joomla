<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Plugin\Task\RfSeitenwart\Extension;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status as TaskStatus;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;
use Rfleischer\RfSeitenwart\Worker;

\defined('_JEXEC') or die;

/**
 * Scheduler routines of Seitenwart.
 */
final class Seitenwart extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'rf_seitenwart.wartung' => [
            'langConstPrefix' => 'PLG_TASK_RF_SEITENWART_WARTUNG',
            'form'            => 'wartung',
            'method'          => 'maintenance',
        ],
        'rf_seitenwart.backup' => [
            'langConstPrefix' => 'PLG_TASK_RF_SEITENWART_BACKUP',
            'form'            => 'backup',
            'method'          => 'backup',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    protected function maintenance(ExecuteTaskEvent $event): int
    {
        if (!class_exists(Worker::class)) {
            $this->logTask('Seitenwart-Bibliothek fehlt.', 'error');

            return TaskStatus::KNOCKOUT;
        }

        $seconds = (int) ($event->getArgument('params')->seconds ?? 25);
        $result  = Worker::run(max(5, min(120, $seconds)));
        $this->logTask($result['message'] ?: 'Nichts zu tun.');

        return $result['more'] ? TaskStatus::WILL_RESUME : TaskStatus::OK;
    }

    protected function backup(ExecuteTaskEvent $event): int
    {
        if (!class_exists(Worker::class)) {
            $this->logTask('Seitenwart-Bibliothek fehlt.', 'error');

            return TaskStatus::KNOCKOUT;
        }

        $seconds = (int) ($event->getArgument('params')->seconds ?? 25);
        $result  = Worker::backup(max(5, min(120, $seconds)));
        $this->logTask($result['message']);

        if ($result['more']) {
            return TaskStatus::WILL_RESUME;
        }

        return ($result['ok'] ?? true) ? TaskStatus::OK : TaskStatus::KNOCKOUT;
    }
}
