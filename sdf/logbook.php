<?php
    session_start();
    include "config/db.php";
    require_once __DIR__ . '/config/elogbook.php';
    sdf_ensure_elogbook_schema($conn);
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
        header("Location: login.php");
        exit();
    }

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>SDF</title>
        <link rel="stylesheet" href="assets/style.css?v=20261029-reverted-ui">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
        <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
        <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
        <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.dataTables.min.css">
        
        <style>
            .sidebar { transition: all 0.3s ease-in-out; }

            .sidebar-links a i {
                margin-right: 12px;
                width: 20px;
                text-align: center;
                font-size: 1.1rem;
            }
            .sidebar-links a { white-space: nowrap; }
            .logbook-signature-link {
                display: inline-block;
                color: #06c;
                font-weight: 700;
                text-decoration: underline;
            }
            .logbook-signature-img {
                display: block;
                width: auto;
                max-width: 150px;
                max-height: 40px;
                margin: 0 auto;
                object-fit: contain;
            }
            .logbook-official-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 18px;
                margin: 0 20px 12px;
                padding: 10px 4px;
                border-top: 5px solid #8f1019;
                border-bottom: 2px solid #8f1019;
                font-family: Arial, sans-serif;
                text-align: left;
            }
            .logbook-official-brand { display:flex; align-items:center; gap:12px; }
            .logbook-official-brand img { width:62px; height:62px; object-fit:contain; }
            .logbook-official-title { border-left:1px solid #b7a5a5; padding-left:18px; text-align:right; }
            #logbookTable thead th {
                color:#fff !important;
                background:#8f1019 !important;
                border-color:#8f1019 !important;
                -webkit-print-color-adjust:exact;
                print-color-adjust:exact;
            }

            .admin-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding: 20px 30px;
            }

            @media (max-width: 760px) {
                .admin-header { align-items: flex-start; flex-wrap: wrap; gap: 10px; }
                .admin-header .welcome-text { font-size: 1rem; }
                .logbook-official-header { align-items:flex-start; flex-direction:column; margin-right:10px; margin-left:10px; }
                .logbook-official-title { border-left:0; border-top:1px solid #b7a5a5; padding:8px 0 0; text-align:left; }
            }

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

            .menu-item { opacity: 0; pointer-events: none; color: #000; font-size: 1rem; font-weight: 800; }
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
            .menu-excel { background: #70cc72; }
            .menu-word { background: #62c2e4; }
            .menu-pdf { background: #fe4365; }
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

            .menu-open:checked ~ .menu-item { opacity: 1; pointer-events: auto; }
            .floating-menu-wrapper, .floating-menu { overflow: visible; }
            .menu-open:checked ~ .menu-item:nth-child(3), .floating-menu:hover .menu-item:nth-child(3), .floating-menu:focus-within .menu-item:nth-child(3) { transform: translateY(-72px); }
            .menu-open:checked ~ .menu-item:nth-child(4), .floating-menu:hover .menu-item:nth-child(4), .floating-menu:focus-within .menu-item:nth-child(4) { transform: translateY(-144px); }
            .menu-open:checked ~ .menu-item:nth-child(5), .floating-menu:hover .menu-item:nth-child(5), .floating-menu:focus-within .menu-item:nth-child(5) { transform: translateY(-216px); }
            .menu-open:checked ~ .menu-item:nth-child(6), .floating-menu:hover .menu-item:nth-child(6), .floating-menu:focus-within .menu-item:nth-child(6) { transform: translateY(-288px); }
            html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(3) { transform: translateY(-76px); }
            html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(4) { transform: translateY(-152px); }
            html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(5) { transform: translateY(-228px); }
            html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(6) { transform: translateY(-304px); }
            .floating-menu:hover .menu-item, .floating-menu:focus-within .menu-item { opacity: 1; pointer-events: auto; }
            .menu-item::after {
                content: attr(title); position: absolute; right: calc(100% + 10px); top: 50%;
                transform: translate(6px, -50%); padding: 8px 11px; border: 1px solid #e6d8d4;
                border-radius: 6px; background: #fff; color: #650912; font-size: .76rem;
                font-weight: 800; line-height: 1.2; white-space: nowrap; opacity: 0;
                pointer-events: none; transition: opacity .15s ease, transform .15s ease;
            }
            .menu-item:hover::after, .menu-item:focus-visible::after { opacity: 1; transform: translate(0, -50%); }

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

            table th, table td {
        text-align: center;
    }

    table thead th {
        text-align: center !important;
        vertical-align: middle !important;
    }
            .custom-pagination {
                display: flex;
                justify-content: flex-end;
                gap: 20px;
                margin: 30px 0 10px;
            }

            .btn-pagi {
                padding: 12px 25px;
                font-weight: 900;
                text-transform: uppercase;
                cursor: pointer;
                border: 3px solid #000;
                box-shadow: 5px 5px 0 #000;
                background: #fff;
                transition: 0.1s;
                display: inline-flex;
                align-items: center;
                gap: 10px;
            }

            .btn-pagi:hover:not(:disabled) { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; background: #ffd43b; }
            .btn-pagi:active:not(:disabled) { transform: translate(2px, 2px); box-shadow: 2px 2px 0 #000; }
            .btn-pagi:disabled { opacity: 0.5; cursor: not-allowed; box-shadow: none; transform: none; }

            .dataTables_paginate { display: none !important; }
            .dataTables_info, #tableInfo { display: none !important; }
            .dt-buttons { display: none; }

            body.elogbook-editor-open { overflow:hidden; }

            @media print {
                .sidebar, .floating-menu-wrapper, .admin-header, .custom-pagination, .burger, .role-switch {
                    display: none !important;
                }

                body, .admin-main-content, .table-wrapper, table {
                    visibility: visible !important;
                    display: block !important;
                    width: 100% !important;
                    margin: 0 !important;
                    padding: 0 !important;
                }

                table {
                    border-collapse: collapse !important;
                }

                table th, table td {
                    border: 1px solid #000 !important;
                    text-align: center !important;
                    vertical-align: middle !important;
                    padding: 10px !important;
                }

                table th {
                    background-color: #000 !important;
                    color: #fff !important;
                    -webkit-print-color-adjust: exact;
                    print-color-adjust: exact;
                }

                @page {
                    size: landscape;
                    margin: 0.5cm;
                }
            }
        </style>
    </head>
    <body class="admin-body-layout">
        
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

                <a href="javascript:void(0)" class="menu-item menu-excel" id="btnDownloadExcel" title="Download Excel">
                    <span class="menu-item-content">
                        <i class="fas fa-file-excel"></i>
                        <span>Excel</span>
                    </span>
                </a>
                <a href="javascript:void(0)" class="menu-item menu-word" id="btnDownloadWord" title="Download Word">
                    <span class="menu-item-content">
                        <i class="fas fa-file-word"></i>
                        <span>Word</span>
                    </span>
                </a>
                <a href="javascript:void(0)" class="menu-item menu-pdf" id="btnDownloadPdf" title="Download PDF">
                    <span class="menu-item-content">
                        <i class="fas fa-file-pdf"></i>
                        <span>PDF</span>
                    </span>
                </a>
                <a href="javascript:void(0)" class="menu-item menu-print" id="btnPrint" title="Print Logbook">
                    <span class="menu-item-content">
                        <i class="fas fa-print"></i>
                        <span>Print</span>
                    </span>
                </a>
            </nav>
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
                <li><a href="logbook.php" class="active"><i class="fas fa-book"></i> E-Logbook</a></li>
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
                <h2 class="welcome-text">E-LOGBOOK</h2>
            </header>
            <div class="table-wrapper logbook-table-wrapper" style="padding: 20px 0;">
                <div class="logbook-official-header">
                    <div class="logbook-official-brand">
                        <img src="assets/csu_logo.php" alt="CSU Logo">
                        <div><div style="font-size:17px;font-weight:bold">CAGAYAN STATE UNIVERSITY</div><div style="font-size:13px;font-weight:bold">GONZAGA CAMPUS</div><div style="font-size:12px;font-style:italic">Flourishing, Gonzaga, Cagayan</div></div>
                    </div>
                    <div class="logbook-official-title">
                        <div style="font-size:15px;font-weight:bold;color:#650912">E-LOGBOOK</div>
                        <div style="font-size:12px;margin-top:5px;letter-spacing:1px">VERIFIED DOCUMENT RELEASES</div>
                        <div style="font-size:11px;margin-top:4px;color:#555">OFFICIAL RECORD</div>
                    </div>
                </div>
                <table id="logbookTable" class="display">
                    <thead>
                        <tr>
                            <th>NO.</th><th>TRACKING NO.</th><th>STUDENT ID</th><th>NAME</th><th>DOCUMENT</th>
                            <th>VERIFICATION</th><th>RELEASED DATE/TIME</th><th>SIGNATURE</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $sql = "SELECT r.request_id, r.status, r.document, r.ready_at, r.released_at, r.request_date,
                                       u.name, u.student_id, l.log_id, l.recipient_name, l.recipient_type, l.verification_method,
                                       l.signature_path, l.signature_source, l.acknowledged_at, l.acknowledgement_text, l.reference_number, l.audit_log,
                                       staff.name AS staff_name
                                FROM requests r
                                JOIN users u ON u.user_id = r.user_id
                                LEFT JOIN logbook l ON l.log_id = (SELECT MAX(l2.log_id) FROM logbook l2 WHERE l2.request_id = r.request_id AND l2.acknowledged_at IS NOT NULL)
                                LEFT JOIN users staff ON staff.user_id = l.staff_user_id
                                WHERE r.status IN ('Ready for Release','Released') AND r.deleted_at IS NULL
                                ORDER BY COALESCE(l.acknowledged_at, r.released_at, r.ready_at, r.request_date) DESC";
                        $res = $conn->query($sql);
                        $no = 1;
                        while($row = $res->fetch_assoc()){
                            $reference = $row['reference_number'] ?: ('SDF-' . date('Y') . '-' . str_pad((string)$row['request_id'], 6, '0', STR_PAD_LEFT));
                            $verificationDetails = [];
                            $auditEvents = json_decode((string)($row['audit_log'] ?? ''), true);
                            if (is_array($auditEvents)) {
                                foreach (array_reverse($auditEvents) as $auditEvent) {
                                    if (($auditEvent['action'] ?? '') !== 'release_acknowledged') continue;
                                    $details = json_decode((string)($auditEvent['details'] ?? ''), true);
                                    if (is_array($details)) { $verificationDetails = $details; break; }
                                }
                            }
                            $verificationMethod = trim((string)($verificationDetails['verification_method'] ?? $row['verification_method'] ?? ''));
                            $verificationLines = [];
                            $verifiedBy = '<small>Verified by: ' . htmlspecialchars((string)($row['staff_name'] ?: 'Not recorded'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</small>';
                            if ($verificationMethod !== '') {
                                $verificationLines[] = '<strong>' . htmlspecialchars($verificationMethod, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' | I verified the recipient\'s identity using a valid Student ID or government-issued ID.</strong><br>' . $verifiedBy;
                            }
                            $verificationDisplay = $verificationLines
                                ? implode('<br>', $verificationLines)
                                : $verifiedBy;
                            $acknowledged = !empty($row['acknowledged_at']);
                            $dateSource = $row['acknowledged_at'] ?: (($row['status'] === 'Released') ? ($row['released_at'] ?? null) : null);
                            $dateDisplay = $dateSource
                                ? date('M d, Y h:i A', strtotime($dateSource)) . ($acknowledged ? '' : ' (no digital acknowledgement)')
                                : ($row['status'] === 'Released' ? 'Release date not recorded' : 'Awaiting release');
                            $signatureDisplay = ($acknowledged && !empty($row['signature_path']))
                                ? '<img class="logbook-signature-img" src="signature_view.php?type=release&amp;log_id=' . (int)$row['log_id'] . '" alt="Release signature">'
                                : 'Not recorded';
                            echo '<tr><td>' . $no++ . '</td><td>' . htmlspecialchars($reference) . '</td><td>' . htmlspecialchars((string)$row['student_id']) . '</td><td>' . htmlspecialchars(sdf_format_student_name($row['name'])) . '</td><td>' . htmlspecialchars((string)$row['document']) . '</td><td>' . $verificationDisplay . '</td><td>' . htmlspecialchars($dateDisplay) . '</td><td>' . $signatureDisplay . '</td></tr>';
                        } ?>
                    </tbody>
                </table>

                <div class="custom-pagination">
                    <button type="button" id="prevBtn" class="btn-pagi"><i class="fas fa-arrow-left"></i> Previous</button>
                    <button type="button" id="nextBtn" class="btn-pagi">Next <i class="fas fa-arrow-right"></i></button>
                </div>
            </div>
        </div>

        <script src="https://code.jquery.com/jquery-3.7.0.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>
        <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
        <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

        <script>
            $(document).ready(function() {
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

                var table;
                async function imageAsDataUrl(source, maxWidth = 0, maxHeight = 0) {
                    const response = await fetch(new URL(source, window.location.href).href, { credentials: 'same-origin' });
                    if (!response.ok) throw new Error('Could not load export image.');
                    const blob = await response.blob();
                    const dataUrl = await new Promise(function(resolve, reject) {
                        const reader = new FileReader();
                        reader.onload = function() { resolve(reader.result); };
                        reader.onerror = reject;
                        reader.readAsDataURL(blob);
                    });
                    if (!maxWidth || !maxHeight) return dataUrl;
                    const sourceImage = new Image();
                    sourceImage.src = dataUrl;
                    await sourceImage.decode();
                    const scale = Math.min(1, maxWidth / sourceImage.naturalWidth, maxHeight / sourceImage.naturalHeight);
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.max(1, Math.round(sourceImage.naturalWidth * scale));
                    canvas.height = Math.max(1, Math.round(sourceImage.naturalHeight * scale));
                    canvas.getContext('2d').drawImage(sourceImage, 0, 0, canvas.width, canvas.height);
                    return canvas.toDataURL('image/png');
                }
                async function exportedLogbookHtml(title, wordMode) {
                    var clonedTable = $('#logbookTable').clone();
                    var body = clonedTable.find('tbody').empty();
                    table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().forEach(function (row) {
                        var clonedRow = row.cloneNode(true);
                        body.append(clonedRow);
                    });
                    const logo = clonedTable[0].ownerDocument.createElement('img');
                    logo.src = new URL('assets/csu_logo.php', window.location.href).href;
                    try { logo.src = await imageAsDataUrl(logo.src, 62, 62); } catch (error) { /* Keep the app URL as a fallback. */ }
                    const exportedImages = clonedTable.find('img').toArray();
                    for (const image of exportedImages) {
                        try { image.src = await imageAsDataUrl(image.getAttribute('src'), 150, 40); }
                        catch (error) { image.src = new URL(image.getAttribute('src'), window.location.href).href; }
                        image.setAttribute('width', '150');
                        image.setAttribute('height', '40');
                        image.style.width = '150px';
                        image.style.height = '40px';
                        image.style.objectFit = 'contain';
                    }
                    clonedTable.attr('width', '100%').css({ width: '100%', tableLayout: 'fixed', borderCollapse: 'collapse' });
                    clonedTable.prepend('<colgroup><col style="width:4%"><col style="width:13%"><col style="width:9%"><col style="width:18%"><col style="width:14%"><col style="width:18%"><col style="width:14%"><col style="width:10%"></colgroup>');
                    clonedTable.find('thead th').attr('style', 'border:1px solid #000;padding:5px 3px;background-color:#8f1019;color:#fff;font:bold 8pt Arial,sans-serif;text-align:center;white-space:normal');
                    clonedTable.find('tbody td').attr('style', 'border:1px solid #000;padding:4px 3px;text-align:center;vertical-align:middle;font:8pt Arial,sans-serif;word-wrap:break-word');
                    const header = '<table style="width:100%;table-layout:fixed;border-collapse:collapse;border-top:4px solid #8f1019;border-bottom:2px solid #8f1019;margin-bottom:8px;font-family:Arial,sans-serif"><colgroup><col style="width:12%"><col style="width:53%"><col style="width:35%"></colgroup><tr><td style="width:12%;padding:5px 4px;text-align:center;vertical-align:middle"><img src="' + logo.src + '" alt="CSU seal" width="62" height="62" style="width:62px;height:62px"></td><td style="width:53%;padding:5px 4px;text-align:left;vertical-align:middle"><strong style="font-size:15px">CAGAYAN STATE UNIVERSITY</strong><br><strong style="font-size:11px">GONZAGA CAMPUS</strong><br><em style="font-size:10px">Flourishing, Gonzaga, Cagayan</em></td><td style="width:35%;padding:5px 8px;text-align:right;vertical-align:middle;border-left:1px solid #b7a5a5"><strong style="font-size:13px;color:#650912">E-LOGBOOK</strong><br><span style="font-size:10px;letter-spacing:.5px">VERIFIED DOCUMENT RELEASES</span><br><span style="font-size:9px;color:#555">OFFICIAL RECORD</span></td></tr></table>';
                    const wordPage = wordMode ? '@page Section1{size:11in 8.5in;mso-page-orientation:landscape;margin:.35in}div.Section1{page:Section1}' : '';
                    const wrapperStart = wordMode ? '<div class="Section1">' : '';
                    const wrapperEnd = wordMode ? '</div>' : '';
                    return '<!DOCTYPE html><html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><meta name="ProgId" content="Word.Document"><meta name="Generator" content="Microsoft Office"><style>' + wordPage + 'body{font-family:Arial,sans-serif;font-size:8pt}table{border-collapse:collapse;width:100%;table-layout:fixed}tr{page-break-inside:avoid}img{object-fit:contain}</style></head><body>' + wrapperStart + header + '<h2 style="text-align:center;font:bold 12pt Arial,sans-serif;margin:5px 0 8px">' + title + '</h2>' + clonedTable.prop('outerHTML') + wrapperEnd + '</body></html>';
                }
                async function downloadLogbookHtml(fileName, mimeType, title) {
                    var html = await exportedLogbookHtml(title, mimeType === 'application/msword');
                    var blob = new Blob(['\ufeff', html], { type: mimeType + ';charset=utf-8' });
                    var url = URL.createObjectURL(blob);
                    var link = document.createElement('a');
                    link.href = url;
                    link.download = fileName;
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                    window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
                }
                async function exportLogbookToExcel() {
                    const xmlEscape = function(value) {
                        return String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&apos;');
                    };
                    const columnName = function(number) {
                        let name = '';
                        while (number > 0) {
                            const remainder = (number - 1) % 26;
                            name = String.fromCharCode(65 + remainder) + name;
                            number = Math.floor((number - 1) / 26);
                        }
                        return name;
                    };
                    const cellXml = function(ref, value, style) {
                        return '<c r="' + ref + '" t="inlineStr" s="' + style + '"><is><t xml:space="preserve">' + xmlEscape(value) + '</t></is></c>';
                    };
                    const rows = table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();
                    const sheetRows = [];
                    sheetRows.push('<row r="1" ht="26" customHeight="1">' + cellXml('B1', 'CAGAYAN STATE UNIVERSITY', 6) + cellXml('F1', 'E-LOGBOOK', 9) + '</row>');
                    sheetRows.push('<row r="2" ht="22" customHeight="1">' + cellXml('B2', 'GONZAGA CAMPUS', 7) + cellXml('F2', 'VERIFIED DOCUMENT RELEASES', 10) + '</row>');
                    sheetRows.push('<row r="3" ht="22" customHeight="1">' + cellXml('B3', 'Flourishing, Gonzaga, Cagayan', 8) + cellXml('F3', 'OFFICIAL RECORD', 11) + '</row>');
                    sheetRows.push('<row r="5" ht="28" customHeight="1">' + cellXml('A5', 'Electronic Release Logbook', 1) + '</row>');
                    const headings = ['NO.', 'TRACKING NO.', 'STUDENT ID', 'NAME', 'DOCUMENT', 'VERIFICATION', 'RELEASED DATE/TIME', 'SIGNATURE'];
                    sheetRows.push('<row r="7" ht="32" customHeight="1">' + headings.map((heading, index) => cellXml(columnName(index + 1) + '7', heading, 4)).join('') + '</row>');
                    const signatureImages = [];
                    for (let index = 0; index < rows.length; index++) {
                        const sourceRow = rows[index];
                        const cells = Array.from(sourceRow.cells);
                        const signature = cells[7] && cells[7].querySelector('.logbook-signature-img');
                        let signatureValue = 'Not recorded';
                        if (signature) {
                            try {
                                const dataUrl = await imageAsDataUrl(signature.getAttribute('src'), 300, 80);
                                signatureImages.push({ dataUrl: dataUrl, row: 7 + index, col: 7, name: 'Student signature ' + (index + 1) });
                                signatureValue = '';
                            } catch (error) { signatureValue = 'Signature unavailable'; }
                        }
                        const rowNumber = 8 + index;
                        const values = [String(index + 1), cells[1].innerText.trim(), cells[2].innerText.trim(), cells[3].innerText.trim(), cells[4].innerText.trim(), cells[5].innerText.trim(), cells[6].innerText.trim(), signatureValue];
                        sheetRows.push('<row r="' + rowNumber + '" ht="42" customHeight="1">' + values.map((value, cellIndex) => cellXml(columnName(cellIndex + 1) + rowNumber, value, 5)).join('') + '</row>');
                    }
                    const logoData = await imageAsDataUrl('assets/csu_logo.php', 120, 120).catch(function() { return null; });
                    if (logoData) signatureImages.unshift({ dataUrl: logoData, row: 0, col: 0, name: 'Cagayan State University seal', isLogo: true });
                    const zip = new JSZip();
                    const drawingContentType = signatureImages.length ? '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>' : '';
                    const contentTypeOverrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' + drawingContentType;
                    zip.file('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>' + contentTypeOverrides + '</Types>');
                    zip.folder('_rels').file('.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
                    zip.folder('xl').file('workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="E-Logbook" sheetId="1" r:id="rId1"/></sheets></workbook>');
                    zip.folder('xl').folder('_rels').file('workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
                    zip.folder('xl').file('styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="5"><font><sz val="10"/><name val="Arial"/></font><font><b/><sz val="16"/><name val="Arial"/></font><font><b/><color rgb="FF650912"/><sz val="12"/><name val="Arial"/></font><font><i/><sz val="10"/><name val="Arial"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="10"/><name val="Arial"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF8F1019"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFB7A5A5"/></left><right style="thin"><color rgb="FFB7A5A5"/></right><top style="thin"><color rgb="FFB7A5A5"/></top><bottom style="thin"><color rgb="FFB7A5A5"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="12"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf><xf numFmtId="0" fontId="4" fillId="2" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="12"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="12"/></xf><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="12"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
                    const columns = [10, 26, 19, 34, 28, 40, 29, 25].map((width, index) => '<col min="' + (index + 1) + '" max="' + (index + 1) + '" width="' + width + '" customWidth="1"/>').join('');
                    let sheetXml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetViews><sheetView showGridLines="0" workbookViewId="0"/></sheetViews><sheetFormatPr defaultRowHeight="20"/><cols>' + columns + '</cols><sheetData>' + sheetRows.join('') + '</sheetData><mergeCells count="7"><mergeCell ref="B1:E1"/><mergeCell ref="F1:H1"/><mergeCell ref="B2:E2"/><mergeCell ref="F2:H2"/><mergeCell ref="B3:E3"/><mergeCell ref="F3:H3"/><mergeCell ref="A5:H5"/></mergeCells><pageMargins left="0.25" right="0.25" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
                    if (signatureImages.length) sheetXml += '<drawing r:id="rId1"/>';
                    sheetXml += '</worksheet>';
                    zip.folder('xl').folder('worksheets').file('sheet1.xml', sheetXml);
                    if (signatureImages.length) {
                        zip.folder('xl').folder('worksheets').folder('_rels').file('sheet1.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/></Relationships>');
                        const drawingRelationships = [];
                        const anchors = [];
                        signatureImages.forEach(function(image, index) {
                            const imageId = 'rId' + (index + 1);
                            const fileName = 'image' + (index + 1) + '.png';
                            const imageBytes = Uint8Array.from(atob(image.dataUrl.split(',')[1]), function(character) { return character.charCodeAt(0); });
                            zip.folder('xl').folder('media').file(fileName, imageBytes);
                            drawingRelationships.push('<Relationship Id="' + imageId + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/' + fileName + '"/>');
                            const picture = '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="' + (index + 1) + '" name="' + xmlEscape(image.name) + '"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr><xdr:blipFill><a:blip r:embed="' + imageId + '"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' + (image.isLogo ? 700000 : 1200000) + '" cy="' + (image.isLogo ? 700000 : 320000) + '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic>';
                            if (image.isLogo) {
                                anchors.push('<xdr:oneCellAnchor><xdr:from><xdr:col>0</xdr:col><xdr:colOff>260000</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>25000</xdr:rowOff></xdr:from><xdr:ext cx="700000" cy="700000"/>' + picture + '<xdr:clientData/></xdr:oneCellAnchor>');
                            } else {
                                const fromCol = image.col;
                                const fromRow = image.row;
                                anchors.push('<xdr:twoCellAnchor editAs="oneCell"><xdr:from><xdr:col>' + fromCol + '</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>' + fromRow + '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>8</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>' + (fromRow + 1) + '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>' + picture + '<xdr:clientData/></xdr:twoCellAnchor>');
                            }
                        });
                        zip.folder('xl').folder('drawings').file('drawing1.xml', '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' + anchors.join('') + '</xdr:wsDr>');
                        zip.folder('xl').folder('drawings').folder('_rels').file('drawing1.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' + drawingRelationships.join('') + '</Relationships>');
                    }
                    const blob = await zip.generateAsync({ type: 'blob', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
                    const url = URL.createObjectURL(blob);
                    const link = document.createElement('a');
                    link.href = url;
                    link.download = 'Electronic-Release-Logbook.xlsx';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                    window.setTimeout(function() { URL.revokeObjectURL(url); }, 1000);
                }
                async function exportLogbookToPdf() {
                    const rows = table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();
                    let logoData = null;
                    try { logoData = await imageAsDataUrl('assets/csu_logo.php'); } catch (error) { /* Text header remains available if the seal cannot load. */ }
                    const body = [[
                        { text: 'NO.', style: 'tableHeader' }, { text: 'TRACKING NO.', style: 'tableHeader' },
                        { text: 'STUDENT ID', style: 'tableHeader' }, { text: 'NAME', style: 'tableHeader' },
                        { text: 'DOCUMENT', style: 'tableHeader' }, { text: 'VERIFICATION', style: 'tableHeader' },
                        { text: 'RELEASED DATE/TIME', style: 'tableHeader' }, { text: 'SIGNATURE', style: 'tableHeader' }
                    ]];
                    for (let index = 0; index < rows.length; index++) {
                        const row = rows[index];
                        const cells = Array.from(row.cells);
                        const signature = cells[7] && cells[7].querySelector('.logbook-signature-img');
                        let signatureCell = 'Not recorded';
                        if (signature) {
                            try { signatureCell = { image: await imageAsDataUrl(signature.getAttribute('src')), fit: [90, 34], alignment: 'center' }; }
                            catch (error) { signatureCell = 'Signature unavailable'; }
                        }
                        body.push([
                            String(index + 1), cells[1].innerText.trim(), cells[2].innerText.trim(),
                            cells[3].innerText.trim(), cells[4].innerText.trim(), cells[5].innerText.trim(),
                            cells[6].innerText.trim(), signatureCell
                        ]);
                    }
                    const brandLeft = [];
                    if (logoData) brandLeft.push({ image: logoData, width: 55, height: 55, margin: [0, 0, 10, 0] });
                    brandLeft.push({ stack: [
                        { text: 'CAGAYAN STATE UNIVERSITY', bold: true, fontSize: 15 },
                        { text: 'GONZAGA CAMPUS', bold: true, fontSize: 11 },
                        { text: 'Flourishing, Gonzaga, Cagayan', italics: true, fontSize: 10 }
                    ], alignment: 'left' });
                    pdfMake.createPdf({
                        pageSize: 'LEGAL', pageOrientation: 'landscape', pageMargins: [24, 24, 24, 28],
                        content: [
                            { columns: [
                                { columns: brandLeft, width: '*' },
                                { stack: [
                                    { text: 'E-LOGBOOK', bold: true, color: '#650912', fontSize: 14 },
                                    { text: 'VERIFIED DOCUMENT RELEASES', fontSize: 10, margin: [0, 4, 0, 0] },
                                    { text: 'OFFICIAL RECORD', fontSize: 9, color: '#555', margin: [0, 3, 0, 0] }
                                ], alignment: 'right', width: 220 }
                            ], columnGap: 12, margin: [0, 0, 0, 12] },
                            { canvas: [{ type: 'line', x1: 0, y1: 0, x2: 960, y2: 0, lineWidth: 2, lineColor: '#8f1019' }], margin: [0, 0, 0, 10] },
                            { text: 'VERIFIED DOCUMENT RELEASES', style: 'title', margin: [0, 0, 0, 10] },
                            { table: { headerRows: 1, widths: [28, 82, 62, '*', '*', '*', 92, 72], body: body }, layout: 'lightHorizontalLines' }
                        ],
                        styles: {
                            title: { fontSize: 14, bold: true, color: '#650912', alignment: 'center' },
                            tableHeader: { bold: true, color: '#ffffff', fillColor: '#8f1019', fontSize: 8, alignment: 'center' }
                        },
                        defaultStyle: { fontSize: 7, alignment: 'center' }
                    }).download('Electronic-Release-Logbook.pdf');
                }
                table = $('#logbookTable').DataTable({
                    "searching": false,
                    "dom": 'Bfrti',
                    "buttons": [
                        { extend: 'pdfHtml5', orientation: 'landscape', pageSize: 'LEGAL', title: 'Electronic Release Logbook', exportOptions: { columns: ':visible' } },
                        {
                            extend: 'print',
                            title: 'ELECTRONIC RELEASE LOGBOOK',
                            exportOptions: { columns: ':visible' },
                            messageTop: '<div style="display:flex;align-items:center;justify-content:space-between;gap:18px;border-top:5px solid #8f1020;border-bottom:2px solid #8f1020;padding:10px 4px;margin:0 auto 12px;font-family:Arial,sans-serif;text-align:left"><div style="display:flex;align-items:center;gap:12px"><img src="' + new URL("assets/csu_logo.php", window.location.href).href + '" alt="CSU Logo" style="width:62px;height:62px;object-fit:contain"><div><div style="font-size:17px;font-weight:bold">CAGAYAN STATE UNIVERSITY</div><div style="font-size:13px;font-weight:bold">GONZAGA CAMPUS</div><div style="font-size:12px;font-style:italic">Flourishing, Gonzaga, Cagayan</div></div></div><div style="text-align:right;border-left:1px solid #b7a5a5;padding-left:18px"><div style="font-size:15px;font-weight:bold;color:#650912"> E-LOGBOOK</div><div style="font-size:12px;margin-top:5px;letter-spacing:1px">VERIFIED DOCUMENT RELEASES</div><div style="font-size:11px;margin-top:4px;color:#555">OFFICIAL RECORD</div></div></div>',
                            autoPrint: true,
                            customize: function (win) {
                                $(win.document.body).find('h1').hide();
                                $(win.document.body).css({'text-align':'center','font-family':'Arial,sans-serif'});
                                $(win.document.body).find('.logbook-signature-link').each(function () {
                                    var signatureUrl = new URL($(this).attr('href'), window.location.href).href;
                                    $('<img>', {
                                        src: signatureUrl,
                                        alt: 'Release signature',
                                        class: 'sig-img'
                                    }).css({
                                        'max-height': '40px',
                                        'max-width': '100%',
                                        'display': 'block',
                                        'margin': '0 auto'
                                    }).replaceAll(this);
                                });
                                $(win.document.body).find('.logbook-signature-img').each(function () {
                                    $(this).attr('src', new URL($(this).attr('src'), window.location.href).href);
                                });

                                var printedAt = new Date().toLocaleString();
                                var printedAtCss = printedAt.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
                                $('<style>').text(
                                    '@page{size:landscape;margin:18mm 12mm 18mm;@bottom-right{content:"Printed ' + printedAtCss + ' | Page " counter(page);font:9px Arial,sans-serif;color:#666}}' +
                                    '.verify-by{display:block;font-size:11px;font-weight:400;color:#666}'
                                ).appendTo(win.document.head);
                                $(win.document.body).find('td:nth-child(6) small').addClass('verify-by');

                                $(win.document.body).find('table')
                                    .addClass('compact')
                                    .css({
                                        'width': '100%',
                                        'border-collapse': 'collapse',
                                        'border': '1px solid #000',
                                        'text-align': 'center'
                                    });

                                $(win.document.body).find('th').css({
                                    'background-color': '#8f1019',
                                    'color': '#fff',
                                    'text-align': 'center',
                                    'border': '1px solid #000',
                                    'padding': '8px',
                                    '-webkit-print-color-adjust': 'exact',
                                    'print-color-adjust': 'exact'
                                });

                                $(win.document.body).find('td').css({
                                    'text-align': 'center',
                                    'vertical-align': 'middle',
                                    'border': '1px solid #000',
                                    'padding': '8px'
                                });
                            }
                        }
                    ],
                    "pageLength": 10,
                    "ordering": false,
                    "drawCallback": function(settings) {
                        var api = this.api();
                        var info = api.page.info();

                        api.column(0, {page:'current'}).nodes().each(function(cell, i) {
                            cell.innerHTML = i + 1;
                        });

                        $('#prevBtn').prop('disabled', info.page === 0);
                        $('#nextBtn').prop('disabled', info.page >= info.pages - 1 || info.pages === 0);
                    }
                });

                $('#prevBtn').on('click', function() { table.page('previous').draw('page'); });
                $('#nextBtn').on('click', function() { table.page('next').draw('page'); });

                $('#btnDownloadExcel').on('click', async function() { await exportLogbookToExcel(); resetFab(); });
                $('#btnDownloadWord').on('click', async function() { await exportLogbookToWord(); resetFab(); });
                $('#btnDownloadPdf').on('click', async function() { await exportLogbookToPdf(); resetFab(); });
                $('#btnPrint').on('click', function() { table.button('.buttons-print').trigger(); resetFab(); });

                async function exportLogbookToWord() {
                    await downloadLogbookHtml('E-Logbook.doc', 'application/msword', 'Logbook');
                }

                function resetFab() { $('#floating-burger-input').prop('checked', false); }
            });
        </script>
    </body>
    </html>
