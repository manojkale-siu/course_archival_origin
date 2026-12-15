<?php
// Queue saved-backup recovery without blocking other scheduled tasks.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_queue;
use local_coursemigrator_origin\migration_recovery;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('migrationrecoverytask', 'local_coursemigrator_origin');
    }

    public function execute(): void {
        global $DB;

        $pending = $DB->get_records_select(
            'course_migrator',
            'backup_status = :backup AND destination_status = :destination AND verification_status = :verification'
                . ' AND (mbz_filename IS NULL OR mbz_filename = :filename)'
                . ' AND source_snapshot IS NULL AND (destination_course_id IS NULL OR destination_course_id = 0)'
                . ' AND updated_at < :cutoff',
            ['backup' => 'pending', 'destination' => 'pending', 'verification' => 'pending',
                'filename' => '', 'cutoff' => time() - HOURSECS],
            'updated_at ASC, id ASC',
            'id',
            0,
            20
        );
        foreach ($pending as $record) {
            try {
                if (migration_queue::resume_pending((int)$record->id)) {
                    mtrace('Queued pending backup for migration ' . $record->id . '.');
                }
            } catch (\Exception $e) {
                mtrace('Could not queue migration ' . $record->id . ': ' . $e->getMessage());
            }
        }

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
        foreach ($records as $record) {
            if (migration_recovery::kind($record) !== '') {
                $task = new recover_migration();
                $task->set_custom_data(['migrationid' => (int)$record->id]);
                \core\task\manager::queue_adhoc_task($task, true);
            }
        }
    }
}
