<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;

\defined('_JEXEC') or die;

/**
 * The scheduled task "Seitenwart: Wartung". Without it nothing starts Seitenwart when visitors come,
 * so Seitenwart creates it once. A task that was switched off or deleted on purpose is only reported.
 */
final class Taskplan
{
    public const TYPE    = 'rf_seitenwart.wartung';
    public const MINUTES = 15;

    /** Cheap check for page requests: does the work only once per Seitenwart version. */
    public static function ensureOnce(): void
    {
        if (State::get('task.geprueft') === Config::VERSION) {
            return;
        }

        self::ensure();
    }

    /** Creates the task when there is none and Seitenwart has never created one. */
    public static function ensure(): void
    {
        if (Cron::mode() !== 'besucher' || !self::schedulerAvailable()) {
            return;
        }

        if (self::find() !== null || State::get('task.angelegt')) {
            self::checked();

            return;
        }

        if (!State::lock('taskplan', 60)) {
            return;
        }

        try {
            // Another request may have been faster.
            if (self::find() === null) {
                self::create();
            }

            self::checked();
        } catch (\Throwable $e) {
            // Try again in the next run, but do not write the same error every few minutes.
            if (State::get('task.fehler') !== $e->getMessage()) {
                State::set('task.fehler', $e->getMessage());
                Log::error('Geplante Aufgabe „Seitenwart: Wartung“ konnte nicht angelegt werden: ' . $e->getMessage());
            }
        } finally {
            State::unlock('taskplan');
        }
    }

    /** @return array{id:int, state:int}|null  the task (an active one first), also when it is off or in the trash */
    public static function find(): ?array
    {
        $db  = State::db();
        $row = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['id', 'state']))
                ->from($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('type') . ' = ' . $db->quote(self::TYPE))
                ->order($db->quoteName('state') . ' DESC'),
            0,
            1
        )->loadAssoc();

        return $row ? ['id' => (int) $row['id'], 'state' => (int) $row['state']] : null;
    }

    /** Why visitors cannot start Seitenwart, or null when everything is fine. */
    public static function problem(): ?string
    {
        if (!self::schedulerAvailable()) {
            return 'Der Joomla-Aufgabenplaner ist nicht verfügbar. Bitte einen Cronjob oder Cron-Dienst einrichten.';
        }

        $task = self::find();

        if ($task === null) {
            return 'Die geplante Aufgabe „Seitenwart: Wartung“ fehlt. Bitte unter System → Geplante Aufgaben anlegen (alle ' . self::MINUTES . ' Minuten).';
        }

        if ($task['state'] !== 1) {
            return 'Die geplante Aufgabe „Seitenwart: Wartung“ ist ausgeschaltet oder im Papierkorb. Bitte unter System → Geplante Aufgaben einschalten.';
        }

        if (!PluginHelper::isEnabled('task', 'rf_seitenwart')) {
            return 'Das Plugin „Aufgabe - RF Seitenwart“ ist ausgeschaltet. Bitte unter System → Plugins einschalten.';
        }

        if (
            !PluginHelper::isEnabled('system', 'schedulerunner')
            || !ComponentHelper::getParams('com_scheduler')->get('lazy_scheduler.enabled', true)
        ) {
            return 'Joomla startet geplante Aufgaben nicht über Besucher (Lazy Scheduler ist aus). Bitte unter Geplante Aufgaben → Optionen einschalten oder einen Cronjob einrichten.';
        }

        return null;
    }

    private static function create(): void
    {
        $now   = Factory::getDate('now', 'UTC');
        $model = Factory::getApplication()->bootComponent('com_scheduler')->getMVCFactory()
            ->createModel('Task', 'Administrator', ['ignore_request' => true]);

        $saved = $model->save([
            'id'              => 0,
            'title'           => 'Seitenwart: Wartung',
            'type'            => self::TYPE,
            'state'           => 1,
            'priority'        => 0,
            'cli_exclusive'   => 0,
            'note'            => 'Von Seitenwart automatisch angelegt.',
            'execution_rules' => [
                'rule-type'        => 'interval-minutes',
                'interval-minutes' => (string) self::MINUTES,
                'exec-day'         => $now->format('d'),
                'exec-time'        => $now->format('H:i'),
            ],
            'params'          => [
                'seconds'        => 25,
                'individual_log' => false,
                'log_file'       => '',
                'notifications'  => ['success_mail' => '0', 'failure_mail' => '1', 'fatal_failure_mail' => '1', 'orphan_mail' => '1'],
            ],
        ]);

        $task = self::find();

        if (!$saved || $task === null) {
            throw new \RuntimeException((method_exists($model, 'getError') ? (string) $model->getError() : '') ?: 'Speichern fehlgeschlagen.');
        }

        State::set('task.angelegt', ['id' => $task['id'], 'zeit' => gmdate('c')]);

        // The security scan must not report Seitenwart's own task as a new one.
        $known = State::get('scan.db_stand');

        if (\is_array($known)) {
            $known['aufgaben'][$task['id']] = 'Seitenwart: Wartung';
            State::set('scan.db_stand', $known);
        }

        Log::info('Geplante Aufgabe „Seitenwart: Wartung“ angelegt (#' . $task['id'] . ', alle ' . self::MINUTES . ' Minuten).');
    }

    private static function checked(): void
    {
        State::delete('task.fehler');
        State::set('task.geprueft', Config::VERSION);
    }

    private static function schedulerAvailable(): bool
    {
        $db = State::db();

        return ComponentHelper::isEnabled('com_scheduler') && \in_array($db->getPrefix() . 'scheduler_tasks', $db->getTableList(), true);
    }
}
