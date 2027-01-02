<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart;

use Rfleischer\RfSeitenwart\Backup\BackupTool;
use Rfleischer\RfSeitenwart\Backup\Cleanup;
use Rfleischer\RfSeitenwart\Backup\Uploader;
use Rfleischer\RfSeitenwart\Maintenance\Orders;
use Rfleischer\RfSeitenwart\Maintenance\StatusBuilder;
use Rfleischer\RfSeitenwart\Maintenance\UpdateService;
use Rfleischer\RfSeitenwart\Storage\Targets;

\defined('_JEXEC') or die;

/**
 * One run of Seitenwart: orders → backup upload → status article. Called by the scheduler task,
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

        $moved = false;

        try {
            $moved = Relocation::handle();
            Taskplan::ensure();
            UpdateService::check(false);

            try {
                // After a move nothing old may linger in this PHP process: new orders start in the next run.
                if (!$moved) {
                    (new Orders())->run($deadline);
                }
            } catch (\Throwable $e) {
                Log::error('Aufträge: ' . $e->getMessage());
                $messages[] = 'Aufträge: ' . $e->getMessage();
            }

            if (Orders::$selfUpdated) {
                // Seitenwart's files were just replaced. Classes not loaded yet would come from the new version,
                // so this run ends here; the next run finishes the order and writes the status.
                return ['ran' => true, 'more' => true, 'message' => 'Seitenwart wurde aktualisiert, der nächste Durchgang schließt den Auftrag ab.'];
            }

            if (!$moved) {
                try {
                    \Rfleischer\RfSeitenwart\Security\Scanner::tick($deadline);
                } catch (\Throwable $e) {
                    Log::error('Sicherheits-Scan: ' . $e->getMessage());
                }
            }

            try {
                \Rfleischer\RfSeitenwart\Security\Vulnerabilities::tick();
            } catch (\Throwable $e) {
                Log::error('Prüfung auf Sicherheitslücken: ' . $e->getMessage());
            }

            if (Targets::active() !== null && Config::bool('upload_enabled', true) && !BackupTool::running()) {
                try {
                    $result     = (new Uploader())->run($deadline);
                    $messages[] = $result['message'];
                } catch (\Throwable $e) {
                    Log::error('Upload: ' . $e->getMessage());
                    $messages[] = 'Upload: ' . $e->getMessage();
                }
            }

            try {
                StatusBuilder::write();
            } catch (\Throwable $e) {
                Log::error('Status schreiben: ' . $e->getMessage());
                $messages[] = 'Status: ' . $e->getMessage();
            }
        } finally {
            State::set('worker.last', ['zeit' => gmdate('c'), 'sekunden' => round(microtime(true) - $start, 1), 'meldung' => implode(' ', $messages)]);
            State::unlock('worker');
        }

        return ['ran' => true, 'more' => $moved || self::hasMoreWork(), 'message' => implode(' ', array_filter($messages))];
    }

    /** Takes (or continues) a scheduled Akeeba backup. */
    public static function backup(int $seconds = 20): array
    {
        if (!self::ready()) {
            return ['ran' => false, 'more' => false, 'message' => 'Seitenwart ist noch nicht eingerichtet.'];
        }

        if (!State::lock('worker', max(120, $seconds * 4))) {
            return ['ran' => false, 'more' => true, 'message' => 'Seitenwart läuft gerade schon.'];
        }

        @set_time_limit(max(60, $seconds + 40));
        @ignore_user_abort(true);

        try {
            if (Relocation::handle()) {
                return ['ran' => true, 'more' => true, 'ok' => true, 'message' => 'Umzug der Seite erkannt, das Backup startet im nächsten Durchgang.'];
            }

            if (\is_array(State::get('orders.job'))) {
                return ['ran' => false, 'more' => false, 'message' => 'Ein Auftrag läuft gerade, geplantes Backup wird übersprungen.'];
            }

            if (!BackupTool::canCreate()) {
                return ['ran' => false, 'more' => false, 'ok' => true, 'message' => 'Mit dem eingestellten Backup-Programm („' . BackupTool::label() . '“) kann Seitenwart keine Backups erstellen.'];
            }

            $step = BackupTool::createStep('Seitenwart: geplantes Backup', microtime(true) + max(5, $seconds));

            if ($step['error'] !== '') {
                Log::error($step['error']);

                return ['ran' => true, 'more' => false, 'ok' => false, 'message' => $step['error']];
            }

            if ($step['done']) {
                Log::info('Geplantes Backup fertig (Akeeba #' . $step['id'] . ').');
                $cleaned = Cleanup::afterBackup();

                return ['ran' => true, 'more' => false, 'ok' => true, 'message' => 'Backup fertig (Akeeba #' . $step['id'] . ').' . ($cleaned ? ' ' . $cleaned : '')];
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
                || BackupTool::running()
                || (\Rfleischer\RfSeitenwart\Security\Scanner::enabled() && (\Rfleischer\RfSeitenwart\Security\Scanner::running() || State::get('scan.requested')))
                || (Targets::active() !== null && Config::bool('upload_enabled', true) && (new Uploader())->hasPending());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function ready(): bool
    {
        static $ready = null;

        if ($ready === null) {
            $db    = State::db();
            $ready = \in_array($db->getPrefix() . 'rf_seitenwart_state', $db->getTableList(), true);
        }

        return $ready;
    }
}
