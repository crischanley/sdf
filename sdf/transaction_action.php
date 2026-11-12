<?php
session_start();
include "config/db.php";
require_once __DIR__ . '/config/elogbook.php';
sdf_ensure_elogbook_schema($conn);

if(!isset($_SESSION['user']) || $_SESSION['user']['user_type'] != 'admin'){
    exit("Unauthorized Access");
}

if(isset($_GET['delete_id'])){
    $t_id = intval($_GET['delete_id']);

    // 1. Kunin muna ang request_id bago burahin ang transaction
    $query = $conn->prepare("SELECT request_id FROM transactions WHERE transaction_id = ?");
    $query->bind_param("i", $t_id);
    $query->execute();
    $result = $query->get_result();
    $data = $result->fetch_assoc();

    if($data) {
        $r_id = $data['request_id'];
        $lockStmt = $conn->prepare('SELECT COUNT(*) AS total FROM logbook WHERE request_id = ? AND acknowledged_at IS NOT NULL');
        $lockStmt->bind_param('i', $r_id);
        $lockStmt->execute();
        $hasAcknowledgement = (int)$lockStmt->get_result()->fetch_assoc()['total'] > 0;
        $lockStmt->close();
        if ($hasAcknowledgement) {
            header('Location: transaction_receipt.php?status=release_locked');
            exit();
        }

        // Simulan ang transaction para kung mag-fail ang isa, hindi matutuloy pareho
        $conn->begin_transaction();

        try {
            // 2. Burahin ang transaction record (Child)
            $stmt1 = $conn->prepare("DELETE FROM transactions WHERE transaction_id = ?");
            $stmt1->bind_param("i", $t_id);
            $stmt1->execute();

            // 3. Burahin ang original request record (Parent)
            // Ginagawa ito para malinis ang database at hindi mag-conflict sa foreign key
            $stmt2 = $conn->prepare("DELETE FROM requests WHERE request_id = ?");
            $stmt2->bind_param("i", $r_id);
            $stmt2->execute();

            $conn->commit();
            header("Location: transaction_receipt.php?status=deleted");
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            header("Location: transaction_receipt.php?status=error");
        }
    } else {
        header("Location: transaction_receipt.php?status=notfound");
    }
}
exit();
