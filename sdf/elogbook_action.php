<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);
if (($_SESSION['user']['user_type'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Unauthorized access.');
}
$token = (string)($_SESSION['csrf_token'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $token === '' || !hash_equals($token, (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    exit('Invalid security token.');
}
$logId = filter_var($_POST['log_id'] ?? null, FILTER_VALIDATE_INT);
$correction = trim((string)($_POST['correction_note'] ?? ''));
if (!$logId || $correction === '' || mb_strlen($correction) > 2000) {
    header('Location: logbook.php?error=correction');
    exit();
}
$lookup = $conn->prepare('SELECT request_id FROM logbook WHERE log_id = ? AND acknowledged_at IS NOT NULL LIMIT 1');
$lookup->bind_param('i', $logId);
$lookup->execute();
$release = $lookup->get_result()->fetch_assoc();
$lookup->close();
if (!$release) {
    header('Location: logbook.php?error=correction');
    exit();
}
sdf_release_audit($conn, (int)$release['request_id'], (int)$_SESSION['user']['user_id'], 'release_correction_recorded', json_encode([
    'log_id' => (int)$logId,
    'correction_note' => $correction,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
header('Location: logbook.php?correction=recorded');
exit();
