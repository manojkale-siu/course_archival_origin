<?php
// Check Destination independently for courses with a completed Origin backup.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_queue;

defined('MOODLE_INTERNAL') || die();

final class destination_status_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('destinationstatustask', 'local_coursemigrator_origin');
    }

    public function execute(): void {
        global $DB;

        $records = $DB->get_records_select('course_migrator',
            'backup_status = :success AND destination_status IN (:pending, :failed)'
                . ' AND mbz_filename IS NOT NULL AND mbz_filename <> :emptyfilename',
            ['success' => 'success', 'pending' => 'pending', 'failed' => 'failed', 'emptyfilename' => ''], 'id ASC', 'id');
        foreach ($records as $record) {
            try {
                migration_queue::queue_stage_job(new recover_migration(), (int)$record->id);
            } catch (\Throwable $e) {
                mtrace('Could not queue Destination status check for migration ' . $record->id . ': ' . $e->getMessage());
            }
        }
    }
}
