<?php
session_start();
include "config/db.php";
require_once __DIR__ . '/config/notifications.php';

if(
    !isset($_SESSION['user']) ||
    !isset($_SESSION['user']['user_id']) ||
    !isset($_SESSION['user']['user_type']) ||
    $_SESSION['user']['user_type'] !== 'student'
){
    header("Location: login.php");
    exit();
}

$user_id   = $_SESSION['user']['user_id'];
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
sdf_ensure_notifications_schema($conn);
$user_name = $_SESSION['user']['name'];
$server_message = '';
$server_message_title = 'Notice';
$acknowledgement_link = 'acknowledgement_receipt.php' . (!empty($_SESSION['latest_request_id']) ? '?id=' . (int)$_SESSION['latest_request_id'] : '');

// Used only for the live fee preview. The amount is recalculated below when
// the request is submitted, so this response cannot determine the final fee.
if (isset($_GET['enrollment_form_fee_check'])) {
    $preview_academic_year = trim((string)($_GET['academic_year'] ?? ''));
    $preview_semester = trim((string)($_GET['semester'] ?? ''));
    header('Content-Type: application/json');
    echo json_encode([
        'is_free' => $preview_academic_year !== '' && $preview_semester !== ''
            && !sdf_has_enrollment_form_request_for_semester($conn, $user_id, $preview_academic_year, $preview_semester),
    ]);
    exit();
}

// ===== PROCESS DOCUMENT REQUEST SUBMISSION =====
if(isset($_POST['submit_request'])){
    $academicYearInput = trim((string)($_POST['academic_year'] ?? ''));
    $semesterInput = trim((string)($_POST['semester'] ?? ''));
    $purposeInput = trim((string)($_POST['purpose'] ?? ''));

    $request_items = [];
    if(!empty($_POST['final_documents_json'])){
        $request_items = json_decode($_POST['final_documents_json'], true);
    }
    if (!is_array($request_items)) $request_items = [];

    $oldOtherAcademicYear = false;
    if (preg_match('/^(\d{4})-(\d{4})$/', $academicYearInput, $academicYearParts)) {
        $oldOtherAcademicYear = (int)$academicYearParts[1] < 2020;
    }
    $noSemesterDocuments = ['Diploma', 'Transcript of Records', 'Authentication: Diploma', 'Authentication: TOR', 'Other: OTR/TOR'];
    $allDocumentsDoNotNeedSemester = !empty($request_items);
    $containsCogRequest = false;
    foreach ($request_items as $requestItem) {
        $documentLabel = is_array($requestItem) ? (string)($requestItem['label'] ?? '') : (string)$requestItem;
        $documentLabel = trim(preg_replace('/\s*\(\s*\d+\s*(?:copy|copies)\s*\)\s*$/i', '', $documentLabel));
        if ($documentLabel === 'COG') $containsCogRequest = true;
        if (!in_array($documentLabel, $noSemesterDocuments, true)) {
            $allDocumentsDoNotNeedSemester = false;
        }
    }
    // COG needs a semester to identify the grades requested; old AY coverage
    // is handled through Registrar/Admin verification instead.
    $semesterRequired = !$oldOtherAcademicYear
        && ($containsCogRequest || !$allDocumentsDoNotNeedSemester);
    $semesterInput = $semesterRequired ? $semesterInput : '';

    $academic_year = mysqli_real_escape_string($conn, $academicYearInput);
    $semester = mysqli_real_escape_string($conn, $semesterInput);
    $purpose = mysqli_real_escape_string($conn, $purposeInput);

    $validSemesters = ['1st Semester', '2nd Semester'];
    if ($containsCogRequest) $validSemesters[] = 'All years';
    if (!preg_match('/^(\d{4})-(\d{4})$/', $academicYearInput, $submittedAcademicYearParts)
        || (int)$submittedAcademicYearParts[2] !== (int)$submittedAcademicYearParts[1] + 1
        || (!empty($request_items) && $semesterRequired && !in_array($semesterInput, $validSemesters, true))) {
        $server_message_title = 'Incomplete Form';
        $server_message = 'Academic year must be consecutive (for example, 2023-2024). Please provide a valid academic year and semester for the selected documents.';
        $request_items = [];
    }

    if(!empty($request_items) && count($request_items) <= 2){
        $active_request = sdf_get_active_request($conn, $user_id);

        if($active_request){
            $server_message_title = 'Active Request Found';
            $server_message = 'You already have an active document request. Please wait until it has been completed before submitting another request. If your request is urgent, please contact the Registrar\'s Office for assistance.';
        } else {
        $docs_final_string = implode(", ", $request_items);
            $storedSemester = $semester !== '' ? $semester : 'N/A';
            $final_purpose     = "AY: $academic_year | Sem: $storedSemester | Purpose: $purpose";

            // First Enrollment Form request per AY and semester is free.
            $initial_amount = sdf_get_request_amount($conn, $user_id, $academic_year, $semester, $request_items);
            $processing_days  = sdf_get_processing_days_from_documents($request_items);
            $request_date     = new DateTime('now');
            $expected_release = sdf_add_business_days(clone $request_date, $processing_days);
            $expected_release->setTime(9, 0, 0);
            $receipt_no       = 'AR-' . date('Ymd-His') . '-' . strtoupper(substr(md5(uniqid((string)$user_id, true)), 0, 4));
            $expected_release_str = $expected_release->format('Y-m-d H:i:s');
            $initial_status = 'Pending';
            $initial_remarks = 'Pending';

            $conn->begin_transaction();

            try {
                $stmt = $conn->prepare("INSERT INTO requests (user_id, document, purpose, receipt_no, processing_days, expected_release_at, due_date, amount, status, remarks) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                if(!$stmt){
                    throw new Exception('Unable to prepare request insert.');
                }

                $stmt->bind_param("isssissdss", $user_id, $docs_final_string, $final_purpose, $receipt_no, $processing_days, $expected_release_str, $expected_release_str, $initial_amount, $initial_status, $initial_remarks);

                if(!$stmt->execute()){
                    throw new Exception('Unable to save request.');
                }

                $request_id = (int)$stmt->insert_id;
                $stmt->close();

                $transaction_stmt = $conn->prepare("INSERT INTO transactions (request_id, name, document, amount, status, remarks) VALUES (?, ?, ?, ?, ?, ?)");
                if(!$transaction_stmt){
                    throw new Exception('Unable to prepare transaction insert.');
                }

                $transaction_stmt->bind_param("issdss", $request_id, $user_name, $docs_final_string, $initial_amount, $initial_status, $initial_remarks);

                if(!$transaction_stmt->execute()){
                    throw new Exception('Unable to create transaction.');
                }

                $transaction_stmt->close();
                $conn->commit();

                try {
                    [$notificationTitle, $notificationMessage] = sdf_build_document_status_notification($initial_status, $docs_final_string);
                    sdf_add_notification($conn, (int)$user_id, $notificationTitle, $notificationMessage, 'document_status', $request_id);
                } catch (Throwable $notificationError) {
                    error_log('Pending student notification could not be saved for request ' . $request_id . ': ' . $notificationError->getMessage());
                }

                $_SESSION['request_status'] = 'success';
                $_SESSION['latest_request_id'] = $request_id;
                header("Location: dashboard.php");
                exit();
            } catch (Throwable $e) {
                $conn->rollback();
                $server_message_title = 'Request Error';
                $server_message = 'Unable to submit your request right now. Please try again.';
            }
        }
    } elseif(count($request_items) > 2){
        $server_message_title = 'Request Limit Reached';
        $server_message = 'Only 2 documents are allowed per request.';
    }
}

$active_request = sdf_get_active_request($conn, $user_id);
if ($active_request) {
    $activeRequestId = (int)$active_request['request_id'];
    $existingNotifications = sdf_get_user_notifications($conn, (int)$user_id);
    $hasActiveRequestNotification = false;
    foreach ($existingNotifications as $existingNotification) {
        if (($existingNotification['type'] ?? '') === 'document_status' && (int)($existingNotification['request_id'] ?? 0) === $activeRequestId) {
            $hasActiveRequestNotification = true;
            break;
        }
    }
    if (!$hasActiveRequestNotification) {
        [$notificationTitle, $notificationMessage] = sdf_build_document_status_notification(
            (string)$active_request['status'],
            (string)$active_request['document'],
            null,
            (string)($active_request['scheduled_release_at'] ?? '')
        );
        sdf_add_notification($conn, (int)$user_id, $notificationTitle, $notificationMessage, 'document_status', $activeRequestId);
    }
}
$initialUnreadNotifications = count(array_filter(
    sdf_get_user_notifications($conn, (int)$user_id),
    static fn($item) => empty($item['is_read'])
));

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-fixes">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <title>SDF</title>
    <style>
        html { scrollbar-width: none; }
        html::-webkit-scrollbar { display: none; }
        /* --- */
        .dropdown-container { display: none; list-style: circle; padding-left: 35px; }
        .dropdown-container li { margin-bottom: 10px; }
        .dropdown-container a,
        .dropdown-container a:hover,
        .dropdown-container a.active { padding: 12px; border: 3px solid transparent; background: transparent; box-shadow: none; }
        .dropdown-container a:hover { border-color: #000; background: #fff; box-shadow: 6px 6px 0 #000; }

        /* --- */
        .modal-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.7);
            display: none; justify-content: center; align-items: center; z-index: 50000;
        }
        .success-card {
            background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0 #000;
            padding: 40px; text-align: center; max-width: 400px; width: 90%;
            animation: popIn .4s cubic-bezier(.175,.885,.32,1.275);
        }
        @keyframes popIn { from { transform: scale(.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .circle-wrap  { width: 90px; height: 90px; margin: 0 auto 20px; }
        .circle-check { width: 90px; height: 90px; }
        .circle-check-bg   { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 0; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        .show-check .circle-check-tick { animation: drawTick .4s .2s ease forwards; }
        @keyframes drawTick { to { stroke-dashoffset: 0; } }
        .success-title-box {
            background: #000; color: #fff; padding: 5px 15px; display: inline-block;
            box-shadow: 4px 4px 0 #2ecc71; font-weight: 900; text-transform: uppercase;
            font-size: 1.3rem; margin-bottom: 15px;
        }
        .success-msg-text { font-weight: bold; text-transform: uppercase; color: #000; font-size: .9rem; }
        html body #statusModal .success-card::before,
        html body #statusModal .success-card::after { display:none !important; animation:none !important; }

        /* --- */
        #loading-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(255,255,255,.8); display: none;
            flex-direction: column; justify-content: center; align-items: center; z-index: 10000;
        }
        .loader {
            width: 48px; height: 48px; display: inline-block; position: relative;
            border: 3px solid; border-color: #000 #0000 #000 #0000;
            border-radius: 50% !important; box-sizing: border-box; animation: 1s rotate linear infinite;
        }
        #loading-overlay > .loader { animation: none !important; }
        .loader::before, .loader::after {
            content: ''; top: 0; left: 0; position: absolute;
            border: 10px solid transparent; border-bottom-color: #000;
            transform: translate(-10px,19px) rotate(-35deg);
        }
        .loader::after { border-color: #000 #0000 #0000 #0000; transform: translate(32px,3px) rotate(-35deg); }
        @keyframes rotate { 100% { transform: rotate(360deg); } }
        .loader-text { margin-top: 20px; font-weight: 900; text-transform: uppercase; background: #000; color: #fff; padding: 5px 15px; }

        /* --- */
        .notice-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,.5); display: none; justify-content: center; align-items: center; z-index: 55000;
        }
        .notice-box {
            width: 420px; max-width: calc(100vw - 40px); background: #fff;
            border: 4px solid #000; box-shadow: 12px 12px 0 #000; padding: 34px 28px; text-align: center;
        }
        .notice-title { font-size: 1.4rem; font-weight: 900; text-transform: uppercase; margin-bottom: 16px; }
        .notice-text  { font-weight: 900; line-height: 1.6; margin-bottom: 24px; text-transform: uppercase; white-space: pre-line; }
        .notice-actions { display: flex; gap: 12px; justify-content: center; flex-wrap: wrap; }
        .notice-btn   { min-width: 92px; padding: 12px 24px; background: #2ecc71; border: 3px solid #000; box-shadow: 4px 4px 0 #000; font-weight: 900; text-transform: uppercase; cursor: pointer; text-decoration: none; color: #000; display: inline-block; }
        .notice-btn.secondary { background: #fff; }
        #notice-ok > .action-icon { display: none !important; }

        /* --- */
        #confirmModal .modal-box {
            background: #fff; border: 4px solid #000; box-shadow: 12px 12px 0 #000;
            padding: 30px; max-width: 400px; text-align: center;
            animation: popIn .3s cubic-bezier(.175,.885,.32,1.275);
        }
        .modal-title-txt    { font-weight: 900; font-size: 1.2rem; margin-bottom: 15px; text-transform: uppercase; }
        .modal-action-btns  { display: flex; gap: 15px; margin-top: 25px; }
        .btn-continue       { background: #ffd43b; color: #000; flex: 1; border: 3px solid #000; box-shadow: 4px 4px 0 #000; font-weight: 900; text-transform: uppercase; cursor: pointer; padding: 12px; }
        .btn-cancel-modal   { background: #ff4d4d; color: #fff; flex: 1; border: 3px solid #000; box-shadow: 4px 4px 0 #000; font-weight: 900; text-transform: uppercase; cursor: pointer; padding: 12px; }

        /* --- */
        .request-form-wrapper { padding: 20px; }
        .content-wrapper > .admin-header { margin: 30px 20px; }
        .student-overview { max-width: 980px; margin: 0 auto 24px; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        .student-overview-card { background: #fff; border: 3px solid #000; box-shadow: 8px 8px 0 #000; padding: 22px; }
        .student-overview-card h2 { margin: 0 0 16px; font-size: 1.15rem; text-transform: uppercase; }
        .student-profile-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .student-profile-item { border: 2px solid #000; padding: 10px; min-width: 0; }
        .student-profile-item small { display: block; font-weight: 900; text-transform: uppercase; color: #555; }
        .student-profile-item strong { display: block; overflow-wrap: anywhere; margin-top: 4px; }
        .required-doc-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
        .required-doc-list li { border: 2px solid #000; padding: 11px; font-weight: 800; }
        .required-doc-list .doc-status { float: right; text-transform: uppercase; font-size: .8rem; }
        @media (max-width: 700px) { .student-overview { grid-template-columns: 1fr; } .student-profile-grid { grid-template-columns: 1fr; } }
        .form-card {
            box-sizing: border-box; width: 100%; max-width: 1200px;
            background: #fff; border: 3px solid #000; box-shadow: 10px 10px 0 #000;
            padding: 30px; margin: 0 auto;
        }
        .gate-card {
            background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0 #000;
            box-sizing: border-box; width: 100%; max-width: 1200px;
            padding: 30px; margin: 0 auto; text-align: center;
        }
        .active-request-card {
            width: 100%;
            max-width: 900px;
            padding: 26px;
            margin: 0 auto;
        }
        .gate-card h2 { margin: 0 0 12px; text-transform: uppercase; font-weight: 900; }
        .gate-card p { font-weight: 800; line-height: 1.6; }
        .csm-qr-image { display: block; width: min(240px, 100%); height: auto; margin: 18px auto 8px; border: 1px solid #ddd; }
        html body.dashboard-body .request-form-wrapper .qr-card { box-sizing:border-box !important; width:288px !important; max-width:calc(100vw - 32px) !important; margin:28px auto !important; overflow:hidden !important; background:#8f1019 !important; border:0 !important; border-bottom:5px solid #f4a300 !important; border-radius:16px !important; box-shadow:0 10px 28px rgba(101,9,18,.28) !important; justify-self:center; align-self:center; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-body { box-sizing:border-box !important; display:block !important; padding:20px 20px 16px !important; border:0 !important; outline:0 !important; background:#8f1019 !important; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-tile { box-sizing:border-box !important; display:flex !important; justify-content:center !important; padding:14px !important; border:0 !important; outline:0 !important; background:#fff !important; border-radius:12px !important; line-height:0 !important; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-tile img { display:block !important; width:100% !important; max-width:220px !important; height:auto !important; image-rendering:pixelated; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-footer { box-sizing:border-box !important; padding:0 20px 20px !important; border:0 !important; outline:0 !important; background:#8f1019 !important; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-btn { box-sizing:border-box !important; display:flex !important; align-items:center !important; justify-content:center !important; gap:8px !important; width:100% !important; padding:13px 16px !important; border:0 !important; border-radius:10px !important; background:#fff !important; color:#650912 !important; font-size:.95rem !important; font-weight:700 !important; cursor:pointer; box-shadow:none !important; text-transform:none !important; transition:background .15s ease, transform .1s ease; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-btn:hover { background:#fbf3f2 !important; color:#650912 !important; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-btn:active { background:#fbf3f2 !important; color:#650912 !important; transform:scale(.98); }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-btn:focus-visible { outline:3px solid #f4a300 !important; outline-offset:2px; }
        html body.dashboard-body .request-form-wrapper .qr-card .qr-card-btn[disabled] { opacity:.7; cursor:progress; }
        .flex-row {
            display: grid;
            grid-template-columns: minmax(0, 390px) 170px;
            gap: 16px;
            align-items: start;
            justify-content: center;
            margin-bottom: 20px;
        }
        .field-group {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 10px;
            min-width: 0;
            width: 100%;
        }
        .field-group select {
            width: 100%;
            max-width: 100%;
        }
        .ay-group {
            min-width: 0;
            max-width: 160px;
        }
        .sem-group { min-width: 0; }
        .sem-group[hidden] { display: none !important; }
        .inline-field-label { text-decoration: underline; font-weight: 900; text-transform: uppercase; display: inline-block; }
        #ay_field {
            min-width: 150px !important;
            width: 150px;
        }
        #ay_other_wrap {
            display: none;
            width: fit-content;
        }
        #ay_other_input {
            width: 150px;
            max-width: 150px;
        }
        @media (max-width: 768px) {
            .flex-row {
                grid-template-columns: 1fr;
            }
        }


        @media (max-width: 640px) {
            .request-form-wrapper { padding: 14px; }
            .content-wrapper > .admin-header { margin: 18px 14px; }
            .form-card, .gate-card { padding: 20px 16px; }
            .active-request-card { width: 100%; padding: 20px 16px; }
            .student-overview-card { padding: 17px; }
            .student-overview-card h2 { font-size: 1rem; }
            .form-card, .gate-card { font-size: .92rem; }
            .flex-row {
                grid-template-columns: minmax(0, .9fr) minmax(0, 1.1fr);
                gap: 10px;
                align-items: end;
            }
            .field-group { gap: 7px; }
            .inline-field-label { font-size: .78rem; line-height: 1.2; }
            .ay-group { max-width: none; }
            #ay_field,
            #sem_field {
                width: 100% !important;
                min-width: 0 !important;
                max-width: 100%;
                padding: 8px 24px 8px 8px;
                font-size: .86rem;
            }
            #ay_other_wrap { width: 100%; }
            #ay_other_input { width: 100%; max-width: 100%; }
            .form-card input[type="text"],
            .form-card select {
                min-height: 46px;
                font-size: 1rem;
            }
            .section-title { font-size: .98rem; }
        }


        .form-card input[type="text"],
        .form-card select {
            border: 2px solid #000; padding: 8px 12px; font-weight: bold;
            box-shadow: 4px 4px 0 #000; outline: none; background: #fff; font-family: inherit;
        }
        .form-card select {
            appearance: none;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='3' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");
            background-repeat: no-repeat; background-position: right 10px center; background-size: 1em; cursor: pointer;
        }
        .section-title { text-decoration: underline; font-weight: 900; margin: 20px 0 12px; text-transform: uppercase; display: block; }
        .fee-banner {
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
            margin-bottom: 0; padding: 0 16px; border: 3px solid #000;
            box-shadow: 4px 4px 0 #000; background: #fff3cd; font-weight: 900;
            text-transform: uppercase; letter-spacing: .02em;
            opacity: 0; visibility: hidden; transform: translateY(-8px);
            max-height: 0; overflow: hidden; pointer-events: none;
            transition: opacity 0.25s ease, transform 0.25s ease, max-height 0.25s ease, padding 0.25s ease, margin-bottom 0.25s ease;
        }
        .fee-banner.is-visible {
            opacity: 1; visibility: visible; transform: translateY(0);
            max-height: 80px; padding: 12px 16px; margin-bottom: 16px;
            pointer-events: auto;
        }
        .fee-banner strong { font-size: 1rem; }
        .grid-docs { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; }
        .form-card hr { border: 1px solid #000; margin: 20px 0; }

        /* Checkboxes */
        .custom-checkbox {
            display: inline-flex;
            align-items: center;
            cursor: pointer;
            user-select: none;
            font-size: .85rem;
            font-weight: bold;
            text-transform: uppercase;
            color: #333;
            transition: color 0.3s;
        }
        .custom-checkbox input[type="checkbox"] {
            display: none;
        }
        .custom-checkbox .checkmark {
            width: 24px;
            height: 24px;
            border: 2px solid #333;
            border-radius: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-right: 10px;
            transition: background-color 0.3s, border-color 0.3s, transform 0.3s;
            transform-style: preserve-3d;
        }
        .custom-checkbox .checkmark::before {
            content: "\2713";
            font-size: 16px;
            color: transparent;
            transition: color 0.3s, transform 0.3s;
        }
        .custom-checkbox input[type="checkbox"]:checked + .checkmark {
            background-color: #333;
            border-color: #333;
            transform: scale(1.1) rotateZ(360deg) rotateY(360deg);
        }
        .custom-checkbox input[type="checkbox"]:checked + .checkmark::before {
            color: #fff;
        }
        .custom-checkbox:hover {
            color: #666;
        }
        .custom-checkbox:hover .checkmark {
            border-color: #666;
            background-color: #f0f0f0;
            transform: scale(1.05);
        }
        .custom-checkbox input[type="checkbox"]:focus + .checkmark {
            box-shadow: 0 0 3px 2px rgba(0, 0, 0, 0.2);
            outline: none;
        }
        .custom-checkbox .checkmark,
        .custom-checkbox input[type="checkbox"]:checked + .checkmark {
            transition: background-color 1.3s, border-color 1.3s, color 1.3s, transform 0.3s;
        }

        /* Copies */
        .copies-section { margin-top: 20px; border: 2px dashed #000; padding: 15px; }
        .copy-slot { margin:10px 0; padding:10px; border:2px solid transparent; border-radius:6px; transition:background-color .2s,border-color .2s; }
        .copy-slot.is-selected { border-color:#d49a00; background:#fff6d8; }
        .copy-slot input[type="number"] { background:transparent; border:none; border-bottom:2px solid #000; width:60px; text-align:center; font-weight:bold; outline:none; }
        .copy-slot-price { margin-left:10px; font-weight:bold; }

        /* Other select */
        .other-select-wrap { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .other-select-wrap select,
        .other-select-wrap input[type="number"] {
            border: 2px solid #000; padding: 8px 12px; font-weight: bold;
            box-shadow: 4px 4px 0 #000; outline: none; background: #fff; font-family: inherit;
        }
        .other-select-wrap input[type="number"] { width: 70px; text-align: center; }

        /* Submit button */
        .btn-submit-req {
            width: 100%; padding: 14px; background: #000; color: #fff;
            border: 3px solid #000; font-weight: 900; text-transform: uppercase;
            cursor: pointer; box-shadow: 5px 5px 0 #000; transition: .1s; font-size: 1rem; margin-top: 20px;
        }
        .btn-submit-req:hover,
        .notice-btn:hover,
        .btn-continue:hover,
        .btn-cancel-modal:hover {
            box-shadow: 2px 2px 0 #000;
            transform: translate(3px,3px);
        }

        /* --- */
        .process-guide-toggle {
            width: 100%;
            margin-top: 24px;
            padding: 14px 18px;
            background: #fff;
            border: 3px solid #000;
            box-shadow: 5px 5px 0 #000;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: .1s;
        }
        .process-guide-toggle:hover {
            box-shadow: 2px 2px 0 #000;
            transform: translate(3px,3px);
        }
        .process-guide-toggle .arrow-icon {
            transition: transform .25s ease;
        }
        .process-guide-toggle.is-open .arrow-icon {
            transform: rotate(180deg);
        }
        .process-guide-panel {
            max-height: 0;
            overflow: hidden;
            opacity: 0;
            transition: max-height .35s ease, opacity .35s ease, margin-top .35s ease;
        }
        .process-guide-panel.is-open {
            max-height: 1400px;
            opacity: 1;
            margin-top: 16px;
        }
        .process-guide-inner {
            border: 3px solid #000;
            box-shadow: 5px 5px 0 #000;
            background: #fdfdfd;
            padding: 22px;
        }
        .process-guide-inner h3 {
            text-transform: uppercase;
            font-weight: 900;
            margin: 0 0 16px;
            text-align: center;
        }
        .process-step {
            display: flex;
            gap: 14px;
            padding: 12px 0;
            border-bottom: 2px dashed #000;
        }
        .process-step:last-child { border-bottom: none; }
        .process-step-num {
            flex: 0 0 auto;
            width: 32px;
            height: 32px;
            background: #000;
            color: #fff;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 900;
            font-size: .9rem;
        }
        .process-step-text {
            font-weight: 700;
            line-height: 1.5;
            font-size: .92rem;
        }
        .process-step-text strong {
            text-transform: uppercase;
            display: block;
            margin-bottom: 2px;
        }

        .student-notifications { position: relative; margin-left: auto; z-index: 70000; }
        .notification-bell {
            position: relative; display: grid; place-items: center;
            width: 58px; height: 58px; padding: 0;
            border: 0 !important;
            border-radius: 50% !important;
            background: #f4a51c !important;
            color: #8f1019 !important;
            cursor: pointer;
            transition: background .15s ease, transform .15s ease;
        }
        .notification-bell:hover { background: #ffb938 !important; transform: scale(1.06); }
        .notification-bell:active { transform: scale(.96); }
        .notification-bell:focus-visible { outline: 3px solid #fff; outline-offset: 3px; }
        .notification-bell .notification-bell-icon { display: block; width: 28px; height: 28px; fill: #8f1019; }

        .notification-badge {
            position: absolute; top: -4px; right: -4px;
            display: grid; place-items: center; box-sizing: border-box;
            min-width: 24px; height: 24px; padding: 0 5px;
            border: 2px solid #fff; border-radius: 12px;
            background: #ef3939; color: #fff;
            font-size: .75rem; font-weight: 900; line-height: 1;
        }

        .notification-panel { position: absolute; top: 68px; right: 0; z-index: 70001; box-sizing:border-box; width: min(450px, calc(100vw - 32px)); max-height: 450px; overflow-y: auto; display: none; background: #fff; border: 2px solid #000; box-shadow:none; }
        /* Override the site-wide button theme for the notification control. */
        html body.dashboard-body .student-notifications .notification-bell {
            width: 58px !important; height: 58px !important; padding: 0 !important;
            border: 0 !important; border-radius: 50% !important;
            background: #f4a51c !important; color: #8f1019 !important;
        }
        html body.dashboard-body .student-notifications .notification-bell:hover { background: #ffb938 !important; }
        html body.dashboard-body .student-notifications .notification-bell .notification-bell-icon {
            display: block !important; width: 28px !important; height: 28px !important;
            fill: #8f1019 !important; font-size: initial !important; line-height: 1 !important;
        }
        html body.dashboard-body .student-notifications .notification-badge[hidden] { display: none !important; }
        .notification-panel.is-open { display: block; }
        .notification-panel-header { display: flex; justify-content: flex-start; align-items: center; gap: 8px; padding: 12px 14px 10px; border-bottom: 1px solid #ddd; font-weight: 900; }
        .notification-mark-all, .notification-clear-all, .notification-mark-read { border: 0 !important; border-radius: 8px !important; padding:8px 12px !important; background:#8f1019 !important; color:#fff !important; font-weight:700; cursor:pointer; }
        .notification-clear-all { display:inline-flex; align-items:center; gap:6px; }
        .notification-item { display: block; box-sizing:border-box; width: 100%; margin:0; padding: 12px 14px !important; text-align: left; border: 0 !important; border-bottom: 1px solid #d5d5d5 !important; border-radius:0 !important; background: #fff !important; color:#666 !important; }
        .notification-item-content { display:block; }
        .notification-item.unread { opacity:1; }
        .notification-item.read { opacity:.66; }
        .notification-item strong, .notification-item span { display: block; }
        .notification-item strong { font-weight:900; }
        .notification-item span { margin-top: 8px; font-size: 1rem; line-height: 1.5; }
        .notification-mark-read { margin-top:10px; padding:4px 8px !important; font-size:.8rem; }
        .notification-item small { display: none; }
        .notification-empty { padding: 18px; text-align: center; font-weight: 700; }
        /* Keep notification text readable despite the site's global button theme. */
        html body.dashboard-body .student-notifications .notification-panel { color: #241b1b !important; background: #fff !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-panel-header { color: #650912 !important; background: #fff !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-mark-all,
        html body.dashboard-body .student-notifications .notification-panel .notification-clear-all,
        html body.dashboard-body .student-notifications .notification-panel .notification-mark-read { color: #fff !important; background: #8f1019 !important; border: 0 !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-item,
        html body.dashboard-body .student-notifications .notification-panel .notification-item.unread {
            box-sizing: border-box; color: #666 !important; background: #fff !important; border: 0 !important;
            border-bottom: 1px solid #e8dfdc !important; border-radius: 0 !important; display: block; width: 100%;
            padding: 13px 15px !important; text-align: left !important; text-transform: none !important;
            white-space: normal !important; line-height: 1.45 !important; font-size: .9rem !important; font-weight: 400 !important;
        }
        html body.dashboard-body .student-notifications .notification-panel .notification-item.unread { background: #fff !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-item.unread {
            position: relative; padding-left: 34px !important; background: #fff6f6 !important;
        }
        html body.dashboard-body .student-notifications .notification-panel .notification-item.unread::before {
            content: ''; position: absolute; left: 15px; top: 19px; width: 8px; height: 8px;
            border-radius: 50%; background: #8f1019;
        }
        html body.dashboard-body .student-notifications .notification-panel .notification-item.read { opacity:.66; }
        html body.dashboard-body .student-notifications .notification-panel .notification-item strong { display:block; color:#111 !important; font-size:1.05rem; font-weight:900 !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-item span { display:block; margin-top:8px; color:#111 !important; white-space:normal !important; font-weight:700 !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-item small { display:block; margin-top:7px; color:#71666a !important; }
        html body.dashboard-body .student-notifications .notification-panel .notification-empty { color:#71666a !important; background:#fff !important; }
    
        </style>
</head>
<body class="dashboard-body">

        <!-- --- -->
<div class="modal-overlay" id="statusModal" data-result-modal-persistent="true">
    <div class="success-card">
        <div class="circle-wrap" id="circleWrap">
            <svg class="circle-check" viewBox="0 0 100 100">
                <circle class="circle-check-bg" cx="50" cy="50" r="45"/>
                <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
            </svg>
        </div>
        <h2 class="success-title-box">Request Successfully Received!</h2>
        <p class="success-msg-text">Your document request has been successfully submitted and received by the Registrar's Office.</p>
        <button type="button" id="requestReceivedGotIt" class="btn-confirm" style="margin-top:12px;padding:12px 24px;">Got it!</button>
    </div>
</div>

        <!-- --- -->
<div id="loading-overlay">
    <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
    <div class="loader-text">Processing Request...</div>
</div>

        <!-- --- -->
<div class="notice-overlay" id="notice-modal">
    <div class="notice-box custom-modal notice-modal">
        <span class="notice-icon"><i class="fas fa-info-circle" aria-hidden="true"></i></span>
        <h2 class="notice-title" id="notice-title">Notice</h2>
        <p class="notice-text" id="notice-text"></p>
        <div class="notice-actions">
            <a href="contacts.php" class="notice-btn" id="notice-contact">Contact Registrar</a>
            <a href="process_guide.php" class="notice-btn" id="notice-process-guide" style="display:none;">Process Guide</a>
            <button type="button" class="notice-btn secondary notice-ok" id="notice-ok">Ok</button>
        </div>
    </div>
</div>

        <!-- --- -->
<div class="modal-overlay" id="confirmModal">
    <div class="modal-box custom-modal">
        <span class="modal-svg" aria-hidden="true">
            <svg class="icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M7 3h7l5 5v13H7zM14 3v5h5M10 12h6M10 16h6"/></svg>
        </span>
        <div class="modal-title-txt">Ready to Submit?</div>
        <p style="font-weight:bold;">Do you really want to proceed with requesting a document?</p>
        <div class="modal-action-btns">
            <button type="button" id="confirmYes" class="btn-confirm">Continue</button>
            <button type="button" id="confirmNo"  class="btn-cancel">Cancel</button>
        </div>
    </div>
</div>

<?php if(isset($_SESSION['request_status']) && $_SESSION['request_status'] === 'success'): ?>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const modal  = document.getElementById('statusModal');
        modal.style.display = 'flex';
        document.getElementById('requestReceivedGotIt').addEventListener('click', function() {
            modal.style.display = 'none';
        });
    });
</script>
<?php unset($_SESSION['request_status']); endif; ?>

        <!-- --- -->
<div class="main-layout">

    <!-- SIDEBAR -->
    <nav class="sidebar" id="sidebar">
        <a href="#" class="close-sidebar">&times;</a>
        <div class="sidebar-header">
            <div class="sidebar-brand-logo">
                <span class="sidebar-logo-fallback" hidden aria-hidden="true">CSU</span>
                <img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true; this.previousElementSibling.hidden=false;">
            </div>
            <h3>Student Portal</h3>
            <p style="font-size:.8rem; font-weight:bold;"><?php echo htmlspecialchars(sdf_format_student_name($user_name)); ?></p>
        </div>
        <ul class="sidebar-links">
            <li><a href="dashboard.php" class="active"><i class="fas fa-home"></i> Dashboard</a></li>
            <li><a href="history.php"><i class="fas fa-history"></i> Request History</a></li>
            <li><a href="<?php echo htmlspecialchars($acknowledgement_link); ?>"><i class="fas fa-receipt"></i> Receipt</a></li>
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
            <li><hr style="border:1px solid #000; margin:10px 0;"></li>
            <li><a href="logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> Logout</a></li>
        </ul>
    </nav>

    <!-- MAIN CONTENT -->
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
            <h2 class="welcome-text">DOCUMENT REQUEST</h2>
            <div class="student-notifications" id="studentNotifications">
                <button type="button" class="notification-bell" id="notificationBell" aria-label="Notifications" aria-expanded="false" aria-controls="notificationPanel">
                    <svg class="notification-bell-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <path d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22Zm7-6v-5a7 7 0 0 0-5.5-6.84V3a1.5 1.5 0 0 0-3 0v1.16A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Z"/>
                    </svg>
                    <span class="notification-badge" id="notificationBadge" <?php echo $initialUnreadNotifications === 0 ? 'hidden' : ''; ?>><?php echo $initialUnreadNotifications > 99 ? '99+' : $initialUnreadNotifications; ?></span>
                </button>
                <div class="notification-panel" id="notificationPanel" role="region" aria-label="Notifications">
                    <div class="notification-panel-header"><button type="button" class="notification-mark-all" id="markAllNotificationsRead">Mark All as Read</button><button type="button" class="notification-clear-all" id="clearAllNotifications"><i class="fas fa-eraser" aria-hidden="true"></i> Clear Notifications</button></div>
                    <div id="notificationList"><div class="notification-empty">Loading notifications...</div></div>
                </div>
            </div>
        </header>

        <!-- --- -->
        <div class="request-form-wrapper">
            <?php if($active_request): ?>
            <?php if (($active_request['status'] ?? '') === 'Ready for Release'): ?>
            <div class="qr-card">
                <div class="qr-card-body">
                    <div class="qr-tile">
                    <img id="csmQrImage" src="<?= htmlspecialchars('assets/csm-qr.png', ENT_QUOTES, 'UTF-8') ?>" alt="CSM survey QR code" width="220" height="220">
                    </div>
                </div>
                <div class="qr-card-footer">
                    <button type="button" id="downloadQrBtn" class="qr-card-btn">
                        <i class="fas fa-download" aria-hidden="true"></i>
                        <span>Download QR Code</span>
                    </button>
                </div>
            </div>
            <?php else: ?>
            <div class="gate-card active-request-card">
                <h2>Active Request Found</h2>
                <p>You already have an active document request. Please wait until it has been completed before submitting another request. If your request is urgent, please contact the Registrar's Office for assistance.</p>
                <p><strong>Current Status:</strong> <?php echo htmlspecialchars($active_request['status']); ?></p>
                <div class="notice-actions" style="margin-top:22px;">
                    <a href="contacts.php" class="notice-btn">Contact Registrar</a>
                    <a href="process_guide.php" class="notice-btn">Process Guide</a>
                </div>
            </div>
            <?php endif; ?>
            <?php else: ?>
            <div class="form-card">
                <h2 style="text-align:center; text-transform:uppercase; font-weight:900; margin-bottom:4px;">Document Request Form</h2>
                <p style="text-align:center; font-weight:bold; margin-bottom:20px;">Student: <?php echo strtoupper($user_name); ?></p>
                <hr>

                <form method="POST" id="requestForm">
                    <input type="hidden" name="final_documents_json" id="final_documents_json">

                    <!-- Academic Year & Semester -->
                    <div class="flex-row">
                        <div class="field-group ay-group">
                            <label class="inline-field-label">ACADEMIC YEAR:</label>
                            <select name="academic_year" id="ay_field" required style="min-width:170px;">
                                <option value="">-- Select --</option>
                                <option value="other_ay">Other</option>
                            </select>
                            <div id="ay_other_wrap" style="display:none;">
                                <input type="text" id="ay_other_input" placeholder="2027-2028" style="max-width:180px;">
                            </div>
                        </div>
                        <div class="field-group sem-group">
                            <label class="inline-field-label">SEMESTER:</label>
                            <select name="semester" id="sem_field" required style="min-width:150px;">
                                <option value="">-- Select --</option>
                                <option value="1st Semester">1st Semester</option>
                                <option value="2nd Semester">2nd Semester</option>
                                <option value="All years" id="allYearsSemesterOption" hidden>All years</option>
                            </select>
                        </div>
                    </div>

                    <!-- Request For -->
                    <span class="section-title">Request For:</span>
                    <div class="grid-docs">
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Diploma">
                            <span class="checkmark"></span>
                            <span>Diploma</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Transcript of Records">
                            <span class="checkmark"></span>
                            <span>TOR</span>
                        </label>
                    </div>

                    <!-- Certification -->
                    <span class="section-title">Certification:</span>
                    <div class="grid-docs">
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="COG">
                            <span class="checkmark"></span>
                            <span>COG</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="COE">
                            <span class="checkmark"></span>
                            <span>COE</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Honorable Dismissal">
                            <span class="checkmark"></span>
                            <span>Hon/Dismissal</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="GWA">
                            <span class="checkmark"></span>
                            <span>GWA</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Grade Sheet">
                            <span class="checkmark"></span>
                            <span>Grade Sheet</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Enrollment Form">
                            <span class="checkmark"></span>
                            <span>Enrollment Form</span>
                        </label>
                        <div class="other-select-wrap" style="grid-column:span 3;">
                            <span class="inline-field-label" style="text-decoration:none;">OTHER'S:</span>
                            <select id="other_select" style="min-width:260px;">
                                <option value="">-- Select Other Document --</option>
                                <option value="Other: OTR/TOR">OTR/TOR</option>
                                <option value="Other: Form 137">Form 137</option>
                                <option value="Other: Authentication: CAV">Authentication: CAV</option>
                                <option value="Other: Clearance">Clearance</option>
                                <option value="Other: ID">ID</option>
                                <option value="Other: Add/Drop Form">Add/Drop Form</option>
                                <option value="Other: Completion Form">Completion Form</option>
                                <option value="Other: Medium of Instruction">Medium of Instruction</option>
                            </select>
                        </div>
                    </div>

                    <hr>

                    <!-- Authentication -->
                    <span class="section-title">Authentication:</span>
                    <div style="display:flex; flex-direction:column; gap:10px;">
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Authentication: Diploma">
                            <span class="checkmark"></span>
                            <span>Diploma</span>
                        </label>
                        <label class="custom-checkbox">
                            <input type="checkbox" class="doc-check" value="Authentication: TOR">
                            <span class="checkmark"></span>
                            <span>TOR</span>
                        </label>
                    </div>

                    <!-- Copies -->
                    <div class="copies-section">
                        <p class="copy-slot" id="copy_slot_1"><strong>NO. OF COPY/IES (1st Document):</strong> <span id="copy_doc_1"></span> <input type="number" id="box1_input" value="0" min="0" disabled><span class="copy-slot-price" id="copy_price_1"></span></p>
                        <p class="copy-slot" id="copy_slot_2"><strong>NO. OF COPY/IES (2nd Document):</strong> <span id="copy_doc_2"></span> <input type="number" id="box2_input" value="0" min="0" disabled><span class="copy-slot-price" id="copy_price_2"></span></p>
                    </div>

                    <!-- Purpose -->
                    <span class="section-title">Purpose:</span>
                    <div style="display:flex; flex-wrap:wrap; gap:12px; align-items:center; margin-bottom:16px;">
                        <select id="purpose_select" style="min-width:220px;">
                            <option value="">-- Select Purpose --</option>
                            <option value="Employment">Employment</option>
                            <option value="Scholarship">Scholarship</option>
                            <option value="Transfer of School">Transfer of School</option>
                            <option value="Board Examination">Board Examination</option>
                            <option value="Further Studies / Graduate School">Further Studies / Graduate School</option>
                            <option value="Government Requirement">Government Requirement</option>
                            <option value="Personal Reference">Personal Reference</option>
                            <option value="other_purpose">Other</option>
                        </select>
                         <p style="grid-column:span 3; margin:0; font-size:.82rem; font-weight:bold;">
                            Important Notice: The Enrollment Form is FREE for your first request per semester.</p>
                        <!-- shown when "Other" is selected -->
                        <input type="text" id="purpose_other_input" placeholder="Specify purpose..." style="display:none; min-width:260px;">
                        <!-- carries the value to PHP -->
                        <input type="hidden" id="purpose_field" name="purpose" value="">
                    </div>

                    <div id="fee_banner" class="fee-banner" role="status" aria-live="polite">
                        <span>Amount:</span>
                        <strong id="fee_banner_value">&#8369;0.00</strong>
                    </div>

                    <button type="button" id="triggerModal" class="btn-submit-req">
                        <i class="fas fa-paper-plane"></i>&nbsp; Submit Request
                    </button>

                    <input type="hidden" name="submit_request" value="1">
                </form>
            </div>
            <?php endif; ?>
        </div>
        <!-- --- -->

    </div><!-- /content-wrapper -->
</div><!-- /main-layout -->

<script>
    let selectionHistory = [];

    function getCurrentAcademicYear() {
        const now = new Date();
        const month = now.getMonth(); // 0-based
        const year = now.getFullYear();
        const startYear = month >= 5 ? year : year - 1;
        return `${startYear}-${startYear + 1}`;
    }

    function populateAcademicYears() {
        const aySelect = document.getElementById('ay_field');
        if (!aySelect) return;
        const selectedValue = aySelect.value;
        const currentAY = getCurrentAcademicYear();
        const currentStart = parseInt(currentAY.split('-')[0], 10);

        const fixedOptions = Array.from(aySelect.querySelectorAll('option')).filter(option => {
            return option.value === '' || option.value === 'other_ay';
        });

        aySelect.innerHTML = '';
        fixedOptions.forEach(option => aySelect.appendChild(option));

        const yearsToShow = [
            `${currentStart - 1}-${currentStart}`,
            `${currentStart}-${currentStart + 1}`,
            `${currentStart + 1}-${currentStart + 2}`
        ];

        yearsToShow.forEach(yearValue => {
            const opt = document.createElement('option');
            opt.value = yearValue;
            opt.textContent = yearValue;
            aySelect.insertBefore(opt, aySelect.querySelector('option[value="other_ay"]'));
        });

        aySelect.value = aySelect.querySelector(`option[value="${selectedValue}"]`) ? selectedValue : currentAY;
    }

    populateAcademicYears();

    function getAcademicYearValue() {
        const aySelect  = document.getElementById('ay_field');
        const otherInput = document.getElementById('ay_other_input');
        if (!aySelect || !otherInput) return '';
        return aySelect.value === 'other_ay' ? otherInput.value.trim() : aySelect.value;
    }

    function updateSemesterVisibility() {
        const semesterGroup = document.querySelector('.sem-group');
        const semesterField = document.getElementById('sem_field');
        const aySelect = document.getElementById('ay_field');
        const ayValue = getAcademicYearValue();
        const yearParts = ayValue.match(/^(\d{4})-(\d{4})$/);
        const isOldOtherAcademicYear = aySelect?.value === 'other_ay'
            && yearParts
            && parseInt(yearParts[1], 10) < 2020;
        const noSemesterDocuments = ['Diploma', 'Transcript of Records', 'Authentication: Diploma', 'Authentication: TOR', 'Other: OTR/TOR'];
        const isDocumentWithoutSemester = selectionHistory.length > 0
            && selectionHistory.every(label => noSemesterDocuments.includes(label));
        const hideSemester = Boolean(isOldOtherAcademicYear || isDocumentWithoutSemester);
        const hasCogRequest = selectionHistory.includes('COG');
        const allYearsOption = document.getElementById('allYearsSemesterOption');

        if (!semesterGroup || !semesterField) return;
        if (allYearsOption) {
            allYearsOption.hidden = !hasCogRequest;
            if (!hasCogRequest && semesterField.value === 'All years') semesterField.value = '';
        }
        semesterGroup.hidden = hideSemester;
        semesterField.disabled = hideSemester;
        semesterField.required = !hideSemester;
        if (hideSemester) semesterField.value = '';
    }

    function syncAcademicYearSubmission() {
        const aySelect   = document.getElementById('ay_field');
        const otherInput = document.getElementById('ay_other_input');
        if (!requestForm || !aySelect || !otherInput) return null;
        let hiddenInput  = document.getElementById('ay_hidden_override');

        if (aySelect.value === 'other_ay') {
            const customValue = otherInput.value.trim();
            if (!customValue) return null;
            const yearMatch = customValue.match(/^(\d{4})-(\d{4})$/);
            if (!yearMatch || Number(yearMatch[2]) !== Number(yearMatch[1]) + 1) {
                return null;
            }

            if (!hiddenInput) {
                hiddenInput = document.createElement('input');
                hiddenInput.type = 'hidden';
                hiddenInput.id = 'ay_hidden_override';
                hiddenInput.name = 'academic_year';
                requestForm.appendChild(hiddenInput);
            }

            hiddenInput.value = customValue;
            aySelect.removeAttribute('name');
            return customValue;
        }

        if (hiddenInput) hiddenInput.remove();
        aySelect.setAttribute('name', 'academic_year');
        return aySelect.value;
    }

    // ---
    const ayField = document.getElementById('ay_field');
    if (ayField) ayField.addEventListener('change', function() {
        const otherWrap  = document.getElementById('ay_other_wrap');
        const otherInput = document.getElementById('ay_other_input');
        const hiddenInput = document.getElementById('ay_hidden_override');

        if (this.value === 'other_ay') {
            otherWrap.style.display = 'flex';
            updateSemesterVisibility();
            otherInput.focus();
            return;
        }

        otherWrap.style.display = 'none';
        otherInput.value = '';
        if (hiddenInput) hiddenInput.remove();
        this.setAttribute('name', 'academic_year');
        updateSemesterVisibility();
    });
    const otherAcademicYearInput = document.getElementById('ay_other_input');
    if (otherAcademicYearInput) otherAcademicYearInput.addEventListener('input', updateSemesterVisibility);
    updateSemesterVisibility();

    // ---
    const purposeSelect = document.getElementById('purpose_select');
    if (purposeSelect) purposeSelect.addEventListener('change', function() {
        const otherInput  = document.getElementById('purpose_other_input');
        const hiddenField = document.getElementById('purpose_field');
        if (this.value === 'other_purpose') {
            otherInput.style.display = 'inline-block';
            otherInput.setAttribute('name', 'purpose');
            hiddenField.removeAttribute('name');
            otherInput.focus();
        } else {
            otherInput.style.display = 'none';
            otherInput.removeAttribute('name');
            hiddenField.setAttribute('name', 'purpose');
            hiddenField.value = this.value;
        }
    });

    // ---
    const noticeModal = document.getElementById('notice-modal');
    const noticeTitle = document.getElementById('notice-title');
    const noticeText  = document.getElementById('notice-text');
    const noticeOk    = document.getElementById('notice-ok');
    const noticeContact = document.getElementById('notice-contact');
    const noticeProcessGuide = document.getElementById('notice-process-guide');
    const loader      = document.getElementById('loading-overlay');

    function showNotice(title, message, focusTarget = null, showContact = false) {
        noticeTitle.textContent = title;
        noticeText.textContent  = message;
        noticeContact.style.display = showContact ? 'inline-block' : 'none';
        noticeProcessGuide.style.display = showContact ? 'inline-block' : 'none';
        noticeModal.classList.add('is-open');
        noticeOk.onclick = () => {
            noticeModal.classList.remove('is-open');
            if (focusTarget) focusTarget.focus();
        };
    }

    function formatCopyLabel(val) {
        const n = parseInt(val, 10);
        return n === 1 ? `${n} copy` : `${n} copies`;
    }

    function normalizeDocumentLabel(label) {
        let normalized = (label || '').trim();
        if (normalized.startsWith('Other:')) {
            normalized = normalized.substring(6).trim();
        }
        normalized = normalized.replace(/\s*\([^)]*\)\s*/g, '');
        return normalized;
    }

    function getDocumentUnitAmount(label) {
        const otherFees = {
            'OTR/TOR': 100.00,
            'Form 137': 50.00,
            'Authentication: CAV': 160.00,
            'Clearance': 25.00,
            'ID': 160.00,
            'Add/Drop Form': 20.00,
            'Completion Form': 20.00,
            'Medium of Instruction': 120.00,
        };
        const isOtherDocument = (label || '').trim().startsWith('Other:');
        const normalized = normalizeDocumentLabel(label);
        if (isOtherDocument) {
            return Object.prototype.hasOwnProperty.call(otherFees, normalized)
                ? otherFees[normalized]
                : 0;
        }

        const priceMap = {
            'Diploma': 300.00,
            'Transcript of Records': 100.00,
            'OTR/TOR': 100.00,
            'Form 137': 50.00,
            'Authentication: Diploma': 80.00,
            'Authentication: TOR': 120.00,
            'Authentication: CAV': 160.00,
            'COG': 30.00,
            'GWA': 120.00,
            'Honorable Dismissal': 30.00,
            'GOOD MORAL': 30.00,
            'Good Moral': 30.00,
            'COE': 30.00,
            'Enrollment Form': 30.00,
            'Grade Sheet': 20.00,
            'Enrollment Form': 30.00,
            'Completion Form': 20.00,
            'Medium of Instruction': 120.00,
            'ALUMNI FEE': 1500.00,
            'Clearance': 25.00,
            'ID': 160.00,
            'ADD/DROP FORM': 20.00,
            'Research Fee': 1500.00,
        };

        for (const [docLabel, amount] of Object.entries(priceMap)) {
            if (normalized === docLabel || normalized.startsWith(docLabel)) {
                return amount;
            }
        }
        return 0;
    }

    const documentQuantities = new Map();
    let enrollmentFormFeeStatus = null;
    // Keep each document's copy count attached to its label as selection order changes.
    document.querySelectorAll('.doc-check').forEach(cb => {
        cb.addEventListener('change', function() {
            if (this.checked) {
                if (selectionHistory.length >= 2) {
                    this.checked = false;
                    showNotice("Request Limit Reached", "You can request only 2 documents at a time.");
                    return;
                }
                if (!selectionHistory.includes(this.value)) {
                    selectionHistory.push(this.value);
                    documentQuantities.set(this.value, 1);
                }
            } else {
                selectionHistory = selectionHistory.filter(item => item !== this.value);
                documentQuantities.delete(this.value);
            }
            updateSemesterVisibility();
            renderCopySlots();
            updateFeeBanner();
        });
    });

    function getSelectedDocumentItems() {
        return selectionHistory.slice(0, 2).map(label => ({ label, quantity: Math.max(1, documentQuantities.get(label) || 1) }));
    }

    function renderCopySlots() {
        [0, 1].forEach(index => {
            const label = selectionHistory[index];
            const slotNumber = index + 1;
            const slot = document.getElementById(`copy_slot_${slotNumber}`);
            const input = document.getElementById(`box${slotNumber}_input`);
            slot.classList.toggle('is-selected', Boolean(label));
            document.getElementById(`copy_doc_${slotNumber}`).textContent = label || '';
            input.disabled = !label;
            input.value = label ? (documentQuantities.get(label) || 1) : 0;
            input.min = label ? 1 : 0;
            const unitPrice = document.getElementById(`copy_price_${slotNumber}`);
            const isEnrollmentForm = label && normalizeDocumentLabel(label) === 'Enrollment Form';
            const academicYear = getAcademicYearValue();
            const semester = document.getElementById('sem_field')?.value || '';
            const statusMatchesSelection = enrollmentFormFeeStatus
                && enrollmentFormFeeStatus.academicYear === academicYear
                && enrollmentFormFeeStatus.semester === semester;
            const displayedPrice = isEnrollmentForm && statusMatchesSelection && enrollmentFormFeeStatus.isFree
                ? 0 : getDocumentUnitAmount(label || '');
            unitPrice.textContent = label ? `\u20B1${displayedPrice.toFixed(2)} ` : '';
        });
    }

    [1, 2].forEach(slotNumber => {
        const quantityInput = document.getElementById(`box${slotNumber}_input`);
        if (!quantityInput) return;
        quantityInput.addEventListener('input', event => {
            const label = selectionHistory[slotNumber - 1];
            if (!label) return;
            const quantity = Math.max(1, parseInt(event.target.value, 10) || 1);
            event.target.value = quantity;
            documentQuantities.set(label, quantity);
            updateFeeBanner();
        });
    });

    let feePreviewSequence = 0;

    async function updateFeeBanner() {
        const feeBanner = document.getElementById('fee_banner');
        const feeBannerValue = document.getElementById('fee_banner_value');
        if (!feeBanner || !feeBannerValue) return;

        const selectedItems = getSelectedDocumentItems();
        if (selectedItems.length === 0) {
            feeBanner.classList.remove('is-visible');
            return;
        }

        let totalAmount = selectedItems.reduce((total, item) => {
            return total + (getDocumentUnitAmount(item.label) * (item.quantity || 1));
        }, 0);
        feeBannerValue.textContent = `\u20B1${totalAmount.toFixed(2)}`;
        feeBanner.classList.add('is-visible');

        const assessmentItem = selectedItems.find(item => normalizeDocumentLabel(item.label) === 'Enrollment Form');
        const ay = getAcademicYearValue();
        const semester = document.getElementById('sem_field').value;
        const previewSequence = ++feePreviewSequence;

        if (assessmentItem) {
            enrollmentFormFeeStatus = null;
            renderCopySlots();
        }

        if (assessmentItem && ay && semester) {
            try {
                const params = new URLSearchParams({
                    enrollment_form_fee_check: '1',
                    academic_year: ay,
                    semester: semester
                });
                const response = await fetch(`dashboard.php?${params.toString()}`, { credentials: 'same-origin' });
                const feeStatus = await response.json();
                if (previewSequence !== feePreviewSequence) return;
                enrollmentFormFeeStatus = {
                    academicYear: ay,
                    semester,
                    isFree: Boolean(feeStatus.is_free)
                };
                renderCopySlots();
                if (feeStatus.is_free) {
                    totalAmount -= getDocumentUnitAmount(assessmentItem.label) * (assessmentItem.quantity || 1);
                }
            } catch (error) {
                // Keep the regular fee in the preview. The server remains authoritative.
            }
        }

        feeBannerValue.textContent = `\u20B1${totalAmount.toFixed(2)}`;
        feeBanner.classList.add('is-visible');
    }

    // ---
    const requestForm = document.getElementById('requestForm');
    const confirmNo = document.getElementById('confirmNo');
    const confirmYes = document.getElementById('confirmYes');
    const confirmModal = document.getElementById('confirmModal');

    // ---
    if (requestForm) {
        document.getElementById('ay_field').addEventListener('change', updateFeeBanner);
        document.getElementById('sem_field').addEventListener('change', updateFeeBanner);
        document.getElementById('ay_other_input').addEventListener('input', updateFeeBanner);
        renderCopySlots();
        updateFeeBanner();
    }

    // Keep selectionHistory in sync with the "Other" document dropdown too,
    // using the same pick-order rule as the checkboxes above.
    const otherSelectEl = document.getElementById('other_select');
    if (otherSelectEl) otherSelectEl.addEventListener('change', function() {
        selectionHistory = selectionHistory.filter(item => !item.startsWith('Other:'));
        if (this.value) {
            if (selectionHistory.length >= 2) {
                this.value = '';
                showNotice("Request Limit Reached", "You can request only 2 documents at a time.");
                renderCopySlots();
                updateFeeBanner();
                return;
            }
            selectionHistory.push(this.value);
            documentQuantities.set(this.value, 1);
        }
        updateSemesterVisibility();
        renderCopySlots();
        // Refresh only after selectionHistory reflects the new dropdown value.
        updateFeeBanner();
    });

    // ---
    const triggerModalBtn = document.getElementById('triggerModal');
    if (triggerModalBtn) triggerModalBtn.addEventListener('click', function() {
        const selectedItems = [];

        getSelectedDocumentItems().forEach(item => selectedItems.push(`${item.label} (${formatCopyLabel(item.quantity)})`));

        if (selectedItems.length === 0) { showNotice("No Document Selected", "Please select at least one document."); return; }
        if (selectionHistory.length > 2) { showNotice("Request Limit Reached", "You can request only 2 documents at a time."); return; }

        // Academic Year resolution
        const ayValue = getAcademicYearValue();

        updateSemesterVisibility();
        const sem          = document.getElementById('sem_field').value;
        const purposeEl    = document.querySelector('[name="purpose"]');
        const purp         = purposeEl ? purposeEl.value.trim() : '';

        if (!ayValue || (!document.getElementById('sem_field').disabled && !sem) || !purp) { showNotice("Incomplete Form", "Please fill in all required fields."); return; }

        document.getElementById('final_documents_json').value = JSON.stringify(selectedItems);
        if (confirmModal) {
            confirmModal.style.display = 'flex';
        }
    });

    // ---
    if (confirmNo) {
        confirmNo.addEventListener('click', () => {
            if (confirmModal) {
                confirmModal.style.display = 'none';
            }
        });
    }

    if (confirmYes && requestForm) {
        confirmYes.addEventListener('click', function() {
            const preparedAy = syncAcademicYearSubmission();
            if (!preparedAy) {
                if (confirmModal) {
                    confirmModal.style.display = 'none';
                }
                loader.style.display = 'flex';
                window.setTimeout(() => {
                    loader.style.display = 'none';
                    showNotice("Invalid Academic Year Format", "Please specify the academic year.");
                }, 500);
                return;
            }
            if (confirmModal) {
                confirmModal.style.display = 'none';
            }
            loader.style.display = 'flex';
            requestAnimationFrame(() => {
                requestAnimationFrame(() => requestForm.submit());
            });
        });
    }

    // ---
    const downloadQrBtn = document.getElementById('downloadQrBtn');
    if (downloadQrBtn) {
        downloadQrBtn.addEventListener('click', async function() {
                const btn = this;
            const img = document.getElementById('csmQrImage');
            const src = img.currentSrc || img.src;
                btn.disabled = true;
            try {
                    const res = await fetch(src);
                    if (!res.ok) throw new Error('QR image could not be downloaded.');
                    const blob = await res.blob();
                const ext = blob.type.includes('svg') ? 'svg' : (blob.type.includes('jpeg') ? 'jpg' : 'png');
                const url = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = 'CSM-Survey-QR.' + ext;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(function() { URL.revokeObjectURL(url); }, 1000);
            } catch (error) {
                window.open(src, '_blank', 'noopener');
                } finally {
                    btn.disabled = false;
            }
        });
    }

    // ---
    <?php if (!empty($server_message)): ?>
    document.addEventListener('DOMContentLoaded', function() {
        showNotice(
            <?php echo json_encode($server_message_title); ?>,
            <?php echo json_encode($server_message); ?>,
            null,
            <?php echo $server_message_title === 'Active Request Found' ? 'true' : 'false'; ?>
        );
    });
    <?php endif; ?>

    // CC2 and CC3 are N/A when the respondent does not know or see a CC.
    const cc1Inputs = document.querySelectorAll('input[name="cc1"]');
    const updateCitizenCharterAnswers = () => {
        const cc1 = document.querySelector('input[name="cc1"]:checked');
        const notAware = cc1 && cc1.value === '4';
        [['cc2', '5'], ['cc3', '4']].forEach(([name, naValue]) => {
            document.querySelectorAll(`input[name="${name}"]`).forEach(input => {
                input.disabled = Boolean(notAware && input.value !== naValue);
                input.required = !notAware || input.value === naValue;
                if (notAware && input.value === naValue) input.checked = true;
            });
        });
    };
    cc1Inputs.forEach(input => input.addEventListener('change', updateCitizenCharterAnswers));
    updateCitizenCharterAnswers();

    // ---
    const sidebar       = document.getElementById('sidebar');
    const hamburgerCheck = document.getElementById('label-check');
    const closeBtn      = document.querySelector('.close-sidebar');
    if (sidebar && hamburgerCheck) {
        hamburgerCheck.addEventListener('change', () => sidebar.classList.toggle('active', hamburgerCheck.checked));
    }
    if (closeBtn) {
        closeBtn.addEventListener('click', e => {
            e.preventDefault();
            sidebar.classList.remove('active');
            hamburgerCheck.checked = false;
        });
    }

    // ---
    document.querySelectorAll('.dropdown-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const dc     = this.nextElementSibling;
            const isOpen = dc.style.display === 'block';
            document.querySelectorAll('.dropdown-container').forEach(c => c.style.display = 'none');
            dc.style.display = isOpen ? 'none' : 'block';
        });
    });

    const notificationBell = document.getElementById('notificationBell');
    const notificationPanel = document.getElementById('notificationPanel');
    const notificationList = document.getElementById('notificationList');
    const notificationBadge = document.getElementById('notificationBadge');
    const notificationCsrf = <?php echo json_encode($_SESSION['csrf_token']); ?>;

    function setNotificationCount(count) {
        const safeCount = Math.max(0, Number(count) || 0);
        notificationBadge.hidden = safeCount === 0;
        notificationBadge.textContent = safeCount > 99 ? '99+' : String(safeCount);
        notificationBell.setAttribute('aria-label', safeCount ? `Notifications, ${safeCount} unread` : 'Notifications');
    }

    async function loadNotifications() {
        try {
            const response = await fetch('notifications.php', { credentials: 'same-origin' });
            if (!response.ok) throw new Error('Could not load notifications.');
            const data = await response.json();
            setNotificationCount(data.unread_count);
            notificationList.replaceChildren();
            if (!data.notifications.length) {
                const empty = document.createElement('div');
                empty.className = 'notification-empty';
                empty.textContent = 'No notifications yet.';
                notificationList.appendChild(empty);
                return;
            }
            data.notifications.forEach(item => {
                const row = document.createElement('div');
                row.className = 'notification-item ' + (Number(item.is_read) ? 'read' : 'unread');
                const content = document.createElement('div');
                content.className = 'notification-item-content';
                const title = document.createElement('strong');
                title.textContent = item.title;
                const message = document.createElement('span');
                message.textContent = item.message;
                content.append(title, message);
                row.appendChild(content);
                if (!Number(item.is_read)) {
                    const markReadButton = document.createElement('button');
                    markReadButton.type = 'button';
                    markReadButton.className = 'notification-mark-read';
                    markReadButton.textContent = 'Mark as Read';
                    markReadButton.addEventListener('click', async () => {
                        const body = new URLSearchParams({ csrf_token: notificationCsrf, notification_id: item.notification_id });
                        const result = await fetch('notifications.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
                        if (result.ok) await loadNotifications();
                    });
                    row.appendChild(markReadButton);
                }
                notificationList.appendChild(row);
            });
        } catch (error) {
            notificationList.textContent = 'Notifications are temporarily unavailable.';
        }
    }

    async function markAllNotificationsRead() {
        const body = new URLSearchParams({ csrf_token: notificationCsrf, action: 'mark_all_read' });
        const response = await fetch('notifications.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
        if (response.ok) await loadNotifications();
    }

    notificationBell.addEventListener('click', async () => {
        const isOpen = notificationPanel.classList.toggle('is-open');
        notificationBell.setAttribute('aria-expanded', String(isOpen));
        if (isOpen) await loadNotifications();
        else await markAllNotificationsRead();
    });
    document.addEventListener('click', event => {
        if (!event.target.closest('#studentNotifications')) {
            const wasOpen = notificationPanel.classList.contains('is-open');
            notificationPanel.classList.remove('is-open');
            notificationBell.setAttribute('aria-expanded', 'false');
            if (wasOpen) markAllNotificationsRead();
        }
    });
    document.getElementById('markAllNotificationsRead').addEventListener('click', async () => {
        await markAllNotificationsRead();
    });
    document.getElementById('clearAllNotifications').addEventListener('click', async () => {
        const body = new URLSearchParams({ csrf_token: notificationCsrf, action: 'clear_all' });
        const response = await fetch('notifications.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
        if (response.ok) await loadNotifications();
    });
    // Keep the unread badge current when a request changes status in another session.
    window.setInterval(loadNotifications, 20000);

</script>
</body>
</html>
