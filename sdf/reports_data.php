<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
    http_response_code(403);
    exit();
}

$yr = (int)($_GET['year'] ?? date('Y'));
$include_table = isset($_GET['table']);
$include_detail = isset($_GET['detail']);
$document_patterns = sdf_request_document_patterns();

$chart = [];
foreach ($document_patterns as $label => $like_pattern) {
    $chart[$label] = [];
    $safe_pattern = mysqli_real_escape_string($conn, $like_pattern);

    for ($m = 1; $m <= 12; $m++) {
        $chart[$label][] = (int)$conn->query("SELECT COUNT(*) FROM requests WHERE YEAR(request_date)='$yr' AND MONTH(request_date)='$m' AND document LIKE '$safe_pattern'")->fetch_row()[0];
    }
}

$response = $chart;

if ($include_table) {
    $this_month_num  = (int)date('m');
    $last_month_num  = $this_month_num === 1 ? 12 : $this_month_num - 1;
    $last_month_year = $this_month_num === 1 ? $yr - 1 : $yr;

    $status_list = ['Pending', 'On-Hold', 'Ready for Release', 'Released'];
    $table = [];
    foreach ($status_list as $s) {
        $total      = (int)$conn->query("SELECT COUNT(*) FROM requests WHERE status='$s' AND YEAR(request_date)='$yr'")->fetch_row()[0];
        $this_month = (int)$conn->query("SELECT COUNT(*) FROM requests WHERE status='$s' AND YEAR(request_date)='$yr' AND MONTH(request_date)='$this_month_num'")->fetch_row()[0];
        $last_month = (int)$conn->query("SELECT COUNT(*) FROM requests WHERE status='$s' AND YEAR(request_date)='$last_month_year' AND MONTH(request_date)='$last_month_num'")->fetch_row()[0];
        $table[] = [
            'status'     => $s,
            'total'      => $total,
            'this_month' => $this_month,
            'last_month' => $last_month,
            'trend'      => $this_month - $last_month,
        ];
    }
    $response['table'] = $table;
}

if ($include_detail) {
    $detail = [];
    $res = $conn->query("
        SELECT u.name AS student_name, r.document, r.status, r.request_date
        FROM requests r
        JOIN users u ON r.user_id = u.user_id
        WHERE YEAR(r.request_date) = '$yr'
        ORDER BY r.request_date DESC
    ");

    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $detail[] = $row;
        }
    }

    $response['detail'] = $detail;
}

header('Content-Type: application/json');
echo json_encode($response);
