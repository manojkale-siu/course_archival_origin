<?php
// Collect the six archival course metrics.

defined('MOODLE_INTERNAL') || die();

/** Count intermediate assignment PDFs that already existed at the backup cutoff. */
function coursemigrator_count_legacy_partial_files(int $courseid, int $cutoff): int {
    global $DB;

    $context = context_course::instance($courseid);
    return (int)$DB->count_records_sql(
        "SELECT COUNT(f.id)
           FROM {files} f
           JOIN {context} ctx ON ctx.id = f.contextid
          WHERE (ctx.id = :contextid OR ctx.path LIKE :contextpath)
            AND f.filename <> :directory
            AND f.component = :component AND f.filearea = :filearea
            AND f.timecreated <= :cutoffcreated AND f.timemodified <= :cutoffmodified",
        [
            'contextid' => $context->id,
            'contextpath' => $context->path . '/%',
            'directory' => '.',
            'component' => 'assignfeedback_editpdf',
            'filearea' => 'partial',
            'cutoffcreated' => $cutoff,
            'cutoffmodified' => $cutoff,
        ]
    );
}

function get_course_metadata_counts(int $courseid): array {
    global $DB;

    $context = context_course::instance($courseid);

    // 1. Active enrolled users.
    $enrolledusers = (int)$DB->count_records_sql(
        "SELECT COUNT(DISTINCT ue.userid)
           FROM {user_enrolments} ue
           JOIN {enrol} e ON e.id = ue.enrolid
           JOIN {user} u ON u.id = ue.userid
          WHERE e.courseid = :courseid
            AND e.status = 0
            AND ue.status = 0
            AND u.deleted = 0
            AND u.id <> :guestid",
        [
            'courseid' => $courseid,
            'guestid' => (int)$DB->get_field(
                'user',
                'id',
                ['username' => 'guest']
            ),
        ]
    );

    // 2. All file records in the course context and descendant contexts.
    // Includes course resources, assignment submissions and activity files.
    // $coursefiles = (int)$DB->count_records_sql(
    //     "SELECT COUNT(f.id)
    //       FROM {files} f
    //       JOIN {context} ctx ON ctx.id = f.contextid
    //       WHERE (
    //                 ctx.id = :contextid
    //                 OR ctx.path LIKE :contextpath
    //             )
    //         AND f.filename <> :directory",
    //     [
    //         'contextid' => $context->id,
    //         'contextpath' => $context->path . '/%',
    //         'directory' => '.',
    //     ]
    // );

    $coursefiles = (int)$DB->count_records_sql(
        "SELECT COUNT(f.id)
           FROM {files} f
           JOIN {context} ctx ON ctx.id = f.contextid
          WHERE (
                    ctx.id = :contextid
                    OR ctx.path LIKE :contextpath
                )
            AND f.filename <> :directory
            AND NOT (
                f.component = :editpdfcomponent
                AND f.filearea IN (:combined, :pages, :partial)
            )
            AND NOT (
                f.component = :backupcomponent
                AND f.filearea = :backuparea
            )",
        [
            'contextid' => $context->id,
            'contextpath' => $context->path . '/%',
            'directory' => '.',
            'editpdfcomponent' => 'assignfeedback_editpdf',
            'combined' => 'combined',
            'pages' => 'pages',
            'partial' => 'partial',
            'backupcomponent' => 'backup',
            'backuparea' => 'course',
        ]
    );


    // 3. Course activities excluding modules being deleted.
    $activities = (int)$DB->count_records_sql(
        "SELECT COUNT(id)
           FROM {course_modules}
          WHERE course = :courseid
            AND module <> 0
            AND deletioninprogress = 0",
        ['courseid' => $courseid]
    );

    // 4. Attendance activity and session counts.
    $attendanceactivities = 0;
    $attendancesessions = 0;

    if ($DB->get_manager()->table_exists(new xmldb_table('attendance'))) {
        $attendanceactivities = (int)$DB->count_records(
            'attendance',
            ['course' => $courseid]
        );

        $attendancesessions = (int)$DB->count_records_sql(
            "SELECT COUNT(ats.id)
               FROM {attendance_sessions} ats
               JOIN {attendance} a ON a.id = ats.attendanceid
              WHERE a.course = :courseid",
            ['courseid' => $courseid]
        );
    }

    // 5. Feedback activities.
    $feedbackactivities = 0;
    // $feedbackresponses = 0;

    if ($DB->get_manager()->table_exists(new xmldb_table('feedback'))) {
        $feedbackactivities = (int)$DB->count_records(
            'feedback',
            ['course' => $courseid]
        );

        // $feedbackresponses = (int)$DB->count_records_sql(
        //     "SELECT COUNT(fc.id)
        //       FROM {feedback_completed} fc
        //       JOIN {feedback} f ON f.id = fc.feedback
        //       WHERE f.course = :courseid",
        //     ['courseid' => $courseid]
        // );
    }

    return [
        'enrolled_users' => max(0, $enrolledusers),
        'course_files' => max(0, $coursefiles),
        'activities' => max(0, $activities),
        'attendance_activities' => max(0, $attendanceactivities),
        'attendance_sessions' => max(0, $attendancesessions),
        'feedback_activities' => max(0, $feedbackactivities),
        // 'feedback_responses' => max(0, $feedbackresponses),
    ];
}
