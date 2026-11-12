<?php

function sdf_ensure_elogbook_schema(mysqli $conn): void {
    $logbookColumns = [
        'recipient_name' => "ALTER TABLE logbook ADD COLUMN recipient_name VARCHAR(150) DEFAULT NULL",
        'recipient_type' => "ALTER TABLE logbook ADD COLUMN recipient_type ENUM('student','representative') DEFAULT NULL",
        'verification_method' => "ALTER TABLE logbook ADD COLUMN verification_method VARCHAR(80) DEFAULT NULL",
        'acknowledgement_text' => "ALTER TABLE logbook ADD COLUMN acknowledgement_text TEXT DEFAULT NULL",
        'signature_source' => "ALTER TABLE logbook ADD COLUMN signature_source ENUM('saved','fresh') DEFAULT NULL",
        'signature_path' => "ALTER TABLE logbook ADD COLUMN signature_path VARCHAR(255) DEFAULT NULL",
        'reference_number' => "ALTER TABLE logbook ADD COLUMN reference_number VARCHAR(40) DEFAULT NULL",
        'acknowledged_at' => "ALTER TABLE logbook ADD COLUMN acknowledged_at DATETIME DEFAULT NULL",
        'staff_user_id' => "ALTER TABLE logbook ADD COLUMN staff_user_id INT DEFAULT NULL",
        'audit_log' => "ALTER TABLE logbook ADD COLUMN audit_log LONGTEXT DEFAULT NULL",
    ];
    foreach ($logbookColumns as $column => $sql) {
        if (!sdf_column_exists($conn, 'logbook', $column)) $conn->query($sql);
    }
    // Keep the existing signature source field and allow uploaded release signatures.
    $sourceColumn = $conn->query("SHOW COLUMNS FROM logbook LIKE 'signature_source'")->fetch_assoc();
    if ($sourceColumn && !str_contains((string)$sourceColumn['Type'], "'uploaded'")) {
        $conn->query("ALTER TABLE logbook MODIFY COLUMN signature_source ENUM('saved','fresh','uploaded') DEFAULT NULL");
    }
    $userColumns = [
        'signature_path' => "ALTER TABLE users ADD COLUMN signature_path VARCHAR(255) DEFAULT NULL",
        'signature_mime_type' => "ALTER TABLE users ADD COLUMN signature_mime_type VARCHAR(40) DEFAULT NULL",
        'signature_updated_at' => "ALTER TABLE users ADD COLUMN signature_updated_at DATETIME DEFAULT NULL",
        'signature_audit_log' => "ALTER TABLE users ADD COLUMN signature_audit_log LONGTEXT DEFAULT NULL",
    ];
    foreach ($userColumns as $column => $sql) {
        if (!sdf_column_exists($conn, 'users', $column)) $conn->query($sql);
    }
    if (!sdf_column_exists($conn, 'requests', 'audit_log')) {
        $conn->query("ALTER TABLE requests ADD COLUMN audit_log LONGTEXT DEFAULT NULL");
    }

    $storage = sdf_signature_storage_dir();
    if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
        throw new RuntimeException('Private signature storage could not be created.');
    }
    $denyFile = $storage . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($denyFile)) file_put_contents($denyFile, "Require all denied\nOptions -Indexes\n", LOCK_EX);
    $indexFile = $storage . DIRECTORY_SEPARATOR . 'index.php';
    if (!is_file($indexFile)) file_put_contents($indexFile, "<?php http_response_code(404); exit;\n", LOCK_EX);
}

function sdf_signature_storage_dir(): string {
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'signatures';
}

function sdf_store_signature_bytes(string $bytes, string $expectedMime = ''): array {
    if ($bytes === '' || strlen($bytes) > 2 * 1024 * 1024) throw new RuntimeException('Signature image must be under 2 MB.');
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($bytes);
    if (!in_array($mime, ['image/png', 'image/jpeg'], true) || ($expectedMime !== '' && $mime !== $expectedMime)) {
        throw new RuntimeException('Use a valid PNG or JPEG signature image.');
    }
    $imageInfo = @getimagesizefromstring($bytes);
    if (!$imageInfo || $imageInfo[0] > 2400 || $imageInfo[1] > 1200 || $imageInfo[0] < 2 || $imageInfo[1] < 2) {
        throw new RuntimeException('The signature image dimensions are invalid.');
    }
    $extension = $mime === 'image/png' ? 'png' : 'jpg';
    $filename = bin2hex(random_bytes(24)) . '.' . $extension;
    $path = sdf_signature_storage_dir() . DIRECTORY_SEPARATOR . $filename;
    if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) throw new RuntimeException('Signature image could not be saved.');
    @chmod($path, 0600);
    return ['file_path' => 'storage/private/signatures/' . $filename, 'mime_type' => $mime, 'absolute_path' => $path];
}

function sdf_signature_path_is_private(string $relativePath): ?string {
    $relativePath = trim($relativePath);
    if (!preg_match('#^storage/private/signatures/[a-f0-9]{48}\.(?:png|jpg)$#', $relativePath)) return null;
    $base = realpath(sdf_signature_storage_dir());
    $file = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if ($base === false || $file === false || !is_file($file)) return null;
    if (stripos($file, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0) return null;
    return $file;
}

function sdf_release_audit(mysqli $conn, ?int $requestId, ?int $actorId, string $action, string $details = ''): void {
    $event = json_encode([
        'actor_user_id' => $actorId,
        'action' => $action,
        'details' => $details,
        'created_at' => date('Y-m-d H:i:s'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($event === false) throw new RuntimeException('Could not encode the release audit event.');
    if ($requestId !== null) {
        $stmt = $conn->prepare("UPDATE logbook SET audit_log = JSON_ARRAY_APPEND(CASE WHEN JSON_VALID(audit_log) THEN audit_log ELSE JSON_ARRAY() END, '$', JSON_EXTRACT(?, '$')) WHERE request_id = ? ORDER BY log_id DESC LIMIT 1");
        $stmt->bind_param('si', $event, $requestId);
        $stmt->execute();
        $stored = $stmt->affected_rows > 0;
        $stmt->close();
        if (!$stored) {
            $stmt = $conn->prepare("UPDATE requests SET audit_log = JSON_ARRAY_APPEND(CASE WHEN JSON_VALID(audit_log) THEN audit_log ELSE JSON_ARRAY() END, '$', JSON_EXTRACT(?, '$')) WHERE request_id = ?");
            $stmt->bind_param('si', $event, $requestId);
            $stmt->execute();
            $stmt->close();
        }
        return;
    } elseif ($actorId !== null) {
        $stmt = $conn->prepare("UPDATE users SET signature_audit_log = JSON_ARRAY_APPEND(CASE WHEN JSON_VALID(signature_audit_log) THEN signature_audit_log ELSE JSON_ARRAY() END, '$', JSON_EXTRACT(?, '$')) WHERE user_id = ?");
        $stmt->bind_param('si', $event, $actorId);
    } else {
        throw new RuntimeException('An audit event needs a request or user record.');
    }
    $stmt->execute();
    $stmt->close();
}
