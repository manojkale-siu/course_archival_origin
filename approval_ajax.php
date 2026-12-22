<?php
// Director-only AJAX endpoint for the separate approval revocation dialog.

use local_coursemigrator_origin\access;
use local_coursemigrator_origin\approvals;

define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

require_login();
if (!access::is_director()) {
    access::deny('directoraccessdenied', true);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$component = 'local_coursemigrator_origin';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
require_sesskey();

$action = required_param('action', PARAM_ALPHA);
try {
    switch ($action) {
        case 'list':
            $response = approvals::listing();
            break;
        case 'revoke':
            $ids = array_values(array_unique(optional_param_array('approvalids', [], PARAM_INT)));
            $ids = array_filter($ids, static function (int $id): bool {
                return $id > 0;
            });
            if (!$ids) {
                http_response_code(400);
                $response = ['message' => get_string('revokeselect', $component)];
                break;
            }
            $count = approvals::revoke($ids, (int)$USER->id);
            $response = ['message' => get_string($count ? 'revokedcount' : 'revokenone', $component, $count)];
            break;
        default:
            http_response_code(400);
            $response = ['message' => get_string('invalidrequest', 'error')];
    }
} catch (Throwable $e) {
    error_log('[Course Migrator] Approval ' . $action . ' failed: ' . $e->getMessage());
    http_response_code(500);
    $response = ['message' => get_string($action === 'revoke' ? 'revokefailed' : 'approvalsloadfailed', $component)];
}
echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
