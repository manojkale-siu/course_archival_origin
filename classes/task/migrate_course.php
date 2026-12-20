<?php
// Collect metadata and save the backup for one Origin course.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\access;
use local_coursemigrator_origin\migration_queue;
use local_coursemigrator_origin\migration_log;

defined('MOODLE_INTERNAL') || die();

final class migrate_course extends \core\task\adhoc_task {
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $courseid = (int)$data->courseid;
        $migrationid = (int)$data->migrationid;
        $log = new migration_log("Backup migration $migrationid, course $courseid");
        $log->write('Ad hoc backup job started.');
        $lock = migration_queue::lock($courseid);
        if (!$lock) {
            $log->write('Course lock is busy. Moodle will retry the job.');
            throw new \RuntimeException('Course migration is already running.');
        }

        try {
            $record = $DB->get_record('course_migrator', ['id' => $migrationid, 'source_course_id' => $courseid]);
            if (!$record || $record->backup_status !== 'pending' || $record->destination_status !== 'pending'
                    || $record->verification_status !== 'pending' || !empty($record->mbz_filename)
                    || !empty($record->source_snapshot) || !empty($record->destination_course_id)
                    || (!empty($record->backup_requested_by) && (int)$record->backup_requested_by !== (int)$this->get_userid())
                    || !migration_queue::is_latest($record)
                    || $DB->record_exists('course_migrator', ['source_course_id' => $courseid, 'destination_status' => 'success'])) {
                $log->write('Skipped because the record, status, or original requester changed.');
                return;
            }

            $course = $DB->get_record('course', ['id' => $courseid]);
            if (!$course || !access::can_manage() || !migration_queue::approved($course)
                    || !has_capability('moodle/backup:backupcourse', \context_course::instance($courseid))) {
                throw new \RuntimeException('The course or the requester is no longer eligible for migration.');
            }

            require_once(__DIR__ . '/../../migration_worker.php');
            $log->write('Collecting statistics and creating the Moodle backup.');
            coursemigrator_create_backup($courseid, $migrationid);
            $log->write('Backup saved. The Destination task will check the next stage.');
        } catch (\Throwable $e) {
            if (!empty($record) && $DB->get_field('course_migrator', 'backup_status', ['id' => $migrationid]) !== 'success') {
                $DB->update_record('course_migrator', [
                    'id' => $migrationid,
                    'backup_status' => 'failed',
                    'backup_message' => $e->getMessage(),
                    'error_message' => $e->getMessage(),
                    'updated_at' => time(),
                ]);
            }
            $log->write('Backup job failed (' . get_class($e) . '). See the Origin report for the error.');
        } finally {
            $lock->release();
            $log->write('Ad hoc backup job ended.');
        }
    }
}
