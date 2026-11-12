<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user'])) { header("Location: login.php"); exit(); }

$user_id = (int)$_SESSION['user']['user_id'];
$formError = '';
$acknowledgement_link = 'acknowledgement_receipt.php' . (!empty($_SESSION['latest_request_id']) ? '?id=' . (int)$_SESSION['latest_request_id'] : '');

if(isset($_POST['update_contact'])){
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $course = trim((string)($_POST['course'] ?? ''));
    $contact_number = trim($_POST['contact_number'] ?? '');
    if ($name === '' || !sdf_valid_email($email) || !sdf_valid_phone($contact_number)) {
        $formError = 'Enter a name, a valid email, and a Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).';
    } else {
        try {
            $update = $conn->prepare('UPDATE users SET name = ?, email = ?, course = ?, contact_number = ? WHERE user_id = ?');
            $update->bind_param('ssssi', $name, $email, $course, $contact_number, $user_id);
            $update->execute();
            $update->close();
            $_SESSION['user']['name'] = $name;
            $_SESSION['user']['email'] = $email;
            $_SESSION['profile_notice'] = 'Profile information updated successfully.';
            $_SESSION['profile_notice_type'] = 'success';
            header('Location: profile.php');
            exit();
        } catch (Throwable $e) {
            error_log('Student contact information update failed: ' . $e->getMessage());
            $formError = 'Unable to update your information. Check that the email address is not already in use, then try again.';
        }
    }
}

$user = $conn->query("SELECT * FROM users WHERE user_id='$user_id'")->fetch_assoc();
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
        /* ===== SAVE LOADER & SUCCESS MODAL STYLES ===== */
        #loading-overlay {
            position: fixed; inset: 0; background: rgba(255, 255, 255, 0.95); display: none;
            flex-direction: column; justify-content: center; align-items: center; z-index: 99999;
        }
        .loader-text { margin-top: 20px; padding: 8px 16px; color: #fff; background: #000; font-weight: 900; text-transform: uppercase; }

        .loader-text { margin-top: 25px; font-weight: 900; background: #000; color: #fff; padding: 10px 25px; box-shadow: 4px 4px 0px #000; text-transform: uppercase; }
        
        .dropdown-container { display: none; }
        html body.dashboard-body .dashboard-card .form-section-title {
            width: auto !important;
            padding: 0 !important;
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
            box-shadow: none !important;
        }
    </style>
</head>
<body class="dashboard-body">

<?php if ($formError !== ''): ?>
    <div class="profile-notice-overlay is-error" id="profileNotice" role="alert">
        <div class="profile-notice is-error">
            <svg class="profile-notice-icon" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="45"></circle><line x1="35" y1="35" x2="65" y2="65"></line><line x1="65" y1="35" x2="35" y2="65"></line></svg>
            <h2>Notice</h2>
            <p><?php echo htmlspecialchars($formError, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    </div>
<?php endif; ?>

    <div id="loading-overlay" aria-live="assertive" aria-label="Saving changes">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text">Saving Changes...</div>
    </div>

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
            <div class="dashboard-card" style="max-width: 500px; margin: 50px auto;">
                <h3 class="form-section-title">MY INFORMATION</h3>
                <form id="contactForm" method="POST">
                    <label>Full Name</label>
                    <input type="text" name="name" value="<?php echo htmlspecialchars($user['name']); ?>" required class="line-input">
                    <label>Student ID</label>
                    <input type="text" value="<?php echo htmlspecialchars($user['student_id'] ?? ''); ?>" readonly class="line-input">
                    <label>Email Address</label>
                    <input type="email" name="email" value="<?php echo htmlspecialchars($user['email']); ?>" required class="line-input">
                    <label>Course</label>
                    <input type="text" name="course" value="<?php echo htmlspecialchars($user['course']); ?>" class="line-input">
                    <label>Year Level</label>
                    <input type="text" value="<?php echo htmlspecialchars(sdf_normalize_year_level($user['year_level'] ?? '')); ?>" readonly class="line-input">
                    <label>Contact Number</label>
                    <input type="text" name="contact_number" value="<?php echo htmlspecialchars($user['contact_number'] ?? ''); ?>" class="line-input">
                    <div style="margin-top: 20px; display: flex; gap: 10px;">
                        <button type="submit" name="update_contact" class="btn-main">Save Changes</button>
                        <a href="profile.php" class="btn-main" style="text-decoration: none; background: #fff; color: #000; text-align:center; border: 2px solid #000;">Back</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
    const contactForm = document.getElementById('contactForm');
    const loader = document.getElementById('loading-overlay');

    contactForm.addEventListener('submit', function(event) {
        if (contactForm.dataset.saving === 'true') {
            event.preventDefault();
            return;
        }
        contactForm.dataset.saving = 'true';
        loader.style.display = 'flex';
    });
    // Sidebar & Dropdown Logic
    const sidebar = document.getElementById('sidebar');

    function closeAllDropdowns() {
        document.querySelectorAll('.dropdown-container').forEach(content => {
            content.style.display = "none";
        });
        document.querySelectorAll('.dropdown-btn').forEach(btn => {
            btn.classList.remove('active');
        });
    }

    var dropdown = document.getElementsByClassName("dropdown-btn");
    for (var i = 0; i < dropdown.length; i++) {
        dropdown[i].addEventListener("click", function() {
            var dropdownContent = this.nextElementSibling;
            if (dropdownContent.style.display === "block") {
                dropdownContent.style.display = "none";
                this.classList.remove('active');
            } else {
                closeAllDropdowns();
                dropdownContent.style.display = "block";
                this.classList.add('active');
            }
        });
    }

    const closeBtn = document.querySelector('.close-sidebar');
    if(closeBtn) {
        closeBtn.addEventListener('click', (e) => {
            e.preventDefault();
            sidebar.classList.remove('active');
        });
    }
</script>
</body>
</html>
