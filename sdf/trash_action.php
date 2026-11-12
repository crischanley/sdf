<?php
session_start();
include 'config/db.php';
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);

if (!isset($_SESSION['user']) || ($_SESSION['user']['user_type'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Unauthorized Access');
}

function sdf_permanently_delete_requests(mysqli $conn, array $requestIds): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn($id) => $id > 0)));
    if (!$ids) throw new RuntimeException('No valid requests were selected.');
    $idsList = implode(',', $ids);
    $receiptFiles = [];
    $signaturePaths = [];

    $receiptRows = $conn->query("SELECT r.request_id, r.receipt AS request_receipt, t.receipt AS transaction_receipt FROM requests r LEFT JOIN transactions t ON t.request_id = r.request_id WHERE r.request_id IN ($idsList)");
    while ($row = $receiptRows->fetch_assoc()) {
        $receiptFiles[] = [(int)$row['request_id'], $row['request_receipt'] ?? '', $row['transaction_receipt'] ?? ''];
    }
    $signatureRows = $conn->query("SELECT signature_path FROM logbook WHERE request_id IN ($idsList) AND signature_path IS NOT NULL AND signature_path <> ''");
    while ($row = $signatureRows->fetch_assoc()) $signaturePaths[] = (string)$row['signature_path'];

    $conn->begin_transaction();
    try {
        $conn->query("DELETE FROM transactions WHERE request_id IN ($idsList)");
        $conn->query("DELETE FROM logbook WHERE request_id IN ($idsList)");
        $conn->query("DELETE FROM requests WHERE request_id IN ($idsList)");
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }

    foreach ($receiptFiles as [$requestId, $requestReceipt, $transactionReceipt]) {
        sdf_delete_request_receipt_files($requestId, [$requestReceipt, $transactionReceipt]);
    }
    foreach (array_unique($signaturePaths) as $relativePath) {
        $filePath = sdf_signature_path_is_private($relativePath);
        if ($filePath === null) continue;
        $check = $conn->prepare('SELECT (SELECT COUNT(*) FROM logbook WHERE signature_path = ?) + (SELECT COUNT(*) FROM users WHERE signature_path = ?) AS refs');
        $check->bind_param('ss', $relativePath, $relativePath);
        $check->execute();
        $stillReferenced = (int)$check->get_result()->fetch_assoc()['refs'] > 0;
        $check->close();
        if (!$stillReferenced) @unlink($filePath);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string)$_POST['action'];
    $from = ($_POST['from'] ?? 'admin.php') === 'trash.php' ? 'trash.php' : 'admin.php';
    $ids = $_POST['request_ids'] ?? [];
    if (!is_array($ids)) $ids = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));

    if (!$ids) {
        header('Location: ' . $from . '?error=empty');
        exit();
    }
    $idsList = implode(',', $ids);

    if ($action === 'trash_multiple') {
        $lockedRow = $conn->query("SELECT COUNT(DISTINCT r.request_id) AS total FROM requests r JOIN logbook l ON l.request_id = r.request_id WHERE l.acknowledged_at IS NOT NULL AND r.request_id IN ($idsList)")->fetch_assoc();
        $completedReleaseCount = (int)($lockedRow['total'] ?? 0);
        $conn->query("UPDATE requests SET deleted_at = NOW() WHERE request_id IN ($idsList) AND deleted_at IS NULL");
        if ($conn->affected_rows > 0) {
            header('Location: ' . $from . '?delete=success&trashed_release_records=' . $completedReleaseCount);
        } else {
            header('Location: ' . $from . '?error=trash_failed');
        }
        exit();
    }

    if ($action === 'restore_multiple') {
        $conn->query("UPDATE requests SET deleted_at = NULL WHERE request_id IN ($idsList)");
        header('Location: trash.php?restore=success');
        exit();
    }

    if ($action === 'delete_permanent_multiple') {
        try {
            sdf_permanently_delete_requests($conn, $ids);
            header('Location: trash.php?delete_perm=success');
        } catch (Throwable $error) {
            error_log('Permanent request deletion failed: ' . $error->getMessage());
            header('Location: trash.php?error=db');
        }
        exit();
    }

    header('Location: ' . $from . '?error=invalid_action');
    exit();
}

if (isset($_GET['id'], $_GET['action'])) {
    $id = (int)$_GET['id'];
    $action = (string)$_GET['action'];
    $from = ($_GET['from'] ?? 'admin.php') === 'trash.php' ? 'trash.php' : 'admin.php';
    if ($id < 1) {
        header('Location: ' . $from . '?error=empty');
        exit();
    }

    if ($action === 'trash' || $action === 'restore') {
        $deletedAt = $action === 'trash' ? date('Y-m-d H:i:s') : null;
        $stmt = $conn->prepare('UPDATE requests SET deleted_at = ? WHERE request_id = ?');
        $stmt->bind_param('si', $deletedAt, $id);
        $stmt->execute();
        $stmt->close();
        header('Location: ' . ($action === 'trash' ? $from . '?delete=success' : 'trash.php?restore=success'));
        exit();
    }

    if ($action === 'delete') {
        try {
            sdf_permanently_delete_requests($conn, [$id]);
            header('Location: trash.php?delete_perm=success');
        } catch (Throwable $error) {
            error_log('Permanent request deletion failed: ' . $error->getMessage());
            header('Location: trash.php?error=db');
        }
        exit();
    }
}

header('Location: admin.php');
exit();
?>
