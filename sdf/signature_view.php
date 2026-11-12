<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);
$role = (string)($_SESSION['user']['user_type'] ?? '');
$sessionUserId = (int)($_SESSION['user']['user_id'] ?? 0);
if (!in_array($role, ['admin', 'student'], true) || $sessionUserId <= 0) {
    http_response_code(403);
    exit();
}
$type = (string)($_GET['type'] ?? '');
$row = null;
if ($type === 'profile') {
    $ownerId = (int)($_GET['user_id'] ?? 0);
    if ($role !== 'admin' && $ownerId !== $sessionUserId) { http_response_code(403); exit(); }
    $stmt = $conn->prepare('SELECT signature_path AS file_path, signature_mime_type AS mime_type FROM users WHERE user_id = ? AND signature_path IS NOT NULL LIMIT 1');
    $stmt->bind_param('i', $ownerId);
} elseif ($type === 'release') {
    $logId = (int)($_GET['log_id'] ?? 0);
    $stmt = $conn->prepare("SELECT signature_path AS file_path, 'image/png' AS mime_type, user_id FROM logbook WHERE log_id = ? LIMIT 1");
    $stmt->bind_param('i', $logId);
} else {
    http_response_code(404);
    exit();
}
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$row || ($type === 'release' && $role !== 'admin' && (int)$row['user_id'] !== $sessionUserId)) { http_response_code(404); exit(); }
$path = sdf_signature_path_is_private((string)$row['file_path']);
if (!$path) { http_response_code(404); exit(); }
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($path);
if (!in_array($mime, ['image/png', 'image/jpeg'], true)) { http_response_code(404); exit(); }
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($path);
exit();
