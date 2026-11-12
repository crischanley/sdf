<?php
session_start();
include "config/db.php";
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);

if (!isset($_SESSION['user']['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int)$_SESSION['user']['user_id'];
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$profile_notice = $_SESSION['profile_notice'] ?? '';
$profile_notice_type = $_SESSION['profile_notice_type'] ?? 'success';
unset($_SESSION['profile_notice']);
unset($_SESSION['profile_notice_type']);
$acknowledgement_link = 'acknowledgement_receipt.php' . (!empty($_SESSION['latest_request_id']) ? '?id=' . (int)$_SESSION['latest_request_id'] : '');
$stmt = $conn->prepare("SELECT name, student_id, course, year_level, email, contact_number FROM users WHERE user_id = ? LIMIT 1");
$profile = [];
if ($stmt) {
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $profile = $result ? ($result->fetch_assoc() ?: []) : [];
    $stmt->close();
}
$display = static function ($value) { return htmlspecialchars(trim((string)$value) !== '' ? (string)$value : 'Not provided', ENT_QUOTES, 'UTF-8'); };
$signatureStmt = $conn->prepare('SELECT signature_path AS file_path FROM users WHERE user_id = ? AND signature_path IS NOT NULL LIMIT 1');
if (!$signatureStmt) {
    throw new RuntimeException('Could not load the saved profile signature.');
}
$signatureStmt->bind_param('i', $user_id);
$signatureQuerySucceeded = $signatureStmt->execute();
if (!$signatureQuerySucceeded) {
    $signatureStmt->close();
    throw new RuntimeException('Could not load the saved profile signature.');
}
$savedSignature = $signatureStmt->get_result()->fetch_assoc();
$signatureStmt->close();
$hasSavedSignature = $savedSignature
    && sdf_signature_path_is_private((string)$savedSignature['file_path']) !== null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-unified">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <title>SDF</title>
    <style>
        .dropdown-container { display: none; list-style: circle; padding-left: 35px; }
        .dropdown-container li { margin-bottom: 10px; }
        .dropdown-container a,
        .dropdown-container a:hover,
        .dropdown-container a.active { padding: 12px; border: 3px solid transparent; background: transparent; box-shadow: none; }
        .dropdown-container a:hover { border-color: #000; background: #fff; box-shadow: 6px 6px 0 #000; }
        .profile-wrap { max-width: 900px; margin: 52px auto 30px; padding: 0 18px; }
        /* Keep the original full-width desktop header; only constrain it on phones below. */
        .content-wrapper > .admin-header { width: auto; max-width: none; margin: 30px; }
        .profile-card { background: #fff; border: 3px solid #000; box-shadow: 8px 8px 0 #000; padding: 26px; margin-bottom: 22px; }
        .profile-card h2 { margin: 0 0 18px; text-transform: uppercase; }
        .saved-signature-icon { display: inline-block; width: 1em; height: 1em; margin-right: .2em; vertical-align: -.12em; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .student-information-card { padding-top: 32px; margin-top: 28px; }
        .student-information-card h2 { margin-top: 4px; }
        .profile-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .profile-field { border: 2px solid #000; padding: 13px; min-width: 0; }
        .profile-field small { display: block; color: #555; font-weight: 900; text-transform: uppercase; }
        .profile-field strong { display: block; margin-top: 5px; overflow-wrap: anywhere; }
        .profile-actions { display: flex; flex-wrap: wrap; gap: 14px; }
        .profile-notice-overlay { position: fixed; inset: 0; z-index: 10000; display: flex; justify-content: center; align-items: center; padding: 20px; background: rgba(0,0,0,.7); }
        .profile-notice { width: min(340px, calc(100vw - 32px)); min-height: 0; max-width: 100%; padding: 30px 24px 36px; display: flex; flex-direction: column; align-items: center; justify-content: flex-start; text-align: center; background: #fff; border: 1px solid #e8dfdc; border-radius: 12px !important; box-shadow: 0 18px 50px rgba(71,16,23,.18) !important; animation: profileNoticePop .3s ease-out; }
        .profile-notice-icon { width: 64px; height: 64px; margin: 0 auto 14px; }
        .profile-notice-icon circle, .profile-notice-icon polyline { fill: none; stroke: #2ecc71; stroke-width: 7; }
        .profile-notice.is-error .profile-notice-icon circle, .profile-notice.is-error .profile-notice-icon polyline { stroke: #c62828; }
        .profile-notice-icon circle { stroke-dasharray: 283; stroke-dashoffset: 283; animation: profileCheckCircle .55s ease-out forwards; }
        .profile-notice-icon polyline { stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 60; stroke-dashoffset: 60; animation: profileCheckTick .35s .45s ease-out forwards; }
        .profile-notice h2 { width: auto; max-width: 100%; margin: 0; padding: 0; color: #650912; background: transparent; box-shadow: none; font-size: 1.2rem; font-weight: 600; text-transform: none; }
        .profile-notice p { max-width: 330px; margin: 8px 0 0; color: #71666a; font-weight: 400; font-size: .9rem; line-height: 1.5; text-transform: none; }
        @keyframes profileCheckCircle { to { stroke-dashoffset: 0; } }
        @keyframes profileCheckTick { to { stroke-dashoffset: 0; } }
        @keyframes profileNoticePop { from { transform: scale(.85); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .profile-action { display: inline-block; padding: 12px 16px; background: #ffd43b; color: #000; border: 3px solid #000; box-shadow: 6px 6px 0 #000; text-decoration: none; font-weight: 900; text-transform: uppercase; transition: transform .1s ease, box-shadow .1s ease, background-color .1s ease; }
        .profile-action:hover, .profile-action:focus-visible { box-shadow: 2px 2px 0 #000; transform: translate(3px, 3px); }
        .profile-action:active { background: #e0e0e0; box-shadow: 0 0 0 #000; transform: translate(6px, 6px); }
        .signature-methods { display:flex; flex-wrap:wrap; gap:16px; margin:14px 0; }
        .signature-methods label { font-weight:800; }
        #profile-signature-pad { display:block; width:100%; height:150px; touch-action:none; border:2px dashed #555; background:#fff; }
        .signature-pad-container { display:grid; gap:10px; }
        .signature-pad-container[hidden] { display:none; }
        .signature-pad-tools { display:flex; align-items:center; gap:10px; }
        .signature-pad-tools button { display:inline-flex; align-items:center; justify-content:center; width:44px; height:44px; padding:0; cursor:pointer; }
        .signature-pad-tools button[hidden] { display:none; }
        .signature-pad-tools .signature-maximize-action { width:112px; min-width:112px; height:44px; margin-left:auto; padding:0 10px; gap:7px; font-size:.82rem; }
        .signature-clear-action svg { display:block; width:20px; height:20px; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
        .signature-maximize-action svg { display:block; width:20px; height:20px; fill:none; stroke:currentColor; stroke-width:2.4; stroke-linecap:round; stroke-linejoin:round; }
        .signature-maximize-action svg[hidden] { display:none; }
        .signature-controls > .profile-action[hidden] { display:none; }
        .signature-pad-expanded {
            position:fixed;
            inset:0;
            z-index:10001;
            display:flex;
            flex-direction:column;
            justify-content:center;
            gap:16px;
            padding: max(16px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) max(16px, env(safe-area-inset-bottom)) max(16px, env(safe-area-inset-left));
            background:#fff;
        }
        .signature-pad-expanded #profile-signature-pad { height:min(48dvh, 420px); }
        body.signature-pad-open { overflow:hidden; }
        .signature-controls { display:grid; gap:12px; max-width:560px; }
        .signature-upload-wrap { display:block; color:#302c35; font-size:.95rem; }
        .signature-upload-wrap[hidden] { display:none; }
        .signature-upload-input {
            display:block; width:100%; max-width:420px; margin-top:8px; overflow:hidden;
            color:#6b6870; background:#fff; border:1px solid #d9d6dc; border-radius:8px;
            font-size:.9rem;
        }
        .signature-upload-input::file-selector-button,
        .signature-upload-input::-webkit-file-upload-button {
            margin-right:12px; padding:10px 14px; color:#fff; background:#8f1019;
            border:0; font-size:.85rem; font-weight:700; cursor:pointer;
        }
        .signature-upload-input::file-selector-button:hover,
        .signature-upload-input::-webkit-file-upload-button:hover { background:#650912; }
        #loading-overlay { position:fixed; inset:0; z-index:99999; display:none; flex-direction:column; justify-content:center; align-items:center; background:rgba(255,255,255,.95); }
        /* ===== Saved Signature (Option 5) ===== */
        .sig-card { display:grid; grid-template-columns:minmax(0, 1fr) 240px; grid-template-rows:auto auto 1fr; grid-template-areas:"head head" "main current" "main actions"; column-gap:22px; background:#fff; border:1px solid #e8dfdc; border-radius:12px; padding:22px; }
        .sig-head { grid-area:head; }
        .sig-main { grid-area:main; min-width:0; }
        .sig-current { grid-area:current; align-self:start; }
        .sig-actions { grid-area:actions; align-self:end; margin-top:14px; }
        .sig-title { display:flex; align-items:center; gap:10px; margin:0 0 8px; color:#650912; font-size:1.35rem; }
        .sig-desc { margin:0 0 16px; color:#71666a; font-size:.9rem; line-height:1.5; }
        .sig-current { display:flex; flex-direction:column; gap:10px; padding:12px; margin:0; background:#fbf8f6; border:1px solid #e8dfdc; border-radius:10px; }
        .sig-current-label { color:#71666a; font-size:.72rem; font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
        .sig-current img, .sig-empty { width:100%; height:72px; box-sizing:border-box; background:#fff; border:1px solid #e8dfdc; border-radius:8px; }
        .sig-current img { object-fit:contain; }
        .sig-empty { display:flex; align-items:center; justify-content:center; padding:8px; color:#a79a9d; border-style:dashed; font-size:.8rem; text-align:center; }
        .sig-status { display:flex; align-items:center; gap:6px; color:#1f6b3f; font-size:.85rem; font-weight:700; }
        .sig-status svg { flex:none; }
        .sig-current small { color:#71666a; font-size:.78rem; line-height:1.4; }
        .sig-current .sig-btn, .sig-actions .sig-btn { width:100%; }
        .sig-tabs { display:flex; gap:10px; margin-bottom:16px; border-bottom:0; }
        .sig-tab { padding:11px 16px; margin-bottom:-1px; color:#71666a; background:none; border:0; border-bottom:3px solid transparent; font:inherit; font-size:.92rem; font-weight:600; cursor:pointer; }
        .sig-tab:hover { color:#650912; background:#fff4dc; }
        .sig-tab.is-active { color:#8f1019; font-weight:800; border-bottom-color:#f4a51c; }
        .sig-tab:focus-visible { outline:3px solid #f4a51c; outline-offset:-3px; }
        .sig-pane[hidden] { display:none !important; }
        .sig-canvas-wrap { position:relative; width:100%; max-width:none; aspect-ratio:3 / 1; background:#fff; border:1.5px dashed #b9a9ac; border-radius:10px; overflow:hidden; touch-action:none; }
        .sig-canvas-wrap canvas { position:absolute; inset:0; width:100%; height:100%; cursor:crosshair; touch-action:none; }
        .sig-hint { position:absolute; top:10px; left:0; right:0; text-align:center; color:#a79a9d; font-size:.78rem; pointer-events:none; transition:opacity .15s; }
        .sig-hint.is-hidden { opacity:0; }
        .sig-bar { display:flex; align-items:center; flex-wrap:wrap; gap:8px; margin-top:12px; }
        .sig-sp { flex:1; }
        .sig-btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:42px; padding:0 16px; color:#fff; background:#8f1019; border:1px solid #8f1019; border-radius:8px; font:inherit; font-size:.88rem; font-weight:600; cursor:pointer; white-space:nowrap; }
        .sig-btn:hover:not(:disabled) { background:#740c14; }
        .sig-btn:disabled { opacity:.45; cursor:not-allowed; }
        .sig-btn-outline { color:#8f1019; background:#fff; border-color:#d8b9b6; }
        .sig-btn-outline:hover:not(:disabled) { color:#8f1019; background:#fbf8f6; }
        .sig-btn:focus-visible { outline:3px solid #f4a51c; outline-offset:2px; }
        .sig-drop { position:relative; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:4px; width:100%; max-width:none; aspect-ratio:3 / 1; box-sizing:border-box; padding:14px; text-align:center; color:#71666a; background:#fdf7f6; border:1.5px dashed #d8b9b6; border-radius:10px; cursor:pointer; overflow:hidden; transition:transform .15s, background-color .15s, border-color .15s, box-shadow .15s; }
        .sig-drop:hover { background:#fbeeee; border-color:#8f1019; }
        .sig-drop input[type=file] { position:absolute; inset:0; width:100%; height:100%; opacity:0; cursor:pointer; }
        .sig-drop-icon { font-size:1.6rem; color:#8f1019; }
        .sig-drop-title { color:#650912; font-size:.95rem; font-weight:600; word-break:break-all; }
        .sig-drop-hint { font-size:.78rem; }
        .sig-drop img { position:absolute; inset:8px; width:calc(100% - 16px); height:calc(100% - 16px); object-fit:contain; background:#fff; border-radius:8px; }
        .sig-drop.has-file { background:#fff4dc; border-color:#f4a51c; }
        .sig-drop.has-file .sig-drop-icon, .sig-drop.has-file .sig-drop-hint { display:none; }
        .sig-drop.has-file .sig-drop-title { position:absolute; left:0; right:0; bottom:6px; z-index:1; font-size:.75rem; background:rgba(255,244,220,.92); padding:3px 8px; }
        .sig-drop.is-drag { background:#fbeeee; border-color:#8f1019; transform:none; box-shadow:none; }
        .sig-drop.is-drag .sig-drop-icon { animation:none; }
        .sig-drop.is-invalid { border-color:#dc2626; background:#fdecee; animation:sigShake .4s; }
        .sig-drop.is-invalid .sig-drop-title { color:#b91c1c; }
        @keyframes sigShake { 0%,100% { transform:translateX(0); } 25% { transform:translateX(-6px); } 75% { transform:translateX(6px); } }
        /* ===== Option I: scanner brackets ===== */
        .dz-corner { position:absolute; width:20px; height:20px; border:3px solid #8f1019; opacity:0; pointer-events:none; z-index:2; transition:top .25s ease, left .25s ease, right .25s ease, bottom .25s ease, opacity .2s ease; }
        .dz-corner.tl { top:24px; left:24px; border-right:0; border-bottom:0; border-top-left-radius:6px; }
        .dz-corner.tr { top:24px; right:24px; border-left:0; border-bottom:0; border-top-right-radius:6px; }
        .dz-corner.bl { bottom:24px; left:24px; border-right:0; border-top:0; border-bottom-left-radius:6px; }
        .dz-corner.br { bottom:24px; right:24px; border-left:0; border-top:0; border-bottom-right-radius:6px; }
        .sig-drop.is-drag .dz-corner { opacity:1; animation:dzCornerPulse 1s ease-in-out infinite; }
        .sig-drop.is-drag .tl { top:10px; left:10px; }
        .sig-drop.is-drag .tr { top:10px; right:10px; }
        .sig-drop.is-drag .bl { bottom:10px; left:10px; }
        .sig-drop.is-drag .br { bottom:10px; right:10px; }
        @keyframes dzCornerPulse { 50% { width:30px; height:30px; } }
        .sig-modal { position:fixed; inset:0; z-index:10001; display:none; align-items:center; justify-content:center; padding:20px; background:rgba(0,0,0,.75); }
        .sig-modal.is-open { display:flex; }
        .sig-modal-box { width:min(1000px, 100%); padding:18px; background:#fff; border-radius:12px; }
        .sig-modal-box .sig-canvas-wrap { max-width:none; }
        .sig-modal-box .sig-bar { max-width:none; }
        .sig-confirm-overlay { position:fixed; inset:0; z-index:10002; display:none; align-items:center; justify-content:center; padding:16px; background:rgba(0,0,0,.55); }
        .sig-confirm-overlay.is-open { display:flex; }
        .sig-confirm-box { box-sizing:border-box; width:min(420px,100%); padding:30px 26px 24px; text-align:center; background:#fff; border:1px solid #e8dfdc; border-radius:14px; box-shadow:0 18px 50px rgba(71,16,23,.25); animation:notice-pop .28s cubic-bezier(.175,.885,.32,1.275); }
        .sig-confirm-icon { display:grid; place-items:center; width:64px; height:64px; margin:0 auto 14px; border-radius:50%; color:#8f1019; background:#fbeaea; font-size:1.6rem; }
        .sig-confirm-box h2 { margin:0; color:#650912; font-size:1.2rem; font-weight:650; text-transform:none; }
        .sig-confirm-box p { margin:8px 0 22px; color:#71666a; font-size:.92rem; line-height:1.5; }
        .sig-confirm-actions { display:flex; justify-content:center; gap:10px; }
        .sig-confirm-actions button { min-width:96px; min-height:42px; padding:0 16px; border:1px solid #8f1019; border-radius:8px; color:#fff; background:#8f1019; font:inherit; font-weight:650; cursor:pointer; }
        .sig-confirm-actions button:hover { background:#740c14; }
        .sig-confirm-actions .sig-confirm-cancel { color:#650912; background:#fff; border-color:#e8dfdc; }
        .sig-confirm-actions .sig-confirm-cancel:hover { background:#fbf8f6; }
        .sig-confirm-actions .sig-confirm-remove { color:#fff; background:#8f1019; border-color:#8f1019; }
        .sig-confirm-actions .sig-confirm-remove:hover { background:#740c14; }
        .sig-confirm-button-icon { width:15px; height:15px; margin-right:6px; vertical-align:-2px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
        @media (prefers-reduced-motion:reduce) { .sig-confirm-box { animation:none; } }
        @media (max-width:760px) {
            .sig-card { grid-template-columns:minmax(0, 1fr); grid-template-rows:auto; grid-template-areas:"head" "current" "main" "actions"; }
            .sig-current { margin-bottom:16px; }
            .sig-actions { align-self:stretch; }
        }
        @media (max-width:560px) { .profile-card.sig-card { padding:16px; } }
        @media (max-width: 600px) {
            .profile-wrap { margin: 18px auto; padding: 0 14px; }
            .content-wrapper > .admin-header { width: calc(100% - 28px); margin: 18px auto; }
            .profile-card { padding: 18px 15px; margin-bottom: 18px; }
            .profile-card h2 { font-size: 1.05rem; line-height: 1.3; }
            .profile-grid { grid-template-columns: 1fr; gap: 10px; }
            .profile-field { padding: 11px; }
            .profile-field strong { font-size: .94rem; }
            .profile-actions { display: grid; grid-template-columns: 1fr; gap: 11px; }
            .profile-action { text-align: center; font-size: .9rem; }
            .profile-notice { min-height: 0; padding: 28px 20px; }
            .profile-notice-icon { width: 64px; height: 64px; margin-bottom: 14px; }
        }
    </style>
</head>
<body class="dashboard-body">
<div id="loading-overlay" aria-live="assertive" aria-label="Saving signature">
    <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
    <div class="loader-text">Saving Signature...</div>
</div>
<div class="main-layout">
    <nav class="sidebar" id="sidebar">
        <a href="#" class="close-sidebar">&times;</a>
        <div class="sidebar-header"><div class="sidebar-brand-logo"><span class="sidebar-logo-fallback" hidden aria-hidden="true">CSU</span><img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true; this.previousElementSibling.hidden=false;"></div><h3>Student Portal</h3><p style="font-size:.8rem;font-weight:bold;"><?php echo $display(sdf_format_student_name($_SESSION['user']['name'] ?? 'Student')); ?></p></div>
        <ul class="sidebar-links">
            <li><a href="dashboard.php"><i class="fas fa-home"></i> Dashboard</a></li>
            <li><a href="history.php"><i class="fas fa-history"></i> Request History</a></li>
            <li><a href="<?php echo htmlspecialchars($acknowledgement_link, ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-receipt"></i> Receipt</a></li>
            <li class="dropdown"><a href="javascript:void(0)" class="dropdown-btn"><i class="fas fa-user-circle"></i> Account <i class="fas fa-caret-down"></i></a><ul class="dropdown-container"><li><a href="profile.php" class="active">Profile</a></li></ul></li>
            <li class="dropdown"><a href="javascript:void(0)" class="dropdown-btn"><i class="fas fa-cog"></i> System <i class="fas fa-caret-down"></i></a><ul class="dropdown-container"><li><a href="contacts.php">Contact</a></li></ul></li>
            <li><hr style="border:1px solid #000;margin:10px 0;"></li>
            <li><a href="logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> Logout</a></li>
        </ul>
    </nav>
    <div class="content-wrapper">
        <header class="admin-header">
            <div class="hamburger-container"><input type="checkbox" id="label-check"><label for="label-check" class="hamburger-label" id="hamburger"><div class="line1"></div><div class="line2"></div><div class="line3"></div></label></div>
            <h2 class="welcome-text">MY PROFILE</h2>
            <?php include __DIR__ . '/assets/student_notification_bell.php'; ?>
        </header>
        <main class="profile-wrap">
<?php if ($profile_notice !== ''): ?><div class="profile-notice-overlay" id="profileNotice" role="status"><div class="profile-notice success-card<?= $profile_notice_type === 'error' ? ' is-error' : '' ?>"><svg class="profile-notice-icon" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="45"></circle><polyline points="28,52 44,67 73,36"></polyline></svg><h2><?= $profile_notice_type === 'error' ? 'Notice' : 'Successful' ?></h2><p><?php echo htmlspecialchars($profile_notice, ENT_QUOTES, 'UTF-8'); ?></p></div></div><?php endif; ?>
            <section class="profile-card student-information-card">
                <h2><i class="fas fa-user-graduate"></i> Student Information</h2>
                <div class="profile-grid">
                    <div class="profile-field"><small>Student Name</small><strong><?php echo $display(sdf_format_student_name($profile['name'] ?? '')); ?></strong></div>
                    <div class="profile-field"><small>Student ID</small><strong><?php echo $display($profile['student_id'] ?? ''); ?></strong></div>
                    <div class="profile-field"><small>Course</small><strong><?php echo $display($profile['course'] ?? ''); ?></strong></div>
                    <div class="profile-field"><small>Year Level</small><strong><?php echo $display(sdf_normalize_year_level($profile['year_level'] ?? '')); ?></strong></div>
                </div>
            </section>
            <section class="profile-card">
                <h2><i class="fas fa-address-card"></i> Contact Information</h2>
                <div class="profile-grid">
                    <div class="profile-field"><small>Email</small><strong><?php echo $display($profile['email'] ?? ''); ?></strong></div>
                    <div class="profile-field"><small>Contact Number</small><strong><?php echo $display($profile['contact_number'] ?? ''); ?></strong></div>
                </div>
            </section>
            <section class="profile-card">
                <h2><i class="fas fa-shield-halved"></i> Account Settings</h2>
                <div class="profile-actions"><a class="profile-action" href="contact_info.php">Edit Info</a><a class="profile-action" href="change_password.php">Change Password</a></div>
            </section>
            <form method="POST" action="student_signature_action.php" enctype="multipart/form-data" class="profile-card sig-card" id="sigForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <input type="hidden" name="signature_method" id="sigMode" value="draw">
                <input type="hidden" name="signature_data" id="sigData">
                <div class="sig-head">
                    <h2 class="sig-title"><svg class="saved-signature-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19l7-7 3 3-7 7-3-3z"/><path d="M18 13l-1.5-7.5L2 2l3.5 14.5L13 18l5-5z"/><path d="M2 2l7.586 7.586"/><circle cx="11" cy="11" r="2"/></svg>Saved Signature</h2>
                    <p class="sig-desc">Used for your E-Logbook release acknowledgement; the recipient must still acknowledge receipt each time.</p>
                </div>
                <div class="sig-main">
                    <div class="sig-tabs" role="tablist" aria-label="Signature method">
                        <button type="button" class="sig-tab is-active" id="sigTabDraw" role="tab" aria-selected="true" data-mode="draw"><?= $hasSavedSignature ? 'Draw new' : 'Draw Signature' ?></button>
                        <button type="button" class="sig-tab" id="sigTabUpload" role="tab" aria-selected="false" data-mode="upload"><?= $hasSavedSignature ? 'Upload new' : 'Upload Signature' ?></button>
                    </div>
                    <div class="sig-pane" id="sigPaneDraw" role="tabpanel" aria-labelledby="sigTabDraw">
                        <div class="sig-canvas-wrap"><canvas id="sigCanvas" aria-label="Signature drawing area"></canvas><span class="sig-hint" id="sigHint">Sign above the line</span></div>
                        <div class="sig-bar">
                            <button type="button" class="sig-btn sig-btn-outline" id="sigClear"><i class="fas fa-eraser" aria-hidden="true"></i> Clear</button>
                            <button type="button" class="sig-btn sig-btn-outline" id="sigMax"><svg class="saved-signature-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg>Maximize</button>
                        </div>
                    </div>
                    <div class="sig-pane" id="sigPaneUpload" role="tabpanel" aria-labelledby="sigTabUpload" hidden>
                        <label class="sig-drop" id="sigDrop" for="sigFile">
                            <span class="dz-corner tl" aria-hidden="true"></span><span class="dz-corner tr" aria-hidden="true"></span><span class="dz-corner bl" aria-hidden="true"></span><span class="dz-corner br" aria-hidden="true"></span>
                            <img id="sigPreview" alt="" hidden>
                            <i class="fas fa-upload sig-drop-icon" aria-hidden="true"></i>
                            <span class="sig-drop-title" id="sigFileName">Choose a PNG or JPEG image</span>
                            <span class="sig-drop-hint">Drop a file here or click to browse. Maximum 2 MB.</span>
                            <input type="file" id="sigFile" name="signature_image" accept="image/png,image/jpeg,.png,.jpg,.jpeg">
                        </label>
                    </div>
                </div>
                <aside class="sig-current" aria-label="Current signature">
                    <span class="sig-current-label">Current signature</span>
                    <?php if ($hasSavedSignature): ?>
                        <img src="signature_view.php?type=profile&amp;user_id=<?= $user_id ?>" alt="Your saved signature">
                        <div class="sig-status"><svg class="saved-signature-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>Signature Saved</div>
                        <small>Draw or upload a new one to replace it.</small>
                        <button type="submit" name="action" value="remove" class="sig-btn sig-btn-outline" id="removeSavedSignature" formnovalidate><i class="fas fa-trash-can" aria-hidden="true"></i> Remove</button>
                    <?php else: ?>
                        <div class="sig-empty">No signature saved yet</div>
                        <small>Draw or upload one to get started.</small>
                    <?php endif; ?>
                </aside>
                <div class="sig-actions"><button type="submit" name="action" value="save" class="sig-btn sig-save" disabled><i class="fas fa-floppy-disk" aria-hidden="true"></i> <?= $hasSavedSignature ? 'Replace Signature' : 'Save Signature' ?></button></div>
            </form>
            <div class="sig-modal" id="sigModal" aria-hidden="true">
                <div class="sig-modal-box">
                    <div class="sig-canvas-wrap"><canvas id="sigBig" aria-label="Large signature drawing area"></canvas></div>
                    <div class="sig-bar"><button type="button" class="sig-btn sig-btn-outline" id="sigBigClear"><i class="fas fa-eraser" aria-hidden="true"></i> Clear</button><span class="sig-sp"></span><button type="button" class="sig-btn sig-save" id="sigBigDone"><i class="fas fa-check" aria-hidden="true"></i> Done</button></div>
                </div>
            </div>
            <div class="sig-confirm-overlay" id="removeSignatureConfirm" aria-hidden="true">
                <div class="sig-confirm-box" role="dialog" aria-modal="true" aria-labelledby="removeSignatureTitle" aria-describedby="removeSignatureDescription">
                    <span class="sig-confirm-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 8v5"></path><circle cx="12" cy="16.5" r=".7" fill="currentColor" stroke="none"></circle></svg></span>
                    <h2 id="removeSignatureTitle">Remove Signature?</h2>
                    <p id="removeSignatureDescription">Are you sure you want to remove your saved signature?</p>
                    <div class="sig-confirm-actions">
                        <button type="button" class="sig-confirm-remove" id="confirmRemoveSignature"><svg class="sig-confirm-button-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18"></path><path d="M8 6V4h8v2"></path><path d="m19 6-1 14H6L5 6"></path><path d="M10 11v5M14 11v5"></path></svg>Remove</button>
                        <button type="button" class="sig-confirm-cancel" id="cancelRemoveSignature"><svg class="sig-confirm-button-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"></path></svg>Cancel</button>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>
<script>
// ---- Saved Signature (Option 5) ----
(function () {
    const form = document.getElementById('sigForm');
    if (!form) return;
    const modeInput = document.getElementById('sigMode');
    const dataInput = document.getElementById('sigData');
    const tabs = form.querySelectorAll('.sig-tab');
    const paneDraw = document.getElementById('sigPaneDraw');
    const paneUpload = document.getElementById('sigPaneUpload');
    const saveButtons = form.querySelectorAll('.sig-save');
    const hint = document.getElementById('sigHint');
    const canvas = document.getElementById('sigCanvas');
    const big = document.getElementById('sigBig');
    const modal = document.getElementById('sigModal');
    const fileInput = document.getElementById('sigFile');
    const drop = document.getElementById('sigDrop');
    const preview = document.getElementById('sigPreview');
    const fileName = document.getElementById('sigFileName');
    const removeButton = document.getElementById('removeSavedSignature');
    const removeConfirm = document.getElementById('removeSignatureConfirm');
    const confirmRemoveButton = document.getElementById('confirmRemoveSignature');
    const cancelRemoveButton = document.getElementById('cancelRemoveSignature');
    const defaultLabel = 'Choose a PNG or JPEG image';
    const maxBytes = 2 * 1024 * 1024;
    const allowedTypes = ['image/png', 'image/jpeg'];
    const strokes = [];
    let hasValidFile = false;

    function closeRemoveConfirmation() {
        removeConfirm.classList.remove('is-open');
        removeConfirm.setAttribute('aria-hidden', 'true');
        if (removeButton) removeButton.focus();
    }
    if (removeButton) {
        removeButton.addEventListener('click', function (event) {
            event.preventDefault();
            removeConfirm.classList.add('is-open');
            removeConfirm.setAttribute('aria-hidden', 'false');
            cancelRemoveButton.focus();
        });
        cancelRemoveButton.addEventListener('click', closeRemoveConfirmation);
        confirmRemoveButton.addEventListener('click', function () {
            closeRemoveConfirmation();
            form.requestSubmit(removeButton);
        });
        removeConfirm.addEventListener('click', function (event) {
            if (event.target === removeConfirm) closeRemoveConfirmation();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && removeConfirm.classList.contains('is-open')) closeRemoveConfirmation();
        });
    }

    function setMode(mode) {
        modeInput.value = mode;
        tabs.forEach(function (tab) {
            const active = tab.dataset.mode === mode;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        paneDraw.hidden = mode !== 'draw';
        paneUpload.hidden = mode !== 'upload';
        if (mode === 'draw') render(canvas);
        updateSave();
    }
    function updateSave() {
        const ready = modeInput.value === 'draw' ? strokes.length > 0 : hasValidFile;
        saveButtons.forEach(function (button) { button.disabled = !ready; });
        hint.classList.toggle('is-hidden', strokes.length > 0);
    }
    tabs.forEach(function (tab) { tab.addEventListener('click', function () { setMode(tab.dataset.mode); }); });

    function render(cv, exportScale) {
        const dpr = exportScale || window.devicePixelRatio || 1;
        const width = exportScale ? 900 : cv.clientWidth;
        const height = exportScale ? 300 : cv.clientHeight;
        if (!width || !height) return;
        cv.width = Math.round(width * (exportScale ? 1 : dpr));
        cv.height = Math.round(height * (exportScale ? 1 : dpr));
        const ctx = cv.getContext('2d');
        ctx.setTransform(exportScale ? 1 : dpr, 0, 0, exportScale ? 1 : dpr, 0, 0);
        ctx.clearRect(0, 0, width, height);
        ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#111'; ctx.fillStyle = '#111';
        ctx.lineWidth = exportScale ? 4 : Math.max(2, width / 260);
        strokes.forEach(function (stroke) {
            if (stroke.length === 1) {
                ctx.beginPath(); ctx.arc(stroke[0][0] * width, stroke[0][1] * height, ctx.lineWidth / 2, 0, Math.PI * 2); ctx.fill();
                return;
            }
            ctx.beginPath();
            stroke.forEach(function (point, index) { index ? ctx.lineTo(point[0] * width, point[1] * height) : ctx.moveTo(point[0] * width, point[1] * height); });
            ctx.stroke();
        });
    }
    function attachPad(cv) {
        let drawing = null;
        function point(event) {
            const rect = cv.getBoundingClientRect();
            return [Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width)), Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height))];
        }
        cv.addEventListener('pointerdown', function (event) {
            event.preventDefault(); cv.setPointerCapture(event.pointerId); drawing = [point(event)]; strokes.push(drawing); render(cv); updateSave();
        });
        cv.addEventListener('pointermove', function (event) { if (!drawing) return; drawing.push(point(event)); render(cv); });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (name) { cv.addEventListener(name, function () { drawing = null; }); });
    }
    attachPad(canvas); attachPad(big);
    function clearPad() {
        strokes.length = 0; render(canvas);
        if (modal.classList.contains('is-open')) render(big);
        updateSave();
    }
    document.getElementById('sigClear').addEventListener('click', clearPad);
    document.getElementById('sigBigClear').addEventListener('click', clearPad);
    function openModal() { modal.classList.add('is-open'); modal.setAttribute('aria-hidden', 'false'); requestAnimationFrame(function () { render(big); }); }
    function closeModal() { modal.classList.remove('is-open'); modal.setAttribute('aria-hidden', 'true'); render(canvas); }
    document.getElementById('sigMax').addEventListener('click', openModal);
    document.getElementById('sigBigDone').addEventListener('click', closeModal);
    modal.addEventListener('click', function (event) { if (event.target === modal) closeModal(); });
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && modal.classList.contains('is-open')) closeModal(); });
    window.addEventListener('resize', function () { render(canvas); if (modal.classList.contains('is-open')) render(big); });

    function resetFile() {
        fileInput.value = ''; hasValidFile = false; preview.hidden = true;
        if (preview.src) { URL.revokeObjectURL(preview.src); preview.removeAttribute('src'); }
        fileName.textContent = defaultLabel; drop.classList.remove('has-file', 'is-invalid'); updateSave();
    }
    function rejectFile(message) {
        resetFile(); void drop.offsetWidth; drop.classList.add('is-invalid'); fileName.textContent = message;
        window.setTimeout(function () { drop.classList.remove('is-invalid'); fileName.textContent = defaultLabel; }, 1800);
    }
    function acceptFile(file) {
        if (allowedTypes.indexOf(file.type) === -1) { rejectFile('Only PNG or JPEG images are allowed.'); return; }
        if (file.size > maxBytes) { rejectFile('Image is too large. Maximum size is 2 MB.'); return; }
        const transfer = new DataTransfer(); transfer.items.add(file); fileInput.files = transfer.files;
        if (preview.src) URL.revokeObjectURL(preview.src);
        preview.src = URL.createObjectURL(file); preview.hidden = false; fileName.textContent = file.name;
        drop.classList.add('has-file'); drop.classList.remove('is-invalid'); hasValidFile = true; updateSave();
    }
    fileInput.addEventListener('change', function () { if (fileInput.files.length) acceptFile(fileInput.files[0]); else resetFile(); });
    ['dragenter', 'dragover'].forEach(function (name) { drop.addEventListener(name, function (event) { event.preventDefault(); drop.classList.add('is-drag'); }); });
    ['dragleave', 'dragend'].forEach(function (name) { drop.addEventListener(name, function (event) { if (!event.relatedTarget || !drop.contains(event.relatedTarget)) drop.classList.remove('is-drag'); }); });
    drop.addEventListener('drop', function (event) { event.preventDefault(); drop.classList.remove('is-drag'); if (event.dataTransfer && event.dataTransfer.files.length) acceptFile(event.dataTransfer.files[0]); });
    window.addEventListener('dragover', function (event) { event.preventDefault(); });
    window.addEventListener('drop', function (event) { event.preventDefault(); });

    form.addEventListener('submit', function (event) {
        if (event.submitter && event.submitter.value === 'remove') {
            document.getElementById('loading-overlay').style.display = 'flex';
            return;
        }
        if (modeInput.value === 'draw') {
            if (!strokes.length) { event.preventDefault(); return; }
            const output = document.createElement('canvas'); render(output, 1); dataInput.value = output.toDataURL('image/png');
            fileInput.disabled = true;
        } else {
            if (!hasValidFile) { event.preventDefault(); return; }
            dataInput.value = ''; fileInput.disabled = false;
        }
        document.getElementById('loading-overlay').style.display = 'flex';
    });
    setMode('draw');
})();

document.querySelectorAll('.dropdown-btn').forEach(function (button) {
    button.addEventListener('click', function () {
        const content = this.nextElementSibling;
        const shouldOpen = content.style.display !== 'block';
        document.querySelectorAll('.dropdown-container').forEach(function (dropdown) {
            dropdown.style.display = 'none';
        });
        document.querySelectorAll('.dropdown-btn').forEach(function (dropdownButton) {
            dropdownButton.classList.remove('active');
        });
        if (shouldOpen) {
            content.style.display = 'block';
            this.classList.add('active');
        }
    });
});
const profileSidebar = document.getElementById('sidebar');
const profileHamburger = document.getElementById('label-check');
const profileCloseButton = document.querySelector('.close-sidebar');
if (profileSidebar && profileHamburger) {
    profileHamburger.addEventListener('change', function () {
        profileSidebar.classList.toggle('active', profileHamburger.checked);
    });
}
if (profileCloseButton && profileSidebar && profileHamburger) {
    profileCloseButton.addEventListener('click', function (event) {
        event.preventDefault();
        profileSidebar.classList.remove('active');
        profileHamburger.checked = false;
    });
}
</script>
</body>
</html>
