<?php
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--apply') {
    fwrite(STDERR, "Run from the project root with: php migrations/20261029_keep_core_tables.php --apply\n");
    exit(2);
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/elogbook.php';
sdf_ensure_elogbook_schema($conn);

function sdf_migration_table_exists(mysqli $conn, string $table): bool {
    $safe = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '$safe'");
    return $result && $result->num_rows > 0;
}

function sdf_migration_decode_events(?string $json): array {
    if ($json === null || $json === '') return [];
    $events = json_decode($json, true);
    return is_array($events) ? $events : [];
}

function sdf_migration_write_events(mysqli $conn, string $table, string $column, int $id, array $events): void {
    if (!in_array($table, ['logbook', 'requests', 'users'], true)
        || !in_array($column, ['audit_log', 'signature_audit_log'], true)) {
        throw new RuntimeException('Invalid audit migration target.');
    }
    $primaryKey = $table === 'logbook' ? 'log_id' : ($table === 'requests' ? 'request_id' : 'user_id');
    $json = json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) throw new RuntimeException('Could not encode audit records.');
    $sql = "UPDATE `$table` SET `$column` = ? WHERE `$primaryKey` = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('si', $json, $id);
    $stmt->execute();
    if ($stmt->affected_rows < 0) throw new RuntimeException('Could not save migrated audit records.');
    $stmt->close();
}

$conn->begin_transaction();
try {
    if (sdf_migration_table_exists($conn, 'student_signatures')) {
        $result = $conn->query('SELECT user_id, file_path, mime_type, created_at, updated_at FROM student_signatures ORDER BY signature_id');
        $stmt = $conn->prepare('UPDATE users SET signature_path = ?, signature_mime_type = ?, signature_updated_at = ? WHERE user_id = ? AND signature_path IS NULL');
        while ($signature = $result->fetch_assoc()) {
            $updatedAt = $signature['updated_at'] ?: $signature['created_at'];
            $userId = (int)$signature['user_id'];
            $stmt->bind_param('sssi', $signature['file_path'], $signature['mime_type'], $updatedAt, $userId);
            $stmt->execute();
        }
        $stmt->close();
    }

    if (sdf_migration_table_exists($conn, 'release_audit_logs')) {
        $result = $conn->query('SELECT audit_id, request_id, actor_user_id, action, details, created_at FROM release_audit_logs ORDER BY audit_id');
        while ($audit = $result->fetch_assoc()) {
            $event = [
                'actor_user_id' => $audit['actor_user_id'] === null ? null : (int)$audit['actor_user_id'],
                'action' => (string)$audit['action'],
                'details' => (string)($audit['details'] ?? ''),
                'created_at' => (string)$audit['created_at'],
            ];
            if ($audit['request_id'] !== null) {
                $requestId = (int)$audit['request_id'];
                $logStmt = $conn->prepare('SELECT log_id, audit_log FROM logbook WHERE request_id = ? ORDER BY log_id DESC LIMIT 1');
                $logStmt->bind_param('i', $requestId);
                $logStmt->execute();
                $log = $logStmt->get_result()->fetch_assoc();
                $logStmt->close();
                if ($log) {
                    $events = sdf_migration_decode_events($log['audit_log'] ?? null);
                    $events[] = $event;
                    sdf_migration_write_events($conn, 'logbook', 'audit_log', (int)$log['log_id'], $events);
                } else {
                    $requestStmt = $conn->prepare('SELECT audit_log FROM requests WHERE request_id = ? LIMIT 1');
                    $requestStmt->bind_param('i', $requestId);
                    $requestStmt->execute();
                    $request = $requestStmt->get_result()->fetch_assoc();
                    $requestStmt->close();
                    if ($request) {
                        $events = sdf_migration_decode_events($request['audit_log'] ?? null);
                        $events[] = $event;
                        sdf_migration_write_events($conn, 'requests', 'audit_log', $requestId, $events);
                    }
                }
            } elseif ($audit['actor_user_id'] !== null) {
                $userId = (int)$audit['actor_user_id'];
                $userStmt = $conn->prepare('SELECT signature_audit_log FROM users WHERE user_id = ? LIMIT 1');
                $userStmt->bind_param('i', $userId);
                $userStmt->execute();
                $user = $userStmt->get_result()->fetch_assoc();
                $userStmt->close();
                if ($user) {
                    $events = sdf_migration_decode_events($user['signature_audit_log'] ?? null);
                    $events[] = $event;
                    sdf_migration_write_events($conn, 'users', 'signature_audit_log', $userId, $events);
                }
            }
        }
    }
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    fwrite(STDERR, 'Data copy failed; source tables were kept. ' . $error->getMessage() . "\n");
    exit(1);
}

$tablesToDrop = [
    'notifications',
    'sms_notifications',
    'sms_logs',
    'customer_satisfaction_survey',
    'customer_satisfaction_surveys',
    'student_signatures',
    'release_audit_logs',
];
foreach ($tablesToDrop as $table) {
    if (sdf_migration_table_exists($conn, $table)) $conn->query("DROP TABLE `$table`");
}

$result = $conn->query('SHOW TABLES');
$remaining = [];
while ($row = $result->fetch_row()) $remaining[] = $row[0];
sort($remaining);
$expected = ['logbook', 'requests', 'transactions', 'users'];
if ($remaining !== $expected) {
    fwrite(STDERR, 'Tables were removed, but the database has additional tables: ' . implode(', ', $remaining) . "\n");
    exit(1);
}
echo "Migration complete. Remaining tables: " . implode(', ', $remaining) . "\n";
