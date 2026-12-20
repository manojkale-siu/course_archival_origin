<?php
// Check verification and finish Origin cleanup after a confirmed Destination restore.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_queue;

defined('MOODLE_INTERNAL') || die();

final class verification_cleanup_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('verificationcleanuptask', 'local_coursemigrator_origin');
    }

    public function execute(): void {
        global $DB;

        $records = $DB->get_records_sql(
            'SELECT m.id
               FROM {course_migrator} m
              WHERE m.backup_status = :backup AND m.destination_status = :destination
                AND m.destination_course_id > 1 AND m.mbz_filename IS NOT NULL AND m.mbz_filename <> :emptyfilename
                AND (m.verification_status <> :verified OR m.course_cleanup_status = :pending
                     OR (m.course_cleanup_status = :failed
                         AND EXISTS (SELECT 1 FROM {course} c WHERE c.id = m.source_course_id)))
           ORDER BY m.id ASC',
            ['backup' => 'success', 'destination' => 'success', 'emptyfilename' => '', 'verified' => 'success',
                'pending' => 'pending', 'failed' => 'failed']
        );
        foreach ($records as $record) {
            try {
                migration_queue::queue_stage_job(new verify_migration(), (int)$record->id);
            } catch (\Throwable $e) {
                mtrace('Could not queue verification for migration ' . $record->id . ': ' . $e->getMessage());
            }
        }
    }
}
