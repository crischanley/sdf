<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user']) || !isset($_SESSION['user']['user_id'])){
    header("Location: login.php");
    exit();
}
$user_id = $_SESSION['user']['user_id'];
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 5;
$search_like = '%' . $search . '%';
$search_sql = " AND (
    r.document LIKE ? OR r.status LIKE ? OR r.purpose LIKE ? OR r.remarks LIKE ?
    OR CAST(r.amount AS CHAR) LIKE ? OR CAST(r.request_id AS CHAR) LIKE ?
    OR EXISTS (SELECT 1 FROM transactions txs WHERE txs.request_id = r.request_id AND txs.status LIKE ?)
)";
$count_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM requests r WHERE r.user_id = ? AND r.deleted_at IS NULL" . ($search !== '' ? $search_sql : ''));
if ($search !== '') {
    $count_stmt->bind_param('isssssss', $user_id, $search_like, $search_like, $search_like, $search_like, $search_like, $search_like, $search_like);
} else {
    $count_stmt->bind_param('i', $user_id);
}
$count_stmt->execute();
$total_requests = (int)$count_stmt->get_result()->fetch_assoc()['total'];
$total_pages = max(1, (int)ceil($total_requests / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;
$history_result = $conn->prepare("SELECT r.*, t.status AS transaction_status, t.receipt AS transaction_receipt
    FROM requests r
    LEFT JOIN (SELECT request_id, MAX(transaction_id) AS transaction_id FROM transactions GROUP BY request_id) latest_t ON latest_t.request_id = r.request_id
    LEFT JOIN transactions t ON t.transaction_id = latest_t.transaction_id
    WHERE r.user_id = ? AND r.deleted_at IS NULL" . ($search !== '' ? $search_sql : '') . "
    ORDER BY r.request_date DESC LIMIT ? OFFSET ?");
if ($search !== '') {
    $history_result->bind_param('issssssii', $user_id, $search_like, $search_like, $search_like, $search_like, $search_like, $search_like, $search_like, $per_page, $offset);
} else {
    $history_result->bind_param('iii', $user_id, $per_page, $offset);
}
$history_result->execute();
$history_rows = $history_result->get_result();
$page_start = $total_requests > 0 ? $offset + 1 : 0;
$page_end = min($offset + $per_page, $total_requests);
$acknowledgement_link = 'acknowledgement_receipt.php' . (!empty($_SESSION['latest_request_id']) ? '?id=' . (int)$_SESSION['latest_request_id'] : '');
$transaction_receipt_index = sdf_transaction_receipt_index($conn);
$receipt_deleted_request_id = !empty($_SESSION['receipt_delete_request_id']) ? (int)$_SESSION['receipt_delete_request_id'] : 0;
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
        table th, table td {
            text-align: center !important;
            vertical-align: middle;
        }

        /* Keep the history card within the phone viewport. */
        #history-section {
            min-width: 0;
            width: 100%;
        }

        #history-section .table-wrapper {
            width: 100%;
            max-width: 100%;
            overflow-x: auto;
        }

        #history-section .table-wrapper table {
            min-width: 1050px;
        }

        .history-card-header { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 18px; border-bottom: 3px solid #000; padding-bottom: 10px; }
        html body.dashboard-body #history-section .history-card-header { border: 0 !important; border-bottom: 1px solid var(--csu-line) !important; border-radius: 0 !important; box-shadow: none !important; background: transparent !important; }
        .history-card-header .form-section-title { flex: 1; margin: 0; }
        html body.dashboard-body #history-section .history-card-header .form-section-title { border: 0 !important; border-radius: 0 !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; }
        .history-header-actions { display: flex; align-items: center; gap: 10px; }
        .history-search-toggle { width: 42px; height: 42px; display: flex; align-items: center; justify-content: center; border: 3px solid #000; box-shadow: 3px 3px 0 #000; background: #fff; color: #000; cursor: pointer; font-size: 1.1rem; }
        .history-search-toggle:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
        .history-search-panel { display: none; margin: 0 0 18px; padding: 14px; border: 3px solid #000; box-shadow: 6px 6px 0 #000; background: #dbeafe; }
        .history-search-panel.active { display: block; animation: historySlideDown .3s ease-out; }
        @keyframes historySlideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        .history-search-form { display: flex; align-items: center; gap: 12px; }
        .history-search-form input { flex: 1; min-width: 0; border: 3px solid #000; box-shadow: 4px 4px 0 #000; padding: 12px 14px; font-size: .95rem; font-weight: bold; outline: none; background: #fff; }
        .history-search-form button, .history-search-form a, .history-page-link { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 10px 14px; border: 3px solid #000; background: #fff; color: #000; box-shadow: 4px 4px 0 #000; font-weight: 900; text-decoration: none; text-transform: uppercase; cursor: pointer; }
        .history-search-form button:hover, .history-search-form a:hover, .history-page-link:hover:not(.disabled) { background: #ffd43b; }
        .history-pagination { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-top: 18px; }
        .history-page-info { font-weight: 900; }
        .history-page-links { display: flex; gap: 10px; }
        .history-page-link.disabled { opacity: .45; pointer-events: none; box-shadow: none; }

        @media (max-width: 640px) {
            .dashboard-container {
                padding: 0 14px;
            }

            #history-section.dashboard-card {
                padding: 18px;
            }

            #history-section .table-wrapper {
                overflow: visible;
                border: 0;
            }

            #history-section .table-wrapper table {
                min-width: 0;
                display: block;
                border: 0;
            }

            #history-section .table-wrapper thead {
                position: absolute;
                width: 1px;
                height: 1px;
                padding: 0;
                margin: -1px;
                overflow: hidden;
                clip: rect(0, 0, 0, 0);
                white-space: nowrap;
                border: 0;
            }

            #history-section .table-wrapper tbody,
            #history-section .table-wrapper tr {
                display: block;
                width: 100%;
            }

            #history-section .table-wrapper tr {
                margin-bottom: 18px;
                border: 3px solid #000;
                box-shadow: 5px 5px 0 #000;
                background: #fff;
            }

            #history-section .table-wrapper td {
                display: flex;
                align-items: center;
                gap: 12px;
                padding: 12px;
                border: 0;
                border-bottom: 2px solid #000;
                text-align: left !important;
                overflow-wrap: anywhere;
                background-image: linear-gradient(
                    to right,
                    transparent calc(38% + 3px),
                    #000 calc(38% + 3px),
                    #000 calc(38% + 5px),
                    transparent calc(38% + 5px)
                );
            }

            #history-section .table-wrapper td:nth-child(even) {
                background-color: #f4f4f4;
            }

            #history-section .table-wrapper td > * {
                min-width: 0;
            }

            #history-section .table-wrapper td:last-child {
                border-bottom: 0;
            }

            #history-section .table-wrapper td::before {
                content: attr(data-label);
                flex: 0 0 38%;
                align-self: stretch;
                display: flex;
                align-items: center;
                padding-right: 8px;
                font-size: 0.72rem;
                font-weight: 900;
                text-transform: uppercase;
            }

            #history-section .table-wrapper td[colspan] {
                display: block;
                text-align: center !important;
            }

            #history-section .table-wrapper td[colspan]::before {
                content: none;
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
            <li><a href="history.php" class="active"><i class="fas fa-history"></i> Request History</a></li>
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
        <header class="admin-header">
            <div class="hamburger-container">
                <input type="checkbox" id="label-check">
                <label for="label-check" class="hamburger-label" id="hamburger">
                    <div class="line1"></div>
                    <div class="line2"></div>
                    <div class="line3"></div>
                </label>
            </div>
           <h2 class="welcome-text">REQUEST HISTORY</h2>
            <?php include __DIR__ . '/assets/student_notification_bell.php'; ?>
        </header>

        <div class="dashboard-container">
            <div id="history-section" class="dashboard-card">
                <div class="history-card-header">
                    <h3 class="form-section-title" style="text-decoration: none;">Request History</h3>
                    <div class="history-header-actions">
                        <strong><?php echo $total_requests; ?> record<?php echo $total_requests === 1 ? '' : 's'; ?></strong>
                        <button type="button" id="historySearchToggle" class="history-search-toggle" title="Search" aria-label="Open search" aria-expanded="<?php echo $search !== '' ? 'true' : 'false'; ?>" aria-controls="historySearchPanel"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div id="historySearchPanel" class="history-search-panel<?php echo $search !== '' ? ' active' : ''; ?>">
                    <form class="history-search-form" method="get" action="history.php" role="search">
                        <i class="fas fa-search" aria-hidden="true"></i>
                        <input type="search" name="search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search documents, status, purpose..." aria-label="Search request history">
                        <button type="submit">Search</button>
                        <?php if ($search !== ''): ?><a href="history.php">Clear</a><?php endif; ?>
                    </form>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Document/s & Copies</th>
                                <th>Status</th>
                                <th>Date & Time</th>
                                <th>Release Schedule</th>
                                <th>Academic Year & Purpose</th>
                                <th>Amount</th>
                                <th>Remarks</th>
                                <th>Receipt</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            if($history_rows && $history_rows->num_rows > 0){
                                while($row = $history_rows->fetch_assoc()){
                                    $status_text = $row['status'] ?: 'On-Hold';
                                    $status_class = strtolower(str_replace(' ', '-', $status_text));
                                    $is_released_row = strcasecmp(trim((string)$status_text), 'Released') === 0;
                                    $remarks_text = $row['transaction_status'] ?: ($row['remarks'] ?: 'Pending');
                                    $release_overdue = false;
                                    if(!empty($row['release_date'])){
                                        $release_date_ts = strtotime($row['release_date']);
                                        $release = '<span style="color:' . ($is_released_row ? '#2196f3' : '#000') . ';font-weight:700;">' . date('M d, Y h:i A', $release_date_ts) . '</span>';
                                    } elseif(!empty($row['expected_release_at'])) {
                                        $release_ts = strtotime($row['expected_release_at']);
                                        $release_overdue = !$is_released_row && $release_ts !== false && $release_ts <= time();
                                        $release_color = $is_released_row ? '#2196f3' : ($release_overdue ? '#ff4d4d' : '#000');
                                        $release = '<span style="color:' . $release_color . ';font-weight:700;">' . date('M d, Y h:i A', $release_ts) . '</span> <small>' . ($is_released_row ? '(Released)' : ($release_overdue ? '(Overdue)' : '(Expected)')) . '</small>';
                                    } else {
                                        $release = '&ndash;';
                                    }
                                    $receipt_file = '';
                                    if (!empty($row['receipt'])) {
                                        $receipt_file = sdf_receipt_primary_path($row['receipt']);
                                    } elseif (!empty($row['transaction_receipt'])) {
                                        $receipt_file = sdf_receipt_primary_path($row['transaction_receipt']);
                                    } elseif (!empty($transaction_receipt_index[(int)$row['request_id']])) {
                                        $receipt_file = $transaction_receipt_index[(int)$row['request_id']];
                                    }

                                    $display_document = str_ireplace('Assessment Form', 'Enrollment Form', (string)$row['document']);
                                    $has_receipt_file = $receipt_file !== '' && sdf_receipt_file_exists($receipt_file);
                                    if ($receipt_deleted_request_id === (int)$row['request_id']) {
                                        $has_receipt_file = false;
                                    }

                                    $receipt_action = $has_receipt_file
                                        ? "<a href='student_view_receipt.php?request_id=" . (int)$row['request_id'] . "&file=" . rawurlencode($receipt_file) . "' rel='noopener' style='font-weight:900;text-transform:uppercase;'>View</a>"
                                        : "<a href='acknowledgement_receipt.php?id=" . (int)$row['request_id'] . "' style='font-weight:900;text-transform:uppercase;'>Upload</a>";


                                    echo "<tr>
                                        <td data-label='Document/s & Copies'>{$display_document}</td>
                                        <td data-label='Status'><span class='status-pill $status_class'>" . strtoupper($status_text) . "</span></td>
                                        <td data-label='Date & Time'>" . date('M d, Y h:i A', strtotime($row['request_date'])) . "</td>
                                        <td data-label='Release Schedule'>$release</td>
                                        <td data-label='Academic Year & Purpose'>" . htmlspecialchars($row['purpose']) . "</td>
                                        <td data-label='Amount' style='font-weight: bold;'>PHP " . number_format($row['amount'],2) . "</td>
                                        <td data-label='Remarks'><small>" . htmlspecialchars($remarks_text) . "</small></td>
                                        <td data-label='Receipt'>$receipt_action</td>
                                    </tr>";
                                }
                            } else {
                                echo "<tr><td colspan='8' style='text-align:center; padding: 20px;'>" . ($search !== '' ? 'No requests match your search.' : 'No requests found.') . "</td></tr>";
                            }
                            ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($total_requests > 0): ?>
                <nav class="history-pagination" aria-label="Request history pages">
                    <div class="history-page-info">Showing <?php echo $page_start; ?>-<?php echo $page_end; ?> of <?php echo $total_requests; ?></div>
                    <div class="history-page-links">
                        <a class="history-page-link<?php echo $page <= 1 ? ' disabled' : ''; ?>" href="history.php?<?php echo htmlspecialchars(http_build_query(['search' => $search, 'page' => max(1, $page - 1)]), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Previous page"><i class="fas fa-arrow-left"></i> Previous</a>
                        <a class="history-page-link<?php echo $page >= $total_pages ? ' disabled' : ''; ?>" href="history.php?<?php echo htmlspecialchars(http_build_query(['search' => $search, 'page' => min($total_pages, $page + 1)]), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Next page">Next <i class="fas fa-arrow-right"></i></a>
                    </div>
                </nav>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
    const historySearchToggle = document.getElementById('historySearchToggle');
    const historySearchPanel = document.getElementById('historySearchPanel');
    const historySearchInput = historySearchPanel.querySelector('input[name="search"]');
    historySearchToggle.addEventListener('click', function() {
        const isOpen = historySearchPanel.classList.toggle('active');
        this.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        this.setAttribute('aria-label', isOpen ? 'Close search' : 'Open search');
        if (isOpen) historySearchInput.focus();
    });

    const hamburgerCheck = document.getElementById('label-check');
    const sidebar = document.getElementById('sidebar');

    // Reusable function para i-close lahat ng dropdowns
    function closeAllDropdowns() {
        const dropdownContents = document.querySelectorAll('.dropdown-container');
        const dropdownBtns = document.querySelectorAll('.dropdown-btn');
        dropdownContents.forEach(content => { content.style.display = "none"; });
        dropdownBtns.forEach(btn => { btn.classList.remove('active'); });
    }

    hamburgerCheck.addEventListener('change', () => {
        closeAllDropdowns(); // I-close ang dropdowns tuwing pipindutin ang hamburger
        sidebar.classList.toggle('active', hamburgerCheck.checked);
    });

    // Dropdowns open one at a time; all remain closed on initial page load.
    document.querySelectorAll('.dropdown-btn').forEach(function(btn) {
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
    if(closeBtn) {
        closeBtn.addEventListener('click', function(e){
            e.preventDefault();
            closeAllDropdowns();
            sidebar.classList.remove('active');
            hamburgerCheck.checked = false;
        });
    }

    // Siguraduhin na naka-close ang dropdowns pagka-load ng page
    document.addEventListener('DOMContentLoaded', closeAllDropdowns);
</script>
</body>
</html>
