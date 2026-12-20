<?php
// Queue a separate ad hoc backup job for each pending or failed Origin backup.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_queue;
use local_coursemigrator_origin\migration_log;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('migrationrecoverytask', 'local_coursemigrator_origin');
    }

    public function execute(): void {
        $log = new migration_log('Pending backup scan');
        $log->write('Started. This task queues ad hoc jobs for Moodle cron to execute.');
        try {
            $this->scan($log);
        } finally {
            $log->write('Recovery scan ended.');
        }
    }

    private function scan(migration_log $log): void {
        global $DB;

        $log->write('Looking for pending or failed backups with no saved backup or transfer.');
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
            } catch (\Throwable $e) {
                $log->write($id . '. Could not queue backup. See Moodle task or server diagnostics for ' . get_class($e) . '.');
            }
        }
    }
}
