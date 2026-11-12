<?php
session_start();
include "config/db.php";
require_once __DIR__ . '/config/elogbook.php';
require_once __DIR__ . '/config/notifications.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

// 1. Ensure only admin can access
if(
    !isset($_SESSION['user']) ||
    !isset($_SESSION['user']['user_type']) ||
    $_SESSION['user']['user_type'] !== 'admin'
){
    header("Location: login.php");
    exit();
}
sdf_ensure_elogbook_schema($conn);
sdf_ensure_notifications_schema($conn);

// 2. Success/Error flags
$requestEditorId = (int)($_GET['request_editor'] ?? 0);
$updateSuccess = false;
if (isset($_POST['save_changes']) || $requestEditorId > 0) {
$embedMode = $requestEditorId > 0;
$updateSuccess = false;
$updateError = (($_GET['error'] ?? '') === 'receipt_required')
    ? 'Upload the required payment receipt before setting the transaction status to Paid or Verified.'
    : '';
$readyForReleaseError = (($_GET['error'] ?? '') === 'ready_receipt_required')
    ? 'Upload the student\'s payment receipt before moving this request to Ready for Release.'
    : '';
    $workflowError = match ($_GET['error'] ?? '') {
    'workflow_required' => 'Complete the required processing and E-Logbook acknowledgement before marking this request as Released.',
    'released_on_hold' => 'A released document request cannot be placed on hold.',
    'on_hold_transaction_required' => 'An On-Hold request can only have Pending transaction status.',
    'hold_reason_required' => 'Enter the reason this request is being placed On-Hold.',
    'ready_transaction_required' => 'A Ready for Release request can only have Verified transaction status.',
    'ack_required' => 'Select at least one release verification checklist item, confirm the identity verification method, and ensure the student has a saved signature before marking the request as Released.',
    'save_failed' => 'The request could not be saved. No changes were committed; please try again.',
    default => '',
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    if ($sessionToken === '' || !hash_equals($sessionToken, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Invalid security token. Reload the request and try again.');
    }
}

function sdf_parse_datetime_local(?string $value): ?string {
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }

    foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt instanceof DateTime) {
            return $dt->format('Y-m-d H:i:s');
        }
    }

    $timestamp = strtotime($value);
    return $timestamp !== false ? date('Y-m-d H:i:s', $timestamp) : null;
}

function sdf_format_datetime_local(?string $value): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }

    $timestamp = strtotime($value);
    return $timestamp !== false ? date('Y-m-d\TH:i', $timestamp) : '';
}

function sdf_is_free_enrollment_form_only(?string $document, float $amount): bool {
    return $amount <= 0.0
        && preg_match('/^\s*Enrollment Form(?:\s*\(\s*\d+\s*cop(?:y|ies)\s*\))?\s*$/iD', (string)$document) === 1;
}

function sdf_is_paid_enrollment_form_request(?string $document, float $amount): bool {
    return $amount > 0.0
        && preg_match('/(?:^|,\s*)Enrollment Form(?:\s*\(\s*\d+\s*cop(?:y|ies)\s*\))?(?=\s*(?:,|$))/i', (string)$document) === 1;
}

// 2. Logic para sa pag-save ng changes
if(isset($_POST['save_changes'])){
    $request_id = intval($_POST['request_id']);
    $school_last_attended = trim((string)($_POST['school_last_attended'] ?? ''));
    if ($school_last_attended === '') $school_last_attended = null;
    if ($school_last_attended !== null) $school_last_attended = substr($school_last_attended, 0, 255);
    $new_status = trim((string)($_POST['status'] ?? ''));
    $transaction_status = $_POST['transaction_status'] ?? 'Pending';
    $allowed_transaction_status = ['Pending', 'Paid', 'Verified'];
    if(!in_array($transaction_status, $allowed_transaction_status, true)){
        $transaction_status = 'Pending';
    }
    $remarks = $transaction_status;
    
    $pickup_input = $_POST['release_datetime'] ?? '';
    $pickup_datetime = sdf_parse_datetime_local($pickup_input);
    $stmt_get = $conn->prepare("SELECT r.user_id, r.status, r.remarks, r.ready_at, r.released_at, r.release_date, r.document, r.amount, r.due_date, r.expected_release_at, r.receipt, r.school_last_attended, u.name AS student_name, u.student_id, u.school_last_attended AS student_school_last_attended, t.receipt AS transaction_receipt FROM requests r JOIN users u ON u.user_id = r.user_id LEFT JOIN transactions t ON t.request_id = r.request_id WHERE r.request_id = ? LIMIT 1");
    $stmt_get->bind_param("i", $request_id);
    $stmt_get->execute();
    $old_data = $stmt_get->get_result()->fetch_assoc();

    if (!$old_data) {
        $stmt_get->close();
        header('Location: admin.php?error=save_failed');
        exit();
    }

    if ($school_last_attended === null && $old_data) {
        $savedSchool = trim((string)($old_data['school_last_attended'] ?? ''));
        if ($savedSchool === '') $savedSchool = trim((string)($old_data['student_school_last_attended'] ?? ''));
        $school_last_attended = $savedSchool !== '' ? substr($savedSchool, 0, 255) : null;
    }

    if ($old_data && stripos((string)$old_data['document'], 'COG') !== false && $school_last_attended === null) {
        http_response_code(422);
        exit('Verified School Last Attended is required. Select a school or enter one under Others.');
    }

    $has_receipt = $old_data && (
        sdf_receipt_file_exists($old_data['receipt'] ?? '') ||
        sdf_receipt_file_exists($old_data['transaction_receipt'] ?? '') ||
        !empty(sdf_receipt_files_for_request_id($request_id))
    );
    $is_free_enrollment_form_only = $old_data
        && sdf_is_free_enrollment_form_only((string)($old_data['document'] ?? ''), (float)($old_data['amount'] ?? 0));
    $is_paid_enrollment_form_request = $old_data
        && sdf_is_paid_enrollment_form_request((string)($old_data['document'] ?? ''), (float)($old_data['amount'] ?? 0));
    $current_status = $old_data['status'] ?? '';
    $hold_reason = trim((string)($_POST['hold_reason'] ?? ''));
    if ($new_status === 'On-Hold' && $hold_reason === '' && $current_status === 'On-Hold') {
        $hold_reason = trim((string)($old_data['remarks'] ?? ''));
    }
    if ($new_status === 'On-Hold' && $hold_reason === '') {
        $stmt_get->close();
        header("Location: admin.php?request_editor=$request_id&error=hold_reason_required");
        exit();
    }
    if (mb_strlen($hold_reason) > 1000) $hold_reason = mb_substr($hold_reason, 0, 1000);
    $free_enrollment_ready = $is_free_enrollment_form_only
        && $new_status === 'Ready for Release'
        && $transaction_status === 'Verified';
    $free_enrollment_release = $is_free_enrollment_form_only
        && $current_status === 'Ready for Release'
        && $new_status === 'Released';
    $ready_request_release = $current_status === 'Ready for Release'
        && $new_status === 'Released';
    $valid_statuses = ['Pending', 'On-Hold', 'Ready for Release', 'Released'];
    $allowed_transitions = [
        'Pending' => ['Pending', 'Ready for Release', 'On-Hold'],
        'On-Hold' => ['On-Hold', 'Pending', 'Ready for Release'],
        'Ready for Release' => ['Ready for Release', 'Released'],
        'Released' => ['Released'],
    ];
    $allowed_transactions_by_status = [
        'Pending' => ['Pending', 'Paid', 'Verified'],
        'On-Hold' => ['Pending'],
        'Ready for Release' => ['Verified'],
        'Released' => ['Pending', 'Paid'],
    ];
    $is_valid_transition = in_array($new_status, $allowed_transitions[$current_status] ?? [], true);
    if ($current_status === 'On-Hold' && $new_status === 'Ready for Release') {
        $is_valid_transaction = $transaction_status === 'Verified';
    } elseif ($current_status === 'On-Hold' || $new_status === 'On-Hold') {
        $is_valid_transaction = $transaction_status === 'Pending';
    } elseif ($current_status === 'Ready for Release' && $new_status === 'Released') {
        $is_valid_transaction = $transaction_status === 'Paid';
    } elseif ($current_status === 'Ready for Release' || $new_status === 'Ready for Release') {
        $is_valid_transaction = $transaction_status === 'Verified';
    } else {
        $is_valid_transaction = in_array($transaction_status, $allowed_transactions_by_status[$current_status] ?? [], true);
    }
    if ($free_enrollment_ready) {
        $is_valid_transaction = true;
    }
    if ($free_enrollment_release) {
        $is_valid_transaction = true;
    }
    if (!$is_valid_transaction) {
        $stmt_get->close();
        if ($current_status === 'On-Hold' || $new_status === 'On-Hold') {
            $transaction_error = 'on_hold_transaction_required';
        } elseif ($current_status === 'Ready for Release' || $new_status === 'Ready for Release') {
            $transaction_error = 'ready_transaction_required';
        } else {
            $transaction_error = 'workflow_required';
        }
        header("Location: admin.php?request_editor=$request_id&error=$transaction_error");
        exit();
    }
    if (!in_array($new_status, $valid_statuses, true) || !$is_valid_transition) {
        $stmt_get->close();
        header("Location: admin.php?request_editor=$request_id&error=workflow_required");
        exit();
    }
    $releasePayload = null;
    if ($new_status === 'Released' && $current_status !== 'Released') {
        $recipientType = 'student';
        $recipientName = trim((string)$old_data['student_name']);
        $verificationMethod = (string)($_POST['verification_method'] ?? '');
        $identityVerified = ($_POST['identity_verified'] ?? '') === '1';
        $authorizationVerified = ($_POST['authorization_verified'] ?? '') === '1';
        $documentHandedOver = ($_POST['document_handed_over'] ?? '') === '1';
        $recipientAcknowledged = ($_POST['recipient_acknowledged'] ?? '') === '1';
        $validMethods = ['Student ID with photo', 'Government-issued ID'];
        $anyChecklistChecked = $identityVerified || $authorizationVerified
            || $documentHandedOver || $recipientAcknowledged;
        $validAcknowledgement = $recipientName !== '' && mb_strlen($recipientName) <= 150
            && in_array($verificationMethod, $validMethods, true)
            && $anyChecklistChecked;
        if (!$validAcknowledgement) {
            $stmt_get->close();
            header("Location: admin.php?request_editor=$request_id&error=ack_required");
            exit();
        }
        $signatureMode = 'saved';
        $releasePayload = [
            'recipient_type' => $recipientType,
            'recipient_name' => $recipientName,
            'verification_method' => $verificationMethod,
            'signature_mode' => $signatureMode,
            'identity_verified' => $identityVerified,
            'authorization_verified' => $authorizationVerified,
            'document_handed_over' => $documentHandedOver,
            'recipient_acknowledged' => $recipientAcknowledged,
        ];
        $savedStmt = $conn->prepare('SELECT signature_path AS file_path FROM users WHERE user_id = ? AND signature_path IS NOT NULL LIMIT 1');
        $savedStmt->bind_param('i', $old_data['user_id']);
        $savedStmt->execute();
        $savedRow = $savedStmt->get_result()->fetch_assoc();
        $savedStmt->close();
        $savedPath = $savedRow ? sdf_signature_path_is_private((string)$savedRow['file_path']) : null;
        $savedBytes = $savedPath ? file_get_contents($savedPath) : false;
        if (!is_string($savedBytes) || $savedBytes === '') {
            $stmt_get->close();
            header("Location: admin.php?request_editor=$request_id&error=ack_required");
            exit();
        }
        $releasePayload['signature_bytes'] = $savedBytes;
    }
    if ($current_status === 'Pending' && $new_status === 'Ready for Release' && $is_paid_enrollment_form_request && !$has_receipt) {
        $stmt_get->close();
        header("Location: admin.php?request_editor=$request_id&error=ready_receipt_required");
        exit();
    }
    if ($new_status === 'Ready for Release' && $current_status !== 'Ready for Release' && !$has_receipt && !$is_free_enrollment_form_only) {
        $stmt_get->close();
        header("Location: admin.php?request_editor=$request_id&error=ready_receipt_required");
        exit();
    }
    $free_enrollment_ready_verification = $free_enrollment_ready;
    // Receipt/payment proof is checked before Ready for Release. Do not block
    // the actual acknowledgement later just because a proof file was moved.
    if (($transaction_status === 'Paid' || $transaction_status === 'Verified') && !$has_receipt && !$free_enrollment_ready_verification && !$ready_request_release) {
        $stmt_get->close();
        header("Location: admin.php?request_editor=$request_id&error=receipt_required");
        exit();
    }
    $stmt_get->close();

    $ready_at = $old_data['ready_at'] ?? null;
    $released_at = $old_data['released_at'] ?? null;
    $existing_pickup_datetime = $old_data['release_date'] ?? ($old_data['released_at'] ?? ($old_data['ready_at'] ?? ($old_data['expected_release_at'] ?? null)));
    if ($pickup_datetime === null) {
        $pickup_datetime = $existing_pickup_datetime;
    }
    $final_due_date = $pickup_datetime !== null
        ? date('Y-m-d', strtotime($pickup_datetime))
        : ($old_data['due_date'] ?? null);
    $final_expected_release = $pickup_datetime ?? ($old_data['expected_release_at'] ?? null);
    // The amount was fixed when the student submitted the request. Do not
    // recompute it during a status update or a free Enrollment Form becomes paid.
    $amount = (float)($old_data['amount'] ?? 0);

    if($new_status == "Ready for Release"){
        $ready_at = $pickup_datetime;
    } elseif($new_status == "Released"){
        if(empty($ready_at)) $ready_at = $pickup_datetime; 
        $released_at = date('Y-m-d H:i:s');
    }

    // Transaction status belongs in transactions.remarks, not request remarks.
    $request_remarks = $new_status === 'On-Hold'
        ? $hold_reason
        : (($current_status === 'On-Hold') ? null : ($old_data['remarks'] ?? null));

    $release_date = $pickup_datetime;
    $stmt = $conn->prepare("UPDATE requests SET status=?, amount=?, remarks=?, ready_at=?, released_at=?, release_date=?, due_date=?, expected_release_at=?, school_last_attended=? WHERE request_id=?");
    $stmt->bind_param("sdsssssssi", $new_status, $amount, $request_remarks, $ready_at, $released_at, $release_date, $final_due_date, $final_expected_release, $school_last_attended, $request_id);

    $conn->begin_transaction();

    if ($releasePayload !== null) {
        $lockStmt = $conn->prepare('SELECT status FROM requests WHERE request_id = ? FOR UPDATE');
        $lockStmt->bind_param('i', $request_id);
        $lockStmt->execute();
        $lockedRequest = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
        $ackCheck = $conn->prepare('SELECT log_id FROM logbook WHERE request_id = ? AND acknowledged_at IS NOT NULL LIMIT 1');
        $ackCheck->bind_param('i', $request_id);
        $ackCheck->execute();
        $alreadyAcknowledged = (bool)$ackCheck->get_result()->fetch_assoc();
        $ackCheck->close();
        if (!$lockedRequest || $lockedRequest['status'] !== $current_status || $alreadyAcknowledged) {
            $conn->rollback();
            header("Location: admin.php?request_editor=$request_id&error=ack_required");
            exit();
        }
    }

    if($stmt->execute()){
        $get_info_stmt = $conn->prepare("SELECT u.name, r.document FROM requests r JOIN users u ON r.user_id = u.user_id WHERE r.request_id = ? LIMIT 1");
        $get_info_stmt->bind_param("i", $request_id);
        $get_info_stmt->execute();
        $info = $get_info_stmt->get_result()->fetch_assoc();
        $get_info_stmt->close();

        if($info){
            $payment_date = ($transaction_status === 'Pending') ? null : $pickup_datetime;

            $check_stmt = $conn->prepare("SELECT transaction_id FROM transactions WHERE request_id = ? LIMIT 1");
            $check_stmt->bind_param("i", $request_id);
            $check_stmt->execute();
            $existing_transaction = $check_stmt->get_result()->fetch_assoc();
            $check_stmt->close();

            if($existing_transaction){
                $transaction_id = (int)$existing_transaction['transaction_id'];
                $t_stmt = $conn->prepare("UPDATE transactions SET name=?, document=?, payment_date=?, amount=?, status=?, remarks=?, ready_at=?, released_at=? WHERE transaction_id=?");
                $t_stmt->bind_param("sssdssssi", $info['name'], $info['document'], $payment_date, $amount, $transaction_status, $remarks, $ready_at, $released_at, $transaction_id);
            } else {
                $t_stmt = $conn->prepare("INSERT INTO transactions (request_id, name, document, payment_date, amount, status, remarks, ready_at, released_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $t_stmt->bind_param("isssdssss", $request_id, $info['name'], $info['document'], $payment_date, $amount, $transaction_status, $remarks, $ready_at, $released_at);
            }

            $save_succeeded = $t_stmt && $t_stmt->execute();
            if ($save_succeeded && stripos((string)$info['document'], 'COG') !== false && $school_last_attended !== null) {
                $school_stmt = $conn->prepare("UPDATE users SET school_last_attended = ? WHERE user_id = ? AND user_type = 'student'");
                $school_stmt->bind_param("si", $school_last_attended, $old_data['user_id']);
                $save_succeeded = $school_stmt->execute();
                $school_stmt->close();
            }

            $storedReleaseSignature = null;
            try {
            if ($save_succeeded && $releasePayload !== null) {
                $storedReleaseSignature = sdf_store_signature_bytes($releasePayload['signature_bytes']);
                $releaseReference = 'SDF-' . date('Y') . '-' . str_pad((string)$request_id, 6, '0', STR_PAD_LEFT);
                $acknowledgedAt = date('Y-m-d H:i:s');
                $confirmedSteps = [];
                if ($releasePayload['identity_verified']) {
                    $confirmedSteps[] = 'verified the recipient\'s identity using ' . $releasePayload['verification_method'];
                }
                if ($releasePayload['authorization_verified']) {
                    $confirmedSteps[] = 'verified the representative\'s authorization documents';
                }
                if ($releasePayload['document_handed_over']) {
                    $confirmedSteps[] = 'handed the document to the intended recipient';
                }
                if ($releasePayload['recipient_acknowledged']) {
                    $confirmedSteps[] = 'confirmed the recipient acknowledged receipt';
                }
                $acknowledgementText = 'Staff confirmed document release and: ' . implode('; ', $confirmedSteps) . '.';
                $releaseStudentId = (int)$old_data['user_id'];
                $staffUserId = (int)$_SESSION['user']['user_id'];
                $logStmt = $conn->prepare('INSERT INTO logbook (request_id, user_id, release_date, recipient_name, recipient_type, verification_method, acknowledgement_text, signature_source, signature_path, reference_number, acknowledged_at, staff_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $logStmt->bind_param('iisssssssssi', $request_id, $releaseStudentId, $acknowledgedAt, $releasePayload['recipient_name'], $releasePayload['recipient_type'], $releasePayload['verification_method'], $acknowledgementText, $releasePayload['signature_mode'], $storedReleaseSignature['file_path'], $releaseReference, $acknowledgedAt, $staffUserId);
                $save_succeeded = $logStmt->execute();
                $logStmt->close();
                if ($save_succeeded) {
                    $auditDetails = json_encode([
                        'reference_number' => $releaseReference,
                        'recipient_name' => $releasePayload['recipient_name'],
                        'recipient_type' => $releasePayload['recipient_type'],
                        'verification_method' => $releasePayload['verification_method'],
                        'recipient_identity_verified' => $releasePayload['identity_verified'],
                        'representative_authorization_verified' => $releasePayload['authorization_verified'],
                        'document_handed_over' => $releasePayload['document_handed_over'],
                        'recipient_acknowledged' => $releasePayload['recipient_acknowledged'],
                        'verification_confirmed' => true,
                        'signature_source' => $releasePayload['signature_mode'],
                        'acknowledgement_text' => $acknowledgementText,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    sdf_release_audit($conn, $request_id, $staffUserId, 'release_acknowledged', (string)$auditDetails);
                }
            }
            } catch (Throwable $releaseSaveError) {
                $save_succeeded = false;
                $workflowError = 'The release acknowledgement could not be completed. No changes were committed; please try again.';
                error_log('E-Logbook release acknowledgement failed: ' . $releaseSaveError->getMessage());
            }

            if($save_succeeded){
                $conn->commit();
                $statusChanged = ($old_data['status'] ?? '') !== $new_status;
                $holdReasonChanged = $new_status === 'On-Hold'
                    && trim((string)($old_data['remarks'] ?? '')) !== trim((string)$request_remarks);
                if ($statusChanged || $holdReasonChanged) {
                    try {
                        [$notificationTitle, $notificationMessage] = sdf_build_document_status_notification(
                            $new_status,
                            (string)($old_data['document'] ?? ''),
                            $new_status === 'On-Hold' ? $request_remarks : null,
                            $new_status === 'Ready for Release' ? $pickup_datetime : null
                        );
                        sdf_add_notification($conn, (int)$old_data['user_id'], $notificationTitle, $notificationMessage, 'document_status', $request_id);
                    } catch (Throwable $notificationError) {
                        error_log('Student notification could not be saved for request ' . $request_id . ': ' . $notificationError->getMessage());
                    }
                }
                $updateSuccess = true; // Trigger for modal
            } else {
                $conn->rollback();
                if ($storedReleaseSignature && is_file($storedReleaseSignature['absolute_path'])) @unlink($storedReleaseSignature['absolute_path']);
                if ($workflowError === '') {
                    $workflowError = 'The request update was not saved. Check the request fields and try again.';
                }
            }

            if($t_stmt){
                $t_stmt->close();
            }
        } else {
            $conn->rollback();
            $workflowError = 'The request update was not saved because its student record could not be loaded.';
        }
    } else {
        $conn->rollback();
        $workflowError = 'The request update was not saved. Please check the request fields and try again.';
    }
}

// 3. Pagkuha ng Data para sa Form
if($requestEditorId <= 0 && !$updateSuccess){
    header("Location: admin.php");
    exit();
}

$id = $requestEditorId > 0 ? $requestEditorId : $request_id;
$result = $conn->query("SELECT r.*, u.name, u.student_id, u.school_last_attended AS student_school_last_attended, t.status AS transaction_status, t.receipt AS transaction_receipt FROM requests r JOIN users u ON r.user_id = u.user_id LEFT JOIN transactions t ON r.request_id = t.request_id WHERE r.request_id = $id");
$data = $result->fetch_assoc();
if (!$data) {
    http_response_code(404);
    exit('Request not found.');
}
$savedSignatureStmt = $conn->prepare('SELECT signature_path AS file_path FROM users WHERE user_id = ? AND signature_path IS NOT NULL LIMIT 1');
$savedSignatureStmt->bind_param('i', $data['user_id']);
$savedSignatureStmt->execute();
$savedSignature = $savedSignatureStmt->get_result()->fetch_assoc();
$savedSignatureStmt->close();
$hasSavedSignature = $savedSignature
    && sdf_signature_path_is_private((string)$savedSignature['file_path']) !== null;
$signatureMonitorUrl = $hasSavedSignature
    ? 'signature_view.php?type=profile&user_id=' . (int)$data['user_id']
    : '';
$signatureMonitorAlt = "Student's saved signature";
if (!$hasSavedSignature) {
    // A released request consumes the profile copy, but its acknowledgement
    // signature remains attached to this request's E-Logbook record.
    $releaseSignatureStmt = $conn->prepare('SELECT log_id, signature_path FROM logbook WHERE request_id = ? AND signature_path IS NOT NULL AND signature_path <> \'\' ORDER BY log_id DESC LIMIT 1');
    $releaseSignatureStmt->bind_param('i', $data['request_id']);
    $releaseSignatureStmt->execute();
    $releaseSignature = $releaseSignatureStmt->get_result()->fetch_assoc();
    $releaseSignatureStmt->close();
    if ($releaseSignature && sdf_signature_path_is_private((string)$releaseSignature['signature_path']) !== null) {
        $signatureMonitorUrl = 'signature_view.php?type=release&log_id=' . (int)$releaseSignature['log_id'];
        $signatureMonitorAlt = "Signature recorded for this request's release";
    }
}
$amount = (float)($data['amount'] ?? 0);
$isFreeEnrollmentFormOnly = $data
    && sdf_is_free_enrollment_form_only((string)($data['document'] ?? ''), $amount);
$hasReceiptForRequest = $data && (
    sdf_receipt_file_exists($data['receipt'] ?? '') ||
    sdf_receipt_file_exists($data['transaction_receipt'] ?? '') ||
    !empty(sdf_receipt_files_for_request_id((int)$data['request_id']))
);
if ($requestEditorId > 0) {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-icon-size">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        /* ===== OVERLAYS & MODALS ===== */
        #loading-overlay { 
            position: fixed; top: 0; left: 0; width: 100%; height: 100%; 
            background: rgba(255, 255, 255, 0.85); display: none; 
            flex-direction: column; justify-content: center; align-items: center; z-index: 40000; 
        }
        #loading-overlay > .loader {
            animation: none !important;
        }

        .loader {
            width: 48px;
            height: 48px;
            display: inline-block;
            position: relative;
            border: 3px solid;
            border-color: #000 #0000 #000 #0000;
            border-radius: 50% !important;
            box-sizing: border-box;
            animation: 1s rotate linear infinite;
        }
        .loader::before,
        .loader::after {
            content: '';
            top: 0;
            left: 0;
            position: absolute;
            border: 10px solid transparent;
            border-bottom-color: #000;
            transform: translate(-10px, 19px) rotate(-35deg);
        }
        .loader::after {
            border-color: #000 #0000 #0000 #0000;
            transform: translate(32px, 3px) rotate(-35deg);
        }
        @keyframes rotate {
            100% { transform: rotate(360deg); }
        }
        
        #success-modal {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0, 0, 0, 0.7); display: none; justify-content: center; align-items: center; z-index: 50000;
        }
        #receipt-error-modal, #ready-receipt-error-modal {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: #fff; display: none; justify-content: center; align-items: center; z-index: 50001;
        }
        .success-card {
            background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0px #000;
            padding: 40px; text-align: center; max-width: 400px; width: 90%;
            animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }
        @keyframes popIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }

        /* CIRCULAR CHECKMARK ANIMATION */
        .circle-wrap { width: 90px; height: 90px; margin: 0 auto 20px; position: relative; }
        .circle-spinner-inner {
            width: 90px; height: 90px; border-radius: 50% !important;
            border: 6px solid #d4f5e2; border-top: 6px solid #2ecc71; border-right: 6px solid #2ecc71;
            position: absolute; top: 0; left: 0; animation: pureCircleSpin 0.8s linear infinite;
            box-sizing: border-box; box-shadow: 4px 4px 0px #000;
        }
        .circle-check { width: 90px; height: 90px; position: absolute; top: 0; left: 0; opacity: 0; transition: opacity 0.3s; }
        .circle-check-bg { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 283; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        
        .circle-wrap.show-check .circle-spinner-inner { display: none; }
        .circle-wrap.show-check .circle-check { opacity: 1; }
        .circle-wrap.show-check .circle-check-bg { animation: draw 0.6s ease forwards; }
        .circle-wrap.show-check .circle-check-tick { animation: draw 0.3s 0.5s ease forwards; }
        
        @keyframes draw { to { stroke-dashoffset: 0; } }

        .loader-text { margin-top: 25px; font-weight: 900; text-transform: uppercase; background: #000; color: #fff; padding: 8px 20px; box-shadow: 4px 4px 0px #000; letter-spacing: 1px; }
        .approve-btn,
        .cancel-btn,
        .time-btn {
            transition: 0.1s;
        }
        .time-btn {
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .time-btn :is(i, .icon-svg) {
            width: 22px !important;
            height: 22px !important;
            max-width: 22px !important;
            max-height: 22px !important;
            margin: 0 !important;
            font-size: 22px;
            line-height: 1;
        }
        .approve-btn:hover,
        .cancel-btn:hover,
        .time-btn:hover {
            box-shadow: 2px 2px 0px #000 !important;
            transform: translate(3px, 3px);
        }
        .approve-btn:active,
        .cancel-btn:active,
        .time-btn:active {
            box-shadow: 1px 1px 0px #000 !important;
            transform: translate(2px, 2px);
        }
        .receipt-error-card { background:#fff; border:5px solid #000; box-shadow:14px 14px 0 #000; padding:70px 48px 50px; text-align:center; width:min(560px, calc(100% - 40px)); }
        .receipt-error-card h2 { margin:0 0 28px; font-size:2rem; font-weight:900; }
        .receipt-error-card p { margin:0 0 54px; font-size:1.05rem; font-weight:700; }
        .receipt-error-ok { min-width:104px; background:#2ecc71; color:#000; border:3px solid #000; padding:17px 28px; cursor:pointer; font-weight:900; box-shadow:7px 7px 0 #000; text-transform:uppercase; font-size:1rem; }
        .receipt-error-ok:hover { transform:translate(3px, 3px); box-shadow:4px 4px 0 #000; }
        #update-confirmation-modal { position:fixed; inset:0; z-index:60000; display:none; align-items:center; justify-content:center; padding:16px; background:transparent; }
        body.update-confirmation-open .dashboard-container-admin > .dashboard-card-admin { filter:brightness(.2); }
        html body.admin-body-layout .update-confirmation-card { box-sizing:border-box; width:min(480px, calc(100vw - 32px)); padding:30px 28px 36px; text-align:center; background:#fff !important; border:1px solid #e8dfdc !important; border-radius:14px !important; box-shadow:0 18px 50px rgba(71,16,23,.2) !important; animation:popIn .3s cubic-bezier(.175,.885,.32,1.275); }
        .update-confirmation-icon { display:grid; width:64px; height:64px; place-items:center; margin:0 auto 14px; border-radius:50%; color:#8f1019; background:#fbeaea; }
        .update-confirmation-icon svg { width:28px; height:28px; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
        .update-confirmation-card h2 { margin:0 0 8px; color:#650912; font-size:1.15rem; font-weight:600; text-transform:none; }
        .update-confirmation-card p { margin:0; color:#71666a; font-size:.9rem; font-weight:400; line-height:1.5; }
        .update-confirmation-actions { display:flex; gap:10px; margin-top:22px; }
        .update-confirmation-actions button { flex:1; padding:12px 10px; border:1px solid #e8dfdc !important; border-radius:7px !important; font-size:.9rem; font-weight:600 !important; text-transform:none !important; cursor:pointer; box-shadow:none !important; }
        .release-verification { display:grid; gap:10px; padding:12px; border:2px solid #000; }
        .identity-verification-box { animation: identitySectionFadeIn .2s ease; }
        @keyframes identitySectionFadeIn { from { opacity:0; transform:translateY(-6px); } to { opacity:1; transform:translateY(0); } }
        .release-verification > label:first-child { font-weight:900; }
        .release-verification select { width:100%; padding:10px; border:2px solid #000; }
        .release-verification-check { display:flex; align-items:flex-start; gap:9px; line-height:1.4; }
        #updateForm .release-verification-check input { flex:0 0 auto; width:auto; margin:3px 0 0; padding:0 !important; }
        html body.admin-body-layout #update-confirmation-modal .update-confirmation-actions #confirm-update-request { order:1; color:#fff !important; background:#8f1019 !important; border-color:#8f1019 !important; }
        html body.admin-body-layout #update-confirmation-modal .update-confirmation-actions #cancel-update-confirmation { order:2; color:#650912 !important; background:#fff !important; border-color:#e8dfdc !important; }
        <?php if ($embedMode): ?>
        html, body { width: 100%; min-height: 100%; height: 100%; margin: 0; background: transparent !important; }
        html, body { overflow: hidden !important; }
        .dashboard-container-admin { box-sizing: border-box; width: 100%; min-height: 100% !important; height: auto !important; padding: 12px !important; display: flex; justify-content: center; align-items: flex-start !important; overflow: visible !important; }
        .dashboard-card-admin { flex: 0 0 auto !important; width: 100% !important; max-width: 740px !important; padding: 18px !important; margin: 0 auto !important; background: #fff !important; border: 4px solid #000 !important; box-shadow: 8px 8px 0 #000 !important; }
        html, html body.admin-body-layout { background: transparent !important; }
        html body.admin-body-layout .dashboard-container-admin {
            background: transparent !important;
            border: 0 !important;
            box-shadow: none !important;
        }
        html body.admin-body-layout .dashboard-container-admin > .dashboard-card-admin {
            background: #fff !important;
            border: 0 !important;
            border-radius: 14px !important;
            box-shadow: none !important;
        }
        .dashboard-card-admin:not(.request-is-cog) { max-width: 740px !important; padding: 18px !important; }
        .dashboard-card-admin:not(.request-is-cog) h2 { margin-bottom: 20px !important; }
        .dashboard-card-admin:not(.request-is-cog) > div { margin-bottom: 20px !important; }
        .dashboard-card-admin:not(.request-is-cog) hr { margin: 15px 0 !important; }
        .dashboard-card-admin:not(.request-is-cog) #updateForm { gap: 15px !important; }
        .dashboard-card-admin:not(.request-is-cog) #updateForm select,
        .dashboard-card-admin:not(.request-is-cog) #updateForm input { padding: 10px !important; }
        .dashboard-card-admin:not(.request-is-cog) #updateForm > div:last-of-type { margin-top: 15px !important; }
        .dashboard-card-admin:not(.request-is-cog) #updateForm button,
        .dashboard-card-admin:not(.request-is-cog) #updateForm .cancel-btn { padding: 12px !important; }
        .dashboard-card-admin.request-is-cog { max-width: 740px !important; padding: 18px !important; box-shadow: 8px 8px 0 #000 !important; }
        .dashboard-card-admin.request-is-cog h2 { margin-bottom: 20px !important; }
        .dashboard-card-admin.request-is-cog > div { margin-bottom: 20px !important; }
        .dashboard-card-admin.request-is-cog hr { margin: 15px 0 !important; }
        .dashboard-card-admin.request-is-cog #updateForm { gap: 15px !important; }
        .dashboard-card-admin.request-is-cog #updateForm > div:first-of-type { padding: 12px !important; }
        .dashboard-card-admin.request-is-cog #updateForm select,
        .dashboard-card-admin.request-is-cog #updateForm input { padding: 10px !important; }
        .dashboard-card-admin.request-is-cog #updateForm small { display: block; margin-top: 6px; line-height: 1.35; }
        .dashboard-card-admin.request-is-cog #updateForm > div:last-of-type { margin-top: 15px !important; }
        .dashboard-card-admin.request-is-cog #updateForm button,
        .dashboard-card-admin.request-is-cog #updateForm .cancel-btn { padding: 12px !important; }
        .dashboard-card-admin { zoom: 1; }
        <?php endif; ?>
    </style>
    </head>
<body class="admin-body-layout">

    <div id="loading-overlay">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text">Saving Changes...</div>
    </div>

    <div id="success-modal">
        <div class="success-card">
            <div class="circle-wrap" id="circleWrap">
                <svg class="circle-check" viewBox="0 0 100 100">
                    <circle class="circle-check-bg" cx="50" cy="50" r="45" transform="rotate(-90 50 50)"/>
                    <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
                </svg>
            </div>
            <h2>Request updated</h2>
            <p>Taking you back to the dashboard.</p>
        </div>
    </div>

    <div id="receipt-error-modal" role="alertdialog" aria-modal="true" aria-labelledby="receipt-error-title">
        <div class="receipt-error-card">
            <i class="fas fa-circle-exclamation modal-svg" aria-hidden="true"></i>
            <h2 id="receipt-error-title">NOTICE</h2>
            <p id="receipt-error-text">Complete the E-Logbook recipient verification and acknowledgement before marking this request as Released.</p>
            <button type="button" class="receipt-error-ok" id="receiptErrorOk">OK</button>
        </div>
    </div>

    <div id="ready-receipt-error-modal" role="alertdialog" aria-modal="true" aria-labelledby="ready-receipt-error-title">
        <div class="receipt-error-card">
            <i class="fas fa-circle-exclamation modal-svg" aria-hidden="true"></i>
            <h2 id="ready-receipt-error-title">NOTICE</h2>
            <p id="ready-receipt-error-text"><?php echo htmlspecialchars($workflowError !== '' ? $workflowError : 'A student receipt must be uploaded before the request can proceed.'); ?></p>
            <button type="button" class="receipt-error-ok" id="readyReceiptErrorOk">OK</button>
        </div>
    </div>

    <div id="update-confirmation-modal" role="alertdialog" aria-modal="true" aria-labelledby="update-confirmation-title" aria-describedby="update-confirmation-message">
        <div class="update-confirmation-card">
            <i class="fas fa-save" aria-hidden="true"></i>
            <h2 id="update-confirmation-title">Update request?</h2>
            <p id="update-confirmation-message">Are you sure you want to update this request?</p>
            <div class="update-confirmation-actions">
                <button type="button" id="confirm-update-request">CONTINUE</button>
                <button type="button" id="cancel-update-confirmation">CANCEL</button>
            </div>
        </div>
    </div>

    <div class="dashboard-container-admin" style="display: flex; justify-content: center; align-items: center; min-height: 100vh;">
        <div class="dashboard-card-admin<?php echo stripos((string)$data['document'], 'COG') !== false ? ' request-is-cog' : ''; ?>" style="width: 100%; max-width: 500px; padding: 30px; border: 3px solid #000; box-shadow: 10px 10px 0px #000; background: #fff;">
            <h2 style="text-align: center; margin-bottom: 20px; text-decoration: underline; font-weight: 900;">UPDATE REQUEST</h2>
            
            <div style="margin-bottom: 20px;">
                <p><strong>Student:</strong> <?php echo htmlspecialchars(sdf_format_student_name($data['name'])); ?></p>
                <p><strong>Document:</strong> <?php echo htmlspecialchars($data['document']); ?></p>
            </div>

            <hr style="border: 1px solid #000; margin: 15px 0;">

            <form id="updateForm" method="POST" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 15px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="request_id" value="<?php echo $data['request_id']; ?>">

                <?php if (stripos((string)$data['document'], 'COG') !== false): ?>
                <div style="margin: 0 0 5px; padding: 12px; border: 2px solid #000;">
                    <label for="school_last_attended_choice"><strong>Verified School Last Attended <span aria-hidden="true">*</span>:</strong></label>
                    <?php
                    $schoolOptions = [
                        'Gonzaga National High School',
                        "Saint Anthony's Academy of Gonzaga",
                        'Ipil National High School',
                        'Rebecca National High School',
                        'Baua National High School',
                        'Cabiraoan National High School',
                        'CFPJ National High School',
                        'RJ Dama Christian Academy',
                    ];
                    $savedSchool = trim((string)($data['school_last_attended'] ?? ''));
                    if ($savedSchool === '') $savedSchool = trim((string)($data['student_school_last_attended'] ?? ''));
                    $savedSchoolIsListed = in_array($savedSchool, $schoolOptions, true);
                    ?>
                    <select id="school_last_attended_choice" required style="display:block; width:100%; box-sizing:border-box; margin-top:8px; padding:10px; border:2px solid #000;">
                        <option value="">Select a school</option>
                        <?php foreach ($schoolOptions as $schoolOption): ?>
                        <option value="<?php echo htmlspecialchars($schoolOption, ENT_QUOTES); ?>" <?php if ($savedSchoolIsListed && $savedSchool === $schoolOption) echo 'selected'; ?>><?php echo htmlspecialchars($schoolOption); ?></option>
                        <?php endforeach; ?>
                        <option value="__others__" <?php if ($savedSchool !== '' && !$savedSchoolIsListed) echo 'selected'; ?>>Others</option>
                    </select>
                    <input type="text" id="school_last_attended" name="school_last_attended" maxlength="255"
                           value="<?php echo htmlspecialchars($savedSchoolIsListed ? '' : $savedSchool, ENT_QUOTES); ?>"
                           placeholder="Enter school name"
                           style="display:<?php echo ($savedSchool !== '' && !$savedSchoolIsListed) ? 'block' : 'none'; ?>; width:100%; box-sizing:border-box; margin-top:8px; padding:10px; border:2px solid #000;">
                    <small>Required for COG requests. Choose a school or select Others and enter its name.</small>
                </div>
                <?php endif; ?>

                <label for="request_status"><strong>Switch Status:</strong></label>
                <select name="status" id="request_status" class="status-select-admin" style="width: 100%; padding: 10px; border: 2px solid #000; font-weight: bold; box-shadow: 4px 4px 0px #000;" <?php if ($data['status'] === 'Released') echo 'disabled'; ?>>
                    <?php
                    $statusOptions = [
                        'Pending' => ['Pending', 'Ready for Release', 'On-Hold'],
                        'On-Hold' => ['On-Hold', 'Pending', 'Ready for Release'],
                        'Ready for Release' => ['Ready for Release', 'Released'],
                        'Released' => ['Released'],
                    ];
                    foreach (($statusOptions[$data['status']] ?? [$data['status']]) as $statusOption):
                    ?>
                    <option value="<?php echo htmlspecialchars($statusOption); ?>" <?php if ($statusOption === $data['status']) echo 'selected'; ?>><?php echo htmlspecialchars($statusOption); ?></option>
                    <?php endforeach; ?>
                </select>
                <div id="hold-reason-panel" style="display:<?php echo $data['status'] === 'On-Hold' ? 'block' : 'none'; ?>; margin-top:12px;">
                    <label for="hold_reason"><strong>On-Hold Reason:</strong></label>
                    <textarea name="hold_reason" id="hold_reason" maxlength="1000" rows="3" placeholder="Explain what the student needs to address." style="display:block; width:100%; box-sizing:border-box; margin-top:6px; padding:10px; border:2px solid #000;"><?php echo htmlspecialchars((string)($data['remarks'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>
                <div id="release-verification-panel" hidden>
                    <div class="release-verification">
                        <label for="verification_method">Identity verified using</label>
                        <select name="verification_method" id="verification_method">
                            <option value="Student ID with photo" selected>Student ID with photo</option>
                            <option value="Government-issued ID">Government-issued ID</option>
                        </select>
                        <label class="release-verification-check release-checklist-item">
                            <input type="checkbox" name="identity_verified" value="1">
                            <span>I verified the recipient's identity using a valid Student ID or government-issued ID.</span>
                        </label>
                        <label class="release-verification-check release-checklist-item">
                            <input type="checkbox" name="authorization_verified" value="1">
                            <span>I verified the representative's authorization documents, if applicable.</span>
                        </label>
                        <label class="release-verification-check release-checklist-item">
                            <input type="checkbox" name="document_handed_over" value="1">
                            <span>I confirmed that the requested document was handed over to the intended recipient.</span>
                        </label>
                        <label class="release-verification-check release-checklist-item">
                            <input type="checkbox" name="recipient_acknowledged" id="recipient_acknowledged" value="1">
                            <span>I confirm that the recipient explicitly acknowledged receipt of the document.</span>
                        </label>
                        <p id="release-ack-error" role="alert" hidden style="margin:0;color:#a00;font-weight:bold"></p>
                        <div style="padding:10px;border:1px solid #ddd;border-radius:6px;margin-top:12px">
                            <strong>Signature:</strong>
                            <?php if ($signatureMonitorUrl !== ''): ?>
                            <img src="<?= htmlspecialchars($signatureMonitorUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($signatureMonitorAlt, ENT_QUOTES, 'UTF-8') ?>" style="display:block;max-width:100%;max-height:100px;margin-top:8px;background:#fff">
                            <?php else: ?>
                            <p>No saved signature found.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php if ($data['status'] === 'Released'): ?><input type="hidden" name="status" value="Released"><?php endif; ?>

                <label><strong>Transaction Status:</strong></label>
                <select name="transaction_status" id="transaction_status" style="width: 100%; padding: 10px; border: 2px solid #000; font-weight: bold; box-shadow: 4px 4px 0px #000;">
                    <?php
                    $txStatus = $data['transaction_status'] ?? 'Pending';
                    $transactionOptions = [
                        'Pending' => ['Pending', 'Paid', 'Verified'],
                        'On-Hold' => ['Pending'],
                        'Ready for Release' => ['Verified'],
                        'Released' => ['Pending', 'Paid'],
                    ];
                    $availableTransactionOptions = $transactionOptions[$data['status']] ?? ['Pending'];
                    if (!in_array($txStatus, $availableTransactionOptions, true)) $txStatus = $availableTransactionOptions[0] ?? 'Pending';
                    foreach ($availableTransactionOptions as $transactionOption):
                    ?>
                    <option value="<?php echo htmlspecialchars($transactionOption); ?>" <?php if($txStatus === $transactionOption) echo 'selected'; ?>><?php echo htmlspecialchars($transactionOption); ?></option>
                    <?php endforeach; ?>
                </select>

                <div style="display: flex; flex-direction: column; gap: 5px;">
                    <label><strong>Pickup Date & Time:</strong></label>
                    <div style="display: flex; gap: 10px;">
                        <input type="datetime-local" name="release_datetime" id="release_datetime"
                               value="<?php
                                    $pickupValue = $data['release_date']
                                        ?: ($data['released_at']
                                            ?: ($data['ready_at']
                                                ?: ($data['expected_release_at'] ?: '')));
                                    echo sdf_format_datetime_local($pickupValue) ?: date('Y-m-d\TH:i');
                               ?>" 
                               style="flex: 1; padding: 10px; border: 2px solid #000; font-weight: bold; box-shadow: 4px 4px 0px #000;">
                        <button type="button" class="time-btn" onclick="setCurrentTime()" style="background: #f1c40f; border: 2px solid #000; padding: 10px; cursor: pointer; box-shadow: 4px 4px 0px #000;">
                            <i class="fas fa-clock"></i>
                        </button>
                    </div>
                </div>

                <div style="display: flex; gap: 15px; margin-top: 15px;">
                    <button type="submit" id="saveRequestButton" name="save_changes" class="approve-btn" style="flex: 1; background: #8f1019; color: #fff; cursor: pointer; padding: 12px; border: 1px solid #8f1019; border-radius: 8px; font-weight: 600; box-shadow: none; text-transform: none;">SAVE</button>
                    <?php if ($embedMode): ?><button type="button" class="cancel-btn" onclick="parent.postMessage({type: 'close-request-editor'}, location.origin)" style="flex: 1; text-align: center; padding: 12px; background: #fff; border: 2px solid #000; color: #000; font-weight: 900; box-shadow: 5px 5px 0px #000; cursor: pointer;">CANCEL</button><?php else: ?><a href="admin.php" class="cancel-btn" style="flex: 1; text-align: center; padding: 12px; background: #fff; border: 2px solid #000; text-decoration: none; color: #000; font-weight: 900; box-shadow: 5px 5px 0px #000;">CANCEL</a><?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <script>
        const updateForm = document.getElementById('updateForm');
        const saveRequestButton = document.getElementById('saveRequestButton');
        let resizeRequestEditor = function() {};
        if (<?= $embedMode ? 'true' : 'false' ?>) {
            const editorCard = document.querySelector('.dashboard-card-admin');
            window.addEventListener('message', function(event) {
                if (event.origin !== window.location.origin || event.data?.type !== 'request-confirmation-continue') return;
                updateConfirmed = true;
                const saveButton = updateForm.querySelector('button[name="save_changes"]');
                updateForm.requestSubmit(saveButton);
            });
            resizeRequestEditor = () => {
                if (!editorCard) return;
                const contentHeight = Math.ceil(editorCard.getBoundingClientRect().height + 24);
                parent.postMessage({
                    type: 'request-editor-resize',
                    height: contentHeight,
                    releaseTransition: currentRequestStatus === 'Ready for Release' && requestStatus.value === 'Released'
                }, window.location.origin);
            };
            window.addEventListener('resize', resizeRequestEditor);
            requestAnimationFrame(() => requestAnimationFrame(resizeRequestEditor));
            window.addEventListener('load', resizeRequestEditor, { once: true });
        }
        const updateConfirmationModal = document.getElementById('update-confirmation-modal');
        const confirmUpdateRequestButton = document.getElementById('confirm-update-request');
        const cancelUpdateConfirmationButton = document.getElementById('cancel-update-confirmation');
        let updateConfirmed = false;
        const schoolChoice = document.getElementById('school_last_attended_choice');
        const schoolOtherInput = document.getElementById('school_last_attended');
        if (schoolChoice && schoolOtherInput) {
            const syncSchoolField = () => {
                const isOther = schoolChoice.value === '__others__';
                schoolOtherInput.style.display = isOther ? 'block' : 'none';
                schoolOtherInput.required = isOther;
                schoolChoice.required = !isOther;
                if (!isOther) {
                    schoolOtherInput.value = schoolChoice.value;
                }
            };
            schoolChoice.addEventListener('change', syncSchoolField);
            syncSchoolField();
        }
        const loader = document.getElementById('loading-overlay');
        const requestStatus = document.getElementById('request_status');
        const holdReasonPanel = document.getElementById('hold-reason-panel');
        const holdReasonField = document.getElementById('hold_reason');
        const transactionStatus = document.getElementById('transaction_status');
        const receiptErrorModal = document.getElementById('receipt-error-modal');
        const receiptErrorOk = document.getElementById('receiptErrorOk');
        const readyReceiptErrorModal = document.getElementById('ready-receipt-error-modal');
        const readyReceiptErrorOk = document.getElementById('readyReceiptErrorOk');
        const readyReceiptErrorText = document.getElementById('ready-receipt-error-text');
        const hasReceipt = <?php echo $hasReceiptForRequest ? 'true' : 'false'; ?>;
        const freeEnrollmentFormOnly = <?php echo $isFreeEnrollmentFormOnly ? 'true' : 'false'; ?>;
        const paidEnrollmentFormRequest = <?php echo sdf_is_paid_enrollment_form_request((string)($data['document'] ?? ''), $amount) ? 'true' : 'false'; ?>;
        const currentRequestStatus = <?php echo json_encode($data['status'] ?? ''); ?>;
        const releaseVerificationPanel = document.getElementById('release-verification-panel');
        const verificationMethodField = document.getElementById('verification_method');
        const releaseAckError = document.getElementById('release-ack-error');
        const hasSavedSignature = <?php echo $hasSavedSignature ? 'true' : 'false'; ?>;
        const releaseChecklist = Array.from(releaseVerificationPanel.querySelectorAll('.release-checklist-item input[type="checkbox"]'));
        const workflowErrorMessage = 'Complete the required processing and E-Logbook acknowledgement before marking this request as Released.';
        const releasedOnHoldMessage = 'A released request cannot be edited.';
        function refreshHoldReasonField() {
            const isOnHold = requestStatus.value === 'On-Hold';
            holdReasonPanel.style.display = isOnHold ? 'block' : 'none';
            holdReasonField.required = isOnHold;
        }
        requestStatus.addEventListener('change', refreshHoldReasonField);
        refreshHoldReasonField();
        const allowedTransactionsByStatus = {
            'Pending': ['Pending', 'Paid', 'Verified'],
            'On-Hold': ['Pending'],
            'Ready for Release': ['Verified'],
            'Released': ['Pending', 'Paid']
        };
        function updateReleaseProfileSignature() {
            const releaseSelected = requestStatus.value === 'Released' && currentRequestStatus !== 'Released';
            releaseVerificationPanel.hidden = !releaseSelected;
            if (releaseSelected) releaseVerificationPanel.classList.add('identity-verification-box');
            const requiresAcknowledgement = releaseSelected && currentRequestStatus !== 'Released';
            verificationMethodField.required = requiresAcknowledgement;
            if (!releaseSelected) {
                releaseAckError.hidden = true;
                releaseAckError.textContent = '';
            }
            requestAnimationFrame(resizeRequestEditor);
        }
        requestStatus.addEventListener('change', updateReleaseProfileSignature);
        updateReleaseProfileSignature();

        function transactionOptionsForSelectedRequestStatus() {
            if (currentRequestStatus === 'On-Hold' && requestStatus.value === 'Ready for Release') {
                return ['Verified'];
            }
            if (currentRequestStatus === 'On-Hold' || requestStatus.value === 'On-Hold') {
                return ['Pending'];
            }
            if (currentRequestStatus === 'Ready for Release' && requestStatus.value === 'Released') {
                return ['Paid'];
            }
            if (currentRequestStatus === 'Ready for Release' || requestStatus.value === 'Ready for Release') {
                return ['Verified'];
            }
            return allowedTransactionsByStatus[currentRequestStatus] || ['Pending'];
        }

        function refreshTransactionOptions() {
            const previousValue = transactionStatus.value;
            const options = transactionOptionsForSelectedRequestStatus();
            transactionStatus.replaceChildren();
            options.forEach(function (value) {
                const option = document.createElement('option');
                option.value = value;
                option.textContent = value;
                transactionStatus.appendChild(option);
            });
            transactionStatus.value = options.includes(previousValue) ? previousValue : options[0];
        }
        requestStatus.addEventListener('change', function() {
            refreshTransactionOptions();
        });

        function showReceiptRequiredModal(message) {
            loader.style.display = 'none';
            const noticeMessage = message || 'Upload the required payment receipt before setting the transaction status to Paid or Verified.';
            <?php if ($embedMode): ?>
            parent.postMessage({ type: 'request-validation', message: noticeMessage }, window.location.origin);
            <?php else: ?>
            document.getElementById('receipt-error-text').textContent = noticeMessage;
            receiptErrorModal.style.display = 'flex';
            receiptErrorOk.focus();
            <?php endif; ?>
        }

        function showReadyReceiptRequiredModal(message) {
            loader.style.display = 'none';
            const noticeMessage = message || 'A student receipt must be uploaded before the request can proceed.';
            <?php if ($embedMode): ?>
            parent.postMessage({ type: 'request-validation', message: noticeMessage }, window.location.origin);
            <?php else: ?>
            readyReceiptErrorText.textContent = noticeMessage;
            readyReceiptErrorModal.style.display = 'flex';
            readyReceiptErrorOk.focus();
            <?php endif; ?>
        }

        receiptErrorOk.addEventListener('click', function() {
            receiptErrorModal.style.display = 'none';
        });

        readyReceiptErrorOk.addEventListener('click', function() {
            readyReceiptErrorModal.style.display = 'none';
        });

        function showSavingOverlay() {
            <?php if ($embedMode): ?>
            parent.postMessage({ type: 'request-saving' }, window.location.origin);
            <?php else: ?>
            loader.style.display = 'flex';
            <?php endif; ?>
        }

        cancelUpdateConfirmationButton.addEventListener('click', function() {
            updateConfirmationModal.style.display = 'none';
            document.body.classList.remove('update-confirmation-open');
        });

        confirmUpdateRequestButton.addEventListener('click', function() {
            updateConfirmationModal.style.display = 'none';
            document.body.classList.remove('update-confirmation-open');
            updateConfirmed = true;
            const saveButton = updateForm.querySelector('button[name="save_changes"]');
            updateForm.requestSubmit(saveButton);
        });

        updateForm.addEventListener('submit', function(event) {
            const readyToReleasedPaidAllowed = currentRequestStatus === 'Ready for Release'
                && requestStatus.value === 'Released'
                && transactionStatus.value === 'Paid';
            const followsWorkflow = requestStatus.value === currentRequestStatus
                || (currentRequestStatus === 'Pending' && requestStatus.value === 'Ready for Release')
                || (currentRequestStatus === 'Ready for Release' && requestStatus.value === 'Released')
                || (currentRequestStatus === 'Pending' && requestStatus.value === 'On-Hold')
                || (currentRequestStatus === 'On-Hold' && ['Pending', 'Ready for Release'].includes(requestStatus.value));

            let validationMessage = workflowErrorMessage;

            if (currentRequestStatus === 'Released' && requestStatus.value !== 'Released') {
                event.preventDefault();
                showSavingOverlay();
                window.setTimeout(function() { showReadyReceiptRequiredModal(releasedOnHoldMessage); }, 700);
                return;
            }
            let transactionRuleStatus = currentRequestStatus;
            if (currentRequestStatus === 'On-Hold' && requestStatus.value === 'Ready for Release') {
                transactionRuleStatus = 'Ready for Release';
            } else if (currentRequestStatus === 'On-Hold' || requestStatus.value === 'On-Hold') {
                transactionRuleStatus = 'On-Hold';
            } else if (currentRequestStatus === 'Ready for Release' || requestStatus.value === 'Ready for Release') {
                transactionRuleStatus = 'Ready for Release';
            }
            const freeEnrollmentReady = freeEnrollmentFormOnly
                && requestStatus.value === 'Ready for Release'
                && transactionStatus.value === 'Verified';
            const freeEnrollmentRelease = freeEnrollmentFormOnly
                && currentRequestStatus === 'Ready for Release'
                && requestStatus.value === 'Released'
                && transactionStatus.value === 'Paid';
            if (!allowedTransactionsByStatus[transactionRuleStatus]?.includes(transactionStatus.value)
                && !freeEnrollmentReady
                && !freeEnrollmentRelease
                && !readyToReleasedPaidAllowed) {
                event.preventDefault();
                showSavingOverlay();
                const transactionMessage = transactionRuleStatus === 'On-Hold'
                    ? 'An On-Hold request can only have Pending transaction status.'
                    : transactionRuleStatus === 'Ready for Release'
                        ? 'A Ready for Release request can only have Verified transaction status.'
                        : workflowErrorMessage;
                window.setTimeout(function() { showReadyReceiptRequiredModal(transactionMessage); }, 700);
                return;
            }
            if (!followsWorkflow) {
                event.preventDefault();
                showSavingOverlay();
                window.setTimeout(function() { showReadyReceiptRequiredModal(validationMessage); }, 700);
                return;
            }
            if (currentRequestStatus === 'Pending' && requestStatus.value === 'Ready for Release'
                && paidEnrollmentFormRequest && !hasReceipt) {
                event.preventDefault();
                showSavingOverlay();
                window.setTimeout(function() {
                    showReadyReceiptRequiredModal('Upload the payment receipt for this paid Enrollment Form request before moving it to Ready for Release.');
                }, 700);
                return;
            }
            const finalReleaseFromReady = currentRequestStatus === 'Ready for Release'
                && requestStatus.value === 'Released';
            if (!hasReceipt && !freeEnrollmentFormOnly && !finalReleaseFromReady
                && requestStatus.value === 'Ready for Release' && currentRequestStatus !== 'Ready for Release') {
                event.preventDefault();
                showSavingOverlay();
                window.setTimeout(function() {
                    showReadyReceiptRequiredModal('Upload the student\'s payment receipt before moving this request to Ready for Release.');
                }, 700);
                return;
            }
            if (!hasReceipt && !freeEnrollmentReady
                && !freeEnrollmentRelease
                && !finalReleaseFromReady
                && (transactionStatus.value === 'Paid' || transactionStatus.value === 'Verified')) {
                event.preventDefault();
                showSavingOverlay();
                window.setTimeout(function() { showReceiptRequiredModal(); }, 700);
                return;
            }
            if (requestStatus.value === 'Released' && currentRequestStatus !== 'Released') {
                let acknowledgementError = '';
                if (!hasSavedSignature) {
                    acknowledgementError = 'The student must save a signature in their Profile before this request can be released.';
                } else if (!verificationMethodField.value) {
                    acknowledgementError = 'Select how the student\'s identity was verified.';
                } else if (!releaseChecklist.some(function (checkbox) { return checkbox.checked; })) {
                    acknowledgementError = 'Select at least one release verification checklist item before saving the release.';
                }
                if (acknowledgementError) {
                    event.preventDefault();
                    releaseAckError.textContent = acknowledgementError;
                    releaseAckError.hidden = false;
                    releaseAckError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }
                releaseAckError.hidden = true;
                releaseAckError.textContent = '';
            }
            if (!updateConfirmed) {
                event.preventDefault();
                if (<?= $embedMode ? 'true' : 'false' ?>) {
                    parent.postMessage({ type: 'request-confirmation' }, window.location.origin);
                } else {
                    updateConfirmationModal.style.display = 'flex';
                    document.body.classList.add('update-confirmation-open');
                    confirmUpdateRequestButton.focus();
                }
                return;
            }
            showSavingOverlay();
        });

        function setCurrentTime() {
            const now = new Date();
            const offset = now.getTimezoneOffset() * 60000;
            const localISOTime = (new Date(now - offset)).toISOString().slice(0, 16);
            document.getElementById('release_datetime').value = localISOTime;
            console.log("Setting time to: " + localISOTime);
        }

        <?php if($updateSuccess): ?>
        (function() {
            <?php if ($embedMode): ?>
            window.parent.postMessage({ type: 'request-updated' }, window.location.origin);
            <?php else: ?>
            const modal = document.getElementById('success-modal');
            modal.classList.add('is-animating');
            modal.dataset.resultModalRedirect = 'admin.php';
            modal.style.display = 'flex';
            <?php endif; ?>
        })();
        <?php endif; ?>

        <?php if ($embedMode && !$updateSuccess): ?>
        window.parent.postMessage({ type: 'request-save-failed' }, window.location.origin);
        <?php endif; ?>

        <?php if($updateError !== ''): ?>
        window.setTimeout(function () { showReceiptRequiredModal(<?= json_encode($updateError) ?>); }, 300);
        <?php endif; ?>
        <?php if($readyForReleaseError !== ''): ?>
        window.setTimeout(function () { showReadyReceiptRequiredModal(<?= json_encode($readyForReleaseError) ?>); }, 300);
        <?php endif; ?>
        <?php if($workflowError !== ''): ?>
        window.setTimeout(function () { showReadyReceiptRequiredModal(<?= json_encode($workflowError) ?>); }, 300);
        <?php endif; ?>
    </script>
</body>
</html>

<?php exit; }
}

$showTrashSuccess = (isset($_GET['delete']) && $_GET['delete'] == 'success');
$trashedReleaseRecordsCount = max(0, (int)($_GET['trashed_release_records'] ?? 0));
$trashActionError = (string)($_GET['error'] ?? '');
$showUpdateSuccess = (isset($_GET['update']) && $_GET['update'] == 'success');
$showReceiptDeleteSuccess = !empty($_SESSION['receipt_delete_status']) && $_SESSION['receipt_delete_status'] === 'success';
unset($_SESSION['receipt_delete_status'], $_SESSION['receipt_delete_request_id']);
$transaction_receipt_index = sdf_transaction_receipt_index($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-icon-size">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        /* Sidebars and Icons */
        .sidebar-links a .icon-svg { flex: 0 0 22px; width: 22px; height: 22px; margin: 0; }
        .sidebar-links a { white-space: nowrap; }

        /* Header Buttons Container */
        .header-actions { display: flex; align-items: center; justify-content: flex-end; flex: 0 0 auto; gap: 10px; }

        /* Icon Button Style (Top Right) */
        .icon-btn {
            width: 44px; height: 44px; flex: 0 0 44px;
            display: flex; align-items: center; justify-content: center;
            border: 2px solid #000;
            box-shadow: 3px 3px 0 #000;
            cursor: pointer;
            text-decoration: none;
            color: #000;
            transition: 0.1s;
            background: #fff;
            font-size: 1.1rem; padding: 0;
        }
        .icon-btn:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
        .icon-btn:active { transform: translate(2px, 2px); box-shadow: 1px 1px 0 #000; }
        
        /* Button Colors */
        .btn-search { background: #fff; }
        .btn-delete { background: #ff4d4d; color: #fff; }

        /* Kapag Delete lang ang pinindot */
        .delete-mode-active .btn-delete { 
            transform: translate(2px, 2px); 
            box-shadow: none;
            border-style: dashed;
        }

        /* Selection Mode Logic */
        .selection-column { display: none; width: 40px; text-align: center; }
        .selection-mode .selection-column { display: table-cell; }

        /* SEARCH PANEL DESIGN (Based on Image/Screenshot) */
        .search-panel {
            display: none;
            margin: 0 0 18px;
            padding: 14px;
            border: 3px solid #000;
            box-shadow: 6px 6px 0 #000;
            background: #dbeafe; /* Light blue from image */
        }
        .search-panel.active { display: block; animation: slideDown 0.3s ease-out; }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }

        .search-box { display: flex; align-items: center; gap: 12px; }
        .search-input {
            flex: 1;
            border: 3px solid #000;
            box-shadow: 4px 4px 0 #000;
            padding: 12px 14px;
            font-size: 0.95rem;
            font-weight: bold;
            outline: none;
            background: #fff;
        }
        .search-result-count { margin: 12px 0 0; font-weight: 900; text-transform: uppercase; }
        .search-empty-row { display: none; text-align: center; font-weight: 900; text-transform: uppercase; padding: 18px; background: #fff; }
        html body.admin-body-layout .due-date-text { color: #000 !important; font-weight: bold; }
        html body.admin-body-layout .due-date-text.is-due { color: #dc2626 !important; }
        html body.admin-body-layout .due-date-text.is-released { color: #2196f3 !important; }
        
        .admin-card-header { display: flex; justify-content: space-between; align-items: center; gap: 16px; min-width: 0; margin-bottom: 20px; border-bottom: 3px solid #000; padding-bottom: 10px; }
        .admin-table-title { flex: 1 1 auto; min-width: 0; margin: 0; }
        @media (max-width: 640px) {
            .dashboard-container-admin { padding: 10px !important; }
            .dashboard-card-admin { padding: 14px !important; }
            .admin-card-header { flex-wrap: wrap; }
            .admin-table-title { flex-basis: 100%; }
            .header-actions { margin-left: auto; }
        }
        .brutal-checkbox { width: 22px; height: 22px; cursor: pointer; accent-color: #000; border: 2px solid #000; }
        .student-name-link { color: #06c; font-weight: 900; text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 3px; cursor: pointer; }
        .student-name-link:hover, .student-name-link:focus { color: #004b99; text-decoration-thickness: 2px; outline: 2px solid #000; }
            table th, table td {
            text-align: center;
        }
        /* Modals and Animations */
        #loading-overlay { position: fixed !important; inset: 0 !important; width: 100vw !important; height: 100vh !important; box-sizing: border-box; background: rgba(255, 255, 255, 0.85); display: none; flex-direction: column; justify-content: center; align-items: center; z-index: 70000; }
        #loading-overlay > .loader {
            animation: none !important;
        }
        .loader {
            width: 48px;
            height: 48px;
            display: inline-block;
            position: relative;
            border: 3px solid;
            border-color: #000 #0000 #000 #0000;
            border-radius: 50% !important;
            box-sizing: border-box;
            animation: 1s rotate linear infinite;
        }
        .loader::before,
        .loader::after {
            content: '';
            top: 0;
            left: 0;
            position: absolute;
            border: 10px solid transparent;
            border-bottom-color: #000;
            transform: translate(-10px, 19px) rotate(-35deg);
        }
        .loader::after {
            border-color: #000 #0000 #0000 #0000;
            transform: translate(32px, 3px) rotate(-35deg);
        }
        @keyframes rotate {
            100% { transform: rotate(360deg); }
        }
        
        #success-modal-new { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); display: none; justify-content: center; align-items: center; z-index: 50000; }
        .success-card { background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0px #000; padding: 40px; text-align: center; max-width: 400px; width: 90%; animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        @keyframes popIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        
        .circle-wrap { width: 90px; height: 90px; margin: 0 auto 20px; position: relative; }
        .circle-check { width: 90px; height: 90px; }
        .circle-check-bg { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 0; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        .show-check .circle-check-tick { animation: drawTick 0.4s 0.2s ease forwards; }
        @keyframes drawTick { to { stroke-dashoffset: 0; } }
        
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); display: none; align-items: center; justify-content: center; z-index: 9999; }
        #request-validation-modal { position: fixed !important; inset: 0 !important; width: 100vw !important; height: 100vh !important; background: rgba(0, 0, 0, 0.5) !important; z-index: 80000; }
        #request-validation-modal .custom-modal,
        #request-validation-modal .message-text,
        #request-validation-modal h2 { user-select: none; }
        .custom-modal { background: #fff; border: 4px solid #000; box-shadow: 12px 12px 0px #000; width: 450px; padding: 40px; text-align: center; animation: popIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        .modal-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .btn-confirm { background: #ff4d4d; color: #fff; padding: 15px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 5px 5px 0px #000; transition: 0.1s; }
        .btn-cancel { background: #fff; color: #000; padding: 15px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 5px 5px 0px #000; transition: 0.1s; }
        .btn-ok { background: #2ecc71; color: #000; padding: 15px 28px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 5px 5px 0px #000; transition: 0.1s; margin-top: 25px; }
        .btn-ok:hover, .btn-confirm:hover, .btn-cancel:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0px #000; }
        .btn-ok:active, .btn-confirm:active, .btn-cancel:active { transform: translate(2px, 2px); box-shadow: 1px 1px 0px #000; }
        .message-text { font-weight: bold; line-height: 1.6; color: #222; }
        .request-editor-overlay { position: fixed; inset: 0; z-index: 60000; display: none; align-items: center; justify-content: center; padding: 20px; box-sizing: border-box; overflow-y: auto; background: rgba(0,0,0,.8); }
        .request-editor-overlay { scrollbar-width: none; }
        .request-editor-overlay::-webkit-scrollbar { display: none; }
        .request-editor-overlay.is-release-transition { align-items: flex-start; justify-content: center; padding-top: 20px; }
        .request-editor-panel { width: min(780px, calc(100vw - 40px)); height: auto; max-height: none; min-height: 0; margin: auto; overflow: visible; border: 0; outline: 0; box-shadow: none; background: transparent; }
        .request-editor-overlay.is-release-transition .request-editor-panel { margin-top: 0; margin-bottom: auto; }
        .request-editor-frame { display: block; width: 100%; height: min(600px, calc(100dvh - 40px)); max-height: none; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent; }
        html body .request-editor-overlay .request-editor-panel,
        html body .request-editor-overlay .request-editor-frame {
            border: 0 !important;
            border-radius: 0 !important;
            outline: 0 !important;
            box-shadow: none !important;
            background: transparent !important;
        }
        #request-validation-modal .custom-modal { animation: none; }
        .request-editor-overlay.is-saving { display: none !important; }
        body.request-editor-open { overflow: hidden; }
        #parent-update-confirmation-modal { position:fixed; inset:0; z-index:90000; display:none; align-items:center; justify-content:center; padding:16px; box-sizing:border-box; background:rgba(0,0,0,.65); }
        #parent-update-confirmation-modal.show { display:flex; }
        #parent-update-confirmation-modal .update-confirmation-card { animation:popIn .3s cubic-bezier(.175,.885,.32,1.275); }
        html body.admin-body-layout #parent-update-confirmation-modal .update-confirmation-icon svg { fill:none !important; stroke:#8f1019 !important; stroke-width:1.8 !important; stroke-linecap:round !important; stroke-linejoin:round !important; }
        html body.admin-body-layout #parent-update-confirmation-modal #parent-confirm-update-request { order:1; color:#fff !important; background:#8f1019 !important; border-color:#8f1019 !important; }
        html body.admin-body-layout #parent-update-confirmation-modal #parent-cancel-update-confirmation { order:2; color:#650912 !important; background:#fff !important; border-color:#e8dfdc !important; }
        @media (max-width: 640px) { .request-editor-overlay { padding: 12px; } .request-editor-overlay.is-release-transition { padding-top: 12px; } .request-editor-panel { width: 100%; } .request-editor-frame { height: min(600px, calc(100dvh - 24px)); } }
    </style>
    </head>
<body class="admin-body-layout">

    <div id="loading-overlay">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text" style="margin-top: 25px; font-weight: 900; background: #000; color: #fff; padding: 8px 20px;">Processing...</div>
    </div>

    <div id="success-modal-new">
        <div class="success-card">
            <div class="circle-wrap" id="circleWrap">
                <svg class="circle-check" viewBox="0 0 100 100">
                    <circle class="circle-check-bg" cx="50" cy="50" r="45"/>
                    <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
                </svg>
            </div>
            <h2>Successful</h2>
            <p id="successMessage"></p>
        </div>
    </div>

    <div class="sidebar" id="sidebar">
        <a href="javascript:void(0)" class="close-sidebar">&times;</a>
        <div class="sidebar-header">
            <div class="sidebar-brand-logo">
                <span class="sidebar-logo-fallback" hidden aria-hidden="true">CSU</span>
                <img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true; this.previousElementSibling.hidden=false;">
            </div>
            <h3>REGISTRAR</h3>
            <p style="font-size: 0.8rem; font-weight: bold;"><?php echo htmlspecialchars(sdf_format_student_name($_SESSION['user']['name'])); ?></p>
        </div>
        <ul class="sidebar-links">
            <li><a href="admin.php" class="active"><i class="fas fa-gauge"></i> Dashboard</a></li>
            <li><a href="student_list.php"><i class="fas fa-user-graduate"></i> Student List</a></li>
                <li><a href="logbook.php"><i class="fas fa-book"></i> E-Logbook</a></li>
            <li><a href="reports.php"><i class="fas fa-file-contract"></i> Reports</a></li>
            <li><a href="transaction_receipt.php"><i class="fas fa-money-check-dollar"></i> Transaction</a></li>
            <li><a href="trash.php"><i class="fas fa-trash-can"></i> Trash Bin</a></li>
            <li><a href="settings.php"><i class="fas fa-gears"></i> Settings</a></li>
            <li><hr style="border: 1px solid #000;"></li>
            <li><a href="logout.php" class="logout-link"><i class="fas fa-right-from-bracket"></i> Logout</a></li>
        </ul>
    </div>

    <div class="admin-main-content">
        <header class="admin-header">
            <div class="hamburger-container">
                <input type="checkbox" id="label-check">
                <label for="label-check" class="hamburger-label" id="hamburger">
                    <div class="line1"></div>
                    <div class="line2"></div>
                    <div class="line3"></div>
                </label>
            </div>
            <h2 class="welcome-text">DASHBOARD</h2>
        </header>

        <?php if ($trashActionError === 'trash_failed' || $trashActionError === 'empty'): ?>
            <div role="alert" style="margin:0 30px 16px;padding:14px;border:2px solid #8f1019;background:#fff0f0;color:#650912;font-weight:900;">
                <?php if ($trashActionError === 'empty'): ?>Select at least one request first.<?php else: ?>The selected request could not be moved to Trash. Refresh the page and try again.<?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="dashboard-container-admin">
            <div class="dashboard-card-admin" id="mainCard">
                <form id="trashForm" action="trash_action.php" method="POST">
                    <input type="hidden" name="action" value="trash_multiple">
                    <input type="hidden" name="from" value="admin.php">

                    <div class="admin-card-header">
                        <h3 class="admin-table-title">Incoming Document Requests</h3>
                        <div class="header-actions">
                            <button type="button" id="headerSearchBtn" class="icon-btn btn-search" title="Search" aria-label="Search requests" aria-expanded="false" aria-controls="searchPanel"><i class="fas fa-search"></i></button>
                            <button type="button" id="headerDeleteBtn" class="icon-btn btn-delete" title="Trash" aria-label="Select requests to move to trash"><i class="fas fa-trash"></i></button>
                        </div>
                    </div>

                    <div id="searchPanel" class="search-panel">
                        <div class="search-box">
                            <i class="fas fa-search"></i>
                            <input type="text" id="requestSearchInput" class="search-input" placeholder="Search request by student name, document, purpose, status..." autocomplete="off">
                        </div>
                        <p id="searchResultCount" class="search-result-count" aria-live="polite"></p>
                    </div>

                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th class="selection-column"><input type="checkbox" id="selectAll" class="brutal-checkbox"></th>
                                    <th>Student Name</th>
                                    <th>Document</th>
                                    <th>Academic Year, Semester & Purpose</th>
                                    <th>Amount</th>
                                    <th>Date of Release</th>
                                    <th>Date & Time Requested</th>
                                    <th>Status</th>
                                    <th>Receipt</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $result = $conn->query("SELECT r.*, u.name, t.receipt AS transaction_receipt FROM requests r JOIN users u ON r.user_id = u.user_id LEFT JOIN transactions t ON r.request_id = t.request_id WHERE r.deleted_at IS NULL ORDER BY r.request_id DESC");
                                while($row = $result->fetch_assoc()){
                                    $currentStatus = $row['status'] ?: 'On-Hold';
                                    $statusClass = strtolower(str_replace(' ', '-', $currentStatus));
                                    ?>
                                    <tr class="request-row">
                                        <td class="selection-column">
                                            <input type="checkbox" name="request_ids[]" value="<?php echo $row['request_id']; ?>" class="brutal-checkbox row-checkbox">
                                        </td>
                                        <td><a href="admin.php?request_editor=<?php echo (int)$row['request_id']; ?>" class="student-name-link" data-request-id="<?php echo (int)$row['request_id']; ?>" title="Edit Request"><?php echo htmlspecialchars(sdf_format_student_name($row['name'])); ?></a></td>
                                        <td><?php echo htmlspecialchars(str_ireplace('Assessment Form', 'Enrollment Form', (string)$row['document'])); ?></td>
                                        <td><small><?php echo htmlspecialchars($row['purpose']); ?></small></td>
                                        <td style="font-weight: bold;">&#8369;<?php echo number_format($row['amount'], 2); ?></td>
                                        <td style="font-size: 0.85rem;">
                                            <?php
                                                $display_due_date = !empty($row['expected_release_at']) ? $row['expected_release_at'] : (!empty($row['due_date']) ? $row['due_date'] . ' 09:00:00' : '');
                                                $is_released_row = in_array(strtolower(trim((string)$row['status'])), ['received', 'released'], true);
                                                if ($display_due_date) {
                                                    $due_ts = strtotime($display_due_date);
                                                    $is_overdue = !$is_released_row && $due_ts !== false && $due_ts <= time();
                                                    $due_classes = 'due-date-text';
                                                    if ($is_released_row) {
                                                        $due_classes .= ' is-released';
                                                    } elseif ($is_overdue) {
                                                        $due_classes .= ' is-due';
                                                    }
                                                    echo '<span class="' . $due_classes . '" data-due-ts="' . (int)$due_ts . '" data-status="' . htmlspecialchars((string)$row['status'], ENT_QUOTES) . '">' . date("Y-m-d H:i:s", $due_ts) . '</span>';
                                                } else {
                                                    echo '-';
                                                }
                                            ?>
                                        </td>
                                        <td style="font-size: 0.85rem;"><?php echo date("M d, Y | h:i A", strtotime($row['request_date'])); ?></td>
                                        <td><span class='status-pill <?php echo $statusClass; ?>'><?php echo strtoupper($currentStatus); ?></span></td>
                                        <td style="font-size: 0.85rem;">
                                            <?php
                                                $receipt_file = !empty($row['receipt'])
                                                    ? sdf_receipt_primary_path($row['receipt'])
                                                    : (!empty($row['transaction_receipt'])
                                                        ? sdf_receipt_primary_path($row['transaction_receipt'])
                                                        : (!empty($transaction_receipt_index[(int)$row['request_id']]) ? $transaction_receipt_index[(int)$row['request_id']] : ''));
                                                $receipt_url = $receipt_file ? 'view_receipt.php?request_id=' . (int)$row['request_id'] . '&file=' . rawurlencode($receipt_file) : '';
                                            ?>
                                            <?php if (!empty($receipt_url)): ?>
                                                <a href="<?php echo htmlspecialchars($receipt_url); ?>" rel="noopener" style="font-weight: 900; text-transform: uppercase;">View Receipt</a>
                                            <?php else: ?>
                                                No Receipt
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php } ?>
                                <tr id="noSearchResultsRow" class="search-empty-row">
                                    <td colspan="9">No search request found.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="request-editor-overlay" id="requestEditorModal" aria-modal="true" role="dialog" aria-label="Update request">
        <div class="request-editor-panel">
            <iframe class="request-editor-frame" id="requestEditorFrame" title="Update request form" frameborder="0"></iframe>
        </div>
    </div>

    <div id="parent-update-confirmation-modal" role="alertdialog" aria-modal="true" aria-labelledby="parent-update-confirmation-title" aria-describedby="parent-update-confirmation-message">
        <div class="update-confirmation-card">
            <div class="update-confirmation-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 3h12l3 3v15H4V3h1zm3 0v6h8V3M8 21v-8h8v8"/></svg></div>
            <h2 id="parent-update-confirmation-title">Update request?</h2>
            <p id="parent-update-confirmation-message">Are you sure you want to update this request?</p>
            <div class="update-confirmation-actions">
                <button type="button" id="parent-confirm-update-request">CONTINUE</button>
                <button type="button" id="parent-cancel-update-confirmation">CANCEL</button>
            </div>
        </div>
    </div>

    <div id="request-validation-modal" class="modal-overlay" role="alertdialog" aria-modal="true" aria-labelledby="request-validation-title" style="z-index: 80000;">
        <div class="custom-modal">
            <i class="fas fa-exclamation-circle modal-svg" aria-hidden="true"></i>
            <h2 id="request-validation-title">NOTICE</h2>
            <p id="request-validation-message" class="message-text"></p>
            <button type="button" class="btn-ok" id="request-validation-ok">OK</button>
        </div>
    </div>

    <div class="modal-overlay" id="confirmModal">
    <div class="custom-modal">
        <i class="fas fa-trash-can" style="font-size: 3.5rem; color: #ff4d4d; display: block; text-align: center; margin-bottom: 18px;"></i>
        <h2 class="modal-title">MOVE TO TRASH BIN?</h2>
        <p class="modal-text">Do you really want to proceed with moving the selected items to the trash?</p>
        <div class="modal-btns">
            <button type="button" class="btn-confirm" onclick="confirmTrash()">CONTINUE</button>
            <button type="button" class="btn-cancel" onclick="closeModal()">CANCEL</button>
        </div>
    </div>
</div>

    <script>
        const requestEditorModal = document.getElementById('requestEditorModal');
        const requestEditorFrame = document.getElementById('requestEditorFrame');
        const parentUpdateConfirmationModal = document.getElementById('parent-update-confirmation-modal');
        const parentConfirmUpdateButton = document.getElementById('parent-confirm-update-request');
        const parentCancelUpdateButton = document.getElementById('parent-cancel-update-confirmation');
        function closeParentUpdateConfirmation() {
            parentUpdateConfirmationModal.classList.remove('show');
        }
        parentCancelUpdateButton.addEventListener('click', closeParentUpdateConfirmation);
        parentConfirmUpdateButton.addEventListener('click', function() {
            closeParentUpdateConfirmation();
            requestEditorFrame.contentWindow.postMessage({ type: 'request-confirmation-continue' }, window.location.origin);
        });
        function closeRequestEditor() {
            requestEditorModal.style.display = 'none';
            requestEditorModal.classList.remove('is-saving');
            document.body.classList.remove('request-editor-open');
        }

        let loadedRequestUrl = '';
        let loadingRequestUrl = '';
        let pendingRequestUrl = '';

        requestEditorFrame.addEventListener('load', function () {
            loadedRequestUrl = loadingRequestUrl;

            // Buksan lamang kapag ready na ang tamang request form.
            if (pendingRequestUrl && loadedRequestUrl === pendingRequestUrl) {
                requestEditorModal.style.display = 'flex';
                document.body.classList.add('request-editor-open');
                pendingRequestUrl = '';
            }
        });

        document.querySelectorAll('.student-name-link[data-request-id]').forEach(link => {
            // I-load nang maaga habang naka-hover ang mouse sa pangalan.
            link.addEventListener('mouseenter', function () {
                const url = this.href;

                if (loadedRequestUrl === url || loadingRequestUrl === url) {
                    return;
                }

                loadingRequestUrl = url;
                requestEditorFrame.src = url;
            });

            link.addEventListener('click', function (event) {
                event.preventDefault();

                const url = this.href;

                // Kung loaded na, buksan agad ang form.
                if (loadedRequestUrl === url && loadingRequestUrl === url) {
                    requestEditorModal.style.display = 'flex';
                    document.body.classList.add('request-editor-open');
                    return;
                }

                // Kung hindi pa loaded, hintayin muna bago ipakita ang modal.
                pendingRequestUrl = url;

                if (loadingRequestUrl !== url) {
                    loadingRequestUrl = url;
                    requestEditorFrame.src = url;
                }
            });
        });
        requestEditorModal.addEventListener('click', event => {
            if (event.target === requestEditorModal) closeRequestEditor();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && requestEditorModal.style.display === 'flex') closeRequestEditor();
        });
        window.addEventListener('message', event => {
            if (event.origin !== window.location.origin) return;
            const loadingText = document.querySelector('#loading-overlay .loader-text');
            if (event.data?.type === 'close-request-editor') { closeRequestEditor(); return; }
            if (event.data?.type === 'request-confirmation') {
                parentUpdateConfirmationModal.classList.add('show');
                parentConfirmUpdateButton.focus();
                return;
            }
            if (event.data?.type === 'request-editor-resize') {
                const contentHeight = Math.max(240, Number(event.data.height) || 0);
                requestEditorFrame.style.height = contentHeight + 'px';
                requestEditorModal.classList.toggle('is-release-transition', event.data.releaseTransition === true);
                return;
            }
            if (event.data?.type === 'request-saving') {
                requestEditorModal.classList.add('is-saving');
                loadingText.textContent = 'Saving Changes...';
                loader.style.display = 'flex';
                return;
            }
            if (event.data?.type === 'request-save-failed') {
                requestEditorModal.classList.remove('is-saving');
                loader.style.display = 'none';
                loadingText.textContent = 'Processing...';
                return;
            }
            if (event.data?.type === 'request-validation') {
                requestEditorModal.classList.remove('is-saving');
                loader.style.display = 'none';
                const validationModal = document.getElementById('request-validation-modal');
                const validationMessage = document.getElementById('request-validation-message');
                validationMessage.textContent = event.data.message || 'Please check the required fields.';
                validationModal.style.display = 'flex';
                document.getElementById('request-validation-ok').focus();
                return;
            }
            if (event.data?.type === 'request-updated') {
                window.location.href = 'admin.php?update=success';
            }
        });

        document.getElementById('request-validation-ok').addEventListener('click', function () {
            document.getElementById('request-validation-modal').style.display = 'none';
            requestEditorModal.classList.remove('is-saving');
        });

        // Selectors
        const mainCard = document.getElementById('mainCard');
        const trashForm = document.getElementById('trashForm');
        const confirmModal = document.getElementById('confirmModal');
        const selectAll = document.getElementById('selectAll');
        const loader = document.getElementById('loading-overlay');
        const headerSearchBtn = document.getElementById('headerSearchBtn');
        const headerDeleteBtn = document.getElementById('headerDeleteBtn');
        const searchPanel = document.getElementById('searchPanel');
        const requestSearchInput = document.getElementById('requestSearchInput');
        const searchResultCount = document.getElementById('searchResultCount');
        const noSearchResultsRow = document.getElementById('noSearchResultsRow');
        const requestRows = document.querySelectorAll('.request-row');
        const dueDateTexts = document.querySelectorAll('.due-date-text');

        // Prevent Enter in the search field from submitting the trash form.
        trashForm.addEventListener('submit', function(event) {
            event.preventDefault();
        });

        function refreshDueDateFont() {
            const now = Math.floor(Date.now() / 1000);
            dueDateTexts.forEach(function(el) {
                const dueTs = parseInt(el.getAttribute('data-due-ts'), 10);
                const status = (el.getAttribute('data-status') || '').trim().toLowerCase();
                if (!dueTs) return;
                if (status === 'released') {
                    el.classList.add('is-released');
                    el.classList.remove('is-due');
                    return;
                }
                if (now >= dueTs) {
                    el.classList.add('is-due');
                    el.classList.remove('is-released');
                } else {
                    el.classList.remove('is-due');
                    el.classList.remove('is-released');
                }
            });
        }

        refreshDueDateFont();
        setInterval(refreshDueDateFont, 1000);

        // Search Toggle logic (Image design)
        headerSearchBtn.addEventListener('click', function() {
            const isActive = searchPanel.classList.toggle('active');
            headerSearchBtn.setAttribute('aria-expanded', isActive ? 'true' : 'false');
            if (isActive) requestSearchInput.focus();
        });

        // Mode Logic
        function enterMode(modeClass) {
            mainCard.classList.add('selection-mode'); // Para lumabas ang checkboxes
            mainCard.classList.remove('delete-mode-active'); // Reset highlights
            mainCard.classList.add(modeClass); // I-apply ang highlight sa pinindot lang
        }

        function exitMode() {
            mainCard.classList.remove('selection-mode', 'delete-mode-active');
            selectAll.checked = false;
            document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = false);
        }

        // Delete Button logic
        headerDeleteBtn.addEventListener('click', function() {
            if (!mainCard.classList.contains('delete-mode-active')) {
                enterMode('delete-mode-active');
            } else {
                const checkedCount = document.querySelectorAll('.row-checkbox:checked').length;
                if (checkedCount > 0) {
                    confirmModal.style.display = 'flex';
                } else {
                    exitMode();
                }
            }
        });

        function closeModal() {
            confirmModal.style.display = 'none';
            exitMode();
        }
        function confirmTrash() {
            confirmModal.style.display = 'none';
            loader.style.display = 'flex';
            trashForm.submit(); 
        }

        selectAll.addEventListener('change', function() {
            document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = this.checked);
        });

        // Search logic
        function filterRequests() {
            let visibleCount = 0;
            const normalizedSearch = requestSearchInput.value.trim().toLowerCase();
            requestRows.forEach(row => {
                const isMatch = row.innerText.toLowerCase().includes(normalizedSearch);
                row.style.display = isMatch ? '' : 'none';
                if (isMatch) visibleCount++;
            });
            noSearchResultsRow.style.display = visibleCount === 0 ? 'table-row' : 'none';
            searchResultCount.textContent = `Showing ${visibleCount} of ${requestRows.length} requests`;
        }

        requestSearchInput.addEventListener('input', filterRequests);
        filterRequests();

        // Sidebar logic
        const burgerInput = document.getElementById('label-check');
        const sidebar = document.getElementById('sidebar');
        const closeBtn = document.querySelector('.close-sidebar');
        burgerInput.addEventListener('change', function() {
            sidebar.classList.toggle('active', this.checked);
        });
        if (closeBtn) {
            closeBtn.addEventListener('click', function(e) {
                e.preventDefault();
                sidebar.classList.remove('active');
                burgerInput.checked = false;
            });
        }

        // Success Modal logic
        (function() {
            const showTrash = <?php echo json_encode($showTrashSuccess); ?>;
            const trashedReleaseRecordsCount = <?php echo json_encode($trashedReleaseRecordsCount); ?>;
            const showUpdate = <?php echo json_encode($showUpdateSuccess); ?>;
            const showReceiptDelete = <?php echo json_encode($showReceiptDeleteSuccess); ?>;
            if (showTrash || showUpdate || showReceiptDelete) {
                const modal = document.getElementById('success-modal-new');
                const msg = document.getElementById('successMessage');
                modal.classList.add('is-animating');
                modal.style.display = 'flex';
                msg.innerText = showReceiptDelete
                    ? "Receipt deleted successfully."
                    : (showTrash
                        ? (trashedReleaseRecordsCount > 0
                            ? "Request moved to Trash. Its " + trashedReleaseRecordsCount + " completed E-Logbook release record(s) remain saved and can be restored with the request."
                            : "Request Moved to Trash successfully.")
                        : "Request updated successfully.");
                // Tanggalin ang success flags para hindi maulit ang modal sa refresh.
                if (window.history && window.history.replaceState) {
                    const cleanUrl = new URL(window.location.href);
                    cleanUrl.searchParams.delete('update');
                    cleanUrl.searchParams.delete('delete');
                    cleanUrl.searchParams.delete('trashed_release_records');
                    window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
                }
            }
        })();
    </script>
</body>
</html>
