<?php
session_start();
include "config/db.php";
if(!isset($_SESSION['user'])) { header("Location: login.php"); exit(); }
$acknowledgement_link = 'acknowledgement_receipt.php' . (!empty($_SESSION['latest_request_id']) ? '?id=' . (int)$_SESSION['latest_request_id'] : '');

$admin_contact = [
    'name' => 'Developer',
    'contact_number' => '-',
];

$admin_stmt = $conn->prepare("SELECT name, contact_number FROM users WHERE user_type = 'admin' ORDER BY user_id ASC LIMIT 1");
if($admin_stmt){
    $admin_stmt->execute();
    $admin_result = $admin_stmt->get_result();
    if($admin_result && ($row = $admin_result->fetch_assoc())){
        $admin_contact['name'] = $row['name'] ?? $admin_contact['name'];
        $admin_contact['contact_number'] = $row['contact_number'] ?? $admin_contact['contact_number'];
    }
    $admin_stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="assets/style.css?v=20261029-reverted-ui">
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
        /* Accordion Styles */
        .contact-section {
            margin-bottom: 15px;
            border: 3px solid #000;
            background: #fff;
            box-shadow: 6px 6px 0 #000;
            text-align: left;
            overflow: hidden;
        }
        .contacts-content {
            width: 100%;
            margin: 20px 0;
        }
        /* Keep the contact panel centered on desktop, as it was before the phone layout changes. */
        .content-wrapper > .dashboard-container {
            width: 100%;
            max-width: 960px;
            margin: 0 auto;
        }
        .contact-header {
            padding: 20px;
            display: flex;
            align-items: center;
            cursor: pointer;
            background: #fff;
            transition: background 0.2s ease;
            z-index: 2;
            position: relative;
        }
        .contact-header:hover { background: #f0f0f0; }
        .contact-header i.main-icon { font-size: 1.5rem; margin-right: 15px; }
        .contact-header h4 { margin: 0; flex-grow: 1; font-weight: 900; text-transform: uppercase; }
        
        .contact-details {
            max-height: 0;
            padding: 0 20px;
            /* Animation timing like the video */
            transition: max-height 0.4s cubic-bezier(0.4, 0, 0.2, 1), padding 0.4s ease;
            background: #fafafa;
            border-top: 0px solid #000;
            visibility: hidden; /* Prevents focus on hidden items */
        }

        /* Logic for the slide-down effect */
        .contact-details.open {
            max-height: 200px; /* Adjust based on content height */
            padding: 20px;
            border-top: 3px solid #000;
            visibility: visible;
        }

        .detail-item {
            display: flex;
            align-items: center;
            margin-bottom: 10px;
            gap: 15px;
            font-weight: bold;
            opacity: 0;
            transform: translateY(-10px);
            transition: opacity 0.3s ease 0.1s, transform 0.3s ease 0.1s;
        }

        /* Subtle fade-in for text items */
        .contact-details.open .detail-item {
            opacity: 1;
            transform: translateY(0);
        }

        .detail-item i { width: 20px; text-align: center; font-size: 1.1rem; }
        .toggle-arrow { transition: transform 0.4s ease; }

        /* Mobile Optimization */
        @media screen and (max-width: 600px) {
            .dashboard-container { padding: 0 14px; }
            .contacts-content { margin: 20px 0; }
            .contact-header { gap: 10px; padding: 15px 13px; }
            .contact-header i.main-icon { flex: 0 0 22px; margin-right: 0; font-size: 1.2rem; }
            .contact-header h4 { min-width: 0; font-size: 0.84rem; line-height: 1.35; overflow-wrap: anywhere; }
            .toggle-arrow { flex: 0 0 auto; }
            .contact-details.open { max-height: 240px; padding: 15px 13px; }
            .detail-item { gap: 10px; font-size: .9rem; overflow-wrap: anywhere; }
        }
        /* Keep the contacts header aligned with the content panels on phones. */
        @media screen and (max-width: 640px) {
            .content-wrapper > .admin-header {
                margin-left: 14px;
                margin-right: 14px;
            }
        }
    </style>
</head>
<body class="dashboard-body">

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
                    <li><a href="contacts.php" class="active">Contact</a></li>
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
            <h2 class="welcome-text">CONTACTS</h2>
            <?php include __DIR__ . '/assets/student_notification_bell.php'; ?>
        </header>

        <div class="dashboard-container">
            <div class="contacts-content">
                <p style="font-weight: bold; margin-bottom: 15px;">For queries, just contact the following:</p>

                <div class="contact-section">
                    <div class="contact-header" onclick="toggleContact('programmer')">
                        <i class="fas fa-user-tie main-icon"></i>
                        <h4>Developer: <?php echo htmlspecialchars($admin_contact['name']); ?></h4>
                        <i class="fas fa-chevron-down toggle-arrow" id="arrow-programmer"></i>
                    </div>
                    <div id="programmer" class="contact-details">
                        <div class="detail-item"><i class="fas fa-phone"></i> <span><?php echo htmlspecialchars($admin_contact['contact_number']); ?></span></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    // --- SIDEBAR & DROPDOWN LOGIC ---
    const hamburgerCheck = document.getElementById('label-check');
    const sidebar = document.getElementById('sidebar');

    function closeAllDropdowns() {
        const dropdownContents = document.querySelectorAll('.dropdown-container');
        const dropdownBtns = document.querySelectorAll('.dropdown-btn');
        dropdownContents.forEach(content => { content.style.display = "none"; });
        dropdownBtns.forEach(btn => { btn.classList.remove('active'); });
    }

    hamburgerCheck.addEventListener('change', () => {
        closeAllDropdowns();
        sidebar.classList.toggle('active', hamburgerCheck.checked);
    });

    document.querySelectorAll(".dropdown-btn").forEach(btn => {
        btn.addEventListener("click", function() {
            const content = this.nextElementSibling;
            const shouldOpen = content.style.display !== "block";
            closeAllDropdowns();
            if (shouldOpen) {
                content.style.display = "block";
                this.classList.add("active");
            }
        });
    });

    const closeBtn = document.querySelector('.close-sidebar');
    if(closeBtn) {
        closeBtn.addEventListener('click', (e) => {
            e.preventDefault();
            closeAllDropdowns();
            sidebar.classList.remove('active');
            hamburgerCheck.checked = false;
        });
    }

    // --- UPDATED ANIMATION LOGIC ---
    function toggleContact(id) {
        const details = document.getElementById(id);
        const arrow = document.getElementById('arrow-' + id);

        // Toggle the 'open' class
        if (details.classList.contains('open')) {
            details.classList.remove('open');
            arrow.style.transform = 'rotate(0deg)';
        } else {
            details.classList.add('open');
            arrow.style.transform = 'rotate(180deg)';
        }
    }

    document.addEventListener('DOMContentLoaded', closeAllDropdowns);
</script>
</body>
</html>
