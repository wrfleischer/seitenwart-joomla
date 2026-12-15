<?php

/**
 * @package     Seitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\Seitenwart;

use Rfleischer\Seitenwart\Akeeba\AkeebaBridge;
use Rfleischer\Seitenwart\Backup\Uploader;
use Rfleischer\Seitenwart\Drive\GoogleDrive;
use Rfleischer\Seitenwart\Maintenance\Orders;
use Rfleischer\Seitenwart\Maintenance\StatusBuilder;
use Rfleischer\Seitenwart\Maintenance\UpdateService;

\defined('_JEXEC') or die;

/**
 * One run of Seitenwart: orders → backup upload → status file. Called by the scheduler task,
 * the trigger article and the "Jetzt ausführen" button.
 */
final class Worker
{
    /**
     * @param   int   $seconds  Time budget for this run.
     *
     * @return array{ran:bool, more:bool, message:string}  more = there is work left for the next run
     */
    public static function run(int $seconds = 20): array
    {
        if (!self::ready()) {
            return ['ran' => false, 'more' => false, 'message' => 'Seitenwart ist noch nicht eingerichtet (Tabellen fehlen).'];
        }

        if (!State::lock('worker', max(120, $seconds * 4))) {
            return ['ran' => false, 'more' => true, 'message' => 'Seitenwart läuft gerade schon.'];
        }

        @set_time_limit(max(60, $seconds + 40));
        @ignore_user_abort(true);

        $start    = microtime(true);
        $deadline = $start + max(5, $seconds);
        $messages = [];

        try {
            UpdateService::check(false);

            if (GoogleDrive::isConnected()) {
                $drive = new GoogleDrive();

                if (State::get('upload.since') === null) {
                    State::set('upload.since', gmdate('Y-m-d H:i:s'));
                }

                try {
                    (new Orders($drive))->run($deadline);
                } catch (\Throwable $e) {
                    Log::error('Aufträge: ' . $e->getMessage());
                    $messages[] = 'Aufträge: ' . $e->getMessage();
                }

                if (Config::bool('upload_enabled', true) && !AkeebaBridge::backupRunning()) {
                    try {
                        $result     = (new Uploader())->run($deadline);
                        $messages[] = $result['message'];
                    } catch (\Throwable $e) {
                        Log::error('Upload: ' . $e->getMessage());
                        $messages[] = 'Upload: ' . $e->getMessage();
                    }
                }

                try {
                    StatusBuilder::write($drive);
                } catch (\Throwable $e) {
                    Log::error('Status schreiben: ' . $e->getMessage());
                    $messages[] = 'Status: ' . $e->getMessage();
                }
            } else {
                $messages[] = 'Google Drive ist nicht verbunden.';
            }
        } finally {
            State::set('worker.last', ['zeit' => gmdate('c'), 'sekunden' => round(microtime(true) - $start, 1), 'meldung' => implode(' ', $messages)]);
            State::unlock('worker');
        }

        return ['ran' => true, 'more' => self::hasMoreWork(), 'message' => implode(' ', array_filter($messages))];
    }

    /** Takes (or continues) a scheduled Akeeba backup. */
    public static function backup(int $seconds = 20): array
    {
        if (!self::ready()) {
            return ['ran' => false, 'more' => false, 'message' => 'Seitenwart ist noch nicht eingerichtet.'];
        }

        if (\is_array(State::get('orders.job'))) {
            return ['ran' => false, 'more' => false, 'message' => 'Ein Auftrag läuft gerade, geplantes Backup wird übersprungen.'];
        }

        if (!State::lock('worker', max(120, $seconds * 4))) {
            return ['ran' => false, 'more' => true, 'message' => 'Seitenwart läuft gerade schon.'];
        }

        @set_time_limit(max(60, $seconds + 40));
        @ignore_user_abort(true);

        try {
            $step = AkeebaBridge::backupStep('Seitenwart: geplantes Backup', microtime(true) + max(5, $seconds));

            if ($step['error'] !== '') {
                Log::error($step['error']);

                return ['ran' => true, 'more' => false, 'ok' => false, 'message' => $step['error']];
            }

            if ($step['done']) {
                Log::info('Geplantes Backup fertig (Akeeba #' . $step['id'] . ').');

                return ['ran' => true, 'more' => false, 'ok' => true, 'message' => 'Backup fertig (Akeeba #' . $step['id'] . ').'];
            }

            return ['ran' => true, 'more' => true, 'ok' => true, 'message' => 'Backup läuft (' . $step['progress'] . ' %).'];
        } finally {
            State::unlock('worker');
        }
    }

    public static function hasMoreWork(): bool
    {
        try {
            return \is_array(State::get('orders.job'))
                || AkeebaBridge::backupRunning()
                || (GoogleDrive::isConnected() && Config::bool('upload_enabled', true) && (new Uploader())->hasPending());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function ready(): bool
    {
        static $ready = null;

        if ($ready === null) {
            $db    = State::db();
            $ready = \in_array($db->getPrefix() . 'seitenwart_state', $db->getTableList(), true);
        }

        return $ready;
    }
}
