<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user'])) { header("Location: login.php"); exit(); }

$error = "";
$user_id = (int)$_SESSION['user']['user_id'];
$acknowledgement_link = 'acknowledgement_receipt.php' . (!empty($_SESSION['latest_request_id']) ? '?id=' . (int)$_SESSION['latest_request_id'] : '');

if(isset($_POST['change_pass'])){
    $old_pass_raw = (string)($_POST['old_pass'] ?? '');
    $new_pass_raw = (string)($_POST['new_pass'] ?? '');
    $confirm_pass_raw = (string)($_POST['confirm_pass'] ?? '');
    $check = $conn->prepare('SELECT password FROM users WHERE user_id = ? LIMIT 1');
    $check->bind_param('i', $user_id);
    $check->execute();
    $account = $check->get_result()->fetch_assoc();
    $check->close();

    $storedPassword = (string)($account['password'] ?? '');
    $oldPasswordMatches = $storedPassword !== '' && (
        password_verify($old_pass_raw, $storedPassword)
        || (preg_match('/^[a-f0-9]{32}$/i', $storedPassword) && hash_equals(strtolower($storedPassword), md5($old_pass_raw)))
    );

    if (!$oldPasswordMatches) {
        $error = 'Incorrect old password.';
    } elseif (strlen($new_pass_raw) < 6) {
        $error = 'New password must be at least 6 characters.';
    } elseif ($new_pass_raw !== $confirm_pass_raw) {
        $error = 'New passwords do not match.';
    } else {
        $newPasswordHash = password_hash($new_pass_raw, PASSWORD_DEFAULT);
        if ($newPasswordHash === false) {
            $error = 'Unable to secure the new password. Please try again.';
        } else {
            $update = $conn->prepare('UPDATE users SET password = ? WHERE user_id = ?');
            $update->bind_param('si', $newPasswordHash, $user_id);
            if ($update->execute()) {
                $_SESSION['profile_notice'] = 'Password changed successfully.';
                $_SESSION['profile_notice_type'] = 'success';
                $update->close();
                header('Location: profile.php');
                exit();
            }
            $update->close();
            $error = 'Unable to update your password. Please try again.';
        }
    }
}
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
        /* MODAL OVERLAY */
        .dropdown-container { display: none; }
        html body.dashboard-body .dashboard-card .form-section-title {
            width: auto !important;
            padding: 0 !important;
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
            box-shadow: none !important;
        }
        #loading-overlay { position:fixed; inset:0; z-index:99999; display:none; flex-direction:column; justify-content:center; align-items:center; background:rgba(255,255,255,.95); }
    </style>
</head>
<body class="dashboard-body">
<div id="loading-overlay" aria-live="assertive" aria-label="Saving changes">
    <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
    <div class="loader-text">Saving Changes...</div>
</div>
<?php if ($error): ?>
    <div class="profile-notice-overlay is-error" id="profileNotice" role="alert">
        <div class="profile-notice is-error">
            <svg class="profile-notice-icon" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="45"></circle><line x1="35" y1="35" x2="65" y2="65"></line><line x1="65" y1="35" x2="35" y2="65"></line></svg>
            <h2>Notice</h2>
            <p><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    </div>
<?php endif; ?>

<div class="main-layout">
    <nav class="sidebar" id="sidebar">
        <a href="#" class="close-sidebar">&times;</a>
        <div class="sidebar-header">
            <div class="sidebar-brand-logo"><span class="sidebar-logo-fallback" hidden aria-hidden="true">CSU</span><img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true; this.previousElementSibling.hidden=false;"></div>
            <h3>Student Portal</h3>
            <p style="font-size: 0.8rem; font-weight: bold;"><?php echo htmlspecialchars(sdf_format_student_name($_SESSION['user']['name'])); ?></p>
        </div>
        <ul class="sidebar-links">
            <li><a href="dashboard.php"><i class="fas fa-home"></i> Dashboard</a></li>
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
            <li><hr style="border: 1px solid #000; margin: 10px 0;"></li>
            <li><a href="logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> Logout</a></li>
        </ul>
    </nav>

    <div class="content-wrapper">
        <div class="dashboard-container">
            <div class="dashboard-card" style="max-width: 400px; margin: 50px auto;">
                <h3 class="form-section-title">CHANGE PASSWORD</h3>
                <form method="POST">
                    <input type="password" name="old_pass" placeholder="Old Password" required class="line-input" style="border: 2px solid #000; margin-bottom: 15px;">
                    <input type="password" name="new_pass" placeholder="New Password " minlength="6" required class="line-input" style="border: 2px solid #000; margin-bottom: 15px;">
                    <input type="password" name="confirm_pass" placeholder="Confirm New Password" minlength="6" required class="line-input" style="border: 2px solid #000; margin-bottom: 20px;">
                    <div style="display: flex; gap: 10px; align-items: stretch;">
    <button type="submit" name="change_pass" class="btn-main" style="flex: 1;">Update</button>
    <a href="profile.php" class="btn-main" style="flex: 1; text-decoration: none; background: #fff; color: #000; text-align: center; border: 2px solid #000; display: flex; align-items: center; justify-content: center;">Back</a>
</div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
    const sidebar = document.getElementById('sidebar');
    const passwordForm = document.querySelector('.dashboard-card form');
    const passwordSavingOverlay = document.getElementById('loading-overlay');
    if (passwordForm && passwordSavingOverlay) {
        passwordForm.addEventListener('submit', function (event) {
            if (passwordForm.dataset.saving === 'true') {
                event.preventDefault();
                return;
            }
            passwordForm.dataset.saving = 'true';
            passwordSavingOverlay.style.display = 'flex';
        });
    }

    function closeAllDropdowns() {
        document.querySelectorAll('.dropdown-container').forEach(c => c.style.display = "none");
        document.querySelectorAll('.dropdown-btn').forEach(b => b.classList.remove('active'));
    }

    const dropdownBtns = document.querySelectorAll(".dropdown-btn");
    dropdownBtns.forEach(btn => {
        btn.addEventListener("click", function() {
            const dropdownContent = this.nextElementSibling;
            if (dropdownContent.style.display === "block") {
                dropdownContent.style.display = "none";
                this.classList.remove('active');
            } else {
                closeAllDropdowns();
                dropdownContent.style.display = "block";
                this.classList.add('active');
            }
        });
    });

    const closeBtn = document.querySelector('.close-sidebar');
    if(closeBtn) {
        closeBtn.addEventListener('click', (e) => {
            e.preventDefault();
            closeAllDropdowns();
            sidebar.classList.remove('active');
        });
    }
</script>
</body>
</html>
