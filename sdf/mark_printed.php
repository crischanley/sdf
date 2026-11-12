<?php
session_start();
include "config/db.php";

if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
    http_response_code(403);
    exit();
}

$ids = $_POST['ids'] ?? [];
if(!empty($ids)){
    $id_list = implode(',', array_map('intval', $ids));
    $conn->query("DELETE FROM transactions WHERE transaction_id IN ($id_list)");
}

echo "ok";