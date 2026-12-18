<?php
// Queue saved-backup recovery without blocking other scheduled tasks.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_queue;
use local_coursemigrator_origin\migration_recovery;
use local_coursemigrator_origin\migration_log;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('migrationrecoverytask', 'local_coursemigrator_origin');
    }

    public function execute(): void {
        $log = new migration_log('Recovery scan');
        $log->write('Started. This task queues ad hoc jobs for Moodle cron to execute.');
        try {
            $this->scan($log);
        } finally {
            $log->write('Recovery scan ended.');
        }
    }

    private function scan(migration_log $log): void {
        global $DB;

        $log->write('Step 1. Looking for pending or failed backups with no saved backup or transfer.');
        $pending = $DB->get_records_select(
            'course_migrator',
            'backup_status IN (:backup, :failedbackup) AND destination_status = :destination AND verification_status = :verification'
                . ' AND (mbz_filename IS NULL OR mbz_filename = :filename)'
                . ' AND source_snapshot IS NULL AND (destination_course_id IS NULL OR destination_course_id = 0)',
            ['backup' => 'pending', 'failedbackup' => 'failed', 'destination' => 'pending', 'verification' => 'pending',
                'filename' => ''],
            'updated_at ASC, id ASC',
            'id, source_course_id'
        );
        $log->write('Pending or failed backup candidates: ' . count($pending) . '.');
        foreach ($pending as $record) {
            $id = 'Migration ' . $record->id . ', course ' . $record->source_course_id;
            try {
                $log->write($id . '. ' . migration_queue::resume_pending((int)$record->id));
            } catch (\Exception $e) {
                $log->write($id . '. Could not queue backup. See Moodle task or server diagnostics for ' . get_class($e) . '.');
            }
        }

        $log->write('Step 2. Looking for saved backups that need Destination recovery.');
        $select = 'backup_status = :success AND verification_status <> :verified'
            . ' AND destination_status IN (:pending, :failed, :restored)'
            . ' AND mbz_filename IS NOT NULL AND mbz_filename <> :emptyfilename';
        $records = $DB->get_records_select('course_migrator', $select,
            ['success' => 'success', 'verified' => 'success', 'pending' => 'pending', 'failed' => 'failed',
                'restored' => 'success', 'emptyfilename' => ''],
            'updated_at ASC, id ASC', 'id, source_course_id, destination_status, destination_message, error_message');
        $log->write('Saved backup candidates: ' . count($records) . '.');
        foreach ($records as $record) {
            $kind = migration_recovery::kind($record);
            if ($kind !== '') {
                $task = new recover_migration();
                $task->set_custom_data(['migrationid' => (int)$record->id]);
                $queued = \core\task\manager::queue_adhoc_task($task, true);
                $log->write('Migration ' . $record->id . ', course ' . $record->source_course_id
                    . ". Recovery action: $kind. " . ($queued ? 'Queued for cron.' : 'Already queued.'));
            } else {
                $log->write('Migration ' . $record->id . '. Skipped because the current error has no automatic recovery.');
            }
        }
    }
}
