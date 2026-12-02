<?php

declare(strict_types=1);

require_once __DIR__ . '/../../dbconnection.inc.php';
require_once __DIR__ . '/../../core/components/security/config_session.inc.php';
require_once __DIR__ . '/../../core/components/security/router.inc.php';
require_once __DIR__ . '/../../core/components/security/access_control.inc.php';
require_once __DIR__ . '/../../core/components/helpers/sql_error_log_helper.inc.php';
require_once __DIR__ . '/../../core/components/redirects/redirect_config.inc.php';

header('Content-Type: application/json; charset=utf-8');

if (!AccessControl::canAccessSqlErrorLogs()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$token = (string) ($_POST['token'] ?? '');
if ($token === '' || !isset($_SESSION['token']) || !hash_equals((string) $_SESSION['token'], $token)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid token']);
    exit;
}

$action = strtolower(trim((string) ($_POST['action'] ?? 'mark_viewed')));
if ($action !== 'mark_viewed') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    exit;
}

$viewedBy = (string) ($_SESSION['logged_user_emp_name'] ?? 'System Admin');
$updated = sql_error_logs_mark_viewed($pdo, $viewedBy);

echo json_encode([
    'ok' => true,
    'marked' => $updated,
    'unread' => sql_error_logs_unread_count($pdo),
]);
