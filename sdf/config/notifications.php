<?php

function sdf_ensure_notifications_schema(mysqli $conn): void
{
    if (!sdf_column_exists($conn, 'users', 'notification_log')) {
        $conn->query('ALTER TABLE users ADD COLUMN notification_log LONGTEXT NULL');
    }
}

function sdf_get_user_notifications(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT notification_log FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || empty($row['notification_log'])) return [];
    $items = json_decode((string)$row['notification_log'], true);
    return is_array($items) ? $items : [];
}

function sdf_add_notification(mysqli $conn, int $userId, string $title, string $message, string $type = 'general', ?int $requestId = null): void
{
    if ($userId < 1) return;
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT notification_log FROM users WHERE user_id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) { $conn->commit(); return; }
        $items = !empty($row['notification_log']) ? json_decode((string)$row['notification_log'], true) : [];
        if (!is_array($items)) $items = [];
        array_unshift($items, [
            'notification_id' => bin2hex(random_bytes(12)),
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'request_id' => $requestId,
            'is_read' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $items = array_slice($items, 0, 100);
        $json = json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Could not encode the notification.');
        $update = $conn->prepare('UPDATE users SET notification_log = ? WHERE user_id = ?');
        $update->bind_param('si', $json, $userId);
        $update->execute();
        $update->close();
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function sdf_update_user_notifications(mysqli $conn, int $userId, string $action, ?string $notificationId = null): array
{
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT notification_log FROM users WHERE user_id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $items = $row && !empty($row['notification_log']) ? json_decode((string)$row['notification_log'], true) : [];
        if (!is_array($items)) $items = [];
        if ($action === 'clear_all') $items = [];
        elseif ($action === 'mark_all_read') {
            foreach ($items as &$item) $item['is_read'] = 1;
            unset($item);
        } elseif ($action === 'mark_read' && $notificationId !== null) {
            foreach ($items as &$item) if (($item['notification_id'] ?? '') === $notificationId) $item['is_read'] = 1;
            unset($item);
        }
        $json = json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Could not encode notifications.');
        $update = $conn->prepare('UPDATE users SET notification_log = ? WHERE user_id = ?');
        $update->bind_param('si', $json, $userId);
        $update->execute();
        $update->close();
        $conn->commit();
        return $items;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function sdf_build_document_status_notification(string $status, string $document, ?string $holdReason = null, ?string $scheduledRelease = null): array
{
    $document = trim($document) !== '' ? trim($document) : 'your document';
    $holdReason = trim((string)$holdReason);
    $scheduledRelease = trim((string)$scheduledRelease);

    switch ($status) {
        case 'Ready for Release':
            $scheduledReleaseText = 'to be confirmed';
            if ($scheduledRelease !== '') {
                $scheduledTimestamp = strtotime($scheduledRelease);
                if ($scheduledTimestamp !== false) {
                    $scheduledReleaseText = date('F j, Y', $scheduledTimestamp) . ' at ' . date('g:i A', $scheduledTimestamp);
                }
            }
            return [
                'Document Ready for Release',
                'Good news! Your request for ' . $document . ' is now Ready for Release. You may claim your requested documents on ' . $scheduledReleaseText . ' at the Registrar\'s Office. Before claiming your documents, please complete the Client Satisfaction Measurement (CSM) Survey by scanning the QR code on your dashboard. After completing the survey, take a screenshot as proof of completion. Please bring your Student ID or a valid government-issued ID and prepare the necessary requirements for your requested documents. Kindly follow the Registrar\'s instructions, as requirements may vary depending on the type of document requested.',
            ];
        case 'On-Hold':
            $reasonText = $holdReason !== '' ? $holdReason : 'Please check your StudentDocuFlow account for the reason and instructions.';
            return [
                'Document Request On-Hold',
                'Hello! Your ' . $document . ' request is currently On-Hold. Reason: ' . $reasonText . ' Please follow the instructions in your StudentDocuFlow account to address this before processing can continue. If you need assistance or clarification, contact the Registrar\'s Office. Thank you for your patience and understanding.',
            ];
        case 'Released':
            return [
                'Document Successfully Released',
                'Congratulations! Your ' . $document . ' has been successfully Released by the Registrar\'s Office. Please follow any collection or completion instructions provided by the Registrar. We hope everything goes smoothly with your next steps.',
            ];
        case 'Pending':
            return [
                'Document Request Pending',
                'Hello! Your ' . $document . ' request has been successfully submitted and is currently Pending. The Registrar\'s Office will review your request. Please monitor your StudentDocuFlow account for status updates and any additional instructions.',
            ];
        default:
            return [
                'Document Request ' . $status,
                'Your ' . $document . ' request status is now ' . $status . '.',
            ];
    }
}
