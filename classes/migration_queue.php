<?php
// Queue approved Origin courses and serialize work for each course.

namespace local_coursemigrator_origin;

use local_coursemigrator_origin\task\migrate_course;

defined('MOODLE_INTERNAL') || die();

final class migration_queue {
    public const BACKUP_RETRY_MESSAGE = 'Backup retry queued by nightly migration recovery.';

    /** Failed work waits for courses with an outstanding first backup attempt. */
    public static function defer_if_pending(\core\task\adhoc_task $task): bool {
        global $DB;

        $jobs = $DB->get_records('task_adhoc', ['classname' => '\\' . migrate_course::class],
            'nextruntime ASC, id ASC', 'id,customdata,nextruntime');
        foreach ($jobs as $job) {
            $data = json_decode($job->customdata);
            if (empty($data->migrationid) || empty($data->courseid)) {
                continue;
            }
            $record = $DB->get_record('course_migrator', [
                'id' => (int)$data->migrationid,
                'source_course_id' => (int)$data->courseid,
                'backup_status' => 'pending',
                'destination_status' => 'pending',
            ], 'id,backup_message');
            if ($record && $record->backup_message !== self::BACKUP_RETRY_MESSAGE) {
                // Moodle removes the current task when execute() returns. Queue its successor first.
                $class = get_class($task);
                $next = new $class();
                $next->set_userid($task->get_userid());
                $next->set_custom_data($task->get_custom_data());
                $run = max(time() + MINSECS, (int)$job->nextruntime + 1);
                $next->set_next_run_time($run);
                \core\task\manager::queue_adhoc_task($next);
                mtrace('Waiting for pending backup job #' . $job->id . '. Rescheduled for ' . date('c', $run) . '.');
                return true;
            }
        }
        return false;
    }

    public static function next_nightly_run(): int {
        $zone = \core_date::get_server_timezone_object();
        $now = new \DateTimeImmutable('now', $zone);
        $run = $now->setTime(0, 5);
        return ($run < $now ? $run->modify('+1 day') : $run)->getTimestamp();
    }

    public static function run_serially(callable $work): void {
        $factory = \core\lock\lock_config::get_lock_factory('local_coursemigrator_origin');
        $lock = $factory->get_lock('nightly_migration', 0);
        if (!$lock) {
            throw new \RuntimeException('Another Origin migration or cleanup is running. Moodle will retry this task.');
        }
        try {
            $work();
        } finally {
            $lock->release();
        }
    }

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
                        'backup_requested_by' => $userid,
                        'backup_message' => 'Migration queued for background processing.',
                        'created_at' => time(),
                        'updated_at' => time(),
                    ]);
                } else {
                    $id = $record->id;
                    $DB->update_record('course_migrator', [
                        'id' => $id,
                        'backup_status' => 'pending',
                        'backup_requested_by' => $userid,
                        'backup_message' => 'Migration queued for background processing.',
                        'updated_at' => time(),
                    ]);
                }

                $task = new migrate_course();
                $task->set_userid($userid);
                $task->set_custom_data(['migrationid' => (int)$id, 'courseid' => $courseid]);
                $task->set_next_run_time(self::next_nightly_run());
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

    /** Resume an interrupted pending backup without duplicating an existing ad hoc job. */
    public static function resume_pending(int $migrationid): string {
        global $DB;

        $initial = $DB->get_record('course_migrator', ['id' => $migrationid], 'id,source_course_id');
        if (!$initial) {
            return 'Skipped because the migration record no longer exists.';
        }
        $courseid = (int)$initial->source_course_id;
        $lock = self::lock($courseid);
        if (!$lock) {
            return 'Skipped because another job holds the course lock.';
        }
        try {
            $records = $DB->get_records('course_migrator', ['source_course_id' => $courseid], 'id DESC', '*', 0, 1);
            $record = reset($records);
            if (!$record || (int)$record->id !== $migrationid || !in_array($record->backup_status, ['pending', 'failed'], true)
                    || $record->destination_status !== 'pending' || $record->verification_status !== 'pending'
                    || !empty($record->destination_course_id) || !empty($record->mbz_filename)
                    || !empty($record->source_snapshot)) {
                return 'Skipped because the latest course record no longer meets the pending backup rules.';
            }

            $task = new migrate_course();
            $task->set_custom_data(['migrationid' => $migrationid, 'courseid' => $courseid]);
            // Check across users, including jobs queued before requester tracking was added.
            $customdata = $DB->sql_compare_text('customdata', 255);
            $queued = $DB->get_records_select(
                'task_adhoc',
                "classname = :classname AND $customdata = :payload",
                ['classname' => '\\' . migrate_course::class, 'payload' => $task->get_custom_data_as_string()],
                'nextruntime ASC, id ASC',
                'id, nextruntime, timestarted',
                0,
                1
            );
            if ($job = reset($queued)) {
                $state = $job->timestarted ? 'Task has a start time of ' . date('c', (int)$job->timestarted)
                    : 'Task due since or scheduled for ' . date('c', (int)$job->nextruntime);
                return "Backup job #{$job->id} already queued. $state.";
            }

            $userid = (int)$record->backup_requested_by;
            if (!$userid && in_array($record->backup_message, [
                'Migration queued for background processing.',
                'Original requester is unknown. Requeue this course from Migration.',
            ], true)) {
                self::pending_note($migrationid, 'Original requester is unknown. Requeue this course from Migration.');
                return 'Skipped because the original requester is unknown. Requeue the course from Migration.';
            }
            // Legacy report rows predate requester tracking and are resumed by an authorized cron operator.
            $userid = $userid ?: (int)get_admin()->id;
            $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0], 'id');
            $course = $DB->get_record('course', ['id' => $courseid], 'id,category');
            if (!$user || !$course || !self::approved($course)
                    || !has_capability('moodle/backup:backupcourse', \context_course::instance($courseid), $userid)) {
                self::pending_note($migrationid, 'Pending backup could not be queued. Check the course approval and requester permissions.');
                return 'Skipped because the course, approval, or requester permissions failed validation.';
            }

            $task->set_userid($userid);
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->update_record('course_migrator', [
                    'id' => $migrationid,
                    'backup_status' => 'pending',
                    'backup_requested_by' => $userid,
                    'backup_message' => $record->backup_status === 'failed'
                        || $record->backup_message === self::BACKUP_RETRY_MESSAGE
                        ? self::BACKUP_RETRY_MESSAGE : 'Pending backup queued by nightly migration recovery.',
                    'updated_at' => time(),
                ]);
                \core\task\manager::queue_adhoc_task($task);
                $transaction->allow_commit();
            } catch (\Exception $e) {
                $transaction->rollback($e);
            }
            return 'Backup retry queued for Moodle cron.';
        } finally {
            $lock->release();
        }
    }

    private static function pending_note(int $migrationid, string $message): void {
        global $DB;
        $DB->update_record('course_migrator', [
            'id' => $migrationid,
            'backup_message' => $message,
            'updated_at' => time(),
        ]);
    }
}
