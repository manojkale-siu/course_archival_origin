<?php
// Collect metadata, back up and migrate a queued Origin course.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\access;
use local_coursemigrator_origin\migration_queue;

defined('MOODLE_INTERNAL') || die();

final class migrate_course extends \core\task\adhoc_task {
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $courseid = (int)$data->courseid;
        $migrationid = (int)$data->migrationid;
        $lock = migration_queue::lock($courseid);
        if (!$lock) {
            throw new \RuntimeException('Course migration is already running.');
        }

        try {
            $record = $DB->get_record('course_migrator', ['id' => $migrationid, 'source_course_id' => $courseid]);
            if (!$record || $record->backup_status !== 'pending' || $record->destination_status !== 'pending'
                    || !empty($record->backup_requested_by) && (int)$record->backup_requested_by !== (int)$this->get_userid()) {
                return;
            }

            $course = $DB->get_record('course', ['id' => $courseid]);
            if (!$course || !access::can_manage() || !migration_queue::approved($course)
                    || !has_capability('moodle/backup:backupcourse', \context_course::instance($courseid))) {
                throw new \RuntimeException('The course or the requester is no longer eligible for migration.');
            }

            require_once(__DIR__ . '/../../course_statistics.php');
            require_once(__DIR__ . '/../../migration_worker.php');
            $counts = get_course_metadata_counts($courseid);
            $DB->update_record('course_migrator', [
                'id' => $migrationid,
                'course_metadata_json' => json_encode($counts, JSON_THROW_ON_ERROR),
                'updated_at' => time(),
            ]);
            $result = coursemigrator_run_backup($courseid, $migrationid);
            mtrace($result['message']);
        } catch (\Throwable $e) {
            if (!empty($record)) {
                $DB->update_record('course_migrator', [
                    'id' => $migrationid,
                    'backup_status' => 'failed',
                    'backup_message' => $e->getMessage(),
                    'updated_at' => time(),
                ]);
            }
            mtrace($e->getMessage());
        } finally {
            $lock->release();
        }
    }
}
