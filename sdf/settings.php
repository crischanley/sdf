<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
    header("Location: login.php");
    exit();
}

$error = "";
$showSuccess = false;
$successMsg = "";
$currentPasswordInvalid = false;
$showErrorModal = false;
$adminAccountError = '';
$adminAccountSuccess = '';

if (isset($_POST['create_admin'])) {
    $adminName = trim((string)($_POST['new_admin_name'] ?? ''));
    $adminEmail = trim((string)($_POST['new_admin_email'] ?? ''));
    $adminContact = trim((string)($_POST['new_admin_contact'] ?? ''));
    $adminPassword = (string)($_POST['new_admin_password'] ?? '');
    $adminConfirm = (string)($_POST['new_admin_confirm'] ?? '');
    if ($adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL) || !preg_match('/^09[0-9]{9}$/', $adminContact) || strlen($adminPassword) < 6 || $adminPassword !== $adminConfirm) {
        $adminAccountError = 'Check the name, email, phone number, and matching password (at least 6 characters).';
    } else {
        $duplicate = $conn->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
        $duplicate->bind_param('s', $adminEmail);
        $duplicate->execute();
        $exists = $duplicate->get_result()->num_rows > 0;
        $duplicate->close();
        if ($exists) {
            $adminAccountError = 'That email is already registered.';
        } else {
            $adminType = 'admin';
            $adminHash = md5($adminPassword);
            $create = $conn->prepare("INSERT INTO users (name, email, contact_number, password, user_type) VALUES (?, ?, ?, ?, ?)");
            $create->bind_param('sssss', $adminName, $adminEmail, $adminContact, $adminHash, $adminType);
            if ($create->execute()) $adminAccountSuccess = 'Admin account created.';
            else $adminAccountError = 'Unable to create the admin account.';
            $create->close();
        }
    }
}

if(isset($_POST['update_admin'])){
    $newName = mysqli_real_escape_string($conn, $_POST['admin_name']);
    $newEmail = mysqli_real_escape_string($conn, $_POST['admin_email']);
    $uid = $_SESSION['user']['user_id'];
    
    $currentPassword = isset($_POST['current_password']) ? $_POST['current_password'] : '';
    $newPassword = isset($_POST['new_password']) ? $_POST['new_password'] : '';
    $confirmPassword = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';

    if($newPassword !== '' || $confirmPassword !== '' || $currentPassword !== ''){
        $adminResult = $conn->query("SELECT password FROM users WHERE user_id=$uid LIMIT 1");
        $adminData = $adminResult ? $adminResult->fetch_assoc() : null;

        if(!$adminData || $adminData['password'] !== md5($currentPassword)){
            $error = "Invalid current password.";
            $currentPasswordInvalid = true;
            $showErrorModal = true;
        } elseif($newPassword !== $confirmPassword){
            $error = "New password and confirm password do not match.";
            $showErrorModal = true;
        } elseif(strlen($newPassword) < 6){
            $error = "New password must be at least 6 characters.";
            $showErrorModal = true;
        } else {
            $hashedPassword = md5($newPassword);
            $conn->query("UPDATE users SET name='$newName', email='$newEmail', password='$hashedPassword' WHERE user_id=$uid");
            $_SESSION['user']['name'] = $newName;
            $_SESSION['user']['email'] = $newEmail;
            $showSuccess = true;
            $successMsg = "Profile and password updated successfully!";
        }
    } else {
        $conn->query("UPDATE users SET name='$newName', email='$newEmail' WHERE user_id=$uid");
        $_SESSION['user']['name'] = $newName;
        $_SESSION['user']['email'] = $newEmail;
        $showSuccess = true;
        $successMsg = "Profile Updated Successfully!";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-unified">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        .sidebar-links a i { margin-right: 12px; width: 20px; text-align: center; font-size: 1.1rem; }
        .sidebar-links a { white-space: nowrap; }
        .settings-card { background: #fff; border: 5px solid #000; box-shadow: 8px 8px 0px #000; padding: 30px; margin: 30px auto; max-width: 560px; width: 100%; }
        .brutal-input { width: 100%; padding: 12px; border: 3px solid #000; font-weight: 900; background: #fff; box-shadow: 4px 4px 0px #000; margin-bottom: 20px; outline: none; box-sizing: border-box; }
        .brutal-input.input-invalid { border-color: #ff4d4d; box-shadow: 4px 4px 0px #ff4d4d; background: #fff5f5; }
        .form-label { display: block; font-weight: 900; text-transform: uppercase; margin-bottom: 10px; font-size: 0.9rem; }
        .settings-section-title { margin: 10px 0 18px; text-transform: uppercase; font-weight: 900; font-size: 0.95rem; padding-bottom: 8px; border-bottom: 3px solid #000; }
        .settings-heading-row { display:flex; align-items:center; justify-content:center; gap:14px; }
        .settings-heading-row .centered-title { flex:1; margin-bottom:20px; }
        .profile-action-row { display:flex; align-items:stretch; gap:12px; margin-top:10px; }
        .profile-action-row > button { flex:1; height:58px; margin:0 !important; padding:10px 14px; display:flex; align-items:center; justify-content:center; box-sizing:border-box; }
        .add-account-toggle { border:3px solid #000; box-shadow:4px 4px 0 #000; background:#ffd43b; font-weight:900; text-transform:uppercase; cursor:pointer; white-space:nowrap; }
        .add-account-toggle:hover { transform:translate(2px,2px); box-shadow:2px 2px 0 #000; }
        .admin-account-modal { position:fixed; inset:0; z-index:60000; display:flex; align-items:center; justify-content:center; padding:20px; background:rgba(0,0,0,.72); }
        .admin-account-modal[hidden] { display:none !important; }
        .admin-account-modal .settings-card { position:relative; width:min(760px, 100%); max-width:760px; max-height:calc(100vh - 40px); overflow-y:auto; margin:0 auto; }
        .account-modal-close { position:absolute; top:10px; right:12px; z-index:2; display:grid; place-items:center; box-sizing:border-box; width:42px; height:42px; padding:0; overflow:hidden; border:3px solid #000; border-radius:7px; box-shadow:3px 3px 0 #000; background:#ff4d4d; color:#fff; cursor:pointer; }
        .account-modal-close svg { display:block; width:22px; height:22px; fill:none; stroke:currentColor; stroke-width:2.5; stroke-linecap:round; }
        @media (max-width:600px) { .profile-action-row { flex-direction:column; } }

        .centered-title { text-align: center; text-transform: uppercase; font-weight: 900; border-bottom: 4px solid #000; padding-bottom: 15px; margin-bottom: 25px; margin-top: 0; }

        /* UPDATED GREEN CIRCULAR SPINNER */
        #loading-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.95); display: none; flex-direction: column; justify-content: center; align-items: center; z-index: 99999; }
        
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
        
        #success-modal-new, #error-modal-new { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); display: none; justify-content: center; align-items: center; z-index: 100000; }
        .success-card { background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0px #000; padding: 40px; text-align: center; max-width: 400px; width: 90%; animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        @keyframes popIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .circle-wrap { width: 90px; height: 90px; margin: 0 auto 20px; position: relative; }
        .circle-spinner {
            position: absolute;
            inset: 0;
            border-radius: 50%;
            border: 6px solid #d9f7e8;
            border-top: 6px solid #000;
            border-right: 6px solid #2ecc71;
            animation: rotation 1s linear infinite;
            transition: opacity 0.2s ease;
        }
        .circle-check {
            width: 90px;
            height: 90px;
            position: absolute;
            inset: 0;
        }
        .circle-check-bg { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 283; transition: stroke-dashoffset 0.45s ease; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        .show-check .circle-spinner { opacity: 0; }
        .show-check .circle-check-bg { stroke-dashoffset: 0; }
        .show-check .circle-check-tick { animation: drawTick 0.4s 0.2s ease forwards; }
        @keyframes drawTick { to { stroke-dashoffset: 0; } }
        .circle-error-bg { stroke: #ff4d4d; stroke-width: 7; fill: none; }
        .circle-error-mark { stroke: #ff4d4d; stroke-width: 8; fill: none; stroke-linecap: round; }
    </style>
</head>
<body class="admin-body-layout">

    <div id="loading-overlay">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text" style="margin-top: 25px; font-weight: 900; background: #000; color: #fff; padding: 8px 20px; box-shadow: 4px 4px 0px #000;">SAVING CHANGES...</div>
    </div>

    <div id="success-modal-new">
        <div class="success-card">
            <div class="circle-wrap" id="circleWrap">
                <svg width="90" height="90" viewBox="0 0 100 100">
                    <circle class="circle-check-bg" cx="50" cy="50" r="45"/>
                    <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
                </svg>
            </div>
            <h2 style="background: #000; color: #fff; padding: 5px 15px; display: inline-block; box-shadow: 4px 4px 0px #2ecc71; font-weight: 900;">Successful</h2>
            <p id="successMessage" style="font-weight: bold; margin-top: 15px; text-transform: uppercase;"><?php echo $successMsg; ?></p>
        </div>
    </div>

    <div id="error-modal-new">
        <div class="success-card">
            <div class="circle-wrap">
                <svg width="90" height="90" viewBox="0 0 100 100">
                    <circle class="circle-error-bg" cx="50" cy="50" r="45"/>
                    <line class="circle-error-mark" x1="35" y1="35" x2="65" y2="65"/>
                    <line class="circle-error-mark" x1="65" y1="35" x2="35" y2="65"/>
                </svg>
            </div>
            <h2 style="background: #000; color: #fff; padding: 5px 15px; display: inline-block; box-shadow: 4px 4px 0px #ff4d4d; font-weight: 900;">Update failed</h2>
            <p id="errorMessage" style="font-weight: bold; margin-top: 15px; text-transform: uppercase;"><?php echo htmlspecialchars($error); ?></p>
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
            <li><a href="admin.php"><i class="fas fa-gauge"></i> Dashboard</a></li>
            <li><a href="student_list.php"><i class="fas fa-user-graduate"></i> Student List</a></li>
            <li><a href="logbook.php"><i class="fas fa-book"></i> E-Logbook</a></li>
            <li><a href="reports.php"><i class="fas fa-file-contract"></i> Reports</a></li>
            <li><a href="transaction_receipt.php"><i class="fas fa-money-check-dollar"></i> Transaction</a></li>
            <li><a href="trash.php"><i class="fas fa-trash-can"></i> Trash Bin</a></li>
            <li><a href="settings.php" class="active"><i class="fas fa-gears"></i> Settings</a></li>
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
            <h2 class="welcome-text">SETTINGS</h2>
        </header>

        <div class="dashboard-container-admin">
            <div class="settings-card">
                <div class="settings-heading-row"><h3 class="centered-title">Update Profile</h3></div>

                <form method="POST" class="settings-form" onsubmit="showLoading()">
                    <label class="form-label">Name</label>
                    <input type="text" name="admin_name" class="brutal-input" value="<?php echo htmlspecialchars($_SESSION['user']['name']); ?>" required>

                    <label class="form-label">Email Address</label>
                    <input type="email" name="admin_email" class="brutal-input" value="<?php echo htmlspecialchars($_SESSION['user']['email'] ?? ''); ?>" required placeholder="Enter email address">

                    <div class="settings-section-title">Reset Password</div>
                    
                    <label class="form-label">Current Password</label>
                    <input type="password" name="current_password" class="brutal-input <?php echo $currentPasswordInvalid ? 'input-invalid' : ''; ?>" placeholder="Enter current password">

                    <label class="form-label">New Password</label>
                    <input type="password" name="new_password" class="brutal-input" placeholder="Enter new password (at least 6 characters)" minlength="6">

                    <label class="form-label">Confirm New Password</label>
                    <input type="password" name="confirm_password" class="brutal-input" placeholder="Confirm new password" minlength="6">
                    
                    <div class="profile-action-row">
                        <button type="submit" name="update_admin" class="btn-main">SAVE CHANGES</button>
                        <button type="button" id="addAccountToggle" class="add-account-toggle" aria-expanded="<?php echo ($adminAccountError !== '' || $adminAccountSuccess !== '') ? 'true' : 'false'; ?>" aria-controls="adminAccountModal">ADD ACCOUNT</button>
                    </div>
                </form>
            </div>
            <div class="admin-account-modal" id="adminAccountModal" role="dialog" aria-modal="true" aria-labelledby="adminAccountTitle" <?php echo ($adminAccountError === '' && $adminAccountSuccess === '') ? 'hidden' : ''; ?>>
                <div class="settings-card" id="adminAccountCard">
                    <button type="button" class="account-modal-close" id="closeAdminAccountModal" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"></path></svg></button>
                    <h3 class="centered-title" id="adminAccountTitle">Admin Account Management</h3>
                    <p style="font-weight:700;">Create an administrator account. This form is available only to signed-in administrators.</p>
                    <?php if ($adminAccountError !== ''): ?><p role="alert" style="padding:12px;background:#ffe0e0;border:2px solid #000;font-weight:800;"><?php echo htmlspecialchars($adminAccountError); ?></p><?php endif; ?>
                    <?php if ($adminAccountSuccess !== ''): ?><p role="status" style="padding:12px;background:#d8ffe1;border:2px solid #000;font-weight:800;"><?php echo htmlspecialchars($adminAccountSuccess); ?></p><?php endif; ?>
                    <form method="POST">
                        <label class="form-label">Full Name</label><input class="brutal-input" name="new_admin_name" required>
                        <label class="form-label">Email Address</label><input class="brutal-input" type="email" name="new_admin_email" required>
                        <label class="form-label">Contact Number</label><input class="brutal-input" name="new_admin_contact" pattern="09[0-9]{9}" minlength="11" maxlength="11" required>
                        <label class="form-label">Password (at least 6 characters)</label><input class="brutal-input" type="password" name="new_admin_password" minlength="6" required>
                        <label class="form-label">Confirm Password</label><input class="brutal-input" type="password" name="new_admin_confirm" minlength="6" required>
                        <button type="submit" name="create_admin" class="btn-main" style="width:100%;">CREATE ADMIN ACCOUNT</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.0.js"></script>
    <script>
        function showLoading() {
            $('#loading-overlay').css('display', 'flex');
        }

        $(document).ready(function() {
            <?php if($showSuccess): ?>
                $('#success-modal-new').css('display', 'flex');
                setTimeout(() => { $('#circleWrap').addClass('show-check'); }, 150);
setTimeout(() => { $('#success-modal-new').fadeOut(); }, 2500);
            <?php endif; ?>

            <?php if($showErrorModal): ?>
                $('#error-modal-new').css('display', 'flex');
setTimeout(() => { $('#error-modal-new').fadeOut(); }, 2500);
            <?php endif; ?>

            $('#label-check').on('change', function() {
                $('#sidebar').toggleClass('active', this.checked);
            });

            $('#addAccountToggle').on('click', function() {
                const accountModal = document.getElementById('adminAccountModal');
                const isOpening = accountModal.hidden;
                accountModal.hidden = !isOpening;
                $(this).attr('aria-expanded', isOpening ? 'true' : 'false');
                if (isOpening) document.querySelector('#adminAccountModal input[name="new_admin_name"]').focus();
            });

            $('#closeAdminAccountModal').on('click', function() {
                $('#adminAccountModal').prop('hidden', true);
                $('#addAccountToggle').attr('aria-expanded', 'false').focus();
            });
            $('#adminAccountModal').on('click', function(event) {
                if (event.target === this) {
                    this.hidden = true;
                    $('#addAccountToggle').attr('aria-expanded', 'false').focus();
                }
            });
            $(document).on('keydown', function(event) {
                if (event.key === 'Escape' && !document.getElementById('adminAccountModal').hidden) {
                    document.getElementById('adminAccountModal').hidden = true;
                    $('#addAccountToggle').attr('aria-expanded', 'false').focus();
                }
            });

            $('.close-sidebar').on('click', function(e) {
                e.preventDefault();
                closeSidebar();
            });
        });

        function closeSidebar() {
            $('#sidebar').removeClass('active');
            $('#label-check').prop('checked', false);
        }
    </script>
</body>
</html>
