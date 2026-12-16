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

        $log->write('Step 1. Looking for pending backups older than one hour with no saved backup or transfer.');
        $pending = $DB->get_records_select(
            'course_migrator',
            'backup_status = :backup AND destination_status = :destination AND verification_status = :verification'
                . ' AND (mbz_filename IS NULL OR mbz_filename = :filename)'
                . ' AND source_snapshot IS NULL AND (destination_course_id IS NULL OR destination_course_id = 0)'
                . ' AND updated_at < :cutoff',
            ['backup' => 'pending', 'destination' => 'pending', 'verification' => 'pending',
                'filename' => '', 'cutoff' => time() - HOURSECS],
            'updated_at ASC, id ASC',
            'id, source_course_id',
            0,
            20
        );
        $log->write('Pending backup candidates in this batch: ' . count($pending) . ' (limit 20).');
        foreach ($pending as $record) {
            $id = 'Migration ' . $record->id . ', course ' . $record->source_course_id;
            try {
                $log->write($id . '. ' . migration_queue::resume_pending((int)$record->id));
            } catch (\Exception $e) {
                $log->write($id . '. Could not queue backup. See Moodle task or server diagnostics for ' . get_class($e) . '.');
            }
        }

        $log->write('Step 2. Looking for saved backups that need Destination recovery.');
        $conditions = ['destination_status = :pendingfilter'];
        $params = ['success' => 'success', 'pending' => 'pending', 'pendingfilter' => 'pending', 'failed' => 'failed'];
        foreach (['mbz file is missing', 'completed sftp backup is missing', 'already exists on the destination',
            'http code: 504', 'http 504', 'gateway timeout', 'timed out'] as $index => $text) {
            $error = "error$index";
            $destination = "destination$index";
            $conditions[] = $DB->sql_like('error_message', ':' . $error, false);
            $conditions[] = $DB->sql_like('destination_message', ':' . $destination, false);
            $params[$error] = $params[$destination] = '%' . $DB->sql_like_escape($text) . '%';
        }
        $select = 'backup_status = :success AND destination_status IN (:pending, :failed)'
            . ' AND mbz_filename IS NOT NULL AND (' . implode(' OR ', $conditions) . ')';
        $records = $DB->get_records_select('course_migrator', $select, $params, 'updated_at ASC, id ASC', '*', 0, 20);
        $log->write('Saved backup candidates in this batch: ' . count($records) . ' (limit 20).');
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
