<?php
session_start();
include "config/db.php";
if(!isset($_SESSION['user']) || !isset($_SESSION['user']['user_id'])){
    header("Location: login.php");
    exit();
}
$user_id = (int)$_SESSION['user']['user_id'];
$request_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($request_id <= 0 && !empty($_SESSION['latest_request_id'])) {
    $request_id = (int)$_SESSION['latest_request_id'];
}
$request = null;
if ($request_id > 0) {
    $stmt = $conn->prepare("
        SELECT r.*, u.name, u.student_id, u.course, u.year_level, u.email,
               t.transaction_id, t.amount AS transaction_amount, t.remarks AS transaction_remarks,
               t.payment_date, t.ready_at AS transaction_ready_at, t.released_at AS transaction_released_at,
               t.receipt AS transaction_receipt
        FROM requests r
        JOIN users u ON r.user_id = u.user_id
        LEFT JOIN transactions t ON r.request_id = t.request_id
        WHERE r.request_id = ? AND r.user_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("ii", $request_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $request = $result ? $result->fetch_assoc() : null;
}
if(!$request){
    $stmt = $conn->prepare("
        SELECT r.*, u.name, u.student_id, u.course, u.year_level, u.email,
               t.transaction_id, t.amount AS transaction_amount, t.remarks AS transaction_remarks,
               t.payment_date, t.ready_at AS transaction_ready_at, t.released_at AS transaction_released_at,
               t.receipt AS transaction_receipt
        FROM requests r
        JOIN users u ON r.user_id = u.user_id
        LEFT JOIN transactions t ON r.request_id = t.request_id
        WHERE r.user_id = ?
        ORDER BY r.request_id DESC
        LIMIT 1
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $request = $result ? $result->fetch_assoc() : null;
}
$submitted_at = $request && !empty($request['request_date']) ? strtotime($request['request_date']) : time();
$due_at = null;
if ($request && !empty($request['expected_release_at'])) {
    $due_at = strtotime($request['expected_release_at']);
} elseif ($request && !empty($request['due_date'])) {
    $due_at = strtotime($request['due_date'] . ' 09:00:00');
}
$formatted_submitted = date('F d, Y h:i A', $submitted_at);
$formatted_submitted_date = date('F d, Y', $submitted_at);
$formatted_submitted_time = date('h:i A', $submitted_at);
$formatted_due = $due_at ? date('F d, Y, h:i A', $due_at) : 'Not yet available';
$user_name = $_SESSION['user']['name'];
$acknowledgement_link = 'acknowledgement_receipt.php' . (($request && !empty($request['request_id'])) ? '?id=' . (int)$request['request_id'] : '');
$is_released = $request && isset($request['status']) && strcasecmp(trim($request['status']), 'Released') === 0;
$receipt_upload_error = '';
$transaction_receipt_index = sdf_transaction_receipt_index($conn);
function sdf_detect_receipt_extension($tmp_name, $original_name) {
    $allowed = [
        'jpg'  => 'jpg',
        'jpeg' => 'jpg',
        'png'  => 'png',
        'gif'  => 'gif',
        'webp' => 'webp',
        'bmp'  => 'bmp',
        'svg'  => 'svg',
        'pdf'  => 'pdf',
    ];
    $ext = strtolower(pathinfo((string)$original_name, PATHINFO_EXTENSION));
    if (isset($allowed[$ext])) {
        return $allowed[$ext];
    }
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)@finfo_file($finfo, $tmp_name);
            finfo_close($finfo);
        }
    } elseif (function_exists('mime_content_type')) {
        $mime = (string)@mime_content_type($tmp_name);
    }
    $mime_map = [
        'image/jpeg'    => 'jpg',
        'image/png'     => 'png',
        'image/gif'     => 'gif',
        'image/webp'    => 'webp',
        'image/bmp'     => 'bmp',
        'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf',
    ];
    return $mime_map[$mime] ?? '';
}
if(isset($_POST['upload_receipt']) && $request && !$is_released){
    if (!empty($_POST['request_id'])) {
        $request_id = (int)$_POST['request_id'];
    }
    if(!isset($_FILES['payment_receipt'])){
        $receipt_upload_error = 'Please choose at least one valid receipt file.';
    } else {
        $upload_dir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts';
        if(!is_dir($upload_dir)){
            mkdir($upload_dir, 0777, true);
        }
        $names = is_array($_FILES['payment_receipt']['name']) ? $_FILES['payment_receipt']['name'] : [$_FILES['payment_receipt']['name']];
        $tmp_names = is_array($_FILES['payment_receipt']['tmp_name']) ? $_FILES['payment_receipt']['tmp_name'] : [$_FILES['payment_receipt']['tmp_name']];
        $errors = is_array($_FILES['payment_receipt']['error']) ? $_FILES['payment_receipt']['error'] : [$_FILES['payment_receipt']['error']];
        $saved_receipts = [];
        foreach ($names as $index => $original_name) {
            $original_name = (string)$original_name;
            $tmp_name = $tmp_names[$index] ?? '';
            $upload_error = (int)($errors[$index] ?? UPLOAD_ERR_NO_FILE);
            if ($upload_error !== UPLOAD_ERR_OK || trim((string)$tmp_name) === '') {
                continue;
            }
            $detected_ext = sdf_detect_receipt_extension($tmp_name, $original_name);
            if ($detected_ext === '') {
                continue;
            }
            $ext_suffix = '.' . $detected_ext;
            // Keep the student-selected filename in the stored name so it can
            // be shown after the redirect, while the prefix prevents collisions.
            $source_base = pathinfo(basename($original_name), PATHINFO_FILENAME);
            $source_base = preg_replace('/[^\pL\pN._ -]+/u', '_', $source_base);
            $source_base = trim((string)$source_base, " ._");
            if ($source_base === '') {
                $source_base = 'receipt';
            }
            $display_filename = $source_base . $ext_suffix;
            $file_name = $display_filename;
            $duplicate_number = 1;
            while (file_exists($upload_dir . DIRECTORY_SEPARATOR . $file_name)) {
                $file_name = $source_base . ' (' . $duplicate_number . ')' . $ext_suffix;
                $duplicate_number++;
            }
            $relative_path = 'uploads/receipts/' . $file_name;
            $target_path = $upload_dir . DIRECTORY_SEPARATOR . $file_name;
            if (move_uploaded_file($tmp_name, $target_path)) {
                $saved_receipts[] = $relative_path;
            }
        }
        if (empty($saved_receipts)) {
            $receipt_upload_error = 'Please choose at least one valid receipt file.';
        } else {
            $receipt_payload = json_encode($saved_receipts, JSON_UNESCAPED_SLASHES);
            $stmt = $conn->prepare("UPDATE requests SET receipt = ? WHERE request_id = ? AND user_id = ?");
            if($stmt){
                $stmt->bind_param("sii", $receipt_payload, $request_id, $user_id);
                if($stmt->execute()){
                    $tx_stmt = $conn->prepare("UPDATE transactions SET receipt = ? WHERE request_id = ?");
                    if($tx_stmt){
                        $tx_stmt->bind_param("si", $receipt_payload, $request_id);
                        $tx_stmt->execute();
                        $tx_stmt->close();
                    }
                    $_SESSION['receipt_upload_status'] = 'success';
                    header("Location: acknowledgement_receipt.php?id=" . $request_id);
                    exit();
                }
                $stmt->close();
            }
            $receipt_upload_error = 'Unable to save receipt reference.';
        }
    }
}
$receipt_upload_success = !empty($_SESSION['receipt_upload_status']) && $_SESSION['receipt_upload_status'] === 'success';
$receipt_delete_success = !empty($_SESSION['receipt_delete_status']) && $_SESSION['receipt_delete_status'] === 'success';
unset($_SESSION['receipt_upload_status']);
unset($_SESSION['receipt_delete_status']);
// Allow download whenever a valid request is available and the request is not yet released.
// The PDF/PNG export is generated client-side from the visible receipt card, so no
// separate server-side generated file flag is required for this flow.
$isGenerated = !empty($request) && !$is_released;
// Parse the purpose field to extract AY, Semester, and Purpose
$ay_semester_purpose = ['academic_year' => 'N/A', 'semester' => 'N/A', 'purpose' => 'N/A'];
if ($request && !empty($request['purpose'])) {
    $purpose_str = $request['purpose'];
    // Pattern: "AY: 2024-2025 | Sem: 1st Semester | Purpose: Scholarship"
    if (preg_match('/AY:\s*([^|]+?)\s*\|\s*Sem:\s*([^|]+?)\s*\|\s*Purpose:\s*(.+)/', $purpose_str, $matches)) {
        $ay_semester_purpose['academic_year'] = trim($matches[1]);
        $ay_semester_purpose['semester'] = trim($matches[2]);
        $ay_semester_purpose['purpose'] = trim($matches[3]);
    } else {
        // If parsing fails, use the whole string as purpose
        $ay_semester_purpose['purpose'] = $purpose_str;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-fixes">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        .dropdown-container { display: none; list-style: circle; padding-left: 35px; }
        .dropdown-container li { margin-bottom: 10px; }
        .dropdown-container a,
        .dropdown-container a:hover,
        .dropdown-container a.active { padding: 12px; border: 3px solid transparent; background: transparent; box-shadow: none; }
        .dropdown-container a:hover { border-color: #000; background: #fff; box-shadow: 6px 6px 0 #000; }
        .receipt-page { min-height: 100vh; background: #e0e0e0; padding: 30px 20px 90px; }
        .receipt-shell { max-width: 980px; margin: 0 auto; }
        .receipt-card {
            background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0 #000; padding: 28px;
        }
        .receipt-head {
            border-bottom: 3px solid #000; padding-bottom: 18px; margin-bottom: 20px;
        }
        .receipt-title { margin: 0; font-size: 1.8rem; font-weight: 900; text-transform: uppercase; }
        .receipt-subtitle { margin: 6px 0 0; font-weight: 700; }
        .receipt-grid {
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0; margin-bottom: 20px;
        }
        .receipt-box {
            border: 3px solid #000; padding: 14px 16px; background: #f7f7f7; min-height: 96px; margin-right: -3px; margin-bottom: -3px;
        }
        .receipt-box small { display: block; font-weight: 900; text-transform: uppercase; margin-bottom: 6px; }
        .receipt-box strong { font-size: 1rem; line-height: 1.5; }
        .status-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .status-table th, .status-table td { border: 2px solid #000; padding: 12px 14px; vertical-align: top; }
        .status-table th {
            width: 220px;
            background: #f1f1f1;
            text-align: left;
            color: #000 !important;
            font-weight: 900;
        }
        .status-table td { color: #000; }
        /* Hover effects in the table removed */
        .receipt-empty-copy { font-weight: 700; line-height: 1.7; }
        .ack-receipt-sheet {
            box-sizing: border-box;
            width: min(190mm, calc(100vw - 40px));
            min-height: 270mm;
            margin: 0 auto;
            padding: 10mm;
            border: 1px solid #315b46 !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            color: #24352d;
            font-family: Georgia, "Times New Roman", serif !important;
        }
        .ack-sheet-header { text-align: center; border-bottom: 1px solid #d4d9ce; padding-bottom: 14px; margin-bottom: 18px; }
        .ack-csu-logo {
            display: block; width: 70px; height: 70px; margin: 0 auto 10px;
            object-fit: contain;
        }
        .ack-csu-logo[hidden] { display: none; }
        .ack-university { margin: 0; font: 700 1.45rem Georgia, "Times New Roman", serif; color: #17291f; text-transform: uppercase; }
        .ack-campus, .ack-subtitle { margin: 3px 0 0; color: #59645e; font: 400 .95rem Arial, sans-serif; }
        .ack-title { margin: 16px 0 0; font: 700 1.25rem Georgia, "Times New Roman", serif; color: #17291f; text-transform: uppercase; }
        .ack-meta { margin: 0 0 20px; }
        .ack-meta-row, .ack-detail-row { display: flex; justify-content: space-between; gap: 24px; padding: 6px 0; font: 400 1rem Arial, sans-serif; }
        .ack-meta-row span, .ack-detail-row span { color: #59645e; }
        .ack-meta-row strong, .ack-detail-row strong { color: #18251e; text-align: right; font-weight: 700; }
        .ack-section-title { margin: 18px 0 8px; color: #24583d; font: 700 1rem Arial, sans-serif; text-transform: uppercase; }
        body.dashboard-body .ack-section-title {
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
            box-shadow: none !important;
        }
        .ack-detail-list { margin: 0; }
        .ack-amount-row { margin-top: 2px; }
        .ack-amount-row strong { font-size: 1.1rem; }
        .acknowledgement-note { margin: 18px 0 0; padding: 11px 13px; background: #fff3d3; color: #77520b; font: 400 .9rem/1.5 Arial, sans-serif; }
        .ack-sheet-footer { margin-top: 14px; text-align: center; color: #59645e; font: 400 .85rem/1.6 Arial, sans-serif; }
        .receipt-payment-section {
            margin-top: 20px;
            border: 3px dashed #000;
            padding: 18px 18px 16px;
            background: #fff;
        }
        .receipt-loader-overlay {
            position: fixed;
            inset: 0;
            background: rgba(255, 255, 255, 0.82);
            display: none;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            gap: 16px;
            z-index: 65000;
        }
        .receipt-loader-overlay.show {
            display: flex;
        }
        .receipt-loader-overlay.visible {
            display: flex;
        }
        .receipt-loader-card {
            background: transparent;
            border: 0;
            box-shadow: none;
            padding: 0;
            min-width: 0;
            text-align: center;
        }
        .receipt-loader-overlay .loader { margin: 0 auto 14px !important; }
        .receipt-loader-text {
            display: inline-block;
            padding: 9px 18px;
            background: #000;
            color: #fff;
            border: 0;
            box-shadow: 4px 4px 0 #000;
            font-weight: 900;
            text-transform: uppercase;
            font-size: 1rem;
            letter-spacing: .02em;
            line-height: 1.1;
        }
        .receipt-view-spinner {
            width: 16px;
            height: 16px;
            border: 2px solid #d9d9d9;
            border-top-color: #000;
            border-radius: 50%;
            display: none;
            animation: receiptViewSpin 0.75s linear infinite;
            flex: 0 0 auto;
        }
        @keyframes receiptViewSpin {
            to { transform: rotate(360deg); }
        }
        .receipt-view-link {
            transition: transform .15s, box-shadow .15s;
        }
        .receipt-view-link:hover {
            transform: translate(3px, 3px);
            box-shadow: 2px 2px 0 #000;
        }
        .receipt-view-link.loading {
            pointer-events: none;
            opacity: 0.9;
        }
        .receipt-view-link.loading .receipt-view-spinner {
            display: inline-block;
        }
        .receipt-view-link.loading .receipt-view-label {
            opacity: 0.7;
        }
        .capture-receipt .receipt-payment-section,
        .capture-receipt .floating-menu-wrapper { display: none !important; }
        .floating-menu-wrapper {
            position: fixed;
            right: 34px;
            bottom: 34px;
            width: 88px;
            height: 88px;
            z-index: 1000;
        }
        .floating-menu {
            position: relative;
            width: 88px;
            height: 88px;
        }
        .menu-open { display: none; }
        .menu-open-button,
        .menu-item {
            width: 84px;
            height: 84px;
            border-radius: 999px;
            position: absolute;
            right: 0;
            bottom: 0;
            border: 3px solid #000;
            box-shadow: 5px 5px 0 #000;
            display: flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            transition: transform 0.25s ease, box-shadow 0.25s ease, opacity 0.25s ease, background 0.25s ease;
        }
        .menu-open-button { background: #fff; cursor: pointer; z-index: 3; }
        .menu-open-button:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
        .menu-item {
            opacity: 0;
            pointer-events: none;
            color: #000;
            font-size: 1rem;
            font-weight: 800;
        }
        .menu-item:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
        .menu-item-content {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 6px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            line-height: 1;
        }
        .menu-item-content span { font-size: 0.68rem; }
        .menu-pdf { background: #fe4365; }
        .menu-png { background: #62c2e4; }
        .menu-print { background: #fff; }
        .menu-open:checked + .menu-open-button .line-1 {
            transform: translate(-50%, -50%) rotate(45deg);
        }
        .menu-open:checked + .menu-open-button .line-2 {
            transform: translate(-50%, -50%) scaleX(0.15);
            opacity: 0;
        }
        .menu-open:checked + .menu-open-button .line-3 {
            transform: translate(-50%, -50%) rotate(-45deg);
        }
        .floating-menu-wrapper, .floating-menu { overflow: visible; }
        .menu-open:checked ~ .menu-item,
        .floating-menu:hover .menu-item,
        .floating-menu:focus-within .menu-item { opacity: 1; pointer-events: auto; }
        .menu-open:checked ~ .menu-item:nth-child(3),
        .floating-menu:hover .menu-item:nth-child(3),
        .floating-menu:focus-within .menu-item:nth-child(3) { transform: translateY(-72px); }
        .menu-open:checked ~ .menu-item:nth-child(4),
        .floating-menu:hover .menu-item:nth-child(4),
        .floating-menu:focus-within .menu-item:nth-child(4) { transform: translateY(-144px); }
        .menu-open:checked ~ .menu-item:nth-child(5),
        .floating-menu:hover .menu-item:nth-child(5),
        .floating-menu:focus-within .menu-item:nth-child(5) { transform: translateY(-216px); }
        .menu-item::after {
            content: attr(title);
            position: absolute;
            right: calc(100% + 10px);
            top: 50%;
            transform: translate(6px, -50%);
            padding: 8px 11px;
            border: 1px solid #e6d8d4;
            border-radius: 6px;
            background: #fff;
            color: #650912;
            font-size: .76rem;
            font-weight: 800;
            line-height: 1.2;
            white-space: nowrap;
            opacity: 0;
            pointer-events: none;
            transition: opacity .15s ease, transform .15s ease;
        }
        .menu-item:hover::after,
        .menu-item:focus-visible::after { opacity: 1; transform: translate(0, -50%); }
        /* Match the compact export menu used across the admin pages. */
        body.dashboard-body .floating-menu-wrapper { right: 20px; bottom: 20px; width: 68px; height: 68px; }
        body.dashboard-body .floating-menu { width: 68px; height: 68px; overflow: visible; }
        body.dashboard-body .floating-menu :is(.menu-open-button, .menu-item) {
            box-sizing: border-box;
            width: 64px;
            height: 64px;
            border: 1px solid #e6d8d4;
            border-radius: 50%;
            box-shadow: 0 6px 18px rgba(48, 38, 42, .14);
        }
        body.dashboard-body .floating-menu .menu-open-button { background: #8f1019; }
        body.dashboard-body .floating-menu .menu-lines .lines { background: #fff; }
        body.dashboard-body .floating-menu .menu-item { background: #fff5df; color: #650912; }
        body.dashboard-body .floating-menu :is(.menu-pdf, .menu-png) { background: #f4a51c; color: #650912; }
        body.dashboard-body .floating-menu .menu-open:checked ~ .menu-item:nth-child(3),
        body.dashboard-body .floating-menu:hover .menu-item:nth-child(3),
        body.dashboard-body .floating-menu:focus-within .menu-item:nth-child(3) { transform: translateY(-76px); }
        body.dashboard-body .floating-menu .menu-open:checked ~ .menu-item:nth-child(4),
        body.dashboard-body .floating-menu:hover .menu-item:nth-child(4),
        body.dashboard-body .floating-menu:focus-within .menu-item:nth-child(4) { transform: translateY(-152px); }
        body.dashboard-body .floating-menu .menu-open:checked ~ .menu-item:nth-child(5),
        body.dashboard-body .floating-menu:hover .menu-item:nth-child(5),
        body.dashboard-body .floating-menu:focus-within .menu-item:nth-child(5) { transform: translateY(-228px); }
        @media (max-width: 700px) {
            body.dashboard-body .floating-menu-wrapper { right: 12px; bottom: 12px; }
        }
        .menu-lines { position: relative; width: 32px; height: 24px; }
        .menu-lines .lines {
            width: 28px;
            height: 4px;
            background: #000;
            border-radius: 999px;
            position: absolute;
            left: 50%;
            top: 50%;
            transition: transform 0.25s ease, opacity 0.25s ease;
        }
        .menu-lines .line-1 { transform: translate(-50%, -12px); }
        .menu-lines .line-2 { transform: translate(-50%, -50%); }
        .menu-lines .line-3 { transform: translate(-50%, 8px); }
        .payment-receipt-title {
            margin: 0 0 16px;
            font-size: 1.05rem;
            font-weight: 900;
            text-transform: uppercase;
            color: #000;
            letter-spacing: 0.02em;
        }
        .upload-wrap {
            width: 100%;
            max-width: 420px;
            margin: 0;
        }
        .upload-label {
            display: block;
            font-size: .85rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #000;
            margin-bottom: 8px;
        }
        .upload-input {
            width: 100%;
            display: block;
            border: 2px solid #000;
            background: #fff;
            color: #6b7280;
            font-size: .9rem;
            border-radius: 6px;
            box-shadow: 4px 4px 0 #000;
            outline: none;
            overflow: hidden;
            text-align: left;
        }
        .upload-input::file-selector-button {
            border: 0;
            background: #8f1019;
            color: #fff;
            font-size: .85rem;
            font-weight: 700;
            padding: 10px 14px;
            margin-right: 12px;
            cursor: pointer;
        }
        .upload-input::-webkit-file-upload-button {
            border: 0;
            background: #8f1019;
            color: #fff;
            font-size: .85rem;
            font-weight: 700;
            padding: 10px 14px;
            margin-right: 12px;
            cursor: pointer;
        }
        .upload-input::file-selector-button:hover,
        .upload-input::-webkit-file-upload-button:hover { background: #650912; }
        .upload-hint {
            font-size: .8rem;
            color: #666;
            margin-top: 6px;
        }
        .uv-upload-btn {
            margin-top: 12px;
            padding: 12px 16px;
            background: #8f1019;
            color: #fff;
            border: 1px solid #8f1019;
            border-radius: 8px;
            box-shadow: none;
            font-weight: 700;
            cursor: pointer;
            width: 100%;
            font-size: 1rem;
            transition: transform .15s, box-shadow .15s;
        }
        .uv-upload-btn i { margin-right: 8px; }
        .uv-upload-btn:hover { background: #650912; }
        .uv-upload-btn:active { transform: translateY(1px); }
        /* -- Confirmation modal -- */
        .uv-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.52);
            z-index: 9999;
            align-items: center;
            justify-content: center;
        }
        .uv-modal-overlay.show { display: flex; }
        .uv-modal-box {
            background: #fff;
            border: 1px solid #e7ddda;
            border-radius: 14px;
            box-shadow: 0 20px 55px rgba(35, 18, 20, .2);
            padding: 28px 24px;
            max-width: 400px;
            width: 90%;
            text-align: center;
        }
        .uv-modal-overlay.show .uv-modal-box {
            animation: uvConfirmPop .3s cubic-bezier(.175, .885, .32, 1.275) both;
        }
        @keyframes uvConfirmPop {
            from { transform: scale(.7); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }
        .uv-modal-box h2 {
            font-size: 1.2rem;
            font-weight: 700;
            color: #650912;
            margin: 0 0 10px;
        }
        .uv-modal-box p { font-size: .95rem; color: #444; margin: 0 0 20px; }
        .uv-modal-fname {
            display: block;
            margin-top: 6px;
            font-weight: 700;
            color: #000;
            font-size: .85rem;
            word-break: break-all;
        }
        .uv-modal-actions { display: flex; gap: 10px; justify-content: center; }
        .uv-btn-no {
            padding: 10px 24px;
            background: #fff;
            color: #650912;
            border: 1px solid #ded4d2;
            border-radius: 7px;
            box-shadow: none;
            font-weight: 650;
            cursor: pointer;
            transition: transform .15s, box-shadow .15s;
        }
        .uv-btn-no:hover { background: #f8f4f3; }
        .uv-btn-yes {
            padding: 10px 24px;
            background: #8f1019;
            color: #fff;
            border: 1px solid #8f1019;
            border-radius: 7px;
            box-shadow: none;
            font-weight: 650;
            cursor: pointer;
            transition: transform .15s, box-shadow .15s;
        }
        .uv-btn-yes:hover { background: #650912; }
        /* -- File validation notice modal -- */
        .uv-notice-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 9998;
            align-items: center;
            justify-content: center;
        }
        .uv-notice-overlay.show { display: flex; }
        .uv-notice-box {
            width: 420px;
            max-width: calc(100vw - 40px);
            background: #fff;
            border: 1px solid #e7ddda;
            border-radius: 14px;
            box-shadow: 0 20px 55px rgba(35, 18, 20, .2);
            padding: 34px 28px;
            text-align: center;
            animation: uvNoticePop .2s ease-out;
        }
        @keyframes uvNoticePop {
            from { transform: scale(.8); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }
        .uv-notice-title {
            font-size: 1.4rem;
            font-weight: 700;
            text-transform: none;
            margin: 0 0 16px;
            color: #650912;
        }
        .uv-notice-box > .modal-svg {
            display: block;
            width: 44px !important;
            height: 44px !important;
            max-width: none !important;
            margin: 0 auto 12px;
            font-size: 44px !important;
            color: #650912;
        }
        html body .uv-notice-box > svg.icon-svg.action-icon {
            display: block !important;
            width: 44px !important;
            height: 44px !important;
            max-width: none !important;
            max-height: none !important;
            padding: 0 !important;
            margin: 0 auto 12px !important;
            color: #650912 !important;
            background: transparent !important;
            border-radius: 0 !important;
            font-size: 44px !important;
        }
        .uv-notice-text {
            font-weight: 500;
            line-height: 1.6;
            margin: 0 0 24px;
            color: #51484a;
        }
        .uv-notice-btn {
            min-width: 92px;
            padding: 12px 24px;
            background: #8f1019;
            border: 1px solid #8f1019;
            border-radius: 7px;
            box-shadow: none;
            font-weight: 650;
            cursor: pointer;
            text-decoration: none;
            color: #fff;
            display: inline-block;
            transition: transform .15s, box-shadow .15s;
        }
        .uv-notice-btn:hover { background: #650912; }
        /* -- Receipt upload success modal -- */
        .receipt-success-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.65);
            z-index: 60000;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .receipt-success-overlay.show { display: flex; }
        .receipt-success-card {
            width: 100%;
            max-width: 390px;
            background: #fff;
            border: 1px solid #e7ddda;
            border-radius: 14px;
            box-shadow: 0 20px 55px rgba(35, 18, 20, .2);
            text-align: center;
            padding: 38px 28px 34px;
            animation: receiptSuccessPop .4s cubic-bezier(.175, .885, .32, 1.275);
        }
        body.dashboard-body .receipt-success-overlay .receipt-success-card {
            border: 1px solid #e7ddda !important;
            border-radius: 14px !important;
            box-shadow: 0 20px 55px rgba(35, 18, 20, .2) !important;
        }
        @keyframes receiptSuccessPop {
            from { transform: scale(.7); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }
        .receipt-success-icon {
            width: 92px;
            height: 92px;
            margin: 0 auto 28px;
        }
        .receipt-success-icon svg {
            width: 100%;
            height: 100%;
            display: block;
        }
        .receipt-success-circle {
            fill: none;
            stroke: #2ecc71;
            stroke-width: 7;
        }
        .receipt-success-check {
            fill: none;
            stroke: #2ecc71;
            stroke-width: 8;
            stroke-linecap: round;
            stroke-linejoin: round;
            stroke-dasharray: 60;
            stroke-dashoffset: 60;
        }
        .receipt-success-overlay.show .receipt-success-check {
            animation: none;
        }
        html body .receipt-success-overlay .receipt-success-icon,
        html body .receipt-success-overlay .receipt-success-icon svg {
            width: 64px !important;
            height: 64px !important;
        }
        html body .receipt-success-overlay .receipt-success-icon {
            margin: 0 auto 14px !important;
            animation: none !important;
        }
        html body .receipt-success-overlay .receipt-success-circle {
            stroke-dasharray: 283;
            stroke-dashoffset: 283;
            transform-origin: 50px 50px;
            transform: rotate(-90deg);
        }
        html body .receipt-success-overlay .receipt-success-icon.show-check .receipt-success-circle {
            animation: drawReceiptCircle .6s ease forwards;
        }
        html body .receipt-success-overlay .receipt-success-icon.show-check .receipt-success-check {
            animation: drawReceiptCheck .4s .5s ease forwards;
        }
        @keyframes drawReceiptCircle { to { stroke-dashoffset: 0; } }
        @keyframes drawReceiptCheck {
            to { stroke-dashoffset: 0; }
        }
        .receipt-success-title {
            display: inline-block;
            background: #8f1019;
            color: #fff;
            border: 0;
            border-radius: 7px;
            box-shadow: none;
            padding: 6px 16px;
            font-size: 1.35rem;
            line-height: 1;
            font-weight: 700;
            text-transform: none;
            margin: 0 0 22px;
        }
        .receipt-success-text {
            margin: 0;
            color: #000;
            font-size: 1rem;
            font-weight: 600;
            text-transform: none;
            letter-spacing: .2px;
        }
        @media (max-width: 900px) {
            .receipt-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .receipt-page { padding: 16px 14px 82px; }
            .receipt-shell { width: 100%; }
            .receipt-card {
                padding: 18px 14px;
                border-width: 3px;
                box-shadow: 6px 6px 0 #000;
            }
            .receipt-head { padding-bottom: 14px; margin-bottom: 16px; }
            .receipt-title { font-size: 1.35rem; line-height: 1.2; }
            .receipt-subtitle { font-size: .9rem; line-height: 1.45; }
            .receipt-grid { grid-template-columns: 1fr; margin-bottom: 16px; }
            .receipt-box {
                min-height: 0;
                margin: 0 0 -2px;
                padding: 12px;
            }
            .receipt-box small { font-size: .76rem; }
            .receipt-box strong { font-size: .95rem; line-height: 1.4; overflow-wrap: anywhere; }
            .status-table { table-layout: fixed; font-size: .88rem; }
            .status-table th, .status-table td { padding: 10px 8px; overflow-wrap: anywhere; }
            .status-table th { width: 40%; }
            .receipt-payment-section { margin-top: 16px; padding: 14px 12px; }
            .receipt-payment-section h2,
            .receipt-payment-section h3 { font-size: 1rem; line-height: 1.3; }
            .receipt-payment-section p,
            .receipt-payment-section label { font-size: .88rem; line-height: 1.45; }
            .receipt-payment-section input,
            .receipt-payment-section button { max-width: 100%; }
            .floating-menu-wrapper { right: 16px; bottom: 18px; transform: scale(.78); transform-origin: bottom right; }
        }
        @media print {
            .sidebar,
            .admin-header,
            .floating-menu-wrapper,
            .receipt-payment-section {
                display: none !important;
            }
            html,
            body {
                margin: 0 !important;
                padding: 0 !important;
                height: auto !important;
            }
            .receipt-page {
                background: #fff;
                padding: 0;
                min-height: auto !important;
                height: auto !important;
            }
            .receipt-shell {
                max-width: 100%;
                margin: 0;
            }
            .receipt-card {
                box-shadow: none;
                border-width: 2px;
                page-break-inside: avoid;
                break-inside: avoid;
            }
            .receipt-shell { width: 210mm; max-width: none; margin: 0; }
            .ack-receipt-sheet {
                box-sizing: border-box !important;
                width: 210mm !important;
                min-height: 297mm !important;
                margin: 0 !important;
                padding: 12mm !important;
                border: 1px solid #315b46 !important;
                border-radius: 0 !important;
                box-shadow: none !important;
            }
            .submitted-date-line,
            .submitted-time-line {
                display: block;
            }
            @page {
                size: A4 portrait;
                margin: 0;
            }
        }
    </style>
</head>
<body class="dashboard-body">
    <div class="floating-menu-wrapper">
        <nav class="floating-menu">
            <input id="floating-burger-input" name="menu-open" class="menu-open" type="checkbox">
            <label for="floating-burger-input" class="menu-open-button">
                <span class="menu-lines">
                    <span class="lines line-1"></span>
                    <span class="lines line-2"></span>
                    <span class="lines line-3"></span>
                </span>
            </label>
            <a href="javascript:void(0)" class="menu-item menu-pdf" id="fabPdf" title="Download PDF">
                <span class="menu-item-content">
                    <i class="fas fa-file-pdf"></i>
                    <span>PDF</span>
                </span>
            </a>
            <a href="javascript:void(0)" class="menu-item menu-png" id="fabPng" title="Download PNG">
                <span class="menu-item-content">
                    <i class="fas fa-file-image"></i>
                    <span>PNG</span>
                </span>
            </a>
            <a href="javascript:void(0)" class="menu-item menu-print" id="fabPrint" title="Print Receipt">
                <span class="menu-item-content">
                    <i class="fas fa-print"></i>
                    <span>Print</span>
                </span>
            </a>
        </nav>
    </div>
    <div class="main-layout">
        <nav class="sidebar" id="sidebar">
            <a href="javascript:void(0)" class="close-sidebar" aria-label="Close sidebar">&times;</a>
            <div class="sidebar-header">
                <div class="sidebar-brand-logo"><span class="sidebar-logo-fallback" hidden aria-hidden="true">CSU</span><img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true; this.previousElementSibling.hidden=false;"></div>
                <h3>Student Portal</h3>
                <p style="font-size: 0.8rem; font-weight: bold;"><?php echo htmlspecialchars(sdf_format_student_name($user_name)); ?></p>
            </div>
            <ul class="sidebar-links">
                <li><a href="dashboard.php"><i class="fas fa-home"></i> Dashboard</a></li>
                <li><a href="history.php"><i class="fas fa-history"></i> Request History</a></li>
                <li><a href="<?php echo htmlspecialchars($acknowledgement_link ?: 'acknowledgement_receipt.php'); ?>" class="active"><i class="fas fa-receipt"></i> Receipt</a></li>
                <li class="dropdown">
                    <a href="javascript:void(0)" class="dropdown-btn"><i class="fas fa-user-circle"></i> Account <i class="fas fa-caret-down"></i></a>
                    <ul class="dropdown-container">
                        <li><a href="profile.php">Profile</a></li>
                    </ul>
                </li>
                <li class="dropdown">
                    <a href="javascript:void(0)" class="dropdown-btn"><i class="fas fa-cog"></i> System <i class="fas fa-caret-down"></i></a>
                    <ul class="dropdown-container">
                        <li><a href="contacts.php">Contact</a></li>
                    </ul>
                </li>
                <li><hr style="border: 1px solid #000; margin: 10px 0;"></li>
                <li><a href="logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> Logout</a></li>
            </ul>
        </nav>
        <div class="content-wrapper">
            <header class="admin-header">
                <div class="hamburger-container">
                    <input type="checkbox" id="label-check">
                    <label for="label-check" class="hamburger-label" id="hamburger">
                        <div class="line1"></div>
                        <div class="line2"></div>
                        <div class="line3"></div>
                    </label>
                </div>
                <h2 class="welcome-text">ACKNOWLEDGEMENT RECEIPT</h2>
            <?php include __DIR__ . '/assets/student_notification_bell.php'; ?>
            </header>
            <div class="receipt-page">
                <div class="receipt-shell">
                    <?php if ($request && !$is_released): ?>
                    <div class="receipt-card ack-receipt-sheet">
                        <header class="ack-sheet-header">
                            <img class="ack-csu-logo" src="assets/csu_logo.php" alt="Cagayan State University seal" onerror="this.hidden=true;">
                            <h1 class="ack-university">Cagayan State University</h1>
                            <p class="ack-campus">Gonzaga Campus</p>
                            <h2 class="ack-title">Acknowledgement Receipt</h2>
                            <p class="ack-subtitle">Document Request Confirmation</p>
                        </header>
                        <div class="ack-meta">
                            <div class="ack-meta-row"><span>Receipt No.</span><strong><?php echo htmlspecialchars($request['receipt_no'] ?: 'Pending Generation'); ?></strong></div>
                            <div class="ack-meta-row"><span>Date Submitted</span><strong><?php echo htmlspecialchars($formatted_submitted_date); ?></strong></div>
                        </div>
                        <section aria-labelledby="ackStudentHeading">
                            <h3 class="ack-section-title" id="ackStudentHeading">Student Information</h3>
                            <div class="ack-detail-list">
                                <div class="ack-detail-row"><span>Student Name</span><strong><?php echo htmlspecialchars(sdf_format_student_name($request['name'])); ?></strong></div>
                                <div class="ack-detail-row"><span>Student ID</span><strong><?php echo htmlspecialchars($request['student_id'] ?: 'N/A'); ?></strong></div>
                                <?php
                                    $year_level_display = sdf_normalize_year_level($request['year_level'] ?? '') ?: 'N/A';
                                    $course_display = sdf_course_acronym($request['course'] ?? '');
                                ?>
                                <div class="ack-detail-row"><span>Course / Year</span><strong><?php echo htmlspecialchars(trim($course_display . ' / ' . $year_level_display, ' /')); ?></strong></div>
                            </div>
                        </section>
                        <section aria-labelledby="ackRequestHeading">
                            <h3 class="ack-section-title" id="ackRequestHeading">Request Details</h3>
                            <div class="ack-detail-list">
                                <div class="ack-detail-row"><span>Document</span><strong><?php echo htmlspecialchars(str_ireplace('Assessment Form', 'Enrollment Form', (string)$request['document'])); ?></strong></div>
                                <div class="ack-detail-row"><span>AY / Semester</span><strong><?php echo htmlspecialchars($ay_semester_purpose['academic_year'] . ', ' . $ay_semester_purpose['semester']); ?></strong></div>
                                <div class="ack-detail-row"><span>Purpose</span><strong><?php echo htmlspecialchars($ay_semester_purpose['purpose']); ?></strong></div>
                                <div class="ack-detail-row ack-amount-row"><span>Amount Due</span><strong>&#8369;<?php echo number_format((float)($request['amount'] ?? $request['transaction_amount'] ?? 0), 2); ?></strong></div>
                            </div>
                        </section>
                        <p class="acknowledgement-note">Remember: This is just an acknowledgement that the request has been submitted. This is not an official payment receipt.</p>
                        <footer class="ack-sheet-footer">Thank you for using StudentDocuFlow.<br>Generated electronically by StudentDocuFlow</footer>
                        <div class="receipt-payment-section">
                            <?php if (!empty($receipt_upload_error)): ?>
                                <div style="margin-bottom:12px;background:#ffebeb;border:2px solid #000;padding:10px 12px;font-weight:700;">
                                    <?php echo htmlspecialchars($receipt_upload_error); ?>
                                </div>
                            <?php endif; ?>
                            <?php
                                $receipt_source = !empty($request['receipt'])
                                    ? $request['receipt']
                                    : (!empty($request['transaction_receipt'])
                                        ? $request['transaction_receipt']
                                        : (!empty($transaction_receipt_index[(int)$request['request_id']]) ? $transaction_receipt_index[(int)$request['request_id']] : ''));
                                $receipt_files = array_values(array_filter(sdf_receipt_paths($receipt_source), function ($path) {
                                    return sdf_receipt_file_exists($path);
                                }));
                                $receipt_viewer_url = !empty($receipt_files) ? 'student_view_receipt.php?request_id=' . (int)$request['request_id'] . '&file=' . rawurlencode($receipt_files[0]) : '';
                            ?>
                            <?php if (!empty($receipt_files)): ?>
    <div style="display:flex;flex-direction:column;gap:8px;">
        <?php foreach ($receipt_files as $idx => $receipt_path):
            $file_basename = sdf_receipt_display_name($receipt_path);
            $file_ext = strtolower(pathinfo($file_basename, PATHINFO_EXTENSION));
            $is_pdf = $file_ext === 'pdf';
            $uploaded_at = sdf_receipt_upload_timestamp($receipt_path);
            $file_date = $uploaded_at > 0 ? date('F d Y, g:i A', $uploaded_at) : '';
        ?>
        <div style="display:flex;align-items:center;gap:10px;padding:8px 12px;background:#f9f9f9;border:1px solid #ccc;border-radius:4px;">
            <?php if ($is_pdf): ?>
                <!-- PDF icon -->
                <svg width="28" height="36" viewBox="0 0 28 36" fill="none" xmlns="http://www.w3.org/2000/svg" style="flex:0 0 auto;">
                    <rect width="28" height="36" rx="3" fill="#e74c3c"/>
                    <text x="4" y="24" font-family="Arial" font-size="11" font-weight="bold" fill="white">PDF</text>
                </svg>
            <?php else: ?>
                <!-- Image/generic icon -->
                <svg width="28" height="36" viewBox="0 0 28 36" fill="none" xmlns="http://www.w3.org/2000/svg" style="flex:0 0 auto;">
                    <rect width="28" height="36" rx="3" fill="#2980b9"/>
                    <text x="3" y="24" font-family="Arial" font-size="9" font-weight="bold" fill="white">IMG</text>
                </svg>
            <?php endif; ?>
            <div style="display:flex;flex-direction:column;gap:2px;flex:1;min-width:0;">
                <a href="<?php echo htmlspecialchars('student_view_receipt.php?request_id=' . (int)$request['request_id'] . '&file=' . rawurlencode($receipt_path)); ?>"
   style="font-weight:700;color:#0066cc;text-decoration:none;font-size:.9rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
   title="<?php echo htmlspecialchars($file_basename); ?>">
    <?php echo htmlspecialchars($file_basename); ?>
</a>
                <?php if ($file_date): ?>
                <span style="font-size:.78rem;color:#666;"><?php echo htmlspecialchars($file_date); ?></span>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
                                <form
                                    method="POST"
                                    action="acknowledgement_receipt.php?id=<?php echo (int)$request['request_id']; ?>"
                                    enctype="multipart/form-data"
                                    id="receiptUploadForm"
                                    style="display:flex;flex-direction:column;gap:12px;"
                                >
                                    <input type="hidden" name="request_id" value="<?php echo (int)$request['request_id']; ?>">
                                    <input type="hidden" name="upload_receipt" value="1">
                                    <div class="upload-wrap">
                                        <input
                                            class="upload-input"
                                            type="file"
                                            id="picture"
                                            name="payment_receipt[]"
                                            accept="image/*,application/pdf"
                                            multiple
                                            required
                                        />
                                        <div class="upload-hint">You can upload images or PDF files.</div>
                                    </div>
                                    <button type="button" class="uv-upload-btn" onclick="uvHandleUpload()" style="width:100%;">
                                        <i class="fas fa-upload"></i>
                                        Upload Receipt
                                    </button>
                                </form>
                                <div class="uv-modal-overlay" id="uvConfirmModal">
                                    <div class="uv-modal-box custom-modal">
                                        <i class="fas fa-upload modal-svg" aria-hidden="true"></i>
                                        <h2>Confirm Upload</h2>
                                        <p>
                                            Are you sure you want to upload these receipts?
                                            <span class="uv-modal-fname" id="uvModalFileName"></span>
                                        </p>
                                        <div class="uv-modal-actions">
                                            <button type="button" class="uv-btn-yes" onclick="uvSubmitForm()">Yes</button>
                                            <button type="button" class="uv-btn-no" onclick="uvCloseModal()">No</button>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="receipt-card">
                        <div class="receipt-head">
                            <div>
                                <h1 class="receipt-title">Acknowledgement Receipt</h1>
                                <p class="receipt-subtitle">
                                    <?php echo $is_released ? 'This request has already been released' : 'No submitted request found yet'; ?>
                                </p>
                            </div>
                        </div>
                        <div class="receipt-empty-copy">
                            <?php echo $is_released
                                ? 'The acknowledgement receipt is no longer available because the request status is already Released.'
                                : 'You have no document request yet. Submit a request first, then open this page again to view your acknowledgement receipt.'; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="uv-notice-overlay" id="uvNoticeModal" aria-live="polite" aria-hidden="true">
        <div class="uv-notice-box">
            <i class="fas fa-exclamation-circle modal-svg" aria-hidden="true"></i>
            <div class="uv-notice-title" id="uvNoticeTitle">Notice</div>
            <p class="uv-notice-text" id="uvNoticeText"></p>
            <button type="button" class="uv-notice-btn" onclick="uvCloseNotice()">OK</button>
        </div>
    </div>
    <?php if ($receipt_upload_success): ?>
    <div class="receipt-success-overlay" id="receiptSuccessModal" aria-live="polite" aria-hidden="true">
        <div class="receipt-success-card success-card">
            <div class="receipt-success-icon" aria-hidden="true">
                <svg viewBox="0 0 100 100" focusable="false">
                    <circle class="receipt-success-circle" cx="50" cy="50" r="44"></circle>
                    <polyline class="receipt-success-check" points="28,52 43,66 71,36"></polyline>
                </svg>
            </div>
            <div class="receipt-success-title">Successful</div>
            <p class="receipt-success-text">Receipt uploaded successfully.</p>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($receipt_delete_success): ?>
    <div class="receipt-success-overlay" id="receiptDeleteSuccessModal" aria-live="polite" aria-hidden="true">
        <div class="receipt-success-card success-card">
            <div class="receipt-success-icon" aria-hidden="true">
                <svg viewBox="0 0 100 100" focusable="false">
                    <circle class="receipt-success-circle" cx="50" cy="50" r="44"></circle>
                    <polyline class="receipt-success-check" points="28,52 43,66 71,36"></polyline>
                </svg>
            </div>
            <div class="receipt-success-title">Deleted</div>
            <p class="receipt-success-text">Receipt deleted successfully.</p>
        </div>
    </div>
    <?php endif; ?>
    <div class="receipt-loader-overlay" id="receiptLoaderOverlay" aria-hidden="true">
        <div class="receipt-loader-card" role="status" aria-live="polite">
            <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
            <div class="receipt-loader-text">Loading Receipt...</div>
        </div>
    </div>
    <script>
        const acknowledgementGenerated = <?php echo ($isGenerated && $request && !$is_released) ? 'true' : 'false'; ?>;
    </script>
    <script>
        /* -- Sidebar / dropdown -- */
        const hamburgerCheck = document.getElementById('label-check');
        const sidebar = document.getElementById('sidebar');
        const fabInput = document.getElementById('floating-burger-input');
        const receiptCard = document.querySelector('.receipt-card');
        const successModal = document.getElementById('receiptSuccessModal');
        const deleteSuccessModal = document.getElementById('receiptDeleteSuccessModal');
        const receiptLoaderOverlay = document.getElementById('receiptLoaderOverlay');
        function showReceiptSuccessModal(modal) {
            if (!modal) return;
            window.addEventListener('load', () => {
                modal.classList.add('show');
                modal.setAttribute('aria-hidden', 'false');
                setTimeout(() => {
                    modal.style.opacity = '0';
                    modal.style.transition = 'opacity .45s ease';
                    setTimeout(() => {
                        modal.classList.remove('show');
                    }, 450);
                }, 2400);
            });
        }
        showReceiptSuccessModal(successModal);
        showReceiptSuccessModal(deleteSuccessModal);
        function showReceiptLoader() {
            if (!receiptLoaderOverlay) return;
            receiptLoaderOverlay.classList.add('show');
            receiptLoaderOverlay.classList.add('visible');
            receiptLoaderOverlay.setAttribute('aria-hidden', 'false');
            document.body.style.cursor = 'progress';
        }
        function navigateWithReceiptLoader(url) {
            showReceiptLoader();
            window.requestAnimationFrame(function () {
                window.requestAnimationFrame(function () {
                    window.location.href = url;
                });
            });
        }
        document.querySelectorAll('.receipt-view-link').forEach(function(link) {
            link.addEventListener('click', function(e) {
                const href = this.getAttribute('href');
                if (!href || href === '#') {
                    e.preventDefault();
                    return;
                }
                e.preventDefault();
                this.classList.add('loading');
                this.setAttribute('aria-busy', 'true');
                navigateWithReceiptLoader(href);
            });
        });
        function closeAllDropdowns() {
            document.querySelectorAll('.dropdown-container').forEach(content => {
                content.style.display = "none";
            });
            document.querySelectorAll('.dropdown-btn').forEach(btn => {
                btn.classList.remove('active');
            });
        }
        hamburgerCheck.addEventListener('change', () => {
            closeAllDropdowns();
            sidebar.classList.toggle('active', hamburgerCheck.checked);
        });
        document.querySelectorAll('.dropdown-btn').forEach(btn => {
            btn.addEventListener('click', function() {
                const dropdownContent = this.nextElementSibling;
                const shouldOpen = dropdownContent.style.display !== 'block';
                closeAllDropdowns();
                if (shouldOpen) {
                    dropdownContent.style.display = 'block';
                    this.classList.add('active');
                }
            });
        });
        const closeBtn = document.querySelector('.close-sidebar');
        if (closeBtn) {
            closeBtn.addEventListener('click', function(e){
                e.preventDefault();
                closeAllDropdowns();
                sidebar.classList.remove('active');
                hamburgerCheck.checked = false;
            });
        }
        /* -- FAB helpers -- */
        function resetFab() {
            if (fabInput) fabInput.checked = false;
        }
        function showUnavailableNotice(title, text) {
            const noticeModal = document.getElementById('uvNoticeModal');
            const noticeTitle = document.getElementById('uvNoticeTitle');
            const noticeText = document.getElementById('uvNoticeText');
            if (!noticeModal || !noticeTitle || !noticeText) return;
            noticeTitle.textContent = title;
            noticeText.textContent = text;
            noticeModal.classList.add('show');
            noticeModal.style.display = 'flex';
            noticeModal.setAttribute('aria-hidden', 'false');
        }
        function showDownloadUnavailableNotice() {
            showUnavailableNotice('Download Unavailable', 'Download is unavailable until the acknowledgement receipt has been generated.');
        }
        function showPrintUnavailableNotice() {
            showUnavailableNotice('Printing Unavailable', 'Printing is unavailable until the acknowledgement receipt has been generated.');
        }
        let exportToolsPromise = null;
        function loadScriptOnce(src, isReady) {
            if (isReady()) return Promise.resolve();
            return new Promise((resolve, reject) => {
                const existing = document.querySelector('script[data-src="' + src + '"]');
                if (existing) {
                    existing.addEventListener('load', () => resolve(), { once: true });
                    existing.addEventListener('error', () => reject(new Error('Failed to load ' + src)), { once: true });
                    return;
                }
                const script = document.createElement('script');
                script.src = src;
                script.async = true;
                script.dataset.src = src;
                script.onload = () => resolve();
                script.onerror = () => reject(new Error('Failed to load ' + src));
                document.head.appendChild(script);
            });
        }
        function ensureExportTools() {
            if (!exportToolsPromise) {
                exportToolsPromise = Promise.all([
                    loadScriptOnce('https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js', () => typeof window.html2canvas !== 'undefined'),
                    loadScriptOnce('https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js', () => !!(window.jspdf && window.jspdf.jsPDF))
                ]);
            }
            return exportToolsPromise;
        }
        async function captureReceiptCanvas() {
            if (!receiptCard) return null;
            try {
                await ensureExportTools();
            } catch (e) {
                return null;
            }
            if (typeof html2canvas === 'undefined') return null;
            const receiptLogo = receiptCard.querySelector('.ack-csu-logo');
            if (receiptLogo && !receiptLogo.complete) {
                await new Promise(resolve => {
                    receiptLogo.addEventListener('load', resolve, { once: true });
                    receiptLogo.addEventListener('error', resolve, { once: true });
                    setTimeout(resolve, 5000);
                });
            }
            if (receiptLogo && receiptLogo.complete && receiptLogo.naturalWidth > 0 && receiptLogo.decode) {
                await receiptLogo.decode().catch(() => {});
            }
            document.body.classList.add('capture-receipt');
            try {
                return await html2canvas(receiptCard, {
                    backgroundColor: '#ffffff',
                    scale: 2,
                    useCORS: true,
                    allowTaint: false,
                    imageTimeout: 15000
                });
            } finally {
                document.body.classList.remove('capture-receipt');
            }
        }
        const fabPdf   = document.getElementById('fabPdf');
        const fabPng   = document.getElementById('fabPng');
        const fabPrint = document.getElementById('fabPrint');
        const receiptStudentName = <?php echo json_encode(sdf_format_student_name($request['name'] ?? 'Student')); ?>;
        function getReceiptDownloadName(extension) {
            let name = String(receiptStudentName || 'Student').trim();
            // Remove characters that are not safe in Windows filenames
            name = name.replace(/[<>:"\/\\|?*\x00-\x1F]/g, '');
            // Replace multiple spaces with one space
            name = name.replace(/\s+/g, ' ').trim();
            let lastName = '';
            let givenName = '';
            if (name.indexOf(',') !== -1) {
                const commaParts = name.split(',', 2);
                lastName = commaParts[0].trim();
                givenName = commaParts[1].trim();
            } else {
                const nameParts = name.split(' ').filter(Boolean);
                lastName = nameParts.length > 1 ? nameParts[nameParts.length - 1] : (nameParts[0] || '');
                givenName = nameParts.slice(0, -1).join(' ');
            }
            const givenParts = givenName.split(' ').filter(Boolean);
            if (!lastName) {
                return 'Student-receipt.' + extension;
            }
            const firstInitial = givenParts[0] ? givenParts[0].charAt(0).toUpperCase() : '';
            const middlePart = givenParts.slice(1).find(function (part) {
                return part.replace(/\./g, '').length === 1;
            }) || givenParts[1] || '';
            const middleInitial = middlePart.charAt(0).toUpperCase();
            return lastName.replace(/[^a-zA-Z0-9-]/g, '') + firstInitial + middleInitial + ',-receipt.' + extension;
        }
        if (fabPdf) {
            fabPdf.addEventListener('click', async function() {
                resetFab();
                if (!acknowledgementGenerated) {
                    showDownloadUnavailableNotice();
                    return;
                }
                const canvas = await captureReceiptCanvas();
                if (!canvas || !window.jspdf || !window.jspdf.jsPDF) return;
                const { jsPDF } = window.jspdf;
                const pdf = new jsPDF({
                    orientation: canvas.width > canvas.height ? 'landscape' : 'portrait',
                    unit: 'mm',
                    format: 'a4'
                });
                const pageWidth = pdf.internal.pageSize.getWidth();
                const pageHeight = pdf.internal.pageSize.getHeight();
                const margin = 8;
                const maxWidth = pageWidth - (margin * 2);
                const maxHeight = pageHeight - (margin * 2);
                const ratio = canvas.width / canvas.height;
                let imageWidth = maxWidth;
                let imageHeight = imageWidth / ratio;
                if (imageHeight > maxHeight) {
                    imageHeight = maxHeight;
                    imageWidth = imageHeight * ratio;
                }
                const x = (pageWidth - imageWidth) / 2;
                const y = margin;
                pdf.addImage(canvas.toDataURL('image/png'), 'PNG', x, y, imageWidth, imageHeight);
                pdf.save(getReceiptDownloadName('pdf'));
            });
        }
        if (fabPng) {
            fabPng.addEventListener('click', async function() {
                resetFab();
                if (!acknowledgementGenerated) {
                    showDownloadUnavailableNotice();
                    return;
                }
                const canvas = await captureReceiptCanvas();
                if (!canvas) return;
                const isLandscape = canvas.width > canvas.height;
                const pageWidth = isLandscape ? 3508 : 2480;
                const pageHeight = isLandscape ? 2480 : 3508;
                const margin = 80;
                const maxWidth = pageWidth - (margin * 2);
                const maxHeight = pageHeight - (margin * 2);
                const ratio = canvas.width / canvas.height;
                let imageWidth = maxWidth;
                let imageHeight = imageWidth / ratio;
                if (imageHeight > maxHeight) {
                    imageHeight = maxHeight;
                    imageWidth = imageHeight * ratio;
                }
                const outputCanvas = document.createElement('canvas');
                outputCanvas.width = pageWidth;
                outputCanvas.height = pageHeight;
                const ctx = outputCanvas.getContext('2d');
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, pageWidth, pageHeight);
                const x = (pageWidth - imageWidth) / 2;
                const y = margin;
                ctx.drawImage(canvas, x, y, imageWidth, imageHeight);
                const link = document.createElement('a');
                link.href = outputCanvas.toDataURL('image/png');
                link.download = getReceiptDownloadName('png');
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
            });
        }
        if (fabPrint) {
            fabPrint.addEventListener('click', function() {
                resetFab();
                if (!acknowledgementGenerated) {
                    showPrintUnavailableNotice();
                    return;
                }
                window.print();
            });
        }
        document.addEventListener('DOMContentLoaded', closeAllDropdowns);
        /* -- Upload widget -- */
        (function () {
            var fileInput = document.getElementById('picture');
            var modal     = document.getElementById('uvConfirmModal');
            var modalName = document.getElementById('uvModalFileName');
            var uploadForm = document.getElementById('receiptUploadForm');
            var noticeModal = document.getElementById('uvNoticeModal');
            var noticeTitle = document.getElementById('uvNoticeTitle');
            var noticeText = document.getElementById('uvNoticeText');
            window.uvHandleUpload = function () {
                if (!fileInput.files || !fileInput.files.length) {
                    noticeTitle.textContent = 'No File Selected';
                    noticeText.textContent = 'Please choose at least one file first.';
                    noticeModal.classList.add('show');
                    noticeModal.style.display = 'flex';
                    noticeModal.setAttribute('aria-hidden', 'false');
                    return;
                }
                modalName.textContent = fileInput.files.length + ' file(s) ready for upload';
                modal.classList.add('show');
            };
            window.uvCloseNotice = function () {
                noticeModal.classList.remove('show');
                noticeModal.style.display = 'none';
                noticeModal.setAttribute('aria-hidden', 'true');
            };
            window.uvCloseModal = function () {
                modal.classList.remove('show');
            };
            window.uvSubmitForm = function () {
                modal.classList.remove('show');
                showReceiptLoader();
                window.requestAnimationFrame(function () {
                    window.requestAnimationFrame(function () {
                        uploadForm.submit();
                    });
                });
            };
        })();
    </script>
</body>
</html>
