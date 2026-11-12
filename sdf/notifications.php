<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/notifications.php';
if (!isset($_SESSION['user']['user_id']) || ($_SESSION['user']['user_type'] ?? '') !== 'student') {
    http_response_code(401);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
sdf_ensure_notifications_schema($conn);
$userId = (int)$_SESSION['user']['user_id'];
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    if ($sessionToken === '' || !hash_equals($sessionToken, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Invalid security token.']);
        exit;
    }
    $action = (string)($_POST['action'] ?? 'mark_read');
    $notificationId = isset($_POST['notification_id']) ? (string)$_POST['notification_id'] : null;
    if (!in_array($action, ['mark_all_read', 'clear_all', 'mark_read'], true)
        || ($action === 'mark_read' && ($notificationId === null || !preg_match('/^[a-f0-9]{24}$/', $notificationId)))) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid notification action.']);
        exit;
    }
    $items = sdf_update_user_notifications($conn, $userId, $action, $notificationId);
} else {
    $items = sdf_get_user_notifications($conn, $userId);
}
$unreadCount = count(array_filter($items, static fn($item) => empty($item['is_read'])));
echo json_encode(['unread_count' => $unreadCount, 'notifications' => array_slice($items, 0, 20)], JSON_UNESCAPED_UNICODE);
