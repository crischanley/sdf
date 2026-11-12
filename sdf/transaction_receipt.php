<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
    header("Location: login.php");
    exit();
}

$showDeleteSuccess = (isset($_GET['delete']) && $_GET['delete'] === 'success');
$selectedDateFrom = trim((string)($_GET['date_from'] ?? ''));
$selectedDateTo = trim((string)($_GET['date_to'] ?? ''));
$isValidDate = static function ($value) {
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
};
if (!$isValidDate($selectedDateFrom)) $selectedDateFrom = '';
if (!$isValidDate($selectedDateTo)) $selectedDateTo = '';
$selectedDocument = trim($_GET['document'] ?? 'all');
$activeTransactionTab = trim((string)($_GET['transaction_tab'] ?? 'summary'));
if (!in_array($activeTransactionTab, ['summary', 'transactions'], true)) {
    $activeTransactionTab = 'summary';
}
$documentPatterns = sdf_request_document_patterns();
$documentOptions = array_keys($documentPatterns);
if ($selectedDocument !== '' && $selectedDocument !== 'all' && !isset($documentPatterns[$selectedDocument])) {
    $selectedDocument = 'all';
}
$hasActiveFilters = true;
$processedDateSql = "COALESCE(t.payment_date, t.released_at, t.ready_at, t.created_at, r.request_date)";
$whereParts = [];
if ($selectedDateFrom !== '') $whereParts[] = "$processedDateSql >= '" . $conn->real_escape_string($selectedDateFrom) . " 00:00:00'";
if ($selectedDateTo !== '') $whereParts[] = "$processedDateSql < DATE_ADD('" . $conn->real_escape_string($selectedDateTo) . "', INTERVAL 1 DAY)";
if ($selectedDocument !== '' && $selectedDocument !== 'all') {
    $whereParts[] = "t.document LIKE '" . $conn->real_escape_string($documentPatterns[$selectedDocument]) . "'";
}
$whereSql = $whereParts ? 'WHERE ' . implode(' AND ', $whereParts) : '';

if(isset($_POST['bulk_delete']) && $_POST['bulk_delete'] === "1"){
    $ids = $_POST['selected_transactions'] ?? [];
    if(!empty($ids)){
        $id_list = implode(',', array_map('intval', $ids));
        $conn->query("DELETE FROM transactions WHERE transaction_id IN ($id_list)");
        $returnTab = trim((string)($_POST['transaction_tab'] ?? 'summary'));
        if (!in_array($returnTab, ['summary', 'transactions'], true)) $returnTab = 'summary';
        header("Location: transaction_receipt.php?delete=success&transaction_tab=" . urlencode($returnTab));
        exit();
    }
}

$statsSql = "
    SELECT
        COUNT(*) AS total_transactions,
        SUM(CASE WHEN UPPER(t.status)='PENDING' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN UPPER(t.status)='VERIFIED' THEN 1 ELSE 0 END) AS verified,
        COALESCE(SUM(CASE WHEN UPPER(TRIM(t.status)) = 'PAID' AND t.amount > 0 THEN t.amount ELSE 0 END),0) AS collected_amount
    FROM transactions t
    LEFT JOIN requests r ON t.request_id = r.request_id
    $whereSql
";
$statsRow = $hasActiveFilters ? $conn->query($statsSql)->fetch_assoc() : [];
$stats = [
    'total_transactions' => (int)($statsRow['total_transactions'] ?? 0),
    'pending'            => (int)($statsRow['pending'] ?? 0),
    'verified'           => (int)($statsRow['verified'] ?? 0),
    'collected_amount'   => (float)($statsRow['collected_amount'] ?? 0),
];

$reportRows = [];
if ($selectedDocument === '' || $selectedDocument === 'all') {
    $summaryDocumentPatterns = $documentPatterns;
} else {
    $summaryDocumentPatterns = [$selectedDocument => $documentPatterns[$selectedDocument]];
}
if ($hasActiveFilters) {
    $summaryDateFilters = [];
    if ($selectedDateFrom !== '') $summaryDateFilters[] = "$processedDateSql >= '" . $conn->real_escape_string($selectedDateFrom) . " 00:00:00'";
    if ($selectedDateTo !== '') $summaryDateFilters[] = "$processedDateSql < DATE_ADD('" . $conn->real_escape_string($selectedDateTo) . "', INTERVAL 1 DAY)";
    $summaryDateFilterSql = $summaryDateFilters ? 'AND ' . implode(' AND ', $summaryDateFilters) : '';
    $reportRes = $conn->query("
        SELECT
            t.transaction_id,
            t.document,
            t.amount,
            t.status,
            DATE_FORMAT($processedDateSql, '%M') AS month_name,
            DATE_FORMAT($processedDateSql, '%Y-%m') AS month_value
        FROM transactions t
        LEFT JOIN requests r ON t.request_id = r.request_id
        WHERE $processedDateSql IS NOT NULL
        $summaryDateFilterSql
    ");

    $summaryData = [];
    $selectedDocumentAmount = 0.00;
    if ($reportRes) {
        while ($transaction = $reportRes->fetch_assoc()) {
            $monthValue = (string)$transaction['month_value'];
            $monthName = (string)$transaction['month_name'];
            $transactionCategories = [];

            $lineItems = sdf_get_document_line_items(explode(',', (string)$transaction['document']));
            $regularAmount = array_sum(array_column($lineItems, 'amount'));
            $enrollmentFormAmount = 0.00;
            foreach ($lineItems as $lineItem) {
                if (strcasecmp(trim((string)$lineItem['document']), 'Enrollment Form') === 0) {
                    $enrollmentFormAmount += (float)$lineItem['amount'];
                }
            }

            // A free Enrollment Form is stored as a lower transaction amount.
            // In that case, show the Enrollment Form line as PHP 0.00 instead of
            // rebuilding it from the regular PHP 30 price map.
            $isFreeEnrollmentForm = $enrollmentFormAmount > 0
                && abs((float)$transaction['amount'] - ($regularAmount - $enrollmentFormAmount)) < 0.005;

            foreach ($lineItems as $item) {
                $documentLabel = sdf_document_report_category($item);
                if (!isset($summaryDocumentPatterns[$documentLabel])) {
                    continue;
                }

                if (!isset($summaryData[$monthValue][$documentLabel])) {
                    $summaryData[$monthValue][$documentLabel] = [
                        'month_name' => $monthName,
                        'month_value' => $monthValue,
                        'document_name' => $documentLabel,
                        'transaction_count' => 0,
                        'collected_amount' => 0.00,
                    ];
                }

                // A document has one transaction count even when it has several copies.
                $transactionCategories[$documentLabel] = true;
                // Only completed payments count as collected. Verified amounts
                // remain visible in the log but are not yet part of collections.
                if (strtoupper(trim((string)$transaction['status'])) === 'PAID') {
                    $lineAmount = $isFreeEnrollmentForm
                        && strcasecmp(trim((string)$item['document']), 'Enrollment Form') === 0
                        ? 0.00
                        : (float)$item['amount'];
                    $summaryData[$monthValue][$documentLabel]['collected_amount'] += $lineAmount;
                    if ($selectedDocument !== '' && $selectedDocument !== 'all') {
                        $selectedDocumentAmount += $lineAmount;
                    }
                }
            }

            foreach (array_keys($transactionCategories) as $documentLabel) {
                $summaryData[$monthValue][$documentLabel]['transaction_count']++;
            }
        }
    }

    foreach ($summaryData as $monthRows) {
        foreach ($monthRows as $row) {
            $reportRows[] = $row;
        }
    }

    // When a document filter is selected, the card must show that document's
    // line-item total, not the grand total of every matching transaction.
    if ($selectedDocument !== '' && $selectedDocument !== 'all') {
        $stats['collected_amount'] = $selectedDocumentAmount;
    }
}
usort($reportRows, function($a, $b) {
    $monthCompare = strcmp((string)$b['month_value'], (string)$a['month_value']);
    if ($monthCompare !== 0) {
        return $monthCompare;
    }
    return strcmp((string)$a['document_name'], (string)$b['document_name']);
});

$transactions = [];
$sql = "
    SELECT
        t.*,
        r.status AS request_status,
        r.request_date,
        r.receipt_no,
        u.student_id
    FROM transactions t
    LEFT JOIN requests r ON t.request_id = r.request_id
    LEFT JOIN users u ON r.user_id = u.user_id
    $whereSql
    ORDER BY t.transaction_id DESC
";
$res = $hasActiveFilters ? $conn->query($sql) : false;
if($res){
    while($row = $res->fetch_assoc()){
        $transactions[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-unified">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <script defer src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
    <script defer src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <style>
        body.admin-body-layout { background-color: #d1d5db; }
        .sidebar-links a i { margin-right: 12px; width: 20px; text-align: center; font-size: 1.1rem; }
        .sidebar-links a { white-space: nowrap; }
        .exporting .report-filter-panel { display: none !important; }
        .checkbox-col { display: none; width: 60px; text-align: center; }
        .show-selection .checkbox-col { display: table-cell; }
        .receipt-card { background: #fff; border: 5px solid #000; box-shadow: 8px 8px 0 #000; padding: 25px; margin: 30px; }
        .receipt-container { padding: 0 30px 30px; }
        .receipt-table { width: 100%; border-collapse: collapse; background: #fff; margin: 0 auto; }
        .receipt-table th, .receipt-table td { border: 2px solid #000; padding: 12px; text-align: center; font-weight: bold; vertical-align: middle; }
        .receipt-table th { background: #000; color: #fff; text-transform: uppercase; text-align: center !important; }
        .action-btn-brutal { width: 50px; height: 50px; background: #fff; border: 3px solid #000; box-shadow: 4px 4px 0 #000; cursor: pointer; transition: 0.1s; display: inline-flex; align-items: center; justify-content: center; }
        .action-btn-brutal.active-tool { background: #000; color: #fff !important; transform: translate(2px,2px); box-shadow: 0 0 0 #000; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-box { box-sizing: border-box; min-height: 120px; border: 3px solid #000; border-radius: 0; box-shadow: none; padding: 16px; }
        .stat-box h4 { margin: 0 0 8px; text-transform: uppercase; font-size: 0.88rem; }
        .stat-box strong { font-size: 2rem; }
        .report-filter-panel { border: 3px solid #000; box-shadow: 5px 5px 0 #000; padding: 16px; margin-bottom: 24px; background: #f6f6f6; }
        .report-filter-form { display: grid; grid-template-columns: 160px 160px 200px max-content; justify-content: start; column-gap: 24px; row-gap: 14px; align-items: end; }
        .filter-field { display: flex; min-width: 0; flex-direction: column; gap: 7px; }
        .filter-field.date-filter-field { transform: translateY(-10px); }
        .filter-field label { display: block; font-size: 0.78rem; font-weight: 900; line-height: 1.2; text-transform: uppercase; margin: 0; }
        .filter-field select, .filter-field input { box-sizing:border-box; width: 100%; height: 46px; border: 3px solid #000; box-shadow: 3px 3px 0 #000; padding: 10px; font-weight: 800; background: #fff; font-family: inherit; }
        .filter-actions { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; margin-bottom: 9px; }
        .filter-btn { height: 46px; display: inline-flex; align-items: center; border: 3px solid #000; box-shadow: 3px 3px 0 #000; padding: 10px 14px; font-weight: 900; text-transform: uppercase; text-decoration: none; color: #000; background: #70cc72; cursor: pointer; font-family: inherit; }
        .filter-btn.secondary { background: #fff; }
        .filter-btn.secondary {
            height: 46px;
            justify-content: center;
            border: 1px solid #e8dfdc;
            border-radius: 7px;
            padding: 8px 12px;
            color: #650912;
            box-shadow: none;
            font-weight: 650;
            text-transform: none;
        }
        @media (max-width: 680px) { .report-filter-form { grid-template-columns: 1fr; } .filter-actions { justify-content: flex-start; padding-top: 0; } }
        .report-section-title { margin: 26px 0 14px; text-transform: uppercase; font-weight: 900; border-left: 6px solid #000; padding-left: 10px; }
        /* Section titles are labels; keep them free of the global rounded panel treatment. */
        body.admin-body-layout .receipt-card .report-section-title {
            border: 0 !important;
            border-left: 6px solid #000 !important;
            border-radius: 0 !important;
            background: transparent !important;
            box-shadow: none !important;
        }
        .transaction-report-tabs { display:flex; flex-wrap:wrap; gap:10px; margin:0 0 22px; padding:0 0 8px; border-bottom:3px solid #000; }
        .transaction-report-tab { flex:1 1 220px; min-height:46px; padding:10px 16px; border:3px solid #000; background:#fff; color:#000; font-family:inherit; font-size:.9rem; font-weight:900; text-transform:uppercase; cursor:pointer; box-shadow:4px 4px 0 #000; }
        .transaction-report-tab[aria-selected="true"] { background:#000; color:#fff; box-shadow:none; }
        .transaction-tab-panel[hidden] { display:none !important; }
        @media (max-width:640px) { .transaction-report-tabs { gap:8px; } .transaction-report-tab { flex-basis:100%; text-align:left; } }
        .status-pill-admin { display: inline-block; padding: 6px 12px; border: 2px solid #000; text-transform: uppercase; font-size: 0.78rem; font-weight: 900; }
        .status-pending { background: #ffeb3b; color: #000; }
        .status-paid { background: #62c2e4; color: #000; }
        .status-verified { background: #70cc72; color: #000; }
        .status-on-hold { background: #f44336; color: #fff; }
        .status-ready-for-release { background: #9c27b0; color: #fff; }
        .status-released { background: #2196f3; color: #fff; }
        #loading-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255,255,255,0.85); display: none; flex-direction: column; justify-content: center; align-items: center; z-index: 40000; }
        .loader { width: 48px; height: 48px; display: inline-block; position: relative; border: 3px solid; border-color: #000 #0000 #000 #0000; border-radius: 50% !important; box-sizing: border-box; animation: 1s rotate linear infinite; }
        .loader::before, .loader::after { content: ''; top: 0; left: 0; position: absolute; border: 10px solid transparent; border-bottom-color: #000; transform: translate(-10px, 19px) rotate(-35deg); }
        .loader::after { border-color: #000 #0000 #0000 #0000; transform: translate(32px, 3px) rotate(-35deg); }
        @keyframes rotate { 100% { transform: rotate(360deg); } }
        .loader-text { margin-top: 25px; font-weight: 900; text-transform: uppercase; background: #000; color: #fff; padding: 8px 20px; box-shadow: 4px 4px 0 #000; }

        #success-modal-new { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); display: none; justify-content: center; align-items: center; z-index: 50000; }
        .success-card { background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0 #000; padding: 40px; text-align: center; max-width: 400px; width: 90%; animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        @keyframes popIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .circle-wrap { width: 90px; height: 90px; margin: 0 auto 20px; position: relative; }
        .circle-check { width: 90px; height: 90px; }
        .circle-check-bg { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 0; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        .show-check .circle-check-tick { animation: drawTick 0.4s 0.2s ease forwards; }
        @keyframes drawTick { to { stroke-dashoffset: 0; } }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); display: none; align-items: center; justify-content: center; z-index: 3000; }
        .custom-modal { width: 380px; padding: 40px 30px; background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0 #000; text-align: center; animation: popIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        .modal-icon { font-size: 5rem; color: #ff4757; margin-bottom: 15px; }
        .modal-title { font-size: 1.8rem; font-weight: 900; margin-bottom: 10px; text-transform: uppercase; color: #000; }
        .modal-text { font-size: 1rem; font-weight: 700; margin-bottom: 30px; color: #333; }
        .modal-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .btn-yes { background: #ff4757; color: #fff; padding: 12px; border: 3px solid #000; font-weight: 900; cursor: pointer; box-shadow: 4px 4px 0 #000; text-transform: uppercase; transition: 0.1s; }
        .btn-no  { background: #eee; color: #000; padding: 12px; border: 3px solid #000; font-weight: 900; cursor: pointer; box-shadow: 4px 4px 0 #000; text-transform: uppercase; transition: 0.1s; }

        .floating-menu-wrapper { position: fixed; right: 34px; bottom: 34px; width: 88px; height: 88px; z-index: 999; }
        .floating-menu { position: relative; width: 88px; height: 88px; }
        .menu-open { display: none; }
        .menu-open-button, .menu-item { width: 84px; height: 84px; border-radius: 999px; position: absolute; right: 0; bottom: 0; border: 3px solid #000; box-shadow: 5px 5px 0 #000; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: transform 0.25s ease, box-shadow 0.25s ease, opacity 0.25s ease, background 0.25s ease; }
        .menu-open-button { background: #fff; cursor: pointer; z-index: 3; }
        .menu-item { opacity: 0; pointer-events: none; color: #000; font-size: 1rem; font-weight: 800; }
        .menu-item-content { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px; text-transform: uppercase; letter-spacing: 0.04em; line-height: 1; }
        .menu-item-content span { font-size: 0.68rem; }
        .menu-text { background: #62c2e4; }
        .menu-excel { background: #70cc72; }
        .menu-pdf { background: #fe4365; }
        .menu-print { background: #fff; }
        .menu-open:checked + .menu-open-button .line-1 { transform: translate(-50%,-50%) rotate(45deg); }
        .menu-open:checked + .menu-open-button .line-2 { transform: translate(-50%,-50%) scaleX(0.15); opacity: 0; }
        .menu-open:checked + .menu-open-button .line-3 { transform: translate(-50%,-50%) rotate(-45deg); }
        .menu-open:checked ~ .menu-item { opacity: 1; pointer-events: auto; }
        .floating-menu-wrapper, .floating-menu { overflow: visible; }
        .menu-item { position: absolute; }
        .menu-open:checked ~ .menu-item:nth-child(3),
        .floating-menu:hover .menu-item:nth-child(3),
        .floating-menu:focus-within .menu-item:nth-child(3) { transform: translateY(-72px); }
        .menu-open:checked ~ .menu-item:nth-child(4),
        .floating-menu:hover .menu-item:nth-child(4),
        .floating-menu:focus-within .menu-item:nth-child(4) { transform: translateY(-144px); }
        .menu-open:checked ~ .menu-item:nth-child(5),
        .floating-menu:hover .menu-item:nth-child(5),
        .floating-menu:focus-within .menu-item:nth-child(5) { transform: translateY(-216px); }
        .menu-open:checked ~ .menu-item:nth-child(6),
        .floating-menu:hover .menu-item:nth-child(6),
        .floating-menu:focus-within .menu-item:nth-child(6) { transform: translateY(-288px); }
        .floating-menu:hover .menu-item,
        .floating-menu:focus-within .menu-item { opacity: 1; pointer-events: auto; }
        html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(3),
        html body.admin-body-layout .floating-menu:hover .menu-item:nth-child(3),
        html body.admin-body-layout .floating-menu:focus-within .menu-item:nth-child(3) { transform: translateY(-72px); }
        html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(4),
        html body.admin-body-layout .floating-menu:hover .menu-item:nth-child(4),
        html body.admin-body-layout .floating-menu:focus-within .menu-item:nth-child(4) { transform: translateY(-144px); }
        html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(5),
        html body.admin-body-layout .floating-menu:hover .menu-item:nth-child(5),
        html body.admin-body-layout .floating-menu:focus-within .menu-item:nth-child(5) { transform: translateY(-216px); }
        html body.admin-body-layout .floating-menu .menu-open:checked ~ .menu-item:nth-child(6),
        html body.admin-body-layout .floating-menu:hover .menu-item:nth-child(6),
        html body.admin-body-layout .floating-menu:focus-within .menu-item:nth-child(6) { transform: translateY(-288px); }
        .menu-item::after {
            content: attr(title);
            position: absolute;
            right: calc(100% + 10px);
            top: 50%;
            transform: translate(6px, -50%);
            padding: 8px 11px;
            border: 1px solid #e6d8d4;
            border-radius: 6px;
            background: #fff;
            color: #650912;
            font-size: .76rem;
            font-weight: 800;
            line-height: 1.2;
            white-space: nowrap;
            opacity: 0;
            pointer-events: none;
            transition: opacity .15s ease, transform .15s ease;
        }
        .menu-item:hover::after,
        .menu-item:focus-visible::after { opacity: 1; transform: translate(0, -50%); }
        .menu-lines { position: relative; width: 32px; height: 24px; }
        .menu-lines .lines { width: 28px; height: 4px; background: #000; border-radius: 999px; position: absolute; left: 50%; top: 50%; transition: transform 0.25s ease, opacity 0.25s ease; }
        .menu-lines .line-1 { transform: translate(-50%,-12px); }
        .menu-lines .line-2 { transform: translate(-50%,-50%); }
        .menu-lines .line-3 { transform: translate(-50%, 8px); }

        @media (max-width: 640px) {
            .receipt-container { padding: 0 14px 22px; }
            .receipt-card { margin: 18px 0; padding: 18px 14px; }
            .receipt-card h3 { font-size: 1.15rem; }
            .receipt-card p { font-size: .9rem; line-height: 1.45; }
            .report-filter-panel { padding: 14px; margin-bottom: 20px; }
            .report-filter-form { gap: 14px; }
            .filter-field label { font-size: .76rem; }
            .filter-field select, .filter-btn { min-height: 44px; font-size: .9rem; }
            .filter-actions { gap: 10px; }
            .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
            .stat-box { min-width: 0; padding: 13px 11px; }
            .stat-box h4 { font-size: .75rem; line-height: 1.3; }
            .stat-box strong { font-size: 1.55rem; overflow-wrap: anywhere; }
            .report-section-title { margin: 22px 0 12px; font-size: .95rem; }
            .receipt-table { font-size: .78rem; }
            .receipt-table th, .receipt-table td { padding: 9px 7px; }
            .floating-menu-wrapper { right: 16px; bottom: 18px; transform: scale(.78); transform-origin: bottom right; }
        }

       @media print {
    .sidebar, .admin-header, .floating-menu-wrapper, .checkbox-col, .action-btn-brutal, .modal-overlay, .custom-modal,
    .transaction-report-tabs, .report-filter-panel, .stats-grid { display: none !important; }
    body.admin-body-layout { background: #fff !important; }
    .admin-main-content, .receipt-container, .receipt-card { width: 100% !important; max-width: none !important; margin: 0 auto !important; padding: 0 !important; }
    .receipt-card { box-shadow: none !important; border: none !important; }
    .transaction-tab-panel[hidden] { display: none !important; }
    .transaction-tab-panel:not([hidden]) { display: block !important; width: 100% !important; margin: 0 auto !important; }
    .transaction-tab-panel:not([hidden]) .receipt-table { width: 100% !important; table-layout: fixed; margin: 0 auto !important; }
    .transaction-tab-panel:not([hidden]) .receipt-table th, .transaction-tab-panel:not([hidden]) .receipt-table td { text-align: center !important; vertical-align: middle !important; overflow-wrap: anywhere; }
    @page { size: landscape; margin: 1cm; }
    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
}
    </style>
</head>
<body class="admin-body-layout">
    <div id="loading-overlay">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text">Deleting Records...</div>
    </div>

    <div id="success-modal-new">
        <div class="success-card">
            <div class="circle-wrap" id="circleWrap">
                <svg class="circle-check" viewBox="0 0 100 100">
                    <circle class="circle-check-bg" cx="50" cy="50" r="45"/>
                    <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
                </svg>
            </div>
            <h2 style="background:#000;color:#fff;padding:5px 15px;display:inline-block;box-shadow:4px 4px 0 #2ecc71;font-weight:900;">Successful</h2>
            <p style="font-weight:bold;margin-top:15px;text-transform:uppercase;">Records deleted successfully.</p>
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
            <p style="font-size:0.8rem;font-weight:bold;"><?php echo htmlspecialchars(sdf_format_student_name($_SESSION['user']['name'])); ?></p>
        </div>
        <ul class="sidebar-links">
            <li><a href="admin.php"><i class="fas fa-gauge"></i> Dashboard</a></li>
            <li><a href="student_list.php"><i class="fas fa-user-graduate"></i> Student List</a></li>
            <li><a href="logbook.php"><i class="fas fa-book"></i> E-Logbook</a></li>
            <li><a href="reports.php"><i class="fas fa-file-contract"></i> Reports</a></li>
            <li><a href="transaction_receipt.php" class="active"><i class="fas fa-money-check-dollar"></i> Transaction</a></li>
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
            <h2 class="welcome-text">TRANSACTION</h2>
        </header>

        <div class="receipt-container">
            <div class="receipt-card">
                <div class="card-header-flex" style="display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:20px;flex-wrap:wrap;">
                    <div>
                        <h3 style="text-transform:uppercase;font-weight:900;margin:0;">Transaction Log</h3>
                        <p style="margin:8px 0 0;font-weight:700;">Official record for validation, tracking, and request processing.</p>
                    </div>
                </div>

                <div class="report-filter-panel">
                    <form method="GET" class="report-filter-form">
                        <input type="hidden" name="transaction_tab" id="activeTransactionTabInput" value="<?php echo htmlspecialchars($activeTransactionTab); ?>">
                        <div class="filter-field date-filter-field">
                            <label for="dateFromFilter">Date From</label>
                            <input type="date" name="date_from" id="dateFromFilter" value="<?php echo htmlspecialchars($selectedDateFrom); ?>">
                        </div>
                        <div class="filter-field date-filter-field">
                            <label for="dateToFilter">Date To</label>
                            <input type="date" name="date_to" id="dateToFilter" value="<?php echo htmlspecialchars($selectedDateTo); ?>">
                        </div>
                        <div class="filter-field">
                            <label for="documentFilter">Document Type</label>
                            <select name="document" id="documentFilter">
                                <option value="">Select Document</option>
                                <option value="all" <?php echo $selectedDocument === 'all' ? 'selected' : ''; ?>>All Documents</option>
                                <?php foreach($documentOptions as $documentOption): ?>
                                    <option value="<?php echo htmlspecialchars($documentOption); ?>" <?php echo $selectedDocument === $documentOption ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($documentOption); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filter-actions">
    <button type="submit" class="filter-btn">Filter</button>
    <a href="transaction_receipt.php?document=all&amp;transaction_tab=<?php echo urlencode($activeTransactionTab); ?>" class="filter-btn secondary">View All</a>
</div>
                    </form>
                </div>

                <div class="stats-grid">
                    <div class="stat-box" style="background:#fff;">
                        <h4>Total Transactions</h4>
                        <strong><?php echo $stats['total_transactions']; ?></strong>
                    </div>
                    <div class="stat-box" style="background:#ffeb3b;">
                        <h4>Pending Validation</h4>
                        <strong><?php echo $stats['pending']; ?></strong>
                    </div>
                    <div class="stat-box" style="background:#70cc72;">
                        <h4>Verified</h4>
                        <strong><?php echo $stats['verified']; ?></strong>
                    </div>
                    <div class="stat-box" style="background:#62c2e4;">
                        <h4>Total Amount Collected</h4>
                        <strong>&#8369;<?php echo number_format($stats['collected_amount'], 2); ?></strong>
                    </div>
                </div>

                <div class="transaction-report-tabs" role="tablist" aria-label="Transaction report sections">
                    <button type="button" class="transaction-report-tab" id="tab-monthly-summary" role="tab" aria-selected="<?php echo $activeTransactionTab === 'summary' ? 'true' : 'false'; ?>" aria-controls="panel-monthly-summary" tabindex="<?php echo $activeTransactionTab === 'summary' ? '0' : '-1'; ?>">Monthly Document Summary</button>
                    <button type="button" class="transaction-report-tab" id="tab-generated-transactions" role="tab" aria-selected="<?php echo $activeTransactionTab === 'transactions' ? 'true' : 'false'; ?>" aria-controls="panel-generated-transactions" tabindex="<?php echo $activeTransactionTab === 'transactions' ? '0' : '-1'; ?>">Generated Transaction List</button>
                </div>

                <section class="transaction-tab-panel" id="panel-monthly-summary" role="tabpanel" aria-labelledby="tab-monthly-summary" <?php echo $activeTransactionTab !== 'summary' ? 'hidden' : ''; ?>>
                <div class="report-section-title">Monthly Document Summary</div>
                <div class="receipt-table-wrap" style="overflow-x:auto;margin-bottom:24px;">
                    <table class="receipt-table" id="summaryTable">
                        <thead>
                            <tr>
                                <th>Month & Year</th>
                                <th>Document</th>
                                <th>No. of Copies</th>
                                <th>Total Amount Collected</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(!empty($reportRows)): ?>
                                <?php foreach($reportRows as $row): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars(($row['month_name'] ?: 'N/A') . (!empty($row['month_value']) ? ' ' . substr($row['month_value'], 0, 4) : '')); ?></td>
                                        <td><?php echo htmlspecialchars($row['document_name']); ?></td>
                                        <td><?php echo (int)$row['transaction_count']; ?></td>
                                        <td>&#8369;<?php echo number_format((float)$row['collected_amount'], 2); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="4" style="text-align:center;">No summary records found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                </section>

                <section class="transaction-tab-panel" id="panel-generated-transactions" role="tabpanel" aria-labelledby="tab-generated-transactions" <?php echo $activeTransactionTab !== 'transactions' ? 'hidden' : ''; ?>>
                <div class="report-section-title">Generated Transaction List</div>

                <form id="bulkForm" method="POST">
                    <input type="hidden" name="transaction_tab" id="bulkTransactionTabInput" value="<?php echo htmlspecialchars($activeTransactionTab); ?>">
                    <div class="receipt-table-wrap" style="overflow-x:auto;">
                        <table class="receipt-table" id="transactionTable">
                            <thead>
                                <tr>
                                    <th class="checkbox-col"><input type="checkbox" id="selectAll"></th>
                                    <th>Transaction ID</th>
                                    <th>Receipt No.</th>
                                    <th>Student Name</th>
                                    <th>Student ID</th>
                                    <th>Document</th>
                                    <th>Amount</th>
                                    <th>Transaction Status</th>
                                    <th>Request Status</th>
                                    <th>Processed Date</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if(!empty($transactions)): ?>
                                    <?php $counter = 1; ?>
                                    <?php foreach($transactions as $row): ?>
                                        <?php
                                            $transactionStatus = trim($row['status'] ?: 'Pending');
                                            $transactionStatusKey = strtoupper($transactionStatus);
                                            $requestStatus = $row['request_status'] ?: 'Pending';
                                            $txClass = 'status-' . strtolower(str_replace(' ', '-', $transactionStatus));
                                            $reqClass = 'status-' . strtolower(str_replace(' ', '-', $requestStatus));
                                            $processedDate = $row['payment_date'] ?: ($row['released_at'] ?: ($row['ready_at'] ?: $row['request_date']));
                                        ?>
                                        <tr data-id="<?php echo (int)$row['transaction_id']; ?>">
                                            <td class="checkbox-col">
                                                <input type="checkbox" name="selected_transactions[]" value="<?php echo (int)$row['transaction_id']; ?>" class="user-checkbox">
                                            </td>
                                            <td>#<?php echo $counter++; ?></td>
                                            <td><?php echo htmlspecialchars($row['receipt_no'] ?: 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars(sdf_format_student_name($row['name'])); ?></td>
                                            <td><?php echo htmlspecialchars($row['student_id'] ?: 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars($row['document']); ?></td>
                                            <td>
                                                <?php if ($transactionStatusKey === 'PENDING'): ?>
                                                    -
                                                <?php else: ?>
                                                    &#8369;<?php echo number_format((float)$row['amount'], 2); ?>
                                                <?php endif; ?>
                                            </td>
                                            <td><span class="status-pill-admin <?php echo $txClass; ?>"><?php echo htmlspecialchars($transactionStatus); ?></span></td>
                                            <td><span class="status-pill-admin <?php echo $reqClass; ?>"><?php echo htmlspecialchars($requestStatus); ?></span></td>
                                            <td><?php echo $processedDate ? date('M d, Y | h:i A', strtotime($processedDate)) : 'N/A'; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="10" style="text-align:center;">No transaction records found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <input type="hidden" name="bulk_delete" id="bulkDeleteInput" value="0">
                </form>
                </section>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="waitModal">
        <div class="custom-modal">
            <div class="modal-icon"><i class="fas fa-exclamation-triangle"></i></div>
            <h2 class="modal-title">WAIT!</h2>
            <p class="modal-text" id="modalMessage">Are you sure?</p>
            <div class="modal-btns">
                <button type="button" id="finalConfirmDelete" class="btn-yes">YES</button>
                <button type="button" id="closeModalBtn" class="btn-no">NO</button>
            </div>
        </div>
    </div>

    <div class="floating-menu-wrapper">
        <nav class="floating-menu">
            <input id="floating-burger-input" name="menu-open" class="menu-open" type="checkbox">
            <label for="floating-burger-input" class="menu-open-button">
                <span class="menu-lines"><span class="lines line-1"></span><span class="lines line-2"></span><span class="lines line-3"></span></span>
            </label>
            <a href="javascript:void(0)" class="menu-item menu-pdf" id="btnDownloadPdf" title="Download PDF"><span class="menu-item-content"><i class="fas fa-file-pdf"></i><span>PDF</span></span></a>
            <a href="javascript:void(0)" class="menu-item menu-text" id="btnDownloadText" title="Download Text"><span class="menu-item-content"><i class="fas fa-file-lines"></i><span>Text</span></span></a>
            <a href="javascript:void(0)" class="menu-item menu-excel" id="btnDownloadExcel" title="Download Excel"><span class="menu-item-content"><i class="fas fa-file-excel"></i><span>Excel</span></span></a>
            <a href="javascript:void(0)" class="menu-item menu-print" id="btnPrintHistory" title="Print Table"><span class="menu-item-content"><i class="fas fa-print"></i><span>Print</span></span></a>
        </nav>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.0.js"></script>
    <script>
        const transactionReportTabs = Array.from(document.querySelectorAll('.transaction-report-tab'));
        transactionReportTabs.forEach((tab, index) => {
            tab.addEventListener('click', () => activateTransactionReportTab(tab));
            tab.addEventListener('keydown', event => {
                if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
                event.preventDefault();
                const direction = event.key === 'ArrowRight' ? 1 : -1;
                activateTransactionReportTab(transactionReportTabs[(index + direction + transactionReportTabs.length) % transactionReportTabs.length], true);
            });
        });

        function activateTransactionReportTab(tab, moveFocus = false) {
            transactionReportTabs.forEach(button => {
                const selected = button === tab;
                button.setAttribute('aria-selected', selected ? 'true' : 'false');
                button.tabIndex = selected ? 0 : -1;
                document.getElementById(button.getAttribute('aria-controls')).hidden = !selected;
            });
            const activeTab = tab.id === 'tab-generated-transactions' ? 'transactions' : 'summary';
            document.getElementById('activeTransactionTabInput').value = activeTab;
            document.getElementById('bulkTransactionTabInput').value = activeTab;
            // Keep the selected tab in the URL so a refresh restores this view.
            if (window.history && window.history.replaceState) {
                const currentUrl = new URL(window.location.href);
                currentUrl.searchParams.set('transaction_tab', activeTab);
                window.history.replaceState({}, document.title, currentUrl.pathname + currentUrl.search + currentUrl.hash);
            }
            if (moveFocus) tab.focus();
        }

        $(document).ready(function() {
            let isSelectionMode = false;

            <?php if($showDeleteSuccess): ?>
            (function() {
                const modal = document.getElementById('success-modal-new');
                const circle = document.getElementById('circleWrap');
                modal.style.display = 'flex';
                setTimeout(() => { circle.classList.add('show-check'); }, 150);
                setTimeout(() => { modal.style.display = 'none'; }, 2500);
                // Panatilihin ang transaction_tab at ibang filters habang inaalis ang flash flag.
                if (window.history && window.history.replaceState) {
                    const cleanUrl = new URL(window.location.href);
                    cleanUrl.searchParams.delete('delete');
                    window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
                }
            })();
            <?php endif; ?>

            function cancelSelection() {
                $("body").removeClass("show-selection");
                $("#mainDeleteBtn").removeClass("active-tool");
                $(".user-checkbox").prop('checked', false);
                $("#selectAll").prop('checked', false);
                isSelectionMode = false;
            }

            $("#finalConfirmDelete").on('click', function() {
                $("#waitModal").hide();
                $("#loading-overlay").css("display","flex");
                $("#bulkDeleteInput").val("1");
                $("#bulkForm").submit();
            });

            $("#closeModalBtn").on('click', function() {
                $("#waitModal").hide();
                cancelSelection();
            });

            $("#mainDeleteBtn").on('click', function() {
                if (!isSelectionMode) {
                    $("body").addClass("show-selection");
                    $(this).addClass("active-tool");
                    isSelectionMode = true;
                } else {
                    let checkedCount = $(".user-checkbox:checked").length;
                    if(checkedCount === 0) { cancelSelection(); return; }
                    $("#modalMessage").text("Delete " + checkedCount + " transaction record(s) permanently?");
                    $("#waitModal").css("display","flex");
                }
            });

            $("#selectAll").on('click', function() {
                $(".user-checkbox").prop('checked', $(this).prop('checked'));
            });

            $('#btnPrintHistory').on('click', function() {
                resetFab();
                window.print();
            });

            $('#btnDownloadText').on('click', function() {
                exportTableToTXT();
                resetFab();
            });

            $('#btnDownloadExcel').on('click', function() {
                exportReportToExcel();
                resetFab();
            });

            $('#label-check').on('change', function() {
                $('#sidebar').toggleClass('active', this.checked);
            });

            $('#closeSidebarBtn').on('click', function(e) {
                e.preventDefault();
                $('#sidebar').removeClass('active');
                $('#label-check').prop('checked', false);
            });

            function resetFab() {
                $('#floating-burger-input').prop('checked', false);
            }

            async function captureTransactionCanvas() {
                const target = document.querySelector('.receipt-card');
                if (!target || typeof html2canvas === 'undefined') {
                    return null;
                }

                target.classList.add('exporting');

                const canvas = await html2canvas(target, {
                    backgroundColor: '#ffffff',
                    scale: 2,
                    useCORS: true
                });

                target.classList.remove('exporting');

                return canvas;
            }

            $('#btnDownloadPdf').on('click', async function() {
                resetFab();
                const canvas = await captureTransactionCanvas();
                if (!canvas || !window.jspdf || !window.jspdf.jsPDF) {
                    return;
                }

                const { jsPDF } = window.jspdf;
                const pdf = new jsPDF('p', 'mm', 'a4');
                const pageWidth = pdf.internal.pageSize.getWidth();
                const pageHeight = pdf.internal.pageSize.getHeight();
                const margin = 10;
                const contentWidth = pageWidth - (margin * 2);
                const contentHeight = (canvas.height * contentWidth) / canvas.width;
                const finalHeight = Math.min(contentHeight, pageHeight - (margin * 2));

                pdf.addImage(canvas.toDataURL('image/png'), 'PNG', margin, margin, contentWidth, finalHeight);
                pdf.save('Transaction_Report.pdf');
            });

            function exportTableToTXT() {
                var lines = [];
                lines.push("TRANSACTION REPORT");
                lines.push("Generated: " + new Date().toLocaleString());
                lines.push("Date Range: " + ((document.getElementById('dateFromFilter').value || 'Beginning') + ' to ' + (document.getElementById('dateToFilter').value || 'Today')));
                lines.push("Document: " + ($("#documentFilter option:selected").text().trim() || "Select Document"));
                lines.push("");
                lines.push("SUMMARY");
                document.querySelectorAll("#summaryTable tbody tr").forEach(function(row) {
                    var cols = row.querySelectorAll("td");
                    if (cols.length >= 4) {
                        lines.push(
                            "Month: " + cols[0].innerText.trim() + "\n" +
                            "Document: " + cols[1].innerText.trim() + "\n" +
                            "No. of Transactions: " + cols[2].innerText.trim() + "\n" +
                            "Total Amount Collected: " + cols[3].innerText.trim()
                        );
                        lines.push("------------------------------------------------------------------------");
                    }
                });

                lines.push("");
                lines.push("TRANSACTION LIST");

                document.querySelectorAll("#transactionTable tbody tr").forEach(function(row) {
                    var cols = row.querySelectorAll("td");
                    if (cols.length >= 10) {
                        lines.push(
                            "Transaction ID: " + cols[1].innerText.trim() + "\n" +
                            "Receipt No.: " + cols[2].innerText.trim() + "\n" +
                            "Student: " + cols[3].innerText.trim() + "\n" +
                            "Student ID: " + cols[4].innerText.trim() + "\n" +
                            "Document: " + cols[5].innerText.trim() + "\n" +
                            "Amount: " + cols[6].innerText.trim() + "\n" +
                            "Transaction Status: " + cols[7].innerText.trim() + "\n" +
                            "Request Status: " + cols[8].innerText.trim() + "\n" +
                            "Processed Date: " + cols[9].innerText.trim()
                        );
                        lines.push("------------------------------------------------------------------------");
                    }
                });

                var blob = new Blob([lines.join("\n")], {type:"text/plain"});
                var link = document.createElement("a");
                link.href = URL.createObjectURL(blob);
                link.download = "Transaction_Report.txt";
                link.click();
            }

            function exportReportToExcel() {
                var html = '<html><head><meta charset="UTF-8"></head><body>';
                html += '<h2>Transaction Report</h2>';
                html += '<p><strong>Generated:</strong> ' + escapeHtml(new Date().toLocaleString()) + '</p>';
                html += '<p><strong>Date Range:</strong> ' + escapeHtml((document.getElementById('dateFromFilter').value || 'Beginning') + ' to ' + (document.getElementById('dateToFilter').value || 'Today')) + '</p>';
                html += '<p><strong>Document:</strong> ' + escapeHtml($("#documentFilter option:selected").text().trim() || "Select Document") + '</p>';
                html += '<h3>Monthly Document Summary</h3>';
                html += tableToExcelHtml(document.getElementById('summaryTable'), false);
                html += '<h3>Generated Transaction List</h3>';
                html += tableToExcelHtml(document.getElementById('transactionTable'), true);
                html += '</body></html>';

                var blob = new Blob([html], {type: 'application/vnd.ms-excel'});
                var link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = 'Transaction_Report.xls';
                link.click();
            }

            function tableToExcelHtml(table, skipCheckboxColumn) {
                if (!table) {
                    return '';
                }

                var html = '<table border="1">';
                table.querySelectorAll('tr').forEach(function(row) {
                    html += '<tr>';
                    row.querySelectorAll('th,td').forEach(function(cell, index) {
                        if (skipCheckboxColumn && index === 0) {
                            return;
                        }
                        var tag = cell.tagName.toLowerCase() === 'th' ? 'th' : 'td';
                        html += '<' + tag + '>' + escapeHtml(cell.innerText.trim()) + '</' + tag + '>';
                    });
                    html += '</tr>';
                });
                html += '</table>';
                return html;
            }

            function escapeHtml(value) {
                return String(value)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }
        });
    </script>
</body>
</html>
