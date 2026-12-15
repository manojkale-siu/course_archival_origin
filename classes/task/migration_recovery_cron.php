<?php
// Queue saved-backup recovery without blocking other scheduled tasks.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_recovery;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('migrationrecoverytask', 'local_coursemigrator_origin');
    }

    public function execute(): void {
        global $DB;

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
