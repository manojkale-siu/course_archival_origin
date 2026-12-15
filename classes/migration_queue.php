<?php
// Queue approved Origin courses and serialize work for each course.

namespace local_coursemigrator_origin;

use local_coursemigrator_origin\task\migrate_course;

defined('MOODLE_INTERNAL') || die();

final class migration_queue {
    public static function lock(int $courseid) {
        $factory = \core\lock\lock_config::get_lock_factory('local_coursemigrator_origin');
        return $factory->get_lock('course_' . $courseid, 1);
    }

    public static function approved(\stdClass $course): bool {
        global $DB;
        if ($course->id <= SITEID) {
            return false;
        }
        if ($DB->record_exists('course_migrator_approval', [
            'approved_course_id' => $course->id,
            'approval_status' => 'approved',
        ])) {
            return true;
        }
        $path = $DB->get_field('course_categories', 'path', ['id' => $course->category]);
        if (!$path) {
            return false;
        }
        [$sql, $params] = $DB->get_in_or_equal(explode('/', trim($path, '/')), SQL_PARAMS_NAMED);
        $params['status'] = 'approved';
        return $DB->record_exists_select('course_migrator_approval', "category_id $sql AND approval_status = :status", $params);
    }

    public static function enqueue(int $courseid, int $userid): bool {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], 'id,fullname,shortname,category');
        if (!$course || !self::approved($course)
                || !has_capability('moodle/backup:backupcourse', \context_course::instance($courseid), $userid)) {
            return false;
        }
        $lock = self::lock($courseid);
        if (!$lock) {
            return false;
        }
        try {
            $records = $DB->get_records('course_migrator', ['source_course_id' => $courseid], 'id DESC', '*', 0, 1);
            $record = reset($records);
            // An existing backup belongs to recovery. Do not create another one from the browser.
            if ($record && ($record->backup_status === 'success' || $record->destination_status === 'success')) {
                return false;
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                if (!$record) {
                    $id = $DB->insert_record('course_migrator', [
                        'source_course_id' => $courseid,
                        'source_course_fullname' => $course->fullname,
                        'source_course_shortname' => $course->shortname,
                        'backup_message' => 'Migration queued for background processing.',
                        'created_at' => time(),
                        'updated_at' => time(),
                    ]);
                } else {
                    $id = $record->id;
                    $DB->update_record('course_migrator', [
                        'id' => $id,
                        'backup_status' => 'pending',
                        'backup_message' => 'Migration queued for background processing.',
                        'updated_at' => time(),
                    ]);
                }

                $task = new migrate_course();
                $task->set_userid($userid);
                $task->set_custom_data(['migrationid' => (int)$id, 'courseid' => $courseid]);
                \core\task\manager::queue_adhoc_task($task, true);
                $transaction->allow_commit();
            } catch (\Exception $e) {
                $transaction->rollback($e);
            }
            return true;
        } finally {
            $lock->release();
        }
    }
}
