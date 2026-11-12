    <?php
    session_start();
    include "config/db.php";

    if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
        header("Location: login.php");
        exit();


    }

    $document_patterns = sdf_request_document_patterns();

    // One report-wide filter set keeps the activity, chart, and log data
    // aligned to the same request population.
    $ops_from = trim((string)($_GET['date_from'] ?? ''));
    $ops_to = trim((string)($_GET['date_to'] ?? ''));
    $ops_document = trim((string)($_GET['document'] ?? 'all'));
    $ops_purpose = trim((string)($_GET['purpose'] ?? 'all'));
    $ops_status = trim((string)($_GET['status'] ?? 'all'));
    $ops_year = trim((string)($_GET['academic_year'] ?? 'all'));
    $ops_semester = trim((string)($_GET['semester'] ?? 'all'));
    $active_report_tab = trim((string)($_GET['report_tab'] ?? 'operations'));
    if (!in_array($active_report_tab, ['operations', 'log'], true)) $active_report_tab = 'operations';
    $valid_date = static function($value) {
        $date = DateTime::createFromFormat('Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value;
    };
    if (!$valid_date($ops_from)) $ops_from = '';
    if (!$valid_date($ops_to)) $ops_to = '';
    if (!array_key_exists($ops_document, $document_patterns)) $ops_document = 'all';
    $ops_statuses = ['Pending', 'On-Hold', 'Ready for Release', 'Released'];
    if ($ops_status !== 'all' && !in_array($ops_status, $ops_statuses, true)) $ops_status = 'all';
    if ($ops_year !== 'all' && !preg_match('/^\d{4}-\d{4}$/', $ops_year)) $ops_year = 'all';
    $ops_semesters = ['1st Semester', '2nd Semester'];
    if ($ops_semester !== 'all' && !in_array($ops_semester, $ops_semesters, true)) $ops_semester = 'all';

    $ops_year_options = [];
    $ops_purpose_options = [];
    $ay_res = $conn->query("SELECT DISTINCT purpose FROM requests WHERE deleted_at IS NULL AND purpose IS NOT NULL");
    if ($ay_res) {
        while ($ay_row = $ay_res->fetch_assoc()) {
            $stored_purpose = (string)$ay_row['purpose'];
            if (preg_match('/AY:\\s*(\\d{4}-\\d{4})/i', $stored_purpose, $ay_match)) $ops_year_options[$ay_match[1]] = true;
            if (preg_match('/\\|\\s*Purpose:\\s*(.+)$/i', $stored_purpose, $purpose_match)) {
                $purpose_value = trim($purpose_match[1]);
                if ($purpose_value !== '') $ops_purpose_options[$purpose_value] = true;
            }
        }
    }
    $ops_purpose_options = array_keys($ops_purpose_options);
    natcasesort($ops_purpose_options);
    if ($ops_purpose !== 'all' && !in_array($ops_purpose, $ops_purpose_options, true)) $ops_purpose = 'all';
    $ops_year_options = array_keys($ops_year_options);
    rsort($ops_year_options, SORT_STRING);
    if ($ops_year !== 'all' && !in_array($ops_year, $ops_year_options, true)) $ops_year_options[] = $ops_year;

    $period_conditions = ['r.deleted_at IS NULL'];
    if ($ops_from !== '') $period_conditions[] = "r.request_date >= '" . $conn->real_escape_string($ops_from) . " 00:00:00'";
    if ($ops_to !== '') $period_conditions[] = "r.request_date < DATE_ADD('" . $conn->real_escape_string($ops_to) . "', INTERVAL 1 DAY)";
    if ($ops_document !== 'all') $period_conditions[] = "r.document LIKE '" . $conn->real_escape_string($document_patterns[$ops_document]) . "'";
    if ($ops_status === 'On-Hold') $period_conditions[] = "(r.status = 'On-Hold' OR r.status = '' OR r.status IS NULL)";
    elseif ($ops_status !== 'all') $period_conditions[] = "r.status = '" . $conn->real_escape_string($ops_status) . "'";
    if ($ops_year !== 'all') $period_conditions[] = "r.purpose LIKE '%AY: " . $conn->real_escape_string($ops_year) . "%'";
    if ($ops_semester !== 'all') $period_conditions[] = "r.purpose LIKE '%Sem: " . $conn->real_escape_string($ops_semester) . "%'";
    if ($ops_purpose !== 'all') $period_conditions[] = "SUBSTRING_INDEX(r.purpose, ' | Purpose: ', -1) = '" . $conn->real_escape_string($ops_purpose) . "'";
    $period_where = implode(' AND ', $period_conditions);
    $ops_filter_active = $ops_from !== '' || $ops_to !== '' || $ops_document !== 'all' || $ops_purpose !== 'all' || $ops_status !== 'all' || $ops_year !== 'all' || $ops_semester !== 'all';
    $selected_period_label = 'All Time';
    if ($ops_from !== '' || $ops_to !== '') $selected_period_label = ($ops_from ?: 'Beginning') . ' to ' . ($ops_to ?: 'Today');
    if ($ops_filter_active && $ops_from === '' && $ops_to === '') $selected_period_label = 'Filtered Requests';

    $stats_result = $conn->query("SELECT COUNT(*) AS total,
        COUNT(DISTINCT r.user_id) AS students,
        SUM(CASE WHEN r.status = 'Pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN r.status = 'On-Hold' OR r.status = '' OR r.status IS NULL THEN 1 ELSE 0 END) AS onhold,
        SUM(CASE WHEN r.status = 'Ready for Release' THEN 1 ELSE 0 END) AS ready,
        SUM(CASE WHEN r.status = 'Released' THEN 1 ELSE 0 END) AS released
        FROM requests r WHERE $period_where");
    $stats_row = $stats_result ? $stats_result->fetch_assoc() : null;
    $stats = array_map('intval', $stats_row ?: ['total' => 0, 'students' => 0, 'pending' => 0, 'onhold' => 0, 'ready' => 0, 'released' => 0]);

    // Per-request detail rows (student name, document, status)
    $detail_rows = [];
    $res = $conn->query("
        SELECT r.request_id, u.name AS student_name, r.document, r.purpose, r.status,
            r.request_date, r.amount, r.due_date, r.expected_release_at
        FROM requests r
        JOIN users u ON r.user_id = u.user_id
        WHERE $period_where
        ORDER BY r.request_date DESC
    ");
    if($res) while($row = $res->fetch_assoc()) {
        $row['student_name'] = sdf_format_student_name($row['student_name'] ?? '');
        $detail_rows[] = $row;
    }

    // Initialize all known document categories
    $monthly_data = array_fill_keys(array_keys($document_patterns), 0);

    // Always include "Other"
    if (!array_key_exists('Other', $monthly_data)) {
        $monthly_data['Other'] = 0;
    }

    foreach ($detail_rows as $row) {
        $document_value = trim((string)($row['document'] ?? ''));

        if ($document_value === '') {
            continue;
        }

        // Split multiple requested documents
        $items = preg_split('/\s*,\s*/', $document_value);

        foreach ($items as $item) {
            $item = trim($item);

            if ($item === '') {
                continue;
            }

            // Remove quantity: Diploma (1 copy) -> Diploma
            $clean_document = preg_replace(
                '/\s*\(\s*\d+\s*(?:copy|copies)\s*\)\s*/i',
                '',
                $item
            );

            $clean_document = trim($clean_document);
            $matched = false;

            // Match known document categories, except Other
            foreach ($document_patterns as $label => $pattern) {
                if (strcasecmp($label, 'Other') === 0) {
                    continue;
                }

                $pattern_name = trim(str_replace('%', '', $pattern));

                if (strcasecmp($clean_document, $pattern_name) === 0) {
                    $monthly_data[$label]++;
                    $matched = true;
                    break;
                }
            }

            // Anything not matching a known category goes to Other
            if (!$matched) {
                $monthly_data['Other']++;
            }
        }
    }

    $detail_json = json_encode($detail_rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $request_count = count($detail_rows);
    $request_word = $request_count === 1 ? 'request' : 'requests';
    $chart_request_label = "Requests in $selected_period_label: $request_count $request_word";

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>SDF</title>
        <link rel="stylesheet" href="assets/style.css?v=20261029-reverted-ui">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
        <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        <script defer src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
        <script defer src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <style>
            .sidebar-links a i { margin-right: 12px; width: 20px; text-align: center; font-size: 1.1rem; }
            .sidebar-links a { white-space: nowrap; }
            .exporting .report-filter-scroll,
            .exporting .search-bar,
            .report-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; }
            .stat-card { padding: 20px; border: 3px solid #000; box-shadow: 8px 8px 0px #000; transition: 0.2s; }
            .analytics-card { background: #fff; border: 3px solid #000; box-shadow: 8px 8px 0px #000; padding: 25px; margin-top: 25px; }
            .analytics-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
            .analytics-title { font-weight: 900; font-size: 1rem; text-transform: uppercase; border-left: 5px solid #000; padding-left: 10px; }
            .report-filter-scroll { width:100%; min-width:0; overflow-x:hidden; margin:0 0 24px; }
            .report-filter { display:grid; grid-template-columns:repeat(5, minmax(130px, 1fr)) minmax(230px, 1.4fr) minmax(130px, 1fr) max-content max-content; grid-auto-flow:row; align-items:end; gap:14px; width:100%; padding:18px; margin:0; border:3px solid #000; box-shadow:6px 6px 0 #000; background:#f5f5f5; box-sizing:border-box; }
            .report-filter input[type="hidden"] { display:none; }
            .report-filter button, .report-filter .view-all-btn { grid-row:2; }
            .report-filter label { display:flex; min-width:0; flex-direction:column; gap:7px; font-weight:900; font-size:.8rem; line-height:1.2; text-transform:uppercase; }
            .report-filter select, .report-filter input { box-sizing:border-box; display:block; width:100%; min-width:0; height:42px; margin:0; border:2px solid #000; padding:8px 10px; font:inherit; font-size:.9rem; font-weight:800; background:#fff; }
            .report-filter button { min-width:max-content; max-width:100%; height:42px; white-space:nowrap; border:2px solid #000; padding:8px 12px; align-self:end; background:#fff; color:#000; font-weight:900; cursor:pointer; text-transform:uppercase; box-shadow:4px 4px 0 #000; transition:transform .1s, box-shadow .1s; }
            .report-filter button:hover { transform:translate(2px, 2px); box-shadow:2px 2px 0 #000; }
            .report-filter .view-all-btn { min-width:0; max-width:100%; height:42px; display:inline-flex; align-items:center; justify-content:center; align-self:end; border:2px solid #000; padding:8px 12px; font:800 .9rem inherit; font-weight:900; background:#fff; color:#000; text-decoration:none; cursor:pointer; text-transform:uppercase; box-shadow:4px 4px 0 #000; transition:transform .1s, box-shadow .1s; }
            .report-filter .view-all-btn:hover { transform:translate(2px, 2px); box-shadow:2px 2px 0 #000; }
            @media (max-width: 1200px) { .report-filter { grid-template-columns:repeat(4, minmax(0, 1fr)); } .report-filter button, .report-filter .view-all-btn { grid-row:auto; } }
            @media (max-width: 640px) { .report-filter { grid-template-columns:repeat(2, minmax(0, 1fr)); padding:14px; } }
            .ops-report-card { margin: 24px 0; padding: 22px; border: 3px solid #000; box-shadow: 8px 8px 0 #000; background: #f5f5f5; }
            .report-tabs { display:flex; flex-wrap:wrap; gap:10px; margin: 0 0 22px; padding: 0 0 8px; border-bottom: 3px solid #000; }
            .report-tab-button { flex: 1 1 190px; min-height:46px; padding:10px 16px; border:3px solid #000; background:#fff; color:#000; font-family:inherit; font-size:.9rem; font-weight:900; text-transform:uppercase; cursor:pointer; box-shadow:4px 4px 0 #000; }
            .report-tab-button[aria-selected="true"] { background:#000; color:#fff; box-shadow:none; }
            .report-tab-panel[hidden] { display:none !important; }
            .exporting .report-tab-panel[hidden] { display:block !important; }
            /* Extra space and closing borders during export */
            .exporting { border:0 !important; box-shadow:none !important; background:#fff !important; padding:0 0 24px 0 !important; overflow:visible !important; height:auto !important; }
            .exporting .analytics-card,
            .exporting .ops-report-card { margin-bottom:14px !important; }
            .exporting .detail-table,
            .exporting .detail-table tfoot tr { border-bottom:3px solid #000 !important; }
            @media (max-width: 640px) { .report-tabs { gap:8px; } .report-tab-button { flex-basis:100%; text-align:left; } }
            .ops-report-title { margin: 0 0 16px; font-weight: 900; text-transform: uppercase; }
            .ops-summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(155px, 1fr)); gap: 14px; }
            .ops-summary-item { padding: 16px; border: 3px solid #000; box-shadow: 4px 4px 0 #000; background: #fff; }
            .ops-summary-item.status-pending { background:#ffeb3b; }
            .ops-summary-item.status-onhold { background:#f44336; color:#fff; }
            .ops-summary-item.status-ready { background:#9c27b0; color:#fff; }
            .ops-summary-item.status-released { background:#2196f3; color:#fff; }
            .ops-summary-item span { display: block; font-size: .78rem; font-weight: 900; text-transform: uppercase; }
            .ops-summary-item strong { display: block; margin-top: 6px; font-size: 2rem; }
            .year-nav { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: 18px; }
            .year-nav-arrow { width: 36px; height: 36px; border-radius: 999px; border: 2px solid #000; background: #fff; font-size: 1.1rem; font-weight: 900; cursor: pointer; box-shadow: 3px 3px 0 #000; display: flex; align-items: center; justify-content: center; transition: transform 0.15s, box-shadow 0.15s, background 0.15s; flex-shrink: 0; }
            .year-nav-arrow:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; background: #f5f5f5; }
            .year-btn-group { display: flex; gap: 10px; flex-wrap: wrap; justify-content: center; }
            .year-btn { padding: 8px 22px; border-radius: 999px; border: 2px solid #000; font-weight: 800; font-size: 0.88rem; cursor: pointer; background: #fff; color: #000; box-shadow: 3px 3px 0 #000; transition: background 0.2s, color 0.2s, transform 0.15s, box-shadow 0.15s; text-transform: uppercase; }
            .year-btn:hover:not(.active) { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
            .year-btn.active { background: #000; color: #fff; box-shadow: none; transform: none; cursor: default; }
            .chart-wrapper { position: relative; width: 100%; height: 280px; overflow: hidden; }
            .chart-wrapper canvas { display: block !important; width: 100% !important; max-width: 100% !important; }

            /* â”€â”€ DETAIL TABLE â”€â”€ */
            .detail-table { width: 100%; border-collapse: collapse; font-size: 0.87rem; margin-top: 20px; }
            .detail-table thead tr { background: #000; color: #fff; }
            .detail-table th { padding: 10px 14px; font-weight: 900; text-transform: uppercase; text-align: left; letter-spacing: 0.4px; }
            .detail-table td { padding: 10px 14px; border-bottom: 2px solid #000; font-weight: 700; vertical-align: middle; }
            .detail-table tbody tr:hover { background: #f5f5f5; }
            .detail-table tfoot tr { background: #f0f0f0; font-weight: 900; border-top: 3px solid #000; }
            .sqd-response-cell strong, .sqd-response-cell small { display:block; }
            .sqd-response-cell small { margin-top:3px; font-size:.72rem; font-weight:700; }
            .sqd-breakdown-note { margin:10px 0 0; font-size:.82rem; font-weight:700; }
            .cc-answer-card { min-width:0; padding:16px; border:2px solid #000; background:#fff; }
            .cc-answer-card h4 { margin:0 0 12px; font-weight:900; text-transform:uppercase; }
            .cc-answer-card table { width:100%; max-width:100%; border-collapse:collapse; table-layout:fixed; }
            .cc-answer-card th, .cc-answer-card td { box-sizing:border-box; padding:8px 6px; border-bottom:1px solid #bbb; text-align:left; overflow-wrap:anywhere; }
            .cc-answer-card th { font-size:.76rem; text-transform:uppercase; }
            .cc-answer-card th:nth-child(2), .cc-answer-card td:nth-child(2) { width:16%; text-align:right; }
            .cc-answer-card th:nth-child(3), .cc-answer-card td:nth-child(3) { width:26%; text-align:right; }
            .cc-answer-card th:nth-child(3) { white-space:nowrap; }
            .status-badge { display: inline-block; padding: 3px 10px; border: 2px solid #000; font-weight: 900; font-size: 0.78rem; text-transform: uppercase; }
            .badge-pending  { background: #ffeb3b; }
            .badge-onhold   { background: #f44336; color: #fff; }
            .badge-ready    { background: #9c27b0; color: #fff; }
            .badge-released { background: #2196f3; color: #fff; }
            .trend-up   { color: #2ecc71; font-size: 0.8rem; }
            .trend-down { color: #f44336; font-size: 0.8rem; }
            .trend-flat { color: #888;    font-size: 0.8rem; }

            /* Search bar for detail table */
            .search-bar { display: flex; gap: 10px; margin: 16px 0 6px; }
            .search-bar input { flex: 1; border: 3px solid #000; box-shadow: 4px 4px 0 #000; padding: 10px 14px; font-weight: bold; outline: none; font-family: inherit; }
            .search-bar select { border: 3px solid #000; box-shadow: 4px 4px 0 #000; padding: 10px 12px; font-weight: bold; outline: none; background: #fff; cursor: pointer; appearance: none; min-width: 160px; font-family: inherit; }

            /* FAB */
            .floating-menu-wrapper { position: fixed; right: 34px; bottom: 34px; width: 88px; height: 88px; z-index: 1000; }
            .floating-menu { position: relative; width: 88px; height: 88px; }
            .menu-open { display: none; }
            .menu-open-button, .menu-item { width: 84px; height: 84px; border-radius: 999px; position: absolute; right: 0; bottom: 0; border: 3px solid #000; box-shadow: 5px 5px 0 #000; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: transform 0.25s ease, box-shadow 0.25s ease, opacity 0.25s ease; }
            .menu-open-button { background: #fff; cursor: pointer; z-index: 3; }
            .menu-open-button:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
            .menu-item { opacity: 0; pointer-events: none; color: #000; font-size: 1rem; font-weight: 800; }
            .menu-item:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; }
            .menu-item-content { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px; text-transform: uppercase; letter-spacing: 0.04em; line-height: 1; }
            .menu-item-content span { font-size: 0.68rem; }
            .menu-pdf { background: #fe4365; color: #fff; }
            .menu-png { background: #70cc72; }
            .menu-print { background: #fff; }
            .menu-open:checked ~ .menu-item { opacity: 1; pointer-events: auto; }
            .floating-menu-wrapper, .floating-menu { overflow: visible; }
            .menu-open:checked ~ .menu-item,
            .floating-menu:hover .menu-item,
            .floating-menu:focus-within .menu-item { opacity: 1; pointer-events: auto; }
            .menu-open:checked ~ .menu-item:nth-child(3), .floating-menu:hover .menu-item:nth-child(3), .floating-menu:focus-within .menu-item:nth-child(3) { transform: translateY(-72px); }
            .menu-open:checked ~ .menu-item:nth-child(4), .floating-menu:hover .menu-item:nth-child(4), .floating-menu:focus-within .menu-item:nth-child(4) { transform: translateY(-144px); }
            .menu-open:checked ~ .menu-item:nth-child(5), .floating-menu:hover .menu-item:nth-child(5), .floating-menu:focus-within .menu-item:nth-child(5) { transform: translateY(-216px); }
            .menu-item::after {
                content: attr(title); position: absolute; right: calc(100% + 10px); top: 50%;
                transform: translate(6px, -50%); padding: 8px 11px; border: 1px solid #e6d8d4;
                border-radius: 6px; background: #fff; color: #650912; font-size: .76rem;
                font-weight: 800; line-height: 1.2; white-space: nowrap; opacity: 0;
                pointer-events: none; transition: opacity .15s ease, transform .15s ease;
            }
            .menu-item:hover::after, .menu-item:focus-visible::after { opacity: 1; transform: translate(0, -50%); }
            .menu-open:checked + .menu-open-button .line-1 { transform: translate(-50%,-50%) rotate(45deg); }
            .menu-open:checked + .menu-open-button .line-2 { transform: translate(-50%,-50%) scaleX(0.15); opacity: 0; }
            .menu-open:checked + .menu-open-button .line-3 { transform: translate(-50%,-50%) rotate(-45deg); }
            .menu-lines { position: relative; width: 32px; height: 24px; }
            .menu-lines .lines { width: 28px; height: 4px; background: #000; border-radius: 999px; position: absolute; left: 50%; top: 50%; transition: transform 0.25s ease, opacity 0.25s ease; }
            .menu-lines .line-1 { transform: translate(-50%,-12px); }
            .menu-lines .line-2 { transform: translate(-50%,-50%); }
            .menu-lines .line-3 { transform: translate(-50%, 8px); }

            .reports-page-intro { display:flex; align-items:flex-start; justify-content:space-between; gap:18px; margin:0 0 22px; }
            .reports-page-intro h1 { margin:0 0 6px; color:#650912; font-size:clamp(1.35rem, 2.4vw, 1.8rem); }
            .reports-page-intro p { margin:0; color:#71666a; line-height:1.55; }
            .detail-pagination { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-top:14px; color:#71666a; font-size:.88rem; }
            .pagination-actions { display:flex; align-items:center; gap:8px; }
            .pagination-actions button { min-width:84px; min-height:36px; padding:7px 12px; border:1px solid #e8dfdc; border-radius:7px; background:#fff; color:#650912; font:inherit; font-weight:650; cursor:pointer; }
            .pagination-actions button:hover:not(:disabled) { background:#fff4dc; }
            .pagination-actions button:disabled { color:#a59a9d; background:#f7f5f3; cursor:not-allowed; }
            .empty-table-message { padding:20px !important; color:#71666a; text-align:center; }
            .chart-wrapper { min-width:0; max-width:100%; }
            .chart-wrapper canvas { height:100% !important; }
            .report-tab-panel,.analytics-card,.ops-report-card { min-width:0; max-width:100%; }
            /* Modern registrar report layout */
            .admin-body-layout .dashboard-container-admin { align-items:stretch; }
            .admin-body-layout .dashboard-card-admin { width:100%; padding:28px; border:1px solid #e8dfdc; border-radius:14px; background:#fff; box-shadow:0 6px 22px rgba(68,41,43,.08); }
            .admin-body-layout .reports-page-intro { padding:4px 2px 8px; }
            .admin-body-layout .reports-page-intro h1 { color:#650912; font-weight:700; letter-spacing:-.02em; }
            .admin-body-layout .reports-page-intro p { color:#71666a; }
            .admin-body-layout .report-filter-scroll { overflow:visible; }
            .admin-body-layout .report-filter {
                grid-template-columns:repeat(auto-fit,minmax(145px,1fr));
                gap:12px;
                border:1px solid #e8dfdc;
                border-radius:10px;
                background:#fbf8f6;
                box-shadow:none;
            }
            .admin-body-layout .report-filter label { color:#51464a; font-weight:650; text-transform:none; }
            .admin-body-layout .report-filter :is(select,input) { border:1px solid #d9d2d0; border-radius:7px; font-weight:400; }
            .admin-body-layout .report-filter :is(button,.view-all-btn) {
                display:inline-flex; align-items:center; justify-content:center;
                min-width:0; max-width:100%; min-height:42px; white-space:normal;
                border:1px solid #8f1019; border-radius:7px; background:#8f1019;
                color:#fff; box-shadow:none; font-weight:650; text-transform:none;
            }
            .admin-body-layout .report-filter :is(button,.view-all-btn):hover { background:#650912; color:#fff; transform:none; box-shadow:none; }
            .admin-body-layout .report-filter .view-all-btn { background:#fff; color:#650912; border-color:#e8dfdc; }
            .admin-body-layout .admin-table-title { margin:22px 0 14px; color:#650912; font-size:1.2rem; font-weight:700; }
            .admin-body-layout .ops-report-card,.admin-body-layout .analytics-card {
                border:1px solid #e8dfdc; border-radius:12px; background:#fff;
                box-shadow:0 5px 18px rgba(68,41,43,.07);
            }
            .admin-body-layout .ops-report-title { color:#650912; font-size:1.1rem; font-weight:650; text-transform:none; }
            .admin-body-layout .ops-summary-item {
                min-width:0; border:1px solid #e8dfdc; border-radius:10px;
                background:#fbf8f6; box-shadow:none;
            }
            .admin-body-layout .ops-summary-item span { color:#71666a; font-weight:650; text-transform:none; }
            .admin-body-layout .ops-summary-item strong { color:#30262a; font-size:1.8rem; }
            .admin-body-layout .ops-summary-item.status-pending { border-color:#f1d77a; background:#fff8dc; color:#725514; }
            .admin-body-layout .ops-summary-item.status-onhold { border-color:#f0c4c8; background:#fdecee; color:#8f1019; }
            .admin-body-layout .ops-summary-item.status-ready { border-color:#d8c8ed; background:#f4effa; color:#62408a; }
            .admin-body-layout .ops-summary-item.status-released { border-color:#c9ddee; background:#edf5fb; color:#285d83; }
            .admin-body-layout .ops-summary-item:is(.status-pending,.status-onhold,.status-ready,.status-released) span,
            .admin-body-layout .ops-summary-item:is(.status-pending,.status-onhold,.status-ready,.status-released) strong { color:inherit; }
            .admin-body-layout .report-tabs { gap:8px; border-bottom:1px solid #e8dfdc; }
            .admin-body-layout .report-tab-button {
                border:1px solid #e8dfdc; border-radius:8px 8px 0 0;
                background:#fff; color:#650912; box-shadow:none;
                font-weight:650; text-transform:none;
            }
            .admin-body-layout .report-tab-button[aria-selected="true"] { color:#fff; background:#8f1019; border-color:#8f1019; }
            .admin-body-layout .analytics-title { color:#650912; border-left-color:#f4a51c; font-weight:650; text-transform:none; }
            .admin-body-layout .detail-table thead tr { background:#8f1019; color:#fff; }
            .admin-body-layout .detail-table th { padding:11px 12px; border:0; border-bottom:2px solid #f4a51c; background:#8f1019; color:#fff; font-weight:650; text-transform:none; }
            .admin-body-layout .detail-table td { padding:10px 12px; border-bottom:1px solid #e8dfdc; background:#fff; color:#30262a; font-weight:400; }
            .admin-body-layout .detail-table tbody tr:hover { background:#fbf8f6; }
            .admin-body-layout .detail-table tfoot tr { border-top:1px solid #e8dfdc; background:#fbf8f6; }
            .admin-body-layout .status-badge { border:2px solid #000; border-radius:999px; font-weight:900; }
            .admin-body-layout .badge-pending { color:#000; background:#ffeb3b; }
            .admin-body-layout .badge-onhold { color:#fff; background:#f44336; }
            .admin-body-layout .badge-ready { color:#fff; background:#9c27b0; }
            .admin-body-layout .badge-released { color:#fff; background:#2196f3; }
            .admin-body-layout .search-bar input,.admin-body-layout .search-bar select { border:1px solid #d9d2d0; border-radius:7px; box-shadow:none; font-weight:400; }
            .admin-body-layout .pagination-actions button { transition:background .15s ease,border-color .15s ease; }
            .admin-body-layout .empty-table-message { color:#71666a; }
            @media (max-width: 700px) {
                .reports-page-intro { flex-direction:column; }
                .detail-pagination { align-items:flex-start; flex-direction:column; }
                .analytics-card,.ops-report-card { padding:16px; }
                .admin-body-layout .dashboard-card-admin { padding:18px; }
                .chart-wrapper { height:240px; }
            }
            @media print {
                .reports-page-intro,.detail-pagination { break-inside:avoid; }
                .detail-pagination { display:none !important; }
            }

            @media print {
        .sidebar, .floating-menu-wrapper, .admin-header,
        .report-filter, .search-bar, .detail-pagination { display: none !important; }
        body, .admin-main-content { width: 100% !important; margin: 0 !important; padding: 0 !important; }
        .dashboard-card-admin { border: 0 !important; box-shadow: none !important; padding: 0 !important; background: #fff !important; }
        .analytics-card { break-inside: auto !important; page-break-inside: auto !important; overflow: visible !important; }
        .stat-card, .report-grid { break-inside: avoid; page-break-inside: avoid; }
        .analytics-card > div[style*="overflow-x"] { overflow: visible !important; }
        .detail-table { width: 100% !important; table-layout: fixed !important; font-size: 6pt !important; }
        .detail-table th, .detail-table td { padding: 3px !important; overflow-wrap: anywhere !important; word-break: break-word !important; }
        .detail-table thead { display: table-header-group; }
        .detail-table tr { break-inside: avoid; page-break-inside: avoid; }
        @page { size: landscape; margin: 0.5cm; }
        * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    }
        </style>
    </head>
    <body class="admin-body-layout">

        <!-- FAB -->
        <div class="floating-menu-wrapper">
            <nav class="floating-menu">
                <input id="floating-burger-input" name="menu-open" class="menu-open" type="checkbox">
                <label for="floating-burger-input" class="menu-open-button">
                    <span class="menu-lines"><span class="lines line-1"></span><span class="lines line-2"></span><span class="lines line-3"></span></span>
                </label>
                <a href="javascript:void(0)" class="menu-item menu-pdf"   id="btnDownloadPdf" title="PDF"><span class="menu-item-content"><i class="fas fa-file-pdf"></i><span>PDF</span></span></a>
                <a href="javascript:void(0)" class="menu-item menu-png"   id="btnDownloadPng" title="PNG"><span class="menu-item-content"><i class="fas fa-image"></i><span>PNG</span></span></a>
                <a href="javascript:void(0)" class="menu-item menu-print" id="btnPrint"       title="Print"><span class="menu-item-content"><i class="fas fa-print"></i><span>Print</span></span></a>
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
                <p style="font-size:0.8rem; font-weight:bold;"><?php echo htmlspecialchars(sdf_format_student_name($_SESSION['user']['name'])); ?></p>
            </div>
            <ul class="sidebar-links">
                <li><a href="admin.php"><i class="fas fa-gauge"></i> Dashboard</a></li>
                <li><a href="student_list.php"><i class="fas fa-user-graduate"></i> Student List</a></li>
                <li><a href="logbook.php"><i class="fas fa-book"></i> E-Logbook</a></li>
                <li><a href="reports.php" class="active"><i class="fas fa-file-contract"></i> Reports</a></li>
                <li><a href="transaction_receipt.php"><i class="fas fa-money-check-dollar"></i> Transaction</a></li>
                <li><a href="trash.php"><i class="fas fa-trash-can"></i> Trash Bin</a></li>
                <li><a href="settings.php"><i class="fas fa-gears"></i> Settings</a></li>
                <li><hr style="border:1px solid #000;"></li>
                <li><a href="logout.php" class="logout-link"><i class="fas fa-right-from-bracket"></i> Logout</a></li>
            </ul>
        </div>

        <div class="admin-main-content">
            <header class="admin-header">
                <div class="hamburger-container">
                    <input type="checkbox" id="label-check">
                    <label for="label-check" class="hamburger-label" id="hamburger">
                        <div class="line1"></div><div class="line2"></div><div class="line3"></div>
                    </label>
                </div>
                <h2 class="welcome-text">REPORTS</h2>
            </header>

            <div class="dashboard-container-admin">
                <div class="dashboard-card-admin">
                    <section class="reports-page-intro" aria-labelledby="reportsPageTitle">
                        <div>
                            <h1 id="reportsPageTitle">Reports</h1>
                            <p>Overview of document requests and service performance for <?php echo htmlspecialchars($selected_period_label); ?>.</p>
                        </div>
                    </section>
                    <div class="report-filter-scroll">
                    <form class="report-filter" method="get">
                        <input type="hidden" name="report_tab" id="activeReportTabInput" value="<?php echo htmlspecialchars($active_report_tab); ?>">
                        <label>Date From
                            <input type="date" name="date_from" value="<?php echo htmlspecialchars($ops_from); ?>">
                        </label>
                        <label>Date To
                            <input type="date" name="date_to" value="<?php echo htmlspecialchars($ops_to); ?>">
                        </label>
                        <label>Document
                            <select name="document">
                                <option value="all">All Documents</option>
                                <?php foreach ($document_patterns as $document_label => $_pattern): ?>
                                    <option value="<?php echo htmlspecialchars($document_label); ?>" <?php echo $ops_document === $document_label ? 'selected' : ''; ?>><?php echo htmlspecialchars($document_label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Purpose
                            <select name="purpose">
                                <option value="all">All Purposes</option>
                                <?php foreach ($ops_purpose_options as $purpose_option): ?>
                                    <option value="<?php echo htmlspecialchars($purpose_option); ?>" <?php echo $ops_purpose === $purpose_option ? 'selected' : ''; ?>><?php echo htmlspecialchars($purpose_option); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Status
                            <select name="status">
                                <option value="all">All Statuses</option>
                                <?php foreach ($ops_statuses as $status_option): ?>
                                    <option value="<?php echo htmlspecialchars($status_option); ?>" <?php echo $ops_status === $status_option ? 'selected' : ''; ?>><?php echo htmlspecialchars($status_option); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="academic-year-filter">Academic Year
                            <select name="academic_year">
                                <option value="all">All Academic Years</option>
                                <?php foreach ($ops_year_options as $year_option): ?>
                                    <option value="<?php echo htmlspecialchars($year_option); ?>" <?php echo $ops_year === $year_option ? 'selected' : ''; ?>><?php echo htmlspecialchars($year_option); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Semester
                            <select name="semester">
                                <option value="all">All Semesters</option>
                                <?php foreach ($ops_semesters as $semester_option): ?>
                                    <option value="<?php echo htmlspecialchars($semester_option); ?>" <?php echo $ops_semester === $semester_option ? 'selected' : ''; ?>><?php echo htmlspecialchars($semester_option); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit">Generate Report</button>
                        <a href="reports.php?report_tab=<?php echo urlencode($active_report_tab); ?>" class="view-all-btn">All Time</a>
                    </form>
                    </div>

                    <h3 class="admin-table-title">Monthly Activity Summary &mdash; <?php echo htmlspecialchars($selected_period_label); ?></h3>
                    <div class="report-tabs" role="tablist" aria-label="Report sections">
                        <button type="button" class="report-tab-button" id="tab-operations" role="tab" aria-selected="<?php echo $active_report_tab === 'operations' ? 'true' : 'false'; ?>" aria-controls="panel-operations" tabindex="<?php echo $active_report_tab === 'operations' ? '0' : '-1'; ?>">Operational Summary</button>
                        <button type="button" class="report-tab-button" id="tab-log" role="tab" aria-selected="<?php echo $active_report_tab === 'log' ? 'true' : 'false'; ?>" aria-controls="panel-log" tabindex="<?php echo $active_report_tab === 'log' ? '0' : '-1'; ?>">Report Log</button>
                    </div>
                    <section class="report-tab-panel" id="panel-operations" role="tabpanel" aria-labelledby="tab-operations" <?php echo $active_report_tab !== 'operations' ? 'hidden' : ''; ?>>
                    <section class="ops-report-card" aria-labelledby="opsReportTitle">
                        <h3 class="ops-report-title" id="opsReportTitle">Operational Request Summary</h3>
                        <div class="ops-summary-grid">
                            <div class="ops-summary-item"><span>Students</span><strong><?php echo $stats['students']; ?></strong></div>
                            <div class="ops-summary-item"><span>Total Requests</span><strong><?php echo $stats['total']; ?></strong></div>
                            <div class="ops-summary-item status-pending"><span>Pending</span><strong><?php echo $stats['pending']; ?></strong></div>
                            <div class="ops-summary-item status-onhold"><span>On-Hold</span><strong><?php echo $stats['onhold']; ?></strong></div>
                            <div class="ops-summary-item status-ready"><span>Ready for Release</span><strong><?php echo $stats['ready']; ?></strong></div>
                            <div class="ops-summary-item status-released"><span>Released</span><strong><?php echo $stats['released']; ?></strong></div>
                        </div>
                    </section>
                    <div class="analytics-card">
                        <div class="analytics-header">
                            <div class="analytics-title">Number of Requests Per Document &mdash; <?php echo htmlspecialchars($selected_period_label); ?></div>
                        </div>
                        <div class="chart-wrapper"><canvas id="requestsChart"></canvas></div>
                    </div>
                    </section>

                    <!-- ANALYTICS -->
                    <section class="report-tab-panel" id="panel-log" role="tabpanel" aria-labelledby="tab-log" <?php echo $active_report_tab !== 'log' ? 'hidden' : ''; ?>>
                    <div class="analytics-card">
                        <!-- â”€â”€ DETAIL TABLE: Student Name | Document | Status â”€â”€ -->
                        <div style="margin-top:28px;">
                            <div style="font-weight:900; font-size:1rem; text-transform:uppercase; border-left:5px solid #000; padding-left:10px; margin-bottom:14px;">
                                Report Log &mdash; <?php echo htmlspecialchars($selected_period_label); ?>
                            </div>

                            <!-- Search / Filter bar -->
                            <div class="search-bar">
                                <input type="text" id="detailSearch" placeholder="Search student name or document...">
                                <select id="statusFilter">
                                    <option value="">All Statuses</option>
                                    <option value="Pending">Pending</option>
                                    <option value="On-Hold">On-Hold</option>
                                    <option value="Ready for Release">Ready for Release</option>
                                    <option value="Released">Released</option>
                                </select>
                            </div>

                            <div style="overflow-x:auto;">
                                <table class="detail-table" id="detailTable">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>Student Name</th>
                                            <th>Document Requested</th>
                                            <th>Purpose</th>
                                            <th>Status</th>
                                            <th>Date</th>
                                        </tr>
                                    </thead>
                                    <tbody id="detailTableBody"></tbody>
                                    <tfoot>
                                        <tr>
                                            <td colspan="2">TOTAL SHOWN</td>
                                        <td colspan="4" id="detailFootCount">0</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                            <div class="detail-pagination" aria-live="polite">
                                <span id="detailResultCount"></span>
                                <div class="pagination-actions">
                                    <button type="button" id="detailPreviousPage">Previous</button>
                                    <span id="detailPageLabel"></span>
                                    <button type="button" id="detailNextPage">Next</button>
                                </div>
                            </div>
                        </div>
                        <!-- END DETAIL TABLE -->
                    </div>
                    </section>
                </div>
            </div>
        </div>

        <script>
            const chartLabels = <?php echo json_encode(array_keys($monthly_data)); ?>;
            const monthlyData = <?php echo json_encode(array_values($monthly_data)); ?>;
            const reportPeriod = <?php echo json_encode($chart_request_label); ?>;
            const chartColors = {
                'Diploma': '#8f1019',
                'TOR': '#f4a51c',
                'COG': '#9d2630',
                'COE': '#c97b83',
                'Honorable Dismissal': '#71666a',
                'GWA': '#650912',
                'Grade Sheet': '#b94b54',
                'Enrollment Form': '#d8a43a',
                'Authentication': '#a43a31',
                'Other': '#9e9693'
            };

            const badgeMap = {
                'Pending':           'badge-pending',
                'On-Hold':           'badge-onhold',
                'Ready for Release': 'badge-ready',
                'Released':          'badge-released',
            };

            // â”€â”€ Request tables â”€â”€
            let allDetailRows = <?php echo $detail_json; ?> || [];
            const rowsPerPage = 10;
            const htmlEscape = value => String(value ?? '').replace(/[&<>"']/g, char => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
            }[char]));
            const getRequestStatus = row => row.status || 'On-Hold';
            const getRequestPurpose = row => {
                const match = (row.purpose || '').match(/\|\s*Purpose:\s*(.+)$/i);
                return match ? match[1].trim() : (row.purpose || '\u2014');
            };
            function renderDetailTable(rows) {
                const tbody = document.getElementById('detailTableBody');
                const pageCount = Math.max(1, Math.ceil(rows.length / rowsPerPage));
                detailCurrentPage = Math.min(detailCurrentPage, pageCount);
                const pageRows = rows.slice((detailCurrentPage - 1) * rowsPerPage, detailCurrentPage * rowsPerPage);
                tbody.innerHTML = pageRows.length ? pageRows.map((row, index) => {
                    const status = getRequestStatus(row);
                    const badge = badgeMap[status] || '';
                    const dateStr = row.request_date ? row.request_date.substring(0, 10) : '\u2014';
                    return `<tr>
                        <td>${(detailCurrentPage - 1) * rowsPerPage + index + 1}</td>
                        <td>${htmlEscape(row.student_name || '\u2014')}</td>
                        <td>${htmlEscape(row.document || '\u2014')}</td>
                        <td>${htmlEscape(getRequestPurpose(row))}</td>
                        <td><span class="status-badge ${badge}">${htmlEscape(status)}</span></td>
                        <td>${htmlEscape(dateStr)}</td>
                    </tr>`;
                }).join('') : '<tr><td class="empty-table-message" colspan="6">No requests match your search.</td></tr>';
                document.getElementById('detailFootCount').textContent = rows.length + ' record(s)';
                document.getElementById('detailResultCount').textContent = `Showing ${rows.length ? (detailCurrentPage - 1) * rowsPerPage + 1 : 0}\u2013${Math.min(detailCurrentPage * rowsPerPage, rows.length)} of ${rows.length} requests`;
                document.getElementById('detailPageLabel').textContent = `Page ${detailCurrentPage} of ${pageCount}`;
                document.getElementById('detailPreviousPage').disabled = detailCurrentPage <= 1;
                document.getElementById('detailNextPage').disabled = detailCurrentPage >= pageCount;
            }

            let detailCurrentPage = 1;

            function filterDetail() {
                const q      = document.getElementById('detailSearch').value.trim().toLocaleLowerCase();
                const status = document.getElementById('statusFilter').value;
                const filtered = allDetailRows.filter(r => {
                    const searchable = [r.student_name, r.document, r.purpose, r.request_date].join(' ').toLocaleLowerCase();
                    const matchQ = !q || searchable.includes(q);
                    const matchS = !status || getRequestStatus(r) === status;
                    return matchQ && matchS;
                });
                renderDetailTable(filtered);
            }

            document.getElementById('detailSearch').addEventListener('input', () => { detailCurrentPage = 1; filterDetail(); });
            document.getElementById('statusFilter').addEventListener('change', () => { detailCurrentPage = 1; filterDetail(); });
            document.getElementById('detailPreviousPage').addEventListener('click', () => { detailCurrentPage--; filterDetail(); });
            document.getElementById('detailNextPage').addEventListener('click', () => { detailCurrentPage++; filterDetail(); });
            renderDetailTable(allDetailRows);

            // Switch report sections without submitting the shared filter form.
            const reportTabs = Array.from(document.querySelectorAll('.report-tab-button'));
            function activateReportTab(tab, moveFocus = false) {
                reportTabs.forEach(button => {
                    const selected = button === tab;
                    button.setAttribute('aria-selected', selected ? 'true' : 'false');
                    button.tabIndex = selected ? 0 : -1;
                    document.getElementById(button.getAttribute('aria-controls')).hidden = !selected;
                });
                document.getElementById('activeReportTabInput').value = tab.id.replace('tab-', '');
                // Keep the selected tab in the URL so a refresh restores this view.
                if (window.history && window.history.replaceState) {
                    const currentUrl = new URL(window.location.href);
                    currentUrl.searchParams.set('report_tab', tab.id.replace('tab-', ''));
                    window.history.replaceState({}, document.title, currentUrl.pathname + currentUrl.search + currentUrl.hash);
                }
                if (moveFocus) tab.focus();
                if (tab.id === 'tab-operations' && typeof chart !== 'undefined') {
                    requestAnimationFrame(() => { chart.resize(); chart.update('none'); });
                }
            }
            reportTabs.forEach((tab, index) => {
                tab.addEventListener('click', () => activateReportTab(tab));
                tab.addEventListener('keydown', event => {
                    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
                    event.preventDefault();
                    const direction = event.key === 'ArrowRight' ? 1 : -1;
                    activateReportTab(reportTabs[(index + direction + reportTabs.length) % reportTabs.length], true);
                });
            });

            // â”€â”€ Chart â”€â”€ 
            const ctx = document.getElementById('requestsChart').getContext('2d');
            const chart = new Chart(ctx, {
                type: 'bar',
                data: { labels: chartLabels, datasets: [{
                    label: reportPeriod,
                    data: monthlyData,
                    backgroundColor: chartLabels.map(label => {
                        if (chartColors[label] !== undefined) {
                            return chartColors[label];
                        }
                        return chartColors['Other'] || '#9e9693';
                    }),
                    borderColor: '#fff', borderWidth: 1.5, borderRadius: 3, borderSkipped: false
                }] },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    plugins: {
                        legend: { display: true, labels: { font: { weight: '600' }, color: '#30262a', boxWidth: 14, padding: 15 } },
                        tooltip: { backgroundColor: '#650912', titleColor: '#fff', bodyColor: '#fff', borderColor: '#8f1019', borderWidth: 1, padding: 10, titleFont: { weight: '600' }, callbacks: { label: ctx => `${ctx.label}: ${ctx.raw} request${ctx.raw === 1 ? '' : 's'}` } }
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { font: { weight: '600' }, color: '#30262a', minRotation: 0, maxRotation: 0, autoSkip: false } },
                        y: { beginAtZero: true, grid: { color: '#e8dfdc' }, ticks: { font: { weight: '600' }, color: '#71666a', stepSize: 1, precision: 0 } }
                    }
                }
            });

            // Sidebar
            const burgerInput = document.getElementById('label-check');
            const sidebar     = document.getElementById('sidebar');
            const closeBtn    = document.querySelector('.close-sidebar');
            burgerInput.addEventListener('change', function() { this.checked ? sidebar.classList.add('active') : sidebar.classList.remove('active'); });
            if(closeBtn){ closeBtn.addEventListener('click', function(e){ e.preventDefault(); sidebar.classList.remove('active'); burgerInput.checked=false; }); }

            function resetFab() { document.getElementById('floating-burger-input').checked = false; }

            function removeRightExportGutter(canvas) {
                const context = canvas.getContext('2d', { willReadFrequently: true });
                const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
                const sampleStep = 4;
                const sampleCount = Math.ceil(canvas.height / sampleStep);

                // The report card's last border is a continuous black line. If a
                // canvas gutter exists after it, crop only that trailing gutter.
                for (let x = canvas.width - 1; x >= Math.floor(canvas.width * 0.7); x--) {
                    let blackSamples = 0;
                    for (let y = 0; y < canvas.height; y += sampleStep) {
                        const offset = (y * canvas.width + x) * 4;
                        if (pixels[offset] < 25 && pixels[offset + 1] < 25 && pixels[offset + 2] < 25 && pixels[offset + 3] > 200) {
                            blackSamples++;
                        }
                    }

                    if (blackSamples / sampleCount >= 0.88) {
                        const croppedWidth = Math.min(canvas.width, x + 3);
                        if (croppedWidth < canvas.width) {
                            const cropped = document.createElement('canvas');
                            cropped.width = croppedWidth;
                            cropped.height = canvas.height;
                            cropped.getContext('2d').drawImage(canvas, 0, 0);
                            return cropped;
                        }
                        break;
                    }
                }

                return canvas;
            }

            function getActiveReportPanel() {
                const activeTab = document.querySelector('.report-tab-button[aria-selected="true"]');
                return activeTab ? document.getElementById(activeTab.getAttribute('aria-controls')) : null;
            }

            function getActiveReportName() {
                const activeTab = document.querySelector('.report-tab-button[aria-selected="true"]');
                const labels = {
                    'tab-operations': 'Operational_Summary',
                    'tab-log': 'Report_Log'
                };
                return activeTab ? (labels[activeTab.id] || 'System_Report') : 'System_Report';
            }

            // Crop to drawn content and add equal white margins on every side.
            function cropToContentWithMargin(canvas, marginPx = 24) {
                const ctx = canvas.getContext('2d', { willReadFrequently: true });
                const { width, height } = canvas;
                const data = ctx.getImageData(0, 0, width, height).data;
                const isInk = i => !(data[i] > 245 && data[i + 1] > 245 && data[i + 2] > 245) && data[i + 3] > 20;

                let top = height, left = width, right = 0, bottom = 0;
                for (let y = 0; y < height; y++) {
                    for (let x = 0; x < width; x++) {
                        if (isInk((y * width + x) * 4)) {
                            if (x < left) left = x;
                            if (x > right) right = x;
                            if (y < top) top = y;
                            if (y > bottom) bottom = y;
                        }
                    }
                }
                if (right <= left || bottom <= top) return canvas;

                const cw = right - left + 1;
                const ch = bottom - top + 1;
                const out = document.createElement('canvas');
                out.width = cw + marginPx * 2;
                out.height = ch + marginPx * 2;
                const octx = out.getContext('2d');
                octx.fillStyle = '#fff';
                octx.fillRect(0, 0, out.width, out.height);
                octx.drawImage(canvas, left, top, cw, ch, marginPx, marginPx, cw, ch);
                return out;
            }

            // Adds white padding below the report so the final content is not clipped.
            function addExportBottomPadding(canvas, scale = 1) {
                const pad = Math.round(17 * scale);
                const out = document.createElement('canvas');
                out.width = canvas.width;
                out.height = canvas.height + pad;
                const context = out.getContext('2d');
                context.fillStyle = '#fff';
                context.fillRect(0, 0, out.width, out.height);
                context.drawImage(canvas, 0, 0);
                return out;
            }

            async function captureActiveReport() {
                const target = getActiveReportPanel();
                if (!target) throw new Error('No active report tab was found.');
                target.classList.add('exporting');

                try {
                    const chartWrapper = target.querySelector('.chart-wrapper');
                    if (chartWrapper && typeof chart !== 'undefined') {
                        chart.resize(chartWrapper.clientWidth, chartWrapper.clientHeight);
                        chart.update('none');
                    }
                    await new Promise(resolve => requestAnimationFrame(resolve));
                    if (document.fonts && document.fonts.ready) await document.fonts.ready;
                    const rect = target.getBoundingClientRect();
                    const captureWidth = Math.ceil(rect.width);
                    let contentBottom = rect.height;
                    target.querySelectorAll('*').forEach(el => {
                        const elementRect = el.getBoundingClientRect();
                        if (elementRect.height > 0) contentBottom = Math.max(contentBottom, elementRect.bottom - rect.top);
                    });
                    const captureHeight = Math.ceil(Math.max(target.scrollHeight, rect.height, contentBottom) + 24);
                    const scale = Math.max(0.5, Math.min(2, 16000 / captureWidth, 16000 / captureHeight));
                    const canvas = await html2canvas(target, {
                        backgroundColor: '#ffffff',
                        scale,
                        useCORS: true,
                        width: captureWidth,
                        height: captureHeight,
                        windowWidth: captureWidth,
                        windowHeight: captureHeight + 40,
                        scrollX: 0,
                        scrollY: -window.scrollY
                    });
                    return cropToContentWithMargin(canvas, Math.round(24 * scale));
                } finally {
                    target.classList.remove('exporting');
                }
            }

            document.getElementById('btnDownloadPdf').addEventListener('click', async function() {
                resetFab();
                try {
                    const canvas = await captureActiveReport();
                    const { jsPDF } = window.jspdf;
                    const pdf = new jsPDF('portrait', 'mm', 'a4');
                    const pageW = pdf.internal.pageSize.getWidth();
                    const pageH = pdf.internal.pageSize.getHeight();
                    const margin = 10;
                    const printableW = pageW - (margin * 2);
                    const printableH = pageH - (margin * 2);
                    const fit = Math.min(printableW / canvas.width, printableH / canvas.height);
                    const imageW = canvas.width * fit;
                    const imageH = canvas.height * fit;
                    const x = (pageW - imageW) / 2;
                    const y = margin;
                    pdf.addImage(canvas.toDataURL('image/png'), 'PNG', x, y, imageW, imageH, undefined, 'FAST');
                    pdf.save(`StudentDocuFlow_${getActiveReportName()}.pdf`);
                } catch (error) {
                    console.error('Unable to export the active report as PDF.', error);
                    alert('Unable to export this report. Please try again.');
                }
            });

            document.getElementById('btnDownloadPng').addEventListener('click', async function() {
                resetFab();
                try {
                    const canvas = await captureActiveReport();
                    const link = document.createElement('a');
                    link.download = `StudentDocuFlow_${getActiveReportName()}.png`;
                    link.href = canvas.toDataURL('image/png');
                    link.click();
                } catch (error) {
                    console.error('Unable to export the active report as PNG.', error);
                    alert('Unable to export this report. Please try again.');
                }
            });

            document.getElementById('btnPrint').addEventListener('click', async function() {
                resetFab();
                // Open synchronously so the browser does not block the print window.
                const printWindow = window.open('', '_blank');
                if (!printWindow) {
                    alert('Please allow pop-ups to print the report.');
                    return;
                }

                try {
                    const canvas = await captureActiveReport();
                    const imageData = canvas.toDataURL('image/png');
                    const reportName = getActiveReportName();
                    const pageSize = '210mm 297mm';
                    const maxImageWidth = '198mm';
                    const maxImageHeight = '285mm';
                    printWindow.document.write(`<!doctype html>
                        <html><head><title>${reportName.replaceAll('_', ' ')}</title>
                        <style>
                            @page { size: ${pageSize}; margin: 6mm; }
                            html, body { margin: 0; padding: 0; width: 100%; background: #fff; }
                            body { display: block; }
                            img { display: block; width: 100%; max-width: ${maxImageWidth}; max-height: ${maxImageHeight}; height: auto; margin: 0 auto; object-fit: contain; object-position: top center; }
                        </style></head><body><img src="${imageData}" alt="${reportName.replaceAll('_', ' ')}"></body></html>`);
                    printWindow.document.close();
                    printWindow.onload = function() {
                        printWindow.focus();
                        printWindow.print();
                    };
                } catch (error) {
                    printWindow.close();
                    console.error('Unable to print the active report.', error);
                    alert('Unable to prepare this report for printing. Please try again.');
                }
            });
        </script>
    </body>
    </html>
