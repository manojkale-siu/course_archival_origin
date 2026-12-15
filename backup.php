<?php
// Queue an approved migration even for clients using the old backup endpoint.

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
$queued = \local_coursemigrator_origin\migration_queue::enqueue($courseid, (int)$USER->id);
echo json_encode(['success' => $queued, 'message' => $queued ? 'Migration queued.' : 'Course is not approved or eligible.']);
