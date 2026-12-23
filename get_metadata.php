<?php
// get_metadata.php

/**
 * Course Archival & Cleanup Manager - Metadata Handler
 *
 * Responsibilities:
 * - Validate the selected course IDs and Moodle session key.
 * - Collect course, enrolment, file, activity, attendance, and feedback counts.
 * - Build the course category hierarchy and institute information.
 * - Insert or update migration records in the course_migrator table.
 * - Return metadata and migration IDs as JSON to the frontend.
 *
 * Related files: index.php, ajax.php, backup.php.
 */

use local_coursemigrator_origin\access;

require_once(__DIR__ . '/../../config.php');

require_login();
access::require_management(true);

global $DB, $CFG, $USER;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

/**
 * Return a JSON response.
 */
function metadata_json_response(array $data, int $httpcode = 200): void {
    http_response_code($httpcode);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/**
 * Collect metadata counts for one course.
 * Every returned metadata value is an integer.
 */
require_once(__DIR__ . '/course_statistics.php');

// error_log('COLUMNS: ' . implode(',', array_keys($DB->get_columns('course_migrator'))));

try {

    $rawinput = file_get_contents('php://input');
    $input = json_decode($rawinput, true);

    if (
        !is_array($input) ||
        empty($input['courseids']) ||
        !is_array($input['courseids'])
    ) {
        metadata_json_response(['success' => false], 400);
    }

    if (
        empty($input['sesskey']) ||
        !confirm_sesskey($input['sesskey'])
    ) {
        metadata_json_response(['success' => false], 403);
    }

    $courseids = array_values(array_unique(array_filter(
        array_map('intval', $input['courseids']),
        static function ($id) {
            return $id > SITEID;
        }
    )));

    if (!$courseids) {
        metadata_json_response(['success' => false], 400);
    }

    // Use the actual origin table: course_migrator.
    $table = 'course_migrator';
    
    
    if (!$DB->get_manager()->table_exists(new xmldb_table($table))) {
        metadata_json_response([
            'success' => false,
            'message' => 'The Course Migrator database table has not been created. Please configure the Course Migrator component before proceeding.'
        ], 500);
    }

    $results = [];

    foreach ($courseids as $courseid) {
        $course = $DB->get_record(
            'course',
            ['id' => $courseid],
            'id,fullname,shortname,category',
            IGNORE_MISSING
        );

        if (!$course) {
            continue;
        }

        // Calculate counts and encode only the count keys into JSON.
        $counts = get_course_metadata_counts($courseid);

        $metadatajson = json_encode(
            $counts,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($metadatajson === false) {
            throw new coding_exception('Failed to encode course metadata JSON.');
        }
        
        //remove this later
        // {
        // // DEBUG: Confirm the metadata JSON before saving.
        // error_log('[CourseMigrator] Course ID: ' . $courseid);
        // error_log('[CourseMigrator] Encoded metadata JSON: ' . $metadatajson);
        // error_log('[CourseMigrator] Target table: ' . $table);
        // }

        // Build category hierarchy from the course's category ancestors.
        $categorynames = [];
        $categoryid = (int)$course->category;

        while ($categoryid > 0) {
            $category = $DB->get_record(
                'course_categories',
                ['id' => $categoryid],
                'id,name,parent',
                IGNORE_MISSING
            );

            if (!$category) {
                break;
            }

            array_unshift($categorynames, $category->name);
            $categoryid = (int)$category->parent;
        }

        // Institute name is taken from the fixed source course ID 1.
        $institute = '';

        $institutecourse = $DB->get_record(
            'course',
            ['id' => 1],
            'fullname',
            IGNORE_MISSING
        );

        if ($institutecourse) {
            $institute = trim($institutecourse->fullname);
        }

        // Match the existing record by origin course ID.
        $existing = $DB->get_record(
            $table,
            ['source_course_id' => $courseid],
            'id, backup_status, mbz_filename, source_snapshot',
            IGNORE_MULTIPLE
        );

        $now = time();

        if ($existing) {
            // Update metadata and course information on the existing record.
            $recorddata = [
                'id' => $existing->id,
                'source_course_id' => $course->id,
                'source_course_fullname' => $course->fullname,
                'source_course_shortname' => $course->shortname,
                'course_metadata_json' => $metadatajson,
                'institute' => $institute,
                'program' => $categorynames[0] ?? '',
                'batch' => $categorynames[1] ?? '',
                'semester' => $categorynames[2] ?? '',
                'specialization' => $categorynames[3] ?? '',
                'updated_at' => $now,
            ];

            // Pass the complete, explicitly defined record directly to Moodle DML.
            // This ensures course_metadata_json is not dropped by column-key filtering.
            // Keep saved backup statistics paired with the original backup.
            if ($existing->backup_status !== 'success' && empty($existing->mbz_filename) && empty($existing->source_snapshot)) {
                $DB->update_record($table, (object)$recorddata);
            }
            $migrationid = (int)$existing->id;
            
            
            //remove this later
            // {
            // // DEBUG: Read back the value after updating.
            // $savedrecord = $DB->get_record(
            //     $table,
            //     ['id' => $migrationid],
            //     'id,source_course_id,course_metadata_json',
            //     MUST_EXIST
            // );
            
            // error_log('[CourseMigrator] Updated migration ID: ' . $migrationid);
            // error_log('[CourseMigrator] Saved metadata JSON: ' . var_export($savedrecord->course_metadata_json, true));
            // }
            

        } else {
            // Insert a new migration record with the metadata JSON.
            $recorddata = [
                'source_course_id' => $course->id,
                'source_course_fullname' => $course->fullname,
                'source_course_shortname' => $course->shortname,
                'course_metadata_json' => $metadatajson,
                'institute' => $institute,
                'program' => $categorynames[0] ?? '',
                'batch' => $categorynames[1] ?? '',
                'semester' => $categorynames[2] ?? '',
                'specialization' => $categorynames[3] ?? '',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            // Include course_metadata_json explicitly when creating the record.
            $migrationid = (int)$DB->insert_record(
                $table,
                (object)$recorddata
            );
            
            //remove this later.
            // {
            // // DEBUG: Read back the value after inserting.
            // $savedrecord = $DB->get_record(
            //     $table,
            //     ['id' => $migrationid],
            //     'id,source_course_id,course_metadata_json',
            //     MUST_EXIST
            // );
            
            // error_log('[CourseMigrator] Inserted migration ID: ' . $migrationid);
            // error_log('[CourseMigrator] Saved metadata JSON: ' . var_export($savedrecord->course_metadata_json, true));
            // }
            
        }

        $results[] = [
            'courseid' => (int)$courseid,
            'migrationid' => $migrationid,
            'metadata' => $counts,
        ];
    }

    metadata_json_response([
        'success' => true,
        'data' => $results,
    ]);

} catch (Throwable $e) {
    // Error details are not written into course_metadata_json.
    // debugging(
    //     'Course Migrator metadata collection failed: ' . $e->getMessage(),
    //     DEBUG_DEVELOPER
    // );
    
    error_log( '[Course Migrator Metadata] ' . 'User ID: ' . (int)$USER->id . ', Error: ' . $e->getMessage() );

    metadata_json_response(['success' => false], 500);
}
