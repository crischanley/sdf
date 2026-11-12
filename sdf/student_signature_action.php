<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);
if (($_SESSION['user']['user_type'] ?? '') !== 'student') {
    header('Location: login.php');
    exit();
}
$token = (string)($_SESSION['csrf_token'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $token === '' || !hash_equals($token, (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    exit('Invalid security token.');
}
$userId = (int)$_SESSION['user']['user_id'];
$action = (string)($_POST['action'] ?? '');
$existingStmt = $conn->prepare('SELECT signature_path AS file_path FROM users WHERE user_id = ? LIMIT 1');
$existingStmt->bind_param('i', $userId);
$existingStmt->execute();
$existing = $existingStmt->get_result()->fetch_assoc();
$existingStmt->close();

try {
    if ($action === 'save') {
        $signatureMethod = (string)($_POST['signature_method'] ?? '');
        if ($signatureMethod === 'draw') {
            $signatureData = (string)($_POST['signature_data'] ?? '');
            if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/]+={0,2})$#', $signatureData, $matches)) {
                throw new RuntimeException('Draw your signature before saving.');
            }
            $bytes = base64_decode($matches[1], true);
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 2 * 1024 * 1024) {
                throw new RuntimeException('The drawn signature is invalid or exceeds 2 MB.');
            }
            $saved = sdf_store_signature_bytes($bytes, 'image/png');
            $auditDetails = 'Student created or replaced their saved signature by drawing it.';
            $successMessage = 'Saved signature created.';
        } elseif ($signatureMethod === 'upload') {
            $upload = $_FILES['signature_image'] ?? null;
            if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($upload['size'] ?? 0) > 2 * 1024 * 1024) {
                throw new RuntimeException('Choose a PNG or JPEG signature image under 2 MB.');
            }
            $bytes = file_get_contents($upload['tmp_name']);
            if (!is_string($bytes)) throw new RuntimeException('The signature image could not be read.');
            $saved = sdf_store_signature_bytes($bytes);
            $auditDetails = 'Student uploaded or replaced their saved signature.';
            $successMessage = 'Saved signature uploaded.';
        } else {
            throw new RuntimeException('Choose whether to draw or upload your signature.');
        }
        $stmt = $conn->prepare('UPDATE users SET signature_path = ?, signature_mime_type = ?, signature_updated_at = NOW() WHERE user_id = ?');
        $stmt->bind_param('ssi', $saved['file_path'], $saved['mime_type'], $userId);
        $stmt->execute();
        $stmt->close();
        sdf_release_audit($conn, null, $userId, 'saved_signature_updated', $auditDetails);
        if ($existing) {
            $oldPath = sdf_signature_path_is_private((string)$existing['file_path']);
            if ($oldPath) @unlink($oldPath);
        }
        $_SESSION['profile_notice'] = $successMessage;
        $_SESSION['profile_notice_type'] = 'success';
    } elseif ($action === 'remove') {
        if ($existing) {
            $stmt = $conn->prepare('UPDATE users SET signature_path = NULL, signature_mime_type = NULL, signature_updated_at = NULL WHERE user_id = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
            $oldPath = sdf_signature_path_is_private((string)$existing['file_path']);
            if ($oldPath) @unlink($oldPath);
            sdf_release_audit($conn, null, $userId, 'saved_signature_removed', 'Student removed their current saved signature.');
        }
        $_SESSION['profile_notice'] = 'Saved signature removed.';
        $_SESSION['profile_notice_type'] = 'success';
    } else {
        throw new RuntimeException('Unknown signature action.');
    }
} catch (Throwable $e) {
    $_SESSION['profile_notice'] = 'Signature update failed: ' . $e->getMessage();
    $_SESSION['profile_notice_type'] = 'error';
}
header('Location: profile.php');
exit();
