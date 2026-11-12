<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);
if (($_SESSION['user']['user_type'] ?? '') !== 'admin') { header('Location: login.php'); exit(); }
$requestId = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT);
if (!$requestId) { http_response_code(400); exit('Invalid request.'); }
$stmt = $conn->prepare('SELECT audit_log FROM logbook WHERE request_id = ? ORDER BY log_id DESC LIMIT 1');
$stmt->bind_param('i', $requestId);
$stmt->execute();
$auditRow = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$auditRow || empty($auditRow['audit_log'])) {
    $requestAuditStmt = $conn->prepare('SELECT audit_log FROM requests WHERE request_id = ? LIMIT 1');
    $requestAuditStmt->bind_param('i', $requestId);
    $requestAuditStmt->execute();
    $auditRow = $requestAuditStmt->get_result()->fetch_assoc();
    $requestAuditStmt->close();
}
$events = [];
if ($auditRow && is_string($auditRow['audit_log'] ?? null)) {
    $decodedEvents = json_decode($auditRow['audit_log'], true);
    if (is_array($decodedEvents)) {
        $userRows = $conn->query('SELECT user_id, name FROM users')->fetch_all(MYSQLI_ASSOC);
        $userNames = [];
        foreach ($userRows as $userRow) $userNames[(int)$userRow['user_id']] = (string)$userRow['name'];
        foreach ($decodedEvents as $event) {
            if (!is_array($event)) continue;
            $actorId = (int)($event['actor_user_id'] ?? 0);
            $events[] = [
                'action' => (string)($event['action'] ?? 'audit_event'),
                'details' => (string)($event['details'] ?? ''),
                'created_at' => (string)($event['created_at'] ?? ''),
                'actor_name' => $userNames[$actorId] ?? 'System',
            ];
        }
        usort($events, static fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>E-Logbook Audit History</title><link rel="stylesheet" href="assets/style.css?v=20261029-reverted-ui"><style>body{display:block;padding:24px;background:#eee;color:#111}.audit-card{max-width:900px;margin:24px auto;padding:24px;background:#fff;border:3px solid #000;box-shadow:8px 8px #000}.audit-event{padding:14px 0;border-bottom:1px solid #bbb;overflow-wrap:anywhere}.audit-event:last-child{border-bottom:0}pre{white-space:pre-wrap;overflow-wrap:anywhere}a{font-weight:800}</style></head><body><main class="audit-card"><h1>E-Logbook Audit History</h1><p>Request #<?= (int)$requestId ?>. Original release entries remain unchanged; corrections are appended here.</p><p><a href="logbook.php">Back to E-Logbook</a></p><?php if (!$events): ?><p>No audit events found.</p><?php endif; ?><?php foreach ($events as $event): ?><section class="audit-event"><strong><?= htmlspecialchars(str_replace('_', ' ', (string)$event['action'])) ?></strong><br><small><?= htmlspecialchars((string)($event['actor_name'] ?? 'System')) ?> Â· <?= htmlspecialchars((string)$event['created_at']) ?></small><pre><?= htmlspecialchars((string)$event['details']) ?></pre></section><?php endforeach; ?></main></body></html>
