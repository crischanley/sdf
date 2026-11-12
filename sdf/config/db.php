<?php
// Shared input validation for account email and Philippine mobile numbers.
if (!function_exists('sdf_valid_email')) {
    function sdf_valid_email($email) {
        return is_string($email) && trim($email) === $email && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
if (!function_exists('sdf_valid_phone')) {
    function sdf_valid_phone($phone) {
        if (!is_string($phone) || trim($phone) !== $phone || preg_match('/[^0-9+() .-]/', $phone)) return false;
        $digits = preg_replace('/\D/', '', $phone);
        return (strlen($digits) === 11 && substr($digits, 0, 2) === '09') || (strlen($digits) === 12 && substr($digits, 0, 3) === '639');
    }
}
if (!function_exists('sdf_format_student_name')) {
    function sdf_format_student_name($name) {
        $name = trim((string)$name);
        if ($name === '') return '';
        return function_exists('mb_strtoupper')
            ? mb_strtoupper($name, 'UTF-8')
            : strtoupper($name);
    }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db_host = "127.0.0.1";
$db_user = "root";
$db_pass = "";
$db_name = "sdf_db";
$db_ports = [3306, 3307];

$conn = null;
$last_error = null;

foreach ($db_ports as $db_port) {
    try {
        $conn = new mysqli($db_host, $db_user, $db_pass, $db_name, $db_port);
        $conn->set_charset("utf8mb4");
        break;
    } catch (mysqli_sql_exception $e) {
        $last_error = $e;
        $conn = null;
    }
}

if (!$conn) {
    die(
        "Database connection failed. Make sure MySQL is running in XAMPP and the port matches your MySQL config. " .
        "Last error: " . ($last_error ? $last_error->getMessage() : "unknown error")
    );
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

function sdf_column_exists($conn, $table, $column) {
    $table  = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $result = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $result && $result->num_rows > 0;
}

function sdf_public_url($path) {
    $path = trim((string)$path);
    if ($path === '') {
        return '';
    }

    if (preg_match('#^(https?:)?//#i', $path) || str_starts_with($path, 'data:')) {
        return $path;
    }

    $base_path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $normalized = ltrim($path, '/');

    if ($base_path === '' || $base_path === '.') {
        return '/' . $normalized;
    }

    return $base_path . '/' . $normalized;
}

function sdf_receipt_paths($receipt) {
    if (is_array($receipt)) {
        $paths = [];
        foreach ($receipt as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $paths[] = $item;
            }
        }
        return array_values(array_unique($paths));
    }

    $receipt = trim((string)$receipt);
    if ($receipt === '') {
        return [];
    }

    $decoded = json_decode($receipt, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        return sdf_receipt_paths($decoded);
    }

    if (strpos($receipt, "\n") !== false || strpos($receipt, ',') !== false) {
        $parts = preg_split('/[\r\n,]+/', $receipt) ?: [];
        return sdf_receipt_paths($parts);
    }

    return [$receipt];
}

function sdf_receipt_primary_path($receipt) {
    $paths = sdf_receipt_paths($receipt);
    return $paths[0] ?? '';
}

/**
 * Returns the name selected by the student when it is embedded in a receipt
 * storage filename. Older uploads retain their existing filename as fallback.
 */
function sdf_receipt_display_name($path) {
    $filename = basename(trim((string)$path));
    if ($filename === '') {
        return '';
    }

    if (preg_match('/^receipt_\d+_\d+_\d+_\d+__(.+)$/u', $filename, $match) && trim($match[1]) !== '') {
        return $match[1];
    }

    return $filename;
}

/** Returns the Unix upload timestamp embedded in a receipt storage filename. */
function sdf_receipt_upload_timestamp($path) {
    $filename = basename(trim((string)$path));
    if (preg_match('/^receipt_\d+_\d+_(\d{10})_\d+(?:__|\.)/i', $filename, $match)) {
        return (int)$match[1];
    }

    // New uploads preserve the original filename, so use the file's modified
    // time as its upload time when no timestamp exists in the filename.
    $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim(trim((string)$path), "/\\"));
    $base_dir = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts');
    $absolute = realpath(__DIR__ . DIRECTORY_SEPARATOR . $relative);
    if ($base_dir !== false && $absolute !== false) {
        $base_dir = rtrim(str_replace('\\', '/', $base_dir), '/');
        $absolute_normalized = str_replace('\\', '/', $absolute);
        if (str_starts_with($absolute_normalized, $base_dir . '/') && is_file($absolute)) {
            return (int)filemtime($absolute);
        }
    }

    return 0;
}

function sdf_extract_request_id_from_receipt_path($path) {
    $path = basename(trim((string)$path));
    if ($path === '') {
        return 0;
    }

    if (preg_match('/receipt_\d+_(\d+)_/i', $path, $match)) {
        return (int)$match[1];
    }

    return 0;
}

function sdf_transaction_receipt_index($conn) {
    $index = [];
    $result = $conn->query("
        SELECT request_id, receipt
        FROM transactions
        WHERE receipt IS NOT NULL AND receipt <> ''
        ORDER BY transaction_id DESC
    ");

    if (!$result) {
        return $index;
    }

    while ($row = $result->fetch_assoc()) {
        $receipt = sdf_receipt_primary_path($row['receipt'] ?? '');
        if ($receipt === '') {
            continue;
        }

        $request_id = (int)($row['request_id'] ?? 0);
        if ($request_id > 0 && !isset($index[$request_id])) {
            $index[$request_id] = $receipt;
            continue;
        }

        $parsed_request_id = sdf_extract_request_id_from_receipt_path($receipt);
        if ($parsed_request_id > 0 && !isset($index[$parsed_request_id])) {
            $index[$parsed_request_id] = $receipt;
        }
    }

    return $index;
}

function sdf_sync_request_receipts($conn) {
    $result = $conn->query("
        SELECT request_id, receipt
        FROM transactions
        WHERE receipt IS NOT NULL AND receipt <> ''
        ORDER BY transaction_id DESC
    ");

    if (!$result) {
        return;
    }

    while ($row = $result->fetch_assoc()) {
        $receipt = sdf_receipt_primary_path($row['receipt'] ?? '');
        if ($receipt === '') {
            continue;
        }

        $request_id = (int)($row['request_id'] ?? 0);
        if ($request_id <= 0) {
            $request_id = sdf_extract_request_id_from_receipt_path($receipt);
        }

        if ($request_id <= 0) {
            continue;
        }

        $check = $conn->prepare("SELECT receipt FROM requests WHERE request_id = ? LIMIT 1");
        if (!$check) {
            continue;
        }
        $check->bind_param("i", $request_id);
        $check->execute();
        $current = $check->get_result();
        $current_row = $current ? $current->fetch_assoc() : null;
        $check->close();

        if (!$current_row) {
            continue;
        }

        if (!empty($current_row['receipt'])) {
            continue;
        }

        $update = $conn->prepare("UPDATE requests SET receipt = ? WHERE request_id = ? AND (receipt IS NULL OR receipt = '')");
        if ($update) {
            $update->bind_param("si", $receipt, $request_id);
            $update->execute();
            $update->close();
        }
    }
}

function sdf_delete_receipt_files($receipt, $base_dir = null) {
    $paths = sdf_receipt_paths($receipt);
    if (empty($paths)) {
        return;
    }

    $root_dir = $base_dir ?: dirname(__DIR__);
    $receipts_dir = realpath($root_dir . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts');
    if ($receipts_dir === false) {
        return;
    }

    $receipts_dir_norm = rtrim(str_replace('\\', '/', $receipts_dir), '/');

    foreach ($paths as $receipt_path) {
        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim(trim((string)$receipt_path), "/\\"));
        if ($relative === '') {
            continue;
        }

        $absolute = realpath($root_dir . DIRECTORY_SEPARATOR . $relative);
        if ($absolute === false) {
            continue;
        }

        $absolute_norm = str_replace('\\', '/', $absolute);
        if (strpos($absolute_norm, $receipts_dir_norm . '/') !== 0 && $absolute_norm !== $receipts_dir_norm) {
            continue;
        }

        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }
}

function sdf_receipt_files_for_request_id($request_id, $base_dir = null) {
    $request_id = (int)$request_id;
    if ($request_id <= 0) {
        return [];
    }

    $root_dir = $base_dir ?: dirname(__DIR__);
    $receipts_dir = realpath($root_dir . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts');
    if ($receipts_dir === false) {
        return [];
    }

    $pattern = $receipts_dir . DIRECTORY_SEPARATOR . 'receipt_*_' . $request_id . '_*';
    $matches = glob($pattern);
    if ($matches === false) {
        return [];
    }

    $paths = [];
    foreach ($matches as $absolute) {
        if (!is_file($absolute)) {
            continue;
        }
        $paths[] = 'uploads/receipts/' . basename($absolute);
    }

    return array_values(array_unique($paths));
}

function sdf_delete_request_receipt_files($request_id, $receipt_sources = [], $base_dir = null) {
    $combined = [];
    foreach ((array)$receipt_sources as $receipt_source) {
        foreach (sdf_receipt_paths($receipt_source) as $receipt_path) {
            if ($receipt_path !== '') {
                $combined[] = $receipt_path;
            }
        }
    }

    foreach (sdf_receipt_files_for_request_id($request_id, $base_dir) as $receipt_path) {
        if ($receipt_path !== '') {
            $combined[] = $receipt_path;
        }
    }

    $combined = array_values(array_unique($combined));
    sdf_delete_receipt_files($combined, $base_dir);
}

function sdf_receipt_file_exists($receipt, $base_dir = null) {
    $paths = sdf_receipt_paths($receipt);
    if (empty($paths)) {
        return false;
    }

    $root_dir = $base_dir ?: dirname(__DIR__);
    foreach ($paths as $receipt_path) {
        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim(trim((string)$receipt_path), "/\\"));
        if ($relative === '') {
            continue;
        }

        $absolute = realpath($root_dir . DIRECTORY_SEPARATOR . $relative);
        if ($absolute !== false && is_file($absolute)) {
            return true;
        }
    }

    return false;
}

function sdf_normalize_year_level($value) {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }

    $compact = strtolower(preg_replace('/\s+/', ' ', $value));

    $academic_map = [
        '1st' => '1st Year',
        '1st year' => '1st Year',
        '2nd' => '2nd Year',
        '2nd year' => '2nd Year',
        '3rd' => '3rd Year',
        '3rd year' => '3rd Year',
        '4th' => '4th Year',
        '4th year' => '4th Year',
    ];

    if (isset($academic_map[$compact])) {
        return $academic_map[$compact];
    }

    if (preg_match('/^(\d)(st|nd|rd|th)?(?:\s+year)?$/i', $compact, $match)) {
        $suffix_map = [
            '1' => 'st',
            '2' => 'nd',
            '3' => 'rd',
        ];
        $suffix = $suffix_map[$match[1]] ?? 'th';
        return $match[1] . $suffix . ' Year';
    }

    if ($compact === 'graduate' || $compact === 'alumni' || $compact === 'alumni / graduate' || $compact === 'graduate / alumni') {
        return 'Alumni / Graduate';
    }

    return $value;
}

function sdf_column_type($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $result = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    if (!$result || !$result->num_rows) {
        return '';
    }
    $row = $result->fetch_assoc();
    return strtolower((string)($row['Type'] ?? ''));
}

function sdf_ensure_request_schema($conn) {
    $schema_updates = [
        "receipt_no"          => "ALTER TABLE requests ADD COLUMN receipt_no VARCHAR(40) DEFAULT NULL AFTER purpose",
        "receipt"             => "ALTER TABLE requests ADD COLUMN receipt VARCHAR(255) DEFAULT NULL AFTER receipt_no",
        "processing_days"     => "ALTER TABLE requests ADD COLUMN processing_days INT(11) DEFAULT NULL AFTER receipt",
        "expected_release_at" => "ALTER TABLE requests ADD COLUMN expected_release_at DATETIME DEFAULT NULL AFTER processing_days",
        "due_date"            => "ALTER TABLE requests ADD COLUMN due_date DATETIME DEFAULT NULL AFTER expected_release_at",
        "school_last_attended" => "ALTER TABLE requests ADD COLUMN school_last_attended VARCHAR(255) DEFAULT NULL AFTER purpose",
    ];

    foreach ($schema_updates as $column => $sql) {
        if (!sdf_column_exists($conn, 'requests', $column)) {
            $conn->query($sql);
        }
    }

    if (sdf_column_exists($conn, 'requests', 'due_date') && sdf_column_exists($conn, 'requests', 'expected_release_at')) {
        $conn->query("UPDATE requests SET due_date = expected_release_at WHERE due_date IS NULL AND expected_release_at IS NOT NULL");
    }

}

function sdf_ensure_user_schema($conn) {
    $added_school_column = false;
    if (!sdf_column_exists($conn, 'users', 'school_last_attended')) {
        $conn->query("ALTER TABLE users ADD COLUMN school_last_attended VARCHAR(255) DEFAULT NULL AFTER year_level");
        $added_school_column = true;
    }

    // Seed the permanent student value from the most recent saved COG request.
    if ($added_school_column) $conn->query("UPDATE users u
        SET u.school_last_attended = (
            SELECT r.school_last_attended
            FROM requests r
            WHERE r.user_id = u.user_id
              AND r.school_last_attended IS NOT NULL
              AND TRIM(r.school_last_attended) <> ''
            ORDER BY r.request_id DESC
            LIMIT 1
        )
        WHERE (u.school_last_attended IS NULL OR TRIM(u.school_last_attended) = '')
          AND EXISTS (
            SELECT 1 FROM requests r
            WHERE r.user_id = u.user_id
              AND r.school_last_attended IS NOT NULL
              AND TRIM(r.school_last_attended) <> ''
          )");
}

function sdf_ensure_transaction_schema($conn) {
    $schema_updates = [
        "status" => "ALTER TABLE transactions ADD COLUMN status ENUM('Pending','Paid','Verified') NOT NULL DEFAULT 'Pending' AFTER amount",
        "receipt" => "ALTER TABLE transactions ADD COLUMN receipt VARCHAR(255) DEFAULT NULL AFTER status",
    ];

    foreach ($schema_updates as $column => $sql) {
        if (!sdf_column_exists($conn, 'transactions', $column)) {
            $conn->query($sql);
        }
    }
}

function sdf_get_active_request($conn, $user_id) {
    $stmt = $conn->prepare("
        SELECT request_id, document, status, COALESCE(release_date, ready_at, expected_release_at) AS scheduled_release_at
        FROM requests
        WHERE user_id = ?
          AND deleted_at IS NULL
          AND status IN ('Pending', 'On-Hold', 'Ready for Release')
        ORDER BY request_date DESC
        LIMIT 1
    ");
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row ?: null;
}

function sdf_ensure_receipt_column_types($conn) {
    foreach (['requests', 'transactions'] as $table) {
        $type = sdf_column_type($conn, $table, 'receipt');
        if ($type !== '' && strpos($type, 'text') === false) {
            $conn->query("ALTER TABLE `$table` MODIFY `receipt` TEXT NULL");
        }
    }
}

function sdf_request_document_patterns() {
    return [
        'Diploma'                => "%Diploma%",
        'TOR'                    => "%Transcript of Records%",
        'COG'                    => "%COG%",
        'COE'                    => "%COE%",
        'Good Moral'             => "%Good Moral%",
        'Honorable Dismissal'    => "%Honorable Dismissal%",
        'GWA'                    => "%GWA%",
        'Grade Sheet'            => "%Grade Sheet%",
        'Enrollment Form'        => "%Enrollment Form%",
        'Authentication'         => "%Authentication:%",
        'Other'                  => "%Other:%",
    ];
}

function sdf_course_acronym($course) {
    $course = trim((string)$course);
    if ($course === '') {
        return 'N/A';
    }

    $map = [
        'Bachelor of Science in Information Technology' => 'BSIT',
        'Bachelor of Science in Computer Hospitality Management' => 'BSHM',
        'Bachelor of Science in Education (Major in English)' => 'BSEd (English)',
        'Bachelor of Science in Education (Major in Filipino)' => 'BSEd (Filipino)',
        'Bachelor of Elementary Education' => 'BEEd',
        'Bachelor of Science in Accountancy Information System' => 'BSAIS',
        'Bachelor of Science in Criminology' => 'BSCrim',
        'Bachelor of Science in Architecture (Major in Animal Science)' => 'BSA (Animal Science)',
        'Bachelor of Science in Architecture (Major in Crop Science)' => 'BSA (Crop Science)',
    ];

    if (isset($map[$course])) {
        return $map[$course];
    }

    if (preg_match('/^Bachelor of Science in (.+)$/i', $course, $match)) {
        $rest = trim($match[1]);
        $rest = preg_replace('/\((.*?)\)/', ' $1', $rest);
        $parts = preg_split('/\s+/', $rest) ?: [];
        $abbr = 'BS';

        foreach ($parts as $part) {
            $part = trim($part, ".,");
            if ($part === '') {
                continue;
            }

            $lower = strtolower($part);
            if (in_array($lower, ['of', 'in', 'and', 'major'], true)) {
                continue;
            }

            $abbr .= strtoupper(substr($part, 0, 1));
        }

        return $abbr !== 'BS' ? $abbr : $course;
    }

    if (preg_match('/^Bachelor of Elementary Education$/i', $course)) {
        return 'BEEd';
    }

    return $course;
}

function sdf_document_price_map() {
    return [
        'Diploma'                     => 300.00,
        'Transcript of Records'       => 100.00,
        'OTR/TOR'                     => 100.00,
        'Form 137'                    => 50.00,
        'Authentication: Diploma'     => 80.00,
        'Authentication: TOR'         => 120.00,
        'Authentication: CAV'         => 160.00,
        'COG'                         => 30.00,
        'GWA'                         => 120.00,
        'Honorable Dismissal'         => 30.00,
        'GOOD MORAL'                  => 30.00,
        'Good Moral'                  => 30.00,
        'COE'                         => 30.00,
        'Enrollment Form'             => 30.00,
        'Grade Sheet'                 => 20.00,
        'Enrollment Form'             => 30.00,
        'Completion Form'             => 20.00,
        'Medium of Instruction'       => 120.00,
        'ALUMNI FEE'                  => 1500.00,
        'Clearance'                   => 25.00,
        'ID'                          => 160.00,
        'ADD/DROP FORM'               => 20.00,
        'Research Fee'                => 1500.00,
    ];
}

/**
 * Turn the comma-separated request value into billable document line items.
 * Each item keeps its own quantity and amount so reports never reuse the
 * transaction grand total for every document in that transaction.
 */
function sdf_get_document_line_items($documents) {
    $price_map = sdf_document_price_map();
    $items = [];

    foreach ((array)$documents as $document) {
        $document = trim((string)$document);
        if ($document === '') {
            continue;
        }

        $quantity = 1;
        if (preg_match('/\((\d+)\s+cop(?:y|ies)\)/i', $document, $match)) {
            $quantity = max(1, (int)$match[1]);
        }

        $is_other = stripos($document, 'Other:') === 0;
        $clean_document = preg_replace('/\s*\([^)]*\)\s*/', '', $document);
        $clean_document = trim((string)$clean_document);
        if ($is_other) {
            $clean_document = trim(substr($clean_document, 6));
        }

        $unit_price = 0.00;
        foreach ($price_map as $label => $price) {
            if (strcasecmp($clean_document, $label) === 0 || stripos($clean_document, $label) === 0) {
                $unit_price = (float)$price;
                break;
            }
        }

        $items[] = [
            'document' => $clean_document,
            'is_other' => $is_other,
            'quantity' => $quantity,
            'unit_price' => $unit_price,
            'amount' => $unit_price * $quantity,
        ];
    }

    return $items;
}

function sdf_document_report_category(array $item): string {
    if (!empty($item['is_other'])) {
        return 'Other';
    }

    $document = trim((string)($item['document'] ?? ''));
    foreach (sdf_request_document_patterns() as $label => $pattern) {
        if ($label === 'Other') {
            continue;
        }

        $pattern_name = trim(str_replace('%', '', $pattern));
        if (strcasecmp($document, $pattern_name) === 0 || stripos($document, $pattern_name) === 0) {
            return $label;
        }
    }

    return 'Other';
}

function sdf_get_document_amount_from_documents($documents) {

    $total = 0.00;

    foreach (sdf_get_document_line_items($documents) as $item) {
        $total += $item['amount'];
    }

    return $total;
}

/**
 * An Enrollment Form is free once per student for each academic-year and
 * semester. Deleted requests do not consume that free copy.
 */
function sdf_has_enrollment_form_request_for_semester($conn, $user_id, $academic_year, $semester) {
    $stmt = $conn->prepare(
        "SELECT 1
         FROM requests
         WHERE user_id = ?
           AND document LIKE '%Enrollment Form%'
           AND purpose LIKE CONCAT('AY: ', ?, ' | Sem: ', ?, ' | Purpose:%')
           AND deleted_at IS NULL
         LIMIT 1"
    );

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('iss', $user_id, $academic_year, $semester);
    $stmt->execute();
    $stmt->store_result();
    $already_requested = $stmt->num_rows > 0;
    $stmt->close();

    return $already_requested;
}

function sdf_get_request_amount($conn, $user_id, $academic_year, $semester, $documents) {
    $items = sdf_get_document_line_items($documents);
    $total = 0.00;
    $enrollment_form_amount = 0.00;

    foreach ($items as $item) {
        $total += $item['amount'];
        if (strcasecmp(trim((string)$item['document']), 'Enrollment Form') === 0) {
            $enrollment_form_amount += $item['amount'];
        }
    }

    if ($enrollment_form_amount > 0
        && !sdf_has_enrollment_form_request_for_semester($conn, $user_id, $academic_year, $semester)) {
        $total -= $enrollment_form_amount;
    }

    return max(0.00, $total);
}

function sdf_get_processing_days_from_documents($documents) {
    $processing_days = [
        'Diploma'             => 7,
        'Transcript of Records' => 5,
        'COG'                 => 3,
        'COE'                 => 3,
        'Honorable Dismissal' => 5,
        'GWA'                 => 2,
        'Grade Sheet'         => 2,
        'Enrollment Form'     => 2,
        'Authentication: Diploma' => 3,
        'Authentication: TOR' => 3,
        'Other'               => 5,
    ];

    $default_days = 3;
    $max_days = 0;

    foreach ($documents as $document) {
        $clean_document = preg_replace('/\s*\([^)]*\)\s*/', '', $document);
        $clean_document = trim((string)$clean_document);

        if (stripos($clean_document, 'Other:') === 0) {
            $clean_document = 'Other';
        }

        $days = $processing_days[$clean_document] ?? $default_days;
        if ($days > $max_days) {
            $max_days = $days;
        }
    }

    return $max_days > 0 ? $max_days : $default_days;
}

function sdf_add_business_days($date, $days) {
    $result = clone $date;
    $added_days = 0;

    while ($added_days < $days) {
        $result->modify('+1 day');
        $day_of_week = (int)$result->format('N');
        if ($day_of_week < 6) {
            $added_days++;
        }
    }

    return $result;
}

sdf_ensure_request_schema($conn);
sdf_ensure_user_schema($conn);
sdf_ensure_transaction_schema($conn);
sdf_ensure_receipt_column_types($conn);
sdf_sync_request_receipts($conn);
?>
