<?php
// Start an approved course backup and initial HTTPS transfer.

require_once(__DIR__ . '/../../config.php');
require_login();
\local_coursemigrator_origin\access::require_management(true);
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST request is required.']);
    exit;
}
require_sesskey();
$courseid = required_param('courseid', PARAM_INT);
// Allow report requests and let the active migration finish if the browser disconnects.
\core\session\manager::write_close();
ignore_user_abort(true);

try {
    $result = \local_coursemigrator_origin\migration_queue::start_https($courseid, (int)$USER->id);
} catch (Throwable $e) {
    error_log('[Course Migrator] Course ' . $courseid . ': ' . $e->getMessage());
    $result = ['success' => false, 'message' => 'Course migration could not start. Check the Moodle error log.'];
}
echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
