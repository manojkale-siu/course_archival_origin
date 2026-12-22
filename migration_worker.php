<?php
// Shared Origin backup, HTTPS transfer and verified cleanup.

use local_coursemigrator_origin\destination_client;
use local_coursemigrator_origin\migration_recovery;

defined('MOODLE_INTERNAL') || die();

/** Save the Moodle backup and its immutable source metadata before attempting a transfer. */
function coursemigrator_create_backup(int $courseid, int $migrationid): array {
    global $CFG, $DB, $USER;

    require_once(__DIR__ . '/course_statistics.php');
    require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

    $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
    require_capability('moodle/backup:backupcourse', context_course::instance($courseid));

    $path = [];
    $categoryid = (int)$course->category;
    while ($categoryid > 0) {
        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,name,parent', MUST_EXIST);
        array_unshift($path, trim($category->name));
        $categoryid = (int)$category->parent;
    }
    $hierarchy = [
        'institute' => trim($DB->get_field('course', 'fullname', ['id' => SITEID], MUST_EXIST)),
        'program' => $path[0] ?? '',
        'batch' => $path[1] ?? '',
        'semester' => $path[2] ?? '',
        'specialization' => $path[3] ?? '',
    ];
    $counts = get_course_metadata_counts($courseid);
    $DB->update_record('course_migrator', [
        'id' => $migrationid,
        'source_course_fullname' => $course->fullname,
        'source_course_shortname' => $course->shortname,
        'course_metadata_json' => json_encode($counts, JSON_THROW_ON_ERROR),
        'backup_status' => 'pending',
        'backup_message' => 'Backup started.',
        'updated_at' => time(),
    ] + $hierarchy);

    $name = implode('-', array_filter(array_merge(array_values($hierarchy), [$course->shortname ?: $course->fullname])));
    $name = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-_.');
    $filename = clean_filename(substr($name, 0, 160) . '-' . date('Ymd-His') . '-' . $migrationid . '.mbz');
    $bc = new backup_controller(backup::TYPE_1COURSE, $courseid, backup::FORMAT_MOODLE,
        backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id);
    try {
        $plan = $bc->get_plan();
        $settings = [
            'users', 'anonymize', 'role_assignments', 'activities', 'blocks', 'files', 'filters', 'comments', 'badges',
            'calendarevents', 'userscompletion', 'logs', 'grade_histories', 'questionbank', 'groups',
            'competencies', 'customfield', 'contentbankcontent', 'xapistate', 'legacyfiles',
        ];
        foreach ($settings as $name) {
            if ($plan->setting_exists($name)) {
                $setting = $plan->get_setting($name);
                $setting->set_status(base_setting::NOT_LOCKED);
                $setting->set_value($name !== 'anonymize');
                $setting->set_status(base_setting::LOCKED_BY_CONFIG);
            }
        }
        $plan->get_setting('filename')->set_value($filename);
        if (!$bc->get_include_files()) {
            throw new RuntimeException('Course Migrator could not enable file inclusion for this backup.');
        }
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'] ?? null;
        if (!$file instanceof stored_file) {
            throw new RuntimeException('Moodle did not create the backup file.');
        }
        $metadata = [
            'source' => ['moodle_url' => $CFG->wwwroot, 'course_id' => $courseid, 'category_id' => (int)$course->category],
            'course' => ['fullname' => $course->fullname, 'shortname' => $course->shortname],
            'metadata_counts' => $counts,
            'hierarchy' => $hierarchy + ['path' => $path],
            'backup' => ['filename' => $filename, 'created_at' => date('c'), 'files_included' => true, 'https_attempted_at' => null],
        ];
        $DB->update_record('course_migrator', [
            'id' => $migrationid,
            'mbz_filename' => $filename,
            'source_snapshot' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'backup_status' => 'success',
            'backup_message' => 'Backup created successfully.',
            'error_message' => null,
            'updated_at' => time(),
        ]);
        return [$file, $metadata];
    } finally {
        $bc->destroy();
    }
}

/** Run the immediate backup and transfer. The caller holds the course lock. */
function coursemigrator_run_backup(int $courseid, int $migrationid): array {
    global $DB;

    $filepath = null;
    try {
        [$file, $metadata] = coursemigrator_create_backup($courseid, $migrationid);
        $filename = $metadata['backup']['filename'];
        $filepath = make_request_directory() . DIRECTORY_SEPARATOR . $filename;
        if (!$file->copy_content_to($filepath)) {
            throw new RuntimeException('Failed to copy the backup file to temporary storage.');
        }
        $metadata['backup']['https_attempted_at'] = time();
        $payload = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $DB->update_record('course_migrator', [
            'id' => $migrationid,
            'source_snapshot' => $payload,
            'transfer_method' => 'https',
            'destination_message' => 'Sending the backup to Destination via HTTPS.',
            'updated_at' => time(),
        ]);
        $response = destination_client::upload($filepath, $filename, $payload);
        $data = $response['response']['data'] ?? [];
        $verification = $data['verification'] ?? [];
        $destinationid = (int)($verification['courseid'] ?? 0);
        if ($destinationid <= 1 || empty($verification['restore_completed']) || empty($verification['course_exists'])) {
            throw new RuntimeException('Destination did not confirm the course restore. Origin course retained.');
        }

        $course = ['id' => $destinationid] + ($data['course'] ?? []);
        $comparison = $verification['metadata_verification']['comparison'] ?? [];
        // The current receiver's HTTPS response omits the account Private files comparison.
        // The reconciliation endpoint checks all seven counts before cleanup.
        $needsfullverification = !array_key_exists('students_private_files', $comparison);
        if (empty($verification['success']) || empty($verification['metadata_verification']['success'])
                || !coursemigrator_counts_verified($metadata['metadata_counts'], $comparison, $needsfullverification)) {
            migration_recovery::record_unverified($migrationid, $course, $comparison);
            return ['success' => false, 'message' => 'Destination restored the course, but verification failed. Origin course retained.'];
        }

        $DB->update_record('course_migrator', [
            'id' => $migrationid,
            'destination_course_id' => $destinationid,
            'destination_course_fullname' => $course['fullname'] ?? null,
            'destination_course_shortname' => $course['shortname'] ?? null,
            'destination_status' => 'success',
            'destination_message' => 'Destination confirmed the course restore.',
            'verification_status' => $needsfullverification ? 'pending' : 'success',
            'verification_message' => $needsfullverification
                ? 'Waiting for the Destination status check to verify all seven counts, including Moodle Private files.'
                : 'Destination confirmed the course restore and all seven metadata counts.',
            'verification_details' => json_encode($comparison, JSON_INVALID_UTF8_SUBSTITUTE),
            'error_message' => null,
            'updated_at' => time(),
        ]);
        if ($needsfullverification) {
            return [
                'success' => true,
                'message' => 'Destination restored the course. Verification and Origin cleanup are pending.',
            ];
        }
        return coursemigrator_finish_cleanup($courseid, $migrationid, $filepath);
    } catch (Throwable $e) {
        $record = $DB->get_record('course_migrator', ['id' => $migrationid], 'backup_status,destination_status', MUST_EXIST);
        $message = $e->getMessage();
        $updates = ['id' => $migrationid, 'error_message' => $message, 'updated_at' => time()];
        if ($record->backup_status !== 'success') {
            $updates += ['backup_status' => 'failed', 'backup_message' => $message];
        } else if ($record->destination_status !== 'success') {
            $updates += ['destination_status' => 'failed', 'destination_message' => $message];
        }
        $DB->update_record('course_migrator', $updates);
        return ['success' => false, 'message' => $message];
    } finally {
        if ($filepath !== null && is_file($filepath)) {
            @unlink($filepath);
        }
    }
}

/** Check the full comparison against the counts saved with the backup. */
function coursemigrator_counts_verified(array $counts, array $comparison, bool $privatefilespending = false): bool {
    foreach (['enrolled_users', 'course_files', 'students_private_files', 'activities',
        'attendance_activities', 'attendance_sessions', 'feedback_activities'] as $key) {
        if ($privatefilespending && $key === 'students_private_files') {
            continue;
        }
        $expected = filter_var($counts[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($expected === false || $expected !== filter_var($comparison[$key]['source'] ?? null, FILTER_VALIDATE_INT)
                || $expected !== filter_var($comparison[$key]['destination'] ?? null, FILTER_VALIDATE_INT)
                || empty($comparison[$key]['match'])) {
            return false;
        }
    }
    return true;
}

/** Complete Origin cleanup after the verified restore. The caller holds the course lock. */
function coursemigrator_finish_cleanup(int $courseid, int $migrationid, string $filepath = ''): array {
    global $DB;

    $record = $DB->get_record('course_migrator', ['id' => $migrationid, 'source_course_id' => $courseid], '*', MUST_EXIST);
    if ($record->backup_status !== 'success' || $record->destination_status !== 'success'
            || $record->verification_status !== 'success' || (int)$record->destination_course_id <= 1) {
        throw new RuntimeException('Origin cleanup requires a verified Destination restore.');
    }
    if ($record->course_cleanup_status === 'success') {
        return ['success' => true, 'message' => 'Backup transferred and verified. Origin course cleanup was already completed.'];
    }
    $course = $DB->get_record('course', ['id' => $courseid], 'id,category');
    if ($course && !\local_coursemigrator_origin\migration_queue::approved($course)) {
        $DB->update_record('course_migrator', [
            'id' => $migrationid,
            'course_cleanup_status' => 'failed',
            'course_cleanup_message' => 'Director approval was revoked. Origin course retained.',
            'updated_at' => time(),
        ]);
        return ['success' => false, 'message' => 'Backup verified. Director approval is required for Origin cleanup.'];
    }

    require_once(__DIR__ . '/cleanup.php');
    $cleanup = cleanup_course($courseid, $filepath);
    $deleted = !empty($cleanup['course_deleted']);
    $recycledeleted = !empty($cleanup['recyclebin_deleted']);
    $updates = [
        'id' => $migrationid,
        'course_cleanup_status' => $deleted ? 'success' : 'failed',
        'course_cleanup_message' => $deleted ? 'Origin course deleted successfully.' : ($cleanup['error'] ?? $cleanup['message']),
        'recyclebin_cleanup_status' => $recycledeleted ? 'success' : 'failed',
        'recyclebin_cleanup_message' => $recycledeleted ? 'Course permanently deleted from the Recycle Bin.'
            : 'Course could not be permanently deleted from the Recycle Bin.',
        'updated_at' => time(),
    ];
    if ($deleted && $record->user_cleanup_status === 'pending') {
        $updates += [
            'user_cleanup_status' => 'skipped',
            'user_cleanup_message' => 'User cleanup is handled by the separate scheduled task.',
        ];
    }
    $DB->update_record('course_migrator', $updates);
    $success = $deleted && $recycledeleted && !empty($cleanup['temp_cleanup']['success']);
    return [
        'success' => $success,
        'message' => $success ? 'Backup transferred and verified. Origin cleanup completed.'
            : 'Backup transferred and verified. Check the Migration Report for Origin cleanup errors.',
    ];
}
