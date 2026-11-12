<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){ 
    header("Location: login.php"); 
    exit(); 
}

// 1. Check for success flags from trash_action.php
$showRestoreSuccess = (isset($_GET['restore']) && $_GET['restore'] == 'success');
$showDeleteSuccess = (isset($_GET['delete_perm']) && $_GET['delete_perm'] == 'success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-fixes">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        /* SIDEBAR ICONS ALIGNMENT */
        .sidebar-links a i { margin-right: 12px; width: 20px; text-align: center; font-size: 1.1rem; }
        .sidebar-links a { white-space: nowrap; }
        .sidebar { transition: all 0.3s ease-in-out; }
        
        .admin-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 20px 30px;
            background: #bcbcbc;
            border: 5px solid #000;
            box-shadow: 6px 6px 0px #000;
            margin: 30px;
        }
        
        .admin-card-header { 
            display: flex; justify-content: space-between; align-items: center; 
            margin-bottom: 25px; background: #fff; padding: 20px; 
            border: 4px solid #000; box-shadow: 8px 8px 0px #000; 
        }
        
        .approve-btn { 
            padding: 12px; font-weight: 900; cursor: pointer; transition: 0.1s; 
            border: 3px solid #000; display: flex; align-items: center; justify-content: center;
            box-shadow: 4px 4px 0px #000;
        }
        .approve-btn:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0px #000; }
        .approve-btn:active { transform: translate(2px, 2px); box-shadow: 1px 1px 0px #000; }

        table { width: 100%; border-collapse: collapse; background: #fff; border: 4px solid #000; }
        th, td { padding: 12px; border: 2px solid #000; text-align: center; font-weight: bold; vertical-align: middle; }
        th { background: #000; color: #fff; text-transform: uppercase; text-align: center !important; }
        .brutal-checkbox { width: 22px; height: 22px; cursor: pointer; accent-color: #000; border: 2px solid #000; }

        /* ===== LOADING & SUCCESS MODALS ===== */
        #loading-overlay { 
            position: fixed; top: 0; left: 0; width: 100%; height: 100%; 
            background: rgba(255, 255, 255, 0.85); display: none; 
            flex-direction: column; justify-content: center; align-items: center; z-index: 40000; 
        }
        #loading-overlay > .loader { animation: none !important; }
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
        
        #success-modal-new {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0, 0, 0, 0.7); display: none; justify-content: center; align-items: center; z-index: 50000;
        }
        .success-card {
            background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0px #000;
            padding: 40px; text-align: center; max-width: 400px; width: 90%;
            animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }
        @keyframes popIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }

        .circle-wrap { width: 90px; height: 90px; margin: 0 auto 20px; position: relative; }
        .circle-check { width: 90px; height: 90px; }
        .circle-check-bg { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 0; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        
        .show-check .circle-check-tick { animation: drawTick 0.4s 0.2s ease forwards; }
        @keyframes drawTick { to { stroke-dashoffset: 0; } }

        .loader-text { margin-top: 25px; font-weight: 900; text-transform: uppercase; background: #000; color: #fff; padding: 8px 20px; box-shadow: 4px 4px 0px #000; }

        /* CONFIRM MODAL */
        .modal-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.5); display: none; align-items: center; justify-content: center; z-index: 9999;
        }
        .custom-modal {
            background: #fff; border: 4px solid #000; box-shadow: 12px 12px 0px #000;
            width: 450px; padding: 40px; text-align: center; animation: popIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }
        .modal-title { font-size: 1.8rem; font-weight: 900; color: #000; margin-bottom: 20px; text-transform: uppercase; }
        .modal-text { font-size: 1.1rem; color: #000; margin-bottom: 30px; font-weight: bold; }
        .modal-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .btn-confirm { background: #ff4d4d; color: #fff; padding: 15px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 5px 5px 0px #000; transition: 0.1s; }
        .btn-cancel { background: #fff; color: #000; padding: 15px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 5px 5px 0px #000; transition: 0.1s; }
        .btn-ok { background: #2ecc71; color: #000; padding: 15px 28px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 5px 5px 0px #000; transition: 0.1s; margin-top: 25px; }
        .btn-confirm:hover, .btn-cancel:hover, .btn-ok:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0px #000; }
        .btn-confirm:active, .btn-cancel:active, .btn-ok:active { transform: translate(2px, 2px); box-shadow: 1px 1px 0px #000; }
        #modalIconContainer { margin-bottom: 15px; display: block; color: #8f1019; }
        #modalIconContainer .modal-warning-icon { width: 64px; height: 64px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
    </style>
</head>
<body class="admin-body-layout">

    <div id="loading-overlay">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text">Processing Request...</div>
    </div>

    <div id="success-modal-new">
        <div class="success-card">
            <div class="circle-wrap" id="circleWrap">
                <svg class="circle-check" viewBox="0 0 100 100">
                    <circle class="circle-check-bg" cx="50" cy="50" r="45"/>
                    <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
                </svg>
            </div>
            <h2 style="background: #000; color: #fff; padding: 5px 15px; display: inline-block; box-shadow: 4px 4px 0px #2ecc71; font-weight: 900;">Successful</h2>
            <p id="successMessage" style="font-weight: bold; margin-top: 15px; text-transform: uppercase;"></p>
        </div>
    </div>

    <div class="sidebar" id="sidebar">
        <a href="javascript:void(0)" class="close-sidebar" id="closeSidebarBtn">&times;</a>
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
            <li><a href="trash.php" class="active"><i class="fas fa-trash-can"></i> Trash Bin</a></li>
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
            <h2 class="welcome-text">TRASH BIN</h2>
        </header>

        <div style="padding: 0 30px;">
            <form id="trashBinForm" action="trash_action.php" method="POST">
                <input type="hidden" name="action" id="bulkAction" value="">
                <input type="hidden" name="from" value="trash.php">

                <div class="admin-card-header">
                    <div>
                        <h2 style="margin:0; font-weight: 900; text-transform: uppercase;">Deleted Requests</h2>
                        <p style="margin:5px 0 0; font-size: 0.85rem; font-weight: bold;">Restore or remove items permanently.</p>
                    </div>
                    <div style="display: flex; gap: 15px;">
                        <button type="button" onclick="showConfirmation('restore_multiple')" class="icon-btn btn-restore" title="Restore Selected" aria-label="Restore selected">
                            <i class="fas fa-undo"></i>
                        </button>
                        <button type="button" onclick="showConfirmation('delete_permanent_multiple')" class="icon-btn btn-delete" title="Delete Permanently" aria-label="Delete permanently">
                            <i class="fas fa-trash-alt"></i>
                        </button>
                    </div>
                </div>

                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th style="width: 50px;"><input type="checkbox" id="selectAll" class="brutal-checkbox"></th>
                                <th>Student Name</th>
                                <th>Document</th>
                                <th>Date Trashed</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $res = $conn->query("SELECT r.*, u.name FROM requests r JOIN users u ON r.user_id = u.user_id WHERE r.deleted_at IS NOT NULL ORDER BY r.deleted_at DESC");
                            if($res && $res->num_rows > 0){
                                while($row = $res->fetch_assoc()){ ?>
                                    <tr>
                                        <td><input type="checkbox" name="request_ids[]" value="<?php echo $row['request_id']; ?>" class="row-checkbox brutal-checkbox"></td>
                                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                                        <td><?php echo htmlspecialchars($row['document']); ?></td>
                                        <td><?php echo date("M d, Y | h:i A", strtotime($row['deleted_at'])); ?></td>
                                    </tr>
                            <?php } } else { echo "<tr><td colspan='4' style='text-align:center; padding:50px;'>TRASH BIN IS EMPTY.</td></tr>"; } ?>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
    </div>

    <div class="modal-overlay" id="confirmModal">
        <div class="custom-modal">
            <div id="modalIconContainer"></div>
            <h2 class="modal-title" id="modalTitle">WAIT!</h2>
            <p class="modal-text" id="modalText"></p>
            <div class="modal-btns">
                <button type="button" class="btn-confirm" id="confirmBtn">YES</button>
                <button type="button" class="btn-cancel" onclick="closeModal()">NO</button>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="alertModal">
        <div class="custom-modal">
            <div style="color: #f1c40f; font-size: 4rem; margin-bottom: 15px;"><i class="fas fa-exclamation-circle"></i></div>
            <h2 class="modal-title">NOTICE</h2>
            <p class="modal-text">Please select items first.</p>
            <button type="button" class="btn-ok" onclick="closeAlert()">OK</button>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.0.js"></script>
    <script>
        let currentAction = "";
        const trashIcon = `<svg class="modal-warning-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3.1l-8-14a2 2 0 0 0-3.4 0z"/><path d="M12 9v4m0 4h.01"/></svg>`;
        const restoreIcon = `<svg class="modal-warning-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7v5h5"/><path d="M4.5 11a8 8 0 1 1 1.8 6"/><path d="M12 7v5l3 2"/></svg>`;

        $(document).ready(function() {
            // Sidebar Burger Toggle
            $('#label-check').on('change', function() {
                $('#sidebar').toggleClass('active', this.checked);
            });

            $('#closeSidebarBtn').on('click', function(e) {
                e.preventDefault();
                $('#sidebar').removeClass('active');
                $('#label-check').prop('checked', false);
            });

            // Select All Logic
            $('#selectAll').on('change', function() {
                $('.row-checkbox').prop('checked', this.checked);
            });
        });

        function showConfirmation(actionType) {
            const checkedCount = $('.row-checkbox:checked').length;
            if (checkedCount > 0) {
                currentAction = actionType;
                if(actionType === 'delete_permanent_multiple') {
                    $('#modalIconContainer').html(trashIcon);
                    $('#modalIconContainer').css('color', '#b4232c');
                    $('#modalTitle').text("DELETE PERMANENTLY?");
                    $('#modalText').text(`Are you sure you want to permanently delete ${checkedCount} item(s)?`);
                    $('#confirmBtn').css('background', '#ff4d4d');
                } else {
                    $('#modalIconContainer').html(restoreIcon);
                    $('#modalIconContainer').css('color', '#27864a');
                    $('#modalTitle').text("RESTORE ITEMS?");
                    $('#modalText').text(`Restore ${checkedCount} selected item(s)?`);
                    $('#confirmBtn').css('background', '#2ecc71');
                }
                $('#confirmModal').css('display', 'flex');
            } else {
                $('#alertModal').css('display', 'flex');
            }
        }

        function resetSelection() {
            $('#selectAll').prop('checked', false);
            $('.row-checkbox').prop('checked', false);
            currentAction = "";
        }

        function closeModal() {
            $('#confirmModal').hide();
            resetSelection();
        }
        function closeAlert() { $('#alertModal').hide(); }

        $('#confirmBtn').on('click', function() {
            $('#confirmModal').hide();
            $('#loading-overlay').css('display', 'flex');
            $('#bulkAction').val(currentAction);
            $('#trashBinForm').submit();
        });

        // SUCCESS MODAL LOGIC (Circular Tick)
        <?php if($showRestoreSuccess || $showDeleteSuccess): ?>
        (function() {
            const modal = document.getElementById('success-modal-new');
            const circle = document.getElementById('circleWrap');
            const msg = document.getElementById('successMessage');
            msg.innerText = "<?php echo ($showRestoreSuccess) ? 'Restored Successfully.' : 'Deleted Successfully.'; ?>";
            modal.style.display = 'flex';
            setTimeout(() => { circle.classList.add('show-check'); }, 150);
            setTimeout(() => { modal.style.display = 'none'; }, 2500);
            // Tanggalin ang result flags para hindi maulit ang modal sa refresh.
            if (window.history && window.history.replaceState) {
                const cleanUrl = new URL(window.location.href);
                cleanUrl.searchParams.delete('restore');
                cleanUrl.searchParams.delete('delete_perm');
                window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
            }
        })();
        <?php endif; ?>
    </script>
</body>
</html>
