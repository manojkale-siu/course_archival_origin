<?php
// Collect metadata, back up and migrate a queued Origin course.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\access;
use local_coursemigrator_origin\migration_queue;
use local_coursemigrator_origin\migration_log;

defined('MOODLE_INTERNAL') || die();

final class migrate_course extends \core\task\adhoc_task {
    public function execute(): void {
        migration_queue::run_serially(function (): void {
            global $DB;

            $data = $this->get_custom_data();
            $message = $DB->get_field('course_migrator', 'backup_message', [
                'id' => (int)$data->migrationid,
                'source_course_id' => (int)$data->courseid,
                'backup_status' => 'pending',
            ]);
            if ($message === migration_queue::BACKUP_RETRY_MESSAGE && migration_queue::defer_if_pending($this)) {
                return;
            }
            $this->process();
        });
    }

    private function process(): void {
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
                    || !empty($record->backup_requested_by) && (int)$record->backup_requested_by !== (int)$this->get_userid()) {
                $log->write('Skipped because the record, status, or original requester changed.');
                return;
            }

            $course = $DB->get_record('course', ['id' => $courseid]);
            if (!$course || !access::can_manage() || !migration_queue::approved($course)
                    || !has_capability('moodle/backup:backupcourse', \context_course::instance($courseid))) {
                throw new \RuntimeException('The course or the requester is no longer eligible for migration.');
            }

            require_once(__DIR__ . '/../../course_statistics.php');
            require_once(__DIR__ . '/../../migration_worker.php');
            $log->write('Step 1. Collecting source course statistics.');
            $counts = get_course_metadata_counts($courseid);
            $DB->update_record('course_migrator', [
                'id' => $migrationid,
                'course_metadata_json' => json_encode($counts, JSON_THROW_ON_ERROR),
                'updated_at' => time(),
            ]);
            $log->write('Step 2. Statistics saved. Starting backup, transfer and verification.');
            $result = coursemigrator_run_backup($courseid, $migrationid);
            $log->write($result['success'] ? $result['message'] : 'Migration failed. See the Origin report for the error.');
        } catch (\Throwable $e) {
            if (!empty($record)) {
                $DB->update_record('course_migrator', [
                    'id' => $migrationid,
                    'backup_status' => 'failed',
                    'backup_message' => $e->getMessage(),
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
