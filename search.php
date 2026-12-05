<?php
/** Session-authenticated JSON for the navigation search palette. */
declare(strict_types=1);

require_once __DIR__ . '/includes/search.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

function workspace_search_reply(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    workspace_search_reply(405, ['error' => 'Use GET to search.', 'results' => []]);
}

try {
    // current_user() rechecks role/modules, active status and app-token
    // revocation. Unlike require_login(), this endpoint must reply with JSON.
    $user = current_user();
    if (!$user) workspace_search_reply(401, ['error' => 'Please sign in again.', 'results' => []]);
    if (!workspace_search_can_access($user)) {
        workspace_search_reply(403, ['error' => 'Search is not available for your modules.', 'results' => []]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $query = $_GET['q'] ?? '';
    if (!is_string($query) || !mb_check_encoding($query, 'UTF-8') || mb_strlen($query) > 100) {
        workspace_search_reply(400, ['error' => 'Enter up to 100 characters.', 'results' => []]);
    }
    workspace_search_reply(200, ['results' => workspace_search_results(db(), $user, $query)]);
} catch (Throwable $error) {
    error_log('Workspace search failed: ' . get_class($error));
    workspace_search_reply(500, ['error' => 'Search is temporarily unavailable.', 'results' => []]);
}
