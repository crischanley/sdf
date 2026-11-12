<?php
session_start();
include "config/db.php";
require_once __DIR__ . '/config/notifications.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// 1. Ensure only admin can access
if(!isset($_SESSION['user']['user_type']) || $_SESSION['user']['user_type'] !== 'admin'){
    header("Location: login.php");
    exit();
}

// 2. Success Flags
$showUpdateSuccess = (isset($_GET['update']) && $_GET['update'] == 'success');
$showUpdateInvalid = (isset($_GET['update']) && $_GET['update'] == 'invalid');
$showDeleteSuccess = (isset($_GET['delete']) && $_GET['delete'] == 'success');

$bulkUploadMessage = '';
$bulkSuccessModalMessage = '';
$showBulkValidationPopup = false;
$bulkUploadErrors = [];
$bulkUploadPreview = [];
$bulkImportedCount = 0;

function sdf_bulk_cell($value): string {
    return trim((string)$value);
}
function sdf_bulk_read_csv(string $path): array {
    $handle = fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('Could not read the uploaded file.');
    $first = fgets($handle);
    if ($first === false) { fclose($handle); return []; }
    $delimiter = substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',';
    rewind($handle);
    $rows = [];
    while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) $rows[] = $row;
    fclose($handle);
    return $rows;
}
function sdf_bulk_read_xlsx(string $path): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('XLSX support is unavailable on this server. Save the workbook as CSV and upload it.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('The Excel workbook could not be opened.');
    $shared = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $xml = @simplexml_load_string($sharedXml);
        if ($xml) foreach ($xml->xpath('//*[local-name()="si"]') ?: [] as $si) {
            $text = '';
            $plain = $si->xpath('./*[local-name()="t"]') ?: [];
            if ($plain) $text = (string)$plain[0];
            else foreach ($si->xpath('./*[local-name()="r"]') ?: [] as $run) {
                $part = $run->xpath('./*[local-name()="t"]') ?: [];
                if ($part) $text .= (string)$part[0];
            }
            $shared[] = $text;
        }
    }
    $workbookXml = $zip->getFromName('xl/workbook.xml');
    $relationshipsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($workbookXml === false || $relationshipsXml === false) {
        $zip->close();
        throw new RuntimeException('The Excel workbook sheet list could not be read.');
    }
    $workbook = @simplexml_load_string($workbookXml);
    $relationships = @simplexml_load_string($relationshipsXml);
    if (!$workbook || !$relationships) {
        $zip->close();
        throw new RuntimeException('The Excel workbook sheet list is invalid.');
    }
    $targets = [];
    foreach ($relationships->xpath('//*[local-name()="Relationship"]') ?: [] as $relationship) {
        $targets[(string)$relationship['Id']] = (string)$relationship['Target'];
    }
    $sheets = [];
    foreach ($workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') ?: [] as $sheetNode) {
        $sheetName = trim((string)$sheetNode['name']) ?: 'Worksheet ' . (count($sheets) + 1);
        $relationshipId = (string)$sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $targets[$relationshipId] ?? '';
        if ($target === '') continue;
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', ltrim($target, '/'))) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') { array_pop($parts); continue; }
            $parts[] = $part;
        }
        $sheetPath = str_starts_with(ltrim($target, '/'), 'xl/') ? implode('/', $parts) : 'xl/' . implode('/', $parts);
        $sheetXml = $zip->getFromName($sheetPath);
        if ($sheetXml === false) continue;
        $xml = @simplexml_load_string($sheetXml);
        if (!$xml) throw new RuntimeException('Worksheet "' . $sheetName . '" is invalid.');
        $rows = [];
        foreach ($xml->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $rowNode) {
            $rowNumber = max(1, (int)$rowNode['r']);
            if ($rowNumber > 100000) throw new RuntimeException('Worksheet "' . $sheetName . '" exceeds the 100,000-row import limit.');
            $cells = [];
            foreach ($rowNode->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $ref = (string)$cell['r'];
                preg_match('/^([A-Z]+)/i', $ref, $matches);
                $column = 0;
                foreach (str_split(strtoupper($matches[1] ?? 'A')) as $char) $column = $column * 26 + ord($char) - 64;
                $column--;
                if ($column < 0 || $column >= 16384) continue;
                $valueNode = $cell->xpath('./*[local-name()="v"]') ?: [];
                $value = $valueNode ? (string)$valueNode[0] : '';
                if ((string)$cell['t'] === 's') $value = $shared[(int)$value] ?? '';
                elseif ((string)$cell['t'] === 'inlineStr') {
                    $inline = $cell->xpath('./*[local-name()="is"]//*[local-name()="t"]') ?: [];
                    $value = $inline ? (string)$inline[0] : '';
                }
                $cells[$column] = $value;
            }
            $rows[] = ['row_number' => $rowNumber, 'cells' => $cells];
            if (count($rows) > 100000) throw new RuntimeException('A worksheet exceeds the 100,000-row import limit.');
        }
        $sheets[] = ['name' => $sheetName, 'rows' => $rows];
    }
    $zip->close();
    if (!$sheets) throw new RuntimeException('The workbook has no readable worksheets.');
    return $sheets;
}
function sdf_bulk_parse_file(array $file): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Choose a CSV or XLSX file to upload.');
    if (($file['size'] ?? 0) > 10 * 1024 * 1024) throw new RuntimeException('The file must be 10 MB or smaller.');
    $name = strtolower((string)($file['name'] ?? ''));
    if (str_ends_with($name, '.csv')) {
        $rows = sdf_bulk_read_csv($file['tmp_name']);
        return [['name' => 'CSV', 'rows' => array_map(static fn($index, $cells) => ['row_number' => $index + 1, 'cells' => $cells], array_keys($rows), $rows)]];
    }
    if (str_ends_with($name, '.xlsx')) return sdf_bulk_read_xlsx($file['tmp_name']);
    throw new RuntimeException('Upload a .csv or .xlsx file.');
}
function sdf_bulk_header_key(string $name): string {
    $key = strtolower(trim($name));
    $key = preg_replace('/[^a-z0-9]+/', '_', $key);
    return trim($key, '_');
}
function sdf_bulk_contact_key(string $contact): string {
    $digits = preg_replace('/\D+/', '', trim($contact));
    if (strlen($digits) === 12 && str_starts_with($digits, '63')) {
        return '0' . substr($digits, 2);
    }
    if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
        return '0' . $digits;
    }
    return $digits;
}
function sdf_bulk_revalidate_preview_record(mysqli $conn, array $record, array $allRecords, int $recordIndex): array {
    $record['student_id'] = trim((string)($record['student_id'] ?? ''));
    $record['name'] = trim((string)($record['name'] ?? ''));
    $record['gender'] = strtolower(trim((string)($record['gender'] ?? '')));
    $record['email'] = strtolower(trim((string)($record['email'] ?? '')));
    $record['contact'] = trim((string)($record['contact'] ?? ''));
    $record['course'] = trim((string)($record['course'] ?? ''));
    $record['year_level'] = trim((string)($record['year_level'] ?? ''));
    $courses = [
        'BSIT' => 'Bachelor of Science in Information Technology',
        'BSHM' => 'Bachelor of Science in Computer Hospitality Management',
        'BSEd (English)' => 'Bachelor of Science in Education (Major in English)',
        'BSEd (Filipino)' => 'Bachelor of Science in Education (Major in Filipino)',
        'BEEd' => 'Bachelor of Elementary Education',
        'BSAIS' => 'Bachelor of Science in Accountancy Information System',
        'BSCrim' => 'Bachelor of Science in Criminology',
        'BSA (Animal Science)' => 'Bachelor of Science in Architecture (Major in Animal Science)',
        'BSA (Crop Science)' => 'Bachelor of Science in Architecture (Major in Crop Science)',
        'DAT' => 'Diploma in Agricultural Technology',
    ];
    foreach ($courses as $acronym => $fullName) {
        if (strcasecmp($record['course'], $acronym) === 0 || strcasecmp($record['course'], $fullName) === 0) {
            $record['course'] = $acronym;
            break;
        }
    }
    $years = ['1st Year', '2nd Year', '3rd Year', '4th Year', 'Alumni / Graduate', 'Graduated'];
    foreach ($years as $year) if (strcasecmp($record['year_level'], $year) === 0) { $record['year_level'] = $year; break; }

    $errors = [];
    if ($record['student_id'] === '') $errors[] = 'Student ID is required.';
    elseif (!preg_match('/^\d{2}-\d{5}$/', $record['student_id'])) $errors[] = 'Student ID must use the system format YY-#####.';
    if ($record['name'] === '') $errors[] = 'Full name is required.';
    elseif (mb_strlen($record['name']) > 150) $errors[] = 'Full name must be 150 characters or fewer.';
    if (!isset($courses[$record['course']])) $errors[] = 'Course must use an available course option.';
    if (!in_array($record['gender'], ['male', 'female'], true)) $errors[] = 'Gender must be Male or Female.';
    if (!in_array($record['year_level'], $years, true)) $errors[] = 'Year Level must match an available option.';
    if ($record['email'] === '') $errors[] = 'Email is required.';
    elseif (!filter_var($record['email'], FILTER_VALIDATE_EMAIL) || strlen($record['email']) > 150) $errors[] = 'Email is invalid or too long.';
    if ($record['contact'] === '') $errors[] = 'Contact number is required.';
    elseif (strlen($record['contact']) > 20) $errors[] = 'Contact number must be 20 characters or fewer.';

    foreach ($allRecords as $otherIndex => $other) {
        if ($otherIndex === $recordIndex) continue;
        if ($record['student_id'] !== '' && $record['student_id'] === trim((string)($other['student_id'] ?? ''))) {
            $errors[] = 'Duplicate student ID across the uploaded file.';
            break;
        }
    }
    foreach ($allRecords as $otherIndex => $other) {
        if ($otherIndex === $recordIndex) continue;
        if ($record['email'] !== '' && $record['email'] === strtolower(trim((string)($other['email'] ?? '')))) {
            $errors[] = 'Duplicate email in this file.';
            break;
        }
    }
    $contactKey = sdf_bulk_contact_key($record['contact']);
    foreach ($allRecords as $otherIndex => $other) {
        if ($otherIndex === $recordIndex) continue;
        if ($contactKey !== '' && $contactKey === sdf_bulk_contact_key((string)($other['contact'] ?? ''))) {
            $errors[] = 'Duplicate contact number in this file.';
            break;
        }
    }

    $record['existing_user_id'] = null;
    if ($record['student_id'] !== '') {
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE student_id = ? AND user_type = 'student' LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $record['student_id']);
            $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc();
            if ($existing) $record['existing_user_id'] = (int)$existing['user_id'];
            $stmt->close();
        }
    }
    if ($record['email'] !== '') {
        $excludeUserId = (int)($record['existing_user_id'] ?? 0);
        $stmt = $conn->prepare('SELECT user_id FROM users WHERE email = ? AND user_id <> ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('si', $record['email'], $excludeUserId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows) $errors[] = 'Email already exists.';
            $stmt->close();
        }
    }
    if ($contactKey !== '') {
        $excludeUserId = (int)($record['existing_user_id'] ?? 0);
        $stmt = $conn->prepare("SELECT contact_number FROM users WHERE user_type = 'student' AND user_id <> ? AND contact_number IS NOT NULL AND contact_number <> ''");
        if ($stmt) {
            $stmt->bind_param('i', $excludeUserId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($existingContact = $result->fetch_assoc()) {
                if ($contactKey === sdf_bulk_contact_key((string)$existingContact['contact_number'])) {
                    $errors[] = 'Contact number already exists.';
                    break;
                }
            }
            $stmt->close();
        }
    }
    $record['action'] = $record['existing_user_id'] ? 'Update existing' : 'Create new';
    $record['errors'] = array_values(array_unique($errors));
    return $record;
}
function sdf_bulk_validate_rows(mysqli $conn, array $sheets): array {
    $aliases = [
        'student_id' => ['student_id','student_id_no','student_id_number','student_number','student_no','id_number','id_no','id'],
        'name' => ['full_name','name','student_name'],
        'last_name' => ['last_name','lastname','surname','family_name'],
        'first_name' => ['first_name','firstname','given_name'],
        'middle_name' => ['middle_name','middlename','middle_initial','middle'],
        'name_extension' => ['name_extension','extension','ext','suffix'],
        'gender' => ['gender','sex'],
        'email' => ['email','email_address'],
        'course' => ['course','program'],
        'year_level' => ['year_level','year','year_lvl'],
        'contact' => ['contact_number','contact','contact_no','contact_num','phone','phone_number','mobile','mobile_number','cellphone'],
    ];
    $seen = [];
    $seenEmails = [];
    $seenContacts = [];
    $records = [];
    $courseAcronyms = [
        'BSIT' => 'Bachelor of Science in Information Technology',
        'BSHM' => 'Bachelor of Science in Computer Hospitality Management',
        'BSEd (English)' => 'Bachelor of Science in Education (Major in English)',
        'BSEd (Filipino)' => 'Bachelor of Science in Education (Major in Filipino)',
        'BEEd' => 'Bachelor of Elementary Education',
        'BSAIS' => 'Bachelor of Science in Accountancy Information System',
        'BSCrim' => 'Bachelor of Science in Criminology',
        'BSA (Animal Science)' => 'Bachelor of Science in Architecture (Major in Animal Science)',
        'BSA (Crop Science)' => 'Bachelor of Science in Architecture (Major in Crop Science)',
        'DAT' => 'Diploma in Agricultural Technology',
    ];
    $allowedYearLevels = ['1st Year', '2nd Year', '3rd Year', '4th Year', 'Alumni / Graduate', 'Graduated'];
    $usableSheets = 0;
    foreach ($sheets as $sheet) {
        $sheetName = trim((string)($sheet['name'] ?? 'Worksheet')) ?: 'Worksheet';
        $rows = $sheet['rows'] ?? [];
        if (count($rows) > 100000) throw new RuntimeException('Worksheet "' . $sheetName . '" exceeds the 100,000-row import limit.');
        if (!$rows) continue;
        $headerIndex = null;
        $bestScore = 0;
        $bestHeaders = [];
        foreach ($rows as $i => $rowEntry) {
            $cells = $rowEntry['cells'] ?? [];
            if (isset($cells[0])) $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$cells[0]);
            $keys = [];
            foreach ($cells as $column => $value) $keys[$column] = sdf_bulk_header_key(sdf_bulk_cell($value));
            $hits = 0;
            foreach ($aliases as $names) if (array_intersect($names, $keys)) $hits++;
            if ($hits > $bestScore) { $headerIndex = $i; $bestScore = $hits; $bestHeaders = $keys; }
        }
        if ($headerIndex === null || $bestScore < 3) continue;
        $map = [];
        foreach ($aliases as $field => $names) foreach ($bestHeaders as $column => $header) if (in_array($header, $names, true)) { $map[$field] = $column; break; }
        if (!isset($map['student_id']) || (!isset($map['name']) && !isset($map['last_name']) && !isset($map['first_name']) && !isset($map['middle_name']))) continue;
        $requiredLabels = ['student_id' => 'Student ID', 'gender' => 'Gender', 'course' => 'Course', 'year_level' => 'Year Level', 'email' => 'Email', 'contact' => 'Contact Number'];
        foreach ($requiredLabels as $required => $label) {
            if (!isset($map[$required])) throw new RuntimeException('Worksheet "' . $sheetName . '" is missing the required ' . $label . ' column.');
        }
        if (!isset($map['name']) && !isset($map['last_name']) && !isset($map['first_name']) && !isset($map['middle_name'])) {
            throw new RuntimeException('Worksheet "' . $sheetName . '" is missing Full Name or supported name-part columns.');
        }
        $usableSheets++;
        foreach (array_slice($rows, $headerIndex + 1, null, true) as $rowEntry) {
        $row = $rowEntry['cells'] ?? [];
        $repeatedHeader = true;
        foreach ($map as $column) {
            if (sdf_bulk_header_key(sdf_bulk_cell($row[$column] ?? '')) !== ($bestHeaders[$column] ?? '')) {
                $repeatedHeader = false;
                break;
            }
        }
        if ($repeatedHeader) continue;
        $line = $sheetName . ', row ' . (int)($rowEntry['row_number'] ?? 0);
        $get = static fn($key) => isset($map[$key]) ? sdf_bulk_cell($row[$map[$key]] ?? '') : '';
        $id = $get('student_id');
        $fullName = $get('name');
        $nameParts = array_values(array_filter([
            $get('last_name'),
            $get('first_name'),
            $get('middle_name'),
            $get('name_extension'),
        ], static fn($part) => $part !== ''));
        $name = $nameParts ? implode(' ', $nameParts) : $fullName;
        $greetingName = $get('first_name');
        if ($greetingName === '') {
            $nameForGreeting = trim(str_contains($fullName, ',') ? explode(',', $fullName, 2)[1] : $fullName);
            $nameWords = preg_split('/\s+/', $nameForGreeting, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($nameWords) > 1) array_pop($nameWords);
            $greetingName = implode(' ', array_slice($nameWords, 0, 3));
        }
        $gender = strtolower($get('gender')); $course = $get('course'); $yearLevel = $get('year_level');
        foreach ($courseAcronyms as $acronym => $fullCourse) {
            if (strcasecmp($course, $acronym) === 0 || strcasecmp($course, $fullCourse) === 0) { $course = $acronym; break; }
        }
        foreach ($allowedYearLevels as $allowedYearLevel) {
            if (strcasecmp($yearLevel, $allowedYearLevel) === 0) { $yearLevel = $allowedYearLevel; break; }
        }
        $email = strtolower($get('email')); $contact = $get('contact');
        // Some existing upload sheets put the phone number under an Email
        // heading. Treat a valid phone value there as contact, never as email.
        // Skip blank rows and title/note rows that have no other student data.
        $looksLikeStudentId = preg_match('/^\d{2}-\d{5}$/', $id) === 1;
        if (!$looksLikeStudentId && $name === '' && $gender === '' && $email === '' && $course === '' && $yearLevel === '' && $contact === '') continue;
        $rowErrors = [];
        if ($id === '') $rowErrors[] = 'Student ID is required.';
        elseif (!preg_match('/^\d{2}-\d{5}$/', $id)) $rowErrors[] = 'Student ID must use the system format YY-#####.';
        elseif (strlen($id) > 50) $rowErrors[] = 'Student ID is too long.';
        if ($name === '') $rowErrors[] = 'Full name is required.';
        elseif (mb_strlen($name) > 150) $rowErrors[] = 'Full name must be 150 characters or fewer.';
        if ($course === '') $rowErrors[] = 'Course is required.';
        elseif (!array_key_exists($course, $courseAcronyms)) $rowErrors[] = 'Course must use an available acronym (for example, BSIT).';
        if (!in_array($gender, ['male', 'female'], true)) $rowErrors[] = 'Gender must be Male or Female.';
        if ($yearLevel === '') $rowErrors[] = 'Year Level is required.';
        elseif (!in_array($yearLevel, $allowedYearLevels, true)) $rowErrors[] = 'Year Level must match an option in Edit Student Info (for example, 4th Year).';
        if ($email === '') $rowErrors[] = 'Email is required.';
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) $rowErrors[] = 'Email is invalid or too long.';
        if ($contact === '') $rowErrors[] = 'Contact number is required.';
        elseif (strlen($contact) > 20) $rowErrors[] = 'Contact number must be 20 characters or fewer.';
        if ($id !== '' && isset($seen[$id])) $rowErrors[] = 'Duplicate student ID across the uploaded file.';
        if ($id !== '') $seen[$id] = true;
        if ($email !== '' && isset($seenEmails[$email])) $rowErrors[] = 'Duplicate email in this file.';
        if ($email !== '') $seenEmails[$email] = true;
        $contactKey = sdf_bulk_contact_key($contact);
        if ($contactKey !== '' && isset($seenContacts[$contactKey])) $rowErrors[] = 'Duplicate contact number in this file.';
        if ($contactKey !== '') $seenContacts[$contactKey] = true;
        $existingUserId = null;
        if ($id !== '') {
            $check = $conn->prepare("SELECT user_id FROM users WHERE student_id = ? AND user_type = 'student' LIMIT 1");
            $check->bind_param('s', $id); $check->execute();
            $existingUser = $check->get_result()->fetch_assoc();
            if ($existingUser) $existingUserId = (int)$existingUser['user_id'];
            $check->close();
        }
        if ($email !== '') {
            $excludeUserId = $existingUserId ?? 0;
            $check = $conn->prepare('SELECT user_id FROM users WHERE email = ? AND user_id <> ? LIMIT 1');
            $check->bind_param('si', $email, $excludeUserId); $check->execute();
            if ($check->get_result()->num_rows) $rowErrors[] = 'Email already exists.';
            $check->close();
        }
        if ($contactKey !== '') {
            $excludeUserId = $existingUserId ?? 0;
            $check = $conn->prepare("SELECT contact_number FROM users WHERE user_type = 'student' AND user_id <> ? AND contact_number IS NOT NULL AND contact_number <> ''");
            if ($check) {
                $check->bind_param('i', $excludeUserId);
                $check->execute();
                $contactResult = $check->get_result();
                while ($existingContact = $contactResult->fetch_assoc()) {
                    if ($contactKey === sdf_bulk_contact_key((string)$existingContact['contact_number'])) {
                        $rowErrors[] = 'Contact number already exists.';
                        break;
                    }
                }
                $check->close();
            }
        }
        $hasStudentData = $id !== '' || $name !== '' || $gender !== '' || $email !== '' || $course !== '' || $yearLevel !== '' || $contact !== '';
        if ($hasStudentData) $records[] = ['line'=>$line,'student_id'=>$id,'name'=>$name,'greeting_name'=>$greetingName,'gender'=>$gender,'email'=>$email,'course'=>$course,'year_level'=>$yearLevel,'contact'=>$contact,'existing_user_id'=>$existingUserId,'action'=>$existingUserId ? 'Update existing' : 'Create new','errors'=>$rowErrors];
        }
    }
    if (!$usableSheets) throw new RuntimeException('No worksheet contains a recognizable student header row. Include Student ID, Gender, Course, and Year Level headers.');
    if (!$records) throw new RuntimeException('No student records were found.');
    return $records;
}



if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !is_string($sessionToken) || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid security token. Please reload the page and try again.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['preview_upload'])) {
        unset($_SESSION['bulk_student_preview']);
        try {
            $bulkUploadPreview = sdf_bulk_validate_rows($conn, sdf_bulk_parse_file($_FILES['student_file'] ?? []));
            $_SESSION['bulk_student_preview'] = $bulkUploadPreview;
            $bulkSuccessModalMessage = 'Upload successful. ' . count($bulkUploadPreview) . ' student record(s) are ready for review.';
        } catch (Throwable $e) { $bulkUploadErrors[] = $e->getMessage(); }
    } elseif (isset($_POST['save_preview_edit'])) {
        $storedPreview = $_SESSION['bulk_student_preview'] ?? [];
        $editIndex = filter_var($_POST['preview_index'] ?? null, FILTER_VALIDATE_INT);
        if ($editIndex === false || !array_key_exists($editIndex, $storedPreview)) {
            $bulkUploadErrors[] = 'The selected preview record is no longer available. Please upload the file again.';
        } else {
            $candidate = $storedPreview[$editIndex];
            foreach (['student_id', 'name', 'gender', 'email', 'contact', 'course', 'year_level'] as $field) {
                $candidate[$field] = (string)($_POST[$field] ?? '');
            }
            $candidate['greeting_name'] = trim((string)($_POST['greeting_name'] ?? ''));
            $storedPreview[$editIndex] = $candidate;
            foreach ($storedPreview as $index => $record) {
                $storedPreview[$index] = sdf_bulk_revalidate_preview_record($conn, $record, $storedPreview, (int)$index);
            }
            $_SESSION['bulk_student_preview'] = array_values($storedPreview);
            $bulkUploadPreview = array_values($storedPreview);
            $bulkSuccessModalMessage = empty($bulkUploadPreview[$editIndex]['errors'])
                ? 'Preview record updated and validated successfully.'
                : 'Preview record updated. Review its validation messages before importing.';
        }
    } elseif (isset($_POST['delete_selected_rows'])) {
        $storedPreview = $_SESSION['bulk_student_preview'] ?? [];
        $selectedIndices = array_values(array_unique(array_filter(array_map(
            static fn($index) => filter_var($index, FILTER_VALIDATE_INT),
            is_array($_POST['selected_rows'] ?? null) ? $_POST['selected_rows'] : []
        ), static fn($index) => $index !== false && array_key_exists($index, $storedPreview))));
        if (!$selectedIndices) {
            $bulkUploadErrors[] = 'Select at least one preview row to delete.';
        } else {
            foreach ($selectedIndices as $rowIndex) unset($storedPreview[$rowIndex]);
            $_SESSION['bulk_student_preview'] = array_values($storedPreview);
            $bulkUploadPreview = array_values($storedPreview);
            $bulkUploadMessage = count($selectedIndices) . ' row(s) removed from the import preview.';
            $bulkSuccessModalMessage = 'Selected preview row(s) deleted successfully.';
        }
    } elseif (isset($_POST['import_selected_rows'])) {
        $storedPreview = $_SESSION['bulk_student_preview'] ?? [];
        $selectedIndices = array_values(array_unique(array_filter(array_map(
            static fn($index) => filter_var($index, FILTER_VALIDATE_INT),
            is_array($_POST['selected_rows'] ?? null) ? $_POST['selected_rows'] : []
        ), static fn($index) => $index !== false && array_key_exists($index, $storedPreview))));
        if ($selectedIndices) {
            foreach ($storedPreview as $rowIndex => $row) {
                $storedPreview[$rowIndex] = sdf_bulk_revalidate_preview_record($conn, $row, $storedPreview, (int)$rowIndex);
            }
            $_SESSION['bulk_student_preview'] = array_values($storedPreview);
        }
        $bulkUploadPreview = $selectedIndices ? array_intersect_key($storedPreview, array_flip($selectedIndices)) : [];
        if (!$bulkUploadPreview) $bulkUploadErrors[] = 'Select at least one preview row to import.';
        else {
            foreach ($bulkUploadPreview as $row) {
                if (!empty($row['errors'])) {
                    $bulkUploadErrors[] = 'Fix all validation errors before importing. No accounts were created.';
                    $showBulkValidationPopup = true;
                    break;
                }
            }
            if (!$bulkUploadErrors) {
                $accountsCommitted = false;
                $createdCount = 0;
                $updatedCount = 0;
                $createdStudents = [];
                try {
                    $conn->begin_transaction();
                    $insert = $conn->prepare("INSERT INTO users (name,email,password,student_id,course,year_level,contact_number,gender,user_type) VALUES (?,?,?,?,?,?,?,?, 'student')");
                    $findStudent = $conn->prepare("SELECT user_id FROM users WHERE student_id = ? AND user_type = 'student' LIMIT 1 FOR UPDATE");
                    $updateStudent = $conn->prepare("UPDATE users SET name=?, gender=?, course=?, year_level=?, email=IF(? <> '', ?, email), contact_number=IF(? <> '', ?, contact_number) WHERE user_id=? AND user_type='student'");
                    foreach ($bulkUploadPreview as $row) {
                        $studentId = $row['student_id'];
                        $findStudent->bind_param('s', $studentId);
                        $findStudent->execute();
                        $existing = $findStudent->get_result()->fetch_assoc();
                        if ($existing) {
                            $userId = (int)$existing['user_id'];
                            $updateStudent->bind_param('ssssssssi', $row['name'], $row['gender'], $row['course'], $row['year_level'], $row['email'], $row['email'], $row['contact'], $row['contact'], $userId);
                            $updateStudent->execute();
                            $updatedCount++;
                        } else {
                            $email = $row['email'] !== '' ? $row['email'] : strtolower($studentId) . '@no-email.studentdocuflow.local';
                            $password = password_hash($studentId, PASSWORD_DEFAULT);
                            $insert->bind_param('ssssssss', $row['name'], $email, $password, $studentId, $row['course'], $row['year_level'], $row['contact'], $row['gender']);
                            $insert->execute();
                            $userId = (int)$conn->insert_id;
                            $createdCount++;
                            $greetingName = trim((string)($row['greeting_name'] ?? ''));
                            $createdStudents[] = ['user_id' => $userId, 'greeting_name' => $greetingName !== '' ? $greetingName : $row['name']];
                        }
                        $bulkImportedCount++;
                    }
                    $insert->close();
                    $findStudent->close();
                    $updateStudent->close();
                    $conn->commit();
                    $accountsCommitted = true;
                    foreach ($createdStudents as $createdStudent) {
                        try {
                            sdf_add_notification(
                                $conn,
                                $createdStudent['user_id'],
                                'Welcome to StudentDocuFlow!',
                                'Hi, ' . $createdStudent['greeting_name'] . '! Welcome to the StudentDocuFlow Portal. Your student account has been successfully created. You can now submit your document requests online. For your account\'s security, please change your initial password after logging in.',
                                'welcome'
                            );
                        } catch (Throwable $notificationError) {
                            error_log('Welcome notification could not be saved for student ' . $createdStudent['user_id'] . ': ' . $notificationError->getMessage());
                        }
                    }
                    $bulkUploadMessage = $createdCount . ' new account(s) created and ' . $updatedCount . ' existing account(s) updated. Existing passwords were preserved.';
                    $bulkSuccessModalMessage = 'Import successful. ' . $createdCount . ' new account(s) created and ' . $updatedCount . ' existing account(s) updated.';
                    foreach ($selectedIndices as $rowIndex) unset($storedPreview[$rowIndex]);
                    $_SESSION['bulk_student_preview'] = array_values($storedPreview);
                    $bulkUploadPreview = array_values($storedPreview);
                } catch (Throwable $e) {
                    if (!$accountsCommitted) {
                        $conn->rollback();
                        $bulkImportedCount = 0;
                        $bulkUploadErrors[] = 'Import failed because a record conflicts with an existing account. No accounts were created.';
                        $bulkUploadPreview = array_values($storedPreview);
                    } else {
                        $bulkUploadMessage = $createdCount . ' new account(s) created and ' . $updatedCount . ' existing account(s) updated. Existing passwords were preserved. Notification creation stopped unexpectedly.';
                        foreach ($selectedIndices as $rowIndex) unset($storedPreview[$rowIndex]);
                        $_SESSION['bulk_student_preview'] = array_values($storedPreview);
                        $bulkUploadPreview = array_values($storedPreview);
                    }
                    error_log('Bulk student import or notification creation failed: ' . $e->getMessage());
                }
            } else {
                $bulkUploadPreview = array_values($storedPreview);
                $_SESSION['bulk_student_preview'] = $bulkUploadPreview;
            }
        }
    }
}
if (!$bulkUploadPreview && !empty($_SESSION['bulk_student_preview'])) $bulkUploadPreview = $_SESSION['bulk_student_preview'];
$openUploadTab = $_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['preview_upload']) || isset($_POST['import_selected_rows']) || isset($_POST['delete_selected_rows']));

// EDIT LOGIC
if(isset($_POST['edit_student'])){
    $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $contact_number = trim((string)($_POST['contact_number'] ?? ''));
    $gender = trim((string)($_POST['gender'] ?? ''));
    $student_id = trim((string)($_POST['student_id'] ?? ''));
    $course = trim((string)($_POST['course'] ?? ''));
    $year_level = sdf_normalize_year_level($_POST['year_level'] ?? '');
    $new_password = isset($_POST['password']) && !empty($_POST['password']) ? $_POST['password'] : null;

    $allowed_genders = ['male', 'female'];
    $allowed_courses = [
        'BSIT', 'BSHM', 'BSEd (English)', 'BSEd (Filipino)', 'BEEd', 'BSAIS', 'BSCrim',
        'BSA (Animal Science)', 'BSA (Crop Science)', 'DAT',
        'Bachelor of Science in Information Technology',
        'Bachelor of Science in Computer Hospitality Management',
        'Bachelor of Science in Education (Major in English)',
        'Bachelor of Science in Education (Major in Filipino)',
        'Bachelor of Elementary Education',
        'Bachelor of Science in Accountancy Information System',
        'Bachelor of Science in Criminology',
        'Bachelor of Science in Architecture (Major in Animal Science)',
        'Bachelor of Science in Architecture (Major in Crop Science)',
        'Diploma in Agricultural Technology',
    ];
    $allowed_year_levels = ['1st Year', '2nd Year', '3rd Year', '4th Year', 'Alumni / Graduate', 'Graduated'];
    if (!$user_id || $user_id < 1 || $name === '' || strlen($name) > 150 ||
        !preg_match('/^\d{2}-\d{5}$/', $student_id) || $course === '' ||
        !sdf_valid_email($email) || !sdf_valid_phone($contact_number) ||
        !in_array($gender, $allowed_genders, true) || !in_array($course, $allowed_courses, true) ||
        !in_array($year_level, $allowed_year_levels, true) ||
        ($new_password !== null && strlen($new_password) < 6)) {
        header("Location: student_list.php?update=invalid");
        exit();
    }

    $duplicate_stmt = $conn->prepare("SELECT user_id FROM users WHERE (email = ? OR student_id = ?) AND user_id <> ? LIMIT 1");
    $duplicate_stmt->bind_param('ssi', $email, $student_id, $user_id);
    $duplicate_stmt->execute();
    $has_duplicate = $duplicate_stmt->get_result()->num_rows > 0;
    $duplicate_stmt->close();
    if ($has_duplicate) {
        header("Location: student_list.php?update=invalid");
        exit();
    }
    
    if ($new_password) {
        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        if ($hashed_password === false) {
            error_log('Student password hashing failed.');
            header("Location: student_list.php?update=failed");
            exit();
        }
        $stmt = $conn->prepare("UPDATE users SET name=?, email=?, contact_number=?, gender=?, student_id=?, course=?, year_level=?, password=? WHERE user_id=? AND user_type='student'");
        if ($stmt) $stmt->bind_param('ssssssssi', $name, $email, $contact_number, $gender, $student_id, $course, $year_level, $hashed_password, $user_id);
    } else {
        $stmt = $conn->prepare("UPDATE users SET name=?, email=?, contact_number=?, gender=?, student_id=?, course=?, year_level=? WHERE user_id=? AND user_type='student'");
        if ($stmt) $stmt->bind_param('sssssssi', $name, $email, $contact_number, $gender, $student_id, $course, $year_level, $user_id);
    }
    if (!$stmt || !$stmt->execute()) {
        error_log('Student update failed: ' . ($stmt ? $stmt->error : $conn->error));
        if ($stmt) $stmt->close();
        header("Location: student_list.php?update=failed");
        exit();
    }
    $stmt->close();
    header("Location: student_list.php?update=success");
    exit();
}

// PERMANENT DELETE LOGIC
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $uid = filter_var($_POST['delete_user'], FILTER_VALIDATE_INT);
    if (!$uid || $uid < 1) {
        http_response_code(400);
        exit('Invalid student ID.');
    }
    $conn->begin_transaction();
    try {
        $receipt_request_ids = [];
        $signature_paths = [];
        $receipt_stmt = $conn->prepare("
            SELECT r.request_id, r.receipt AS request_receipt, t.receipt AS transaction_receipt
            FROM requests r
            LEFT JOIN transactions t ON r.request_id = t.request_id
            WHERE r.user_id = ?
        ");
        if(!$receipt_stmt){
            throw new Exception('Unable to prepare receipt lookup.');
        }
        $receipt_stmt->bind_param("i", $uid);
        if (!$receipt_stmt->execute()) throw new Exception('Unable to read receipt records.');
        $receipt_result = $receipt_stmt->get_result();
        if (!$receipt_result) throw new Exception('Unable to retrieve receipt records.');
        while($receipt_row = $receipt_result->fetch_assoc()){
            $receipt_request_ids[] = [
                'request_id' => (int)$receipt_row['request_id'],
                'receipts' => [$receipt_row['request_receipt'] ?? '', $receipt_row['transaction_receipt'] ?? ''],
            ];
        }
        $receipt_stmt->close();

        $signature_stmt = $conn->prepare('SELECT signature_path FROM users WHERE user_id = ? AND signature_path IS NOT NULL UNION SELECT signature_path FROM logbook WHERE user_id = ? AND signature_path IS NOT NULL');
        if (!$signature_stmt) throw new Exception('Unable to prepare signature cleanup.');
        $signature_stmt->bind_param('ii', $uid, $uid);
        if (!$signature_stmt->execute()) throw new Exception('Unable to read signature records.');
        $signature_result = $signature_stmt->get_result();
        while ($signature_row = $signature_result->fetch_assoc()) $signature_paths[] = (string)$signature_row['signature_path'];
        $signature_stmt->close();

        $delete_stmt = $conn->prepare("DELETE FROM users WHERE user_id = ? AND user_type = 'student'");
        if(!$delete_stmt){
            throw new Exception('Unable to prepare student delete.');
        }
        $delete_stmt->bind_param("i", $uid);
        if (!$delete_stmt->execute() || $delete_stmt->affected_rows !== 1) {
            throw new Exception('Student delete did not affect exactly one record.');
        }
        $delete_stmt->close();
        $conn->commit();
        foreach ($receipt_request_ids as $receipt_record) {
            sdf_delete_request_receipt_files($receipt_record['request_id'], $receipt_record['receipts']);
        }
        foreach (array_unique($signature_paths) as $relativePath) {
            $signatureFile = sdf_signature_path_is_private($relativePath);
            if ($signatureFile === null) continue;
            $referenceStmt = $conn->prepare('SELECT (SELECT COUNT(*) FROM users WHERE signature_path = ?) + (SELECT COUNT(*) FROM logbook WHERE signature_path = ?) AS refs');
            $referenceStmt->bind_param('ss', $relativePath, $relativePath);
            $referenceStmt->execute();
            $stillReferenced = (int)$referenceStmt->get_result()->fetch_assoc()['refs'] > 0;
            $referenceStmt->close();
            if (!$stillReferenced) @unlink($signatureFile);
        }
        header("Location: student_list.php?delete=success");
        exit();
    } catch (Throwable $e) {
        $conn->rollback();
        header("Location: student_list.php?error=delete");
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>SDF</title>
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-unified">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        .sidebar-links a i { margin-right: 12px; width: 20px; text-align: center; font-size: 1.1rem; }
        .sidebar-links a { white-space: nowrap; }
        .select-col { display: none; width: 40px; text-align: center; }
        .selection-mode .select-col { display: table-cell; }
        .student-name-link { color: #06c; font-weight: 900; text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 3px; cursor: pointer; border: 0; background: transparent; padding: 0; font: inherit; }
        .student-name-link:hover, .student-name-link:focus { color: #004b99; text-decoration-thickness: 2px; outline: 2px solid #000; }
        .student-display-name { text-transform: none; }
        #editName { text-transform: none; }
        
        .search-panel {
            display: none;
            margin: 0 0 18px;
            padding: 14px;
            border: 3px solid #000;
            box-shadow: 6px 6px 0 #000;
            background: #dbeafe; 
        }
        .search-panel.active { display: block; animation: slideDown 0.3s ease-out; }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }

        .search-box { display: flex; align-items: center; gap: 12px; }
        .search-input {
            flex: 1;
            border: 3px solid #000;
            box-shadow: 4px 4px 0 #000;
            padding: 12px 14px;
            font-size: 0.95rem;
            font-weight: bold;
            outline: none;
            background: #fff;
        }

        .header-actions { display: flex; align-items: center; gap: 10px; }
        .action-btn-brutal { 
            width: 45px; height: 45px; 
            background: #fff; 
            border: 3px solid #000; 
            box-shadow: 3px 3px 0px #000; 
            display: flex; align-items: center; justify-content: center; 
            cursor: pointer; font-size: 1.1rem; transition: 0.1s; 
            color: #000;
        }
        .action-btn-brutal:hover { transform: translate(3px, 3px); box-shadow: 2px 2px 0px #000; }
        .action-btn-brutal:active { transform: translate(1px, 1px); box-shadow: 1px 1px 0px #000; }

        .edit-mode-active #globalEditBtn { transform: translate(2px, 2px); box-shadow: none; border-style: dashed; }
        .delete-mode-active #globalDeleteBtn { transform: translate(2px, 2px); box-shadow: none; border-style: dashed; }

        #loading-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.85); display: none; flex-direction: column; justify-content: center; align-items: center; z-index: 99999; }
        #loading-overlay > .loader { animation: none !important; }
        .loader {
            width: 48px; height: 48px; display: inline-block; position: relative;
            border: 3px solid; border-color: #000 #0000 #000 #0000;
            border-radius: 50% !important; box-sizing: border-box;
            animation: 1s rotate linear infinite;
        }
        .loader::before, .loader::after {
            content: ''; top: 0; left: 0; position: absolute;
            border: 10px solid transparent; border-bottom-color: #000;
            transform: translate(-10px, 19px) rotate(-35deg);
        }
        .loader::after { border-color: #000 #0000 #0000 #0000; transform: translate(32px, 3px) rotate(-35deg); }
        @keyframes rotate { 100% { transform: rotate(360deg); } }
        
        #success-modal-new { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); display: none; justify-content: center; align-items: center; z-index: 100000; }
        .success-card { background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0px #000; padding: 40px; text-align: center; max-width: 400px; width: 90%; animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        @keyframes popIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }

        .circle-wrap { width: 90px; height: 90px; margin: 0 auto 20px; position: relative; }
        .circle-check { width: 90px; height: 90px; }
        .circle-check-bg { stroke: #2ecc71; stroke-width: 7; fill: none; stroke-dasharray: 283; stroke-dashoffset: 0; }
        .circle-check-tick { stroke: #2ecc71; stroke-width: 8; fill: none; stroke-linecap: round; stroke-dasharray: 60; stroke-dashoffset: 60; }
        .show-check .circle-check-tick { animation: drawTick 0.4s 0.2s ease forwards; }
        @keyframes drawTick { to { stroke-dashoffset: 0; } }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); display: none; align-items: center; justify-content: center; z-index: 5000; }
        .custom-modal { width: 380px; padding: 30px; background: #fff; border: 4px solid #000; box-shadow: 10px 10px 0px #000; text-align: center; animation: popIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        .modal-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 20px; }
        .btn-confirm { background: #2ecc71; color: #fff; padding: 12px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 4px 4px 0px #000; }
        .btn-delete { background: #ff4757; color: #fff; padding: 12px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 4px 4px 0px #000; }
        .btn-cancel { background: #eee; color: #000; padding: 12px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 4px 4px 0px #000; }
        .btn-ok { background: #ffd43b; color: #000; padding: 12px 24px; border: 3px solid #000; font-weight: 900; cursor: pointer; text-transform: uppercase; box-shadow: 4px 4px 0px #000; margin-top: 20px; }
        .modal-edit-btn { transition: 0.1s; }
        .modal-edit-btn:hover,
        .btn-ok:hover,
        .btn-delete:hover,
        .btn-confirm:hover,
        .btn-cancel:hover {
            box-shadow: 2px 2px 0px #000;
            transform: translate(3px, 3px);
        }
        .modal-edit-btn:active,
        .btn-ok:active,
        .btn-delete:active,
        .btn-confirm:active,
        .btn-cancel:active {
            box-shadow: 1px 1px 0px #000;
            transform: translate(2px, 2px);
        }

        table { width: 100%; border-collapse: collapse; border: 4px solid #000; margin-top: 10px; }
        th, td { padding: 12px; border: 3px solid #000; text-align: center; font-weight: bold; vertical-align: middle; }
        th { background: #000; color: #fff; text-transform: uppercase; font-weight: 900; text-align: center !important; }
        .student-actions { display: flex; justify-content: center; gap: 8px; position: relative; }
        .student-action-button { width: 38px; height: 38px; display: inline-flex; align-items: center; justify-content: center; border: 3px solid #000; box-shadow: 3px 3px 0 #000; color: #000; cursor: pointer; font-size: 1rem; }
        .student-action-edit { background: #ffd43b; }
        .student-action-delete { background: #ff4757; color: #fff; }
        .student-action-button:hover { transform: translate(2px, 2px); box-shadow: 1px 1px 0 #000; }
        .pending-student-status { display:inline-block; padding:7px 9px; border:2px solid #000; background:#ffe08a; font-size:.72rem; font-weight:900; text-transform:uppercase; }
        tr.selected-row { background-color: #f1c40f33 !important; }
        .brutal-input { width: 100%; padding: 10px; border: 3px solid #000; font-weight: bold; outline: none; margin-bottom: 5px; box-sizing: border-box; }
        .admin-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 3px solid #000; padding-bottom: 10px; }

        /* --- PAGINATION --- */
        .pagination-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 20px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .pagination-info {
            font-weight: 800;
            font-size: 0.88rem;
            text-transform: uppercase;
        }
        .pagination-btns { display: flex; gap: 10px; }
        .btn-pagi {
            padding: 10px 22px;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            border: 3px solid #000;
            box-shadow: 4px 4px 0 #000;
            background: #fff;
            transition: 0.1s;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.85rem;
        }
        .btn-pagi:hover:not(:disabled) { transform: translate(3px, 3px); box-shadow: 2px 2px 0 #000; background: #ffd43b; }
        .btn-pagi:active:not(:disabled) { transform: translate(2px, 2px); box-shadow: 1px 1px 0 #000; }
        .btn-pagi:disabled { opacity: 0.4; cursor: not-allowed; box-shadow: none; transform: none; }

        .bulk-import-card { background:#fff; border:1px solid #e8d9d7; border-radius:12px; padding:26px; margin-bottom:22px; }
        .bulk-import-card h2 { color:#8f0b19; font-size:2rem; margin:0 0 22px; }
        .bulk-import-card p { line-height:1.6; }
        .bulk-import-card input[type=file] { display:block; margin:18px 0; max-width:100%; }
        .bulk-upload-button { background:#990e1c; color:#fff; border:0; border-radius:8px; padding:15px 22px; font-weight:800; cursor:pointer; }
        .bulk-upload-template { color:#990e1c; text-decoration:underline; }
        .bulk-preview-toolbar { display:flex; align-items:center; justify-content:space-between; gap:14px; margin-top:24px; }
        .bulk-preview-toolbar h3 { margin:0; }
        .bulk-preview-toolbar-actions { display:flex; align-items:center; justify-content:flex-end; gap:10px; }
        .bulk-preview-toolbar-actions button { min-height:42px; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-import, html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-import:hover, html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-import:disabled { display:inline-grid; place-items:center; width:44px; height:44px; padding:9px !important; color:#fff !important; background:#247a4b !important; border-color:#1d653d !important; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-import svg { width:24px; height:24px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-delete { display:inline-grid; place-items:center; width:44px; height:44px; padding:9px !important; color:#fff; background:#dc2626; border-color:#b91c1c; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-delete svg { width:24px; height:24px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
        .bulk-preview-select { width:18px; height:18px; accent-color:#990e1c; cursor:pointer; }
        @media (max-width:650px) { .bulk-preview-toolbar { align-items:flex-start; flex-direction:column; } .bulk-preview-toolbar-actions { width:100%; justify-content:flex-start; } }
        .bulk-preview-table { width:100%; border-collapse:collapse; }
        .bulk-preview-table th,.bulk-preview-table td { border:1px solid #ddd; padding:9px; text-align:center; vertical-align:middle; }
        .bulk-preview-toolbar p { margin:6px 0 0; }
        .bulk-preview-legend { display:flex; flex-wrap:wrap; gap:8px 16px; margin-top:10px; color:#71666a; font-size:.82rem; }
        .bulk-preview-legend span { display:inline-flex; align-items:center; gap:6px; }
        .bulk-row-status { display:inline-flex; align-items:center; gap:6px; padding:5px 9px; border-radius:999px; font-size:.76rem; font-weight:700; white-space:nowrap; }
        .bulk-row-status.is-new { color:#1f6b3f; background:#e8f6ee; border:1px solid #bfe3cd; }
        .bulk-row-status.is-existing { color:#805400; background:#fff4dc; border:1px solid #f1d77a; }
        .bulk-status-dot { width:8px; height:8px; border-radius:50%; background:currentColor; }
        .bulk-preview-toolbar-actions button:disabled { opacity:.45; cursor:not-allowed; }
        .bulk-preview-errors { color:#a40000; }
        .bulk-preview-edit-cell { white-space:nowrap; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button,
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button:hover,
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button:disabled { display:inline-grid; place-items:center; width:44px; height:44px; padding:9px !important; color:#2a1f21 !important; background:#ffd43b !important; border:1px solid #e4b91f !important; border-radius:8px !important; cursor:pointer; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button:hover:not(:disabled) { background:#f2c21b !important; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button:disabled { opacity:.45; cursor:not-allowed; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button:focus-visible { outline:3px solid #8f1019; outline-offset:2px; }
        html body.admin-body-layout .bulk-preview-toolbar-actions .bulk-preview-edit-button svg { display:block; width:22px; height:22px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
        .bulk-edit-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; text-align:left; }
        .bulk-edit-grid label { display:block; color:#514d56; font-size:.82rem; font-weight:700; }
        .bulk-edit-grid input,.bulk-edit-grid select { width:100%; min-height:42px; margin-top:5px; padding:9px 10px; color:#302c35; background:#fff; border:1px solid #d9d6dc; border-radius:7px; box-sizing:border-box; font:inherit; }
        .bulk-edit-grid input:focus,.bulk-edit-grid select:focus { border-color:#8f1019; outline:3px solid rgba(143,16,25,.11); }
        @media (max-width:560px) { .bulk-edit-grid { grid-template-columns:1fr; } }
        .bulk-import-message { background:#e8ffe9; border:1px solid #267d35; padding:12px; border-radius:6px; }
        .bulk-import-error { background:#ffe8e8; border:1px solid #c88; padding:12px; border-radius:6px; }
        .bulk-import-table-wrap { overflow:auto; margin-top:18px; }

        /* ===== Student list: Option 2 (tabs) ===== */
        html body.admin-body-layout .dashboard-container-admin.student-page-container { display:block; padding:12px 0 24px !important; background:transparent !important; border:0 !important; border-radius:0 !important; }
        html body.admin-body-layout .dashboard-container-admin.student-page-container > #mainCard { width:100%; margin:0 !important; padding:0 !important; overflow:hidden; background:#fff !important; border:1px solid #e8dfdc !important; border-radius:12px !important; box-shadow:none !important; }
        .student-tabs { display:flex; gap:4px; padding:0 14px; overflow-x:auto; overflow-y:hidden; scrollbar-width:none; -ms-overflow-style:none; background:#fbf8f6; border-bottom:1px solid #e8dfdc; }
        .student-tabs::-webkit-scrollbar { display:none; }
        html body.admin-body-layout .student-tabs .student-tab { display:inline-flex; align-items:center; gap:8px; margin:0 0 -1px; padding:15px 18px; color:#71666a !important; background:transparent !important; border:0 !important; border-bottom:3px solid transparent !important; border-radius:0 !important; font-size:.95rem; font-weight:600 !important; white-space:nowrap; cursor:pointer; transition:color .15s ease, background-color .15s ease, border-color .15s ease; }
        html body.admin-body-layout .student-tabs .student-tab:hover { color:#650912 !important; background:#fff4dc !important; }
        html body.admin-body-layout .student-tabs .student-tab:focus-visible { outline:3px solid #f4a51c !important; outline-offset:-3px; }
        html body.admin-body-layout .student-tabs .student-tab.is-active { color:#8f1019 !important; background:#fff !important; border-bottom-color:#f4a51c !important; font-weight:800 !important; }
        html body.admin-body-layout .student-tabs .student-tab.is-active .count-pill { color:#fff; background:#8f1019; }
        .count-pill { padding:2px 9px; color:#650912; background:#fff4dc; border-radius:999px; font-size:.78rem; font-weight:600; line-height:1.5; }
        .count-pill.is-alert { color:#fff; background:#8f1019; }
        .student-pane { padding:22px; }
        .student-pane[hidden] { display:none !important; }
        .student-toolbar { display:flex; align-items:center; justify-content:space-between; gap:16px; margin-bottom:16px; }
        .student-search-group { display:flex; align-items:center; flex-wrap:wrap; gap:12px; min-width:0; }
        .student-year-summary { display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
        .student-year-count { display:inline-flex; align-items:center; gap:6px; padding:8px 11px; color:#650912; background:#fbf8f6; border:1px solid #e8dfdc; border-radius:8px; font-size:.82rem; white-space:nowrap; }
        button.student-year-count { font-family:inherit; cursor:pointer; }
        button.student-year-count:hover, button.student-year-count.is-selected { color:#fff; background:#8f1019; border-color:#8f1019; }
        button.student-year-count:focus-visible { outline:3px solid #f4a51c; outline-offset:2px; }
        .student-year-count.is-total { color:#fff; background:#8f1019; border-color:#8f1019; }
        html body.admin-body-layout .student-search { position:relative; display:flex; align-items:center; max-width:420px; }
        html body.admin-body-layout .student-search svg.icon-svg { position:absolute; left:12px; width:16px !important; height:16px !important; max-width:none !important; max-height:none !important; margin:0 !important; color:#8f1019; pointer-events:none; }
        html body.admin-body-layout .student-search #studentSearchInput { width:100%; height:44px; margin:0 !important; padding:0 14px 0 38px !important; font-size:.9rem; font-weight:500; color:#30262a; background:#fff; border:1px solid #d9d2d0 !important; border-radius:8px !important; }
        html body.admin-body-layout #panelStudents .table-wrapper { margin:0; overflow-x:auto; border:1px solid #e8dfdc; border-radius:10px; }
        html body.admin-body-layout #studentTable { margin:0 !important; border:0 !important; }
        html body.admin-body-layout .student-actions { display:flex; justify-content:center; gap:8px; }
        html body.admin-body-layout .student-actions .student-action-button { width:42px; height:42px; padding:0 !important; color:#fff !important; border-radius:8px !important; }
        html body.admin-body-layout .student-actions .student-action-edit { color:#2a1f21 !important; background:#ffd43b !important; border-color:#e4b91f !important; }
        html body.admin-body-layout .student-actions .student-action-delete { color:#fff !important; background:#dc2626 !important; border-color:#b91c1c !important; }
        html body.admin-body-layout .student-actions .student-action-edit:hover { background:#f2c21b !important; border-color:#d5a900 !important; transform:none !important; }
        html body.admin-body-layout .student-actions .student-action-delete:hover { background:#b91c1c !important; border-color:#991b1b !important; transform:none !important; }
        html body.admin-body-layout .student-actions svg.icon-svg { width:22px !important; height:22px !important; max-width:none !important; max-height:none !important; margin:0 !important; }
        html body.admin-body-layout .pagination-bar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-top:16px; }
        html body.admin-body-layout .pagination-info { color:#71666a; font-size:.88rem; font-weight:500; text-transform:none !important; }
        html body.admin-body-layout .btn-pagi { display:inline-flex; align-items:center; gap:8px; padding:10px 16px; color:#650912 !important; background:#fff !important; border:1px solid #e0d4d1 !important; border-radius:8px !important; font-size:.88rem; font-weight:600 !important; text-transform:none !important; }
        html body.admin-body-layout .btn-pagi:hover:not(:disabled) { background:#fbf8f6 !important; transform:none !important; }
        html body.admin-body-layout .btn-pagi:disabled { opacity:.45; cursor:not-allowed; }
        html body.admin-body-layout .dashboard-container-admin.student-page-container > #bulkStudentUpload { width:100%; margin:0 !important; padding:22px !important; overflow:visible; background:#fff !important; border:0 !important; border-radius:0 !important; box-shadow:none !important; }
        #bulkStudentUpload .bulk-sub { margin:0; color:#71666a; font-size:.9rem; line-height:1.5; }
        #bulkStudentUpload .bulk-help { margin:10px 0 16px; color:#71666a; font-size:.88rem; }
        #bulkStudentUpload .bulk-help summary { width:max-content; cursor:pointer; color:#8f1019; font-weight:600; }
        #bulkStudentUpload .bulk-help p { margin:8px 0 0; line-height:1.6; }
        html body.admin-body-layout #bulkStudentUpload :is(.bulk-import-message,.bulk-import-error) { margin:0 0 12px; padding:12px 14px; border-radius:8px; font-size:.9rem; }
        html body.admin-body-layout #bulkStudentUpload .bulk-import-message { color:#1f6b3f; background:#e8f6ee; border:1px solid #bfe3cd; }
        html body.admin-body-layout #bulkStudentUpload .bulk-import-error { color:#8f1019; background:#fdecee; border:1px solid #f0c4c8; }
        .bulk-form { display:flex; align-items:stretch; flex-wrap:wrap; gap:14px; }
        .bulk-dropzone { position:relative; flex:1 1 300px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:4px; min-height:120px; padding:16px; text-align:center; color:#71666a; background:#fdf7f6; border:1.5px dashed #d8b9b6; border-radius:10px; cursor:pointer; transition:background-color .15s ease,border-color .15s ease; }
        .bulk-dropzone:hover,.bulk-dropzone.is-drag { background:#fbeeee; border-color:#8f1019; }
        .bulk-dropzone.has-file { background:#fff4dc; border-color:#f4a51c; }
        .bulk-dropzone input[type=file] { position:absolute; inset:0; width:100%; height:100%; margin:0; padding:0; opacity:0; cursor:pointer; }
        html body.admin-body-layout .bulk-dropzone svg.icon-svg { width:28px !important; height:28px !important; max-width:none !important; max-height:none !important; margin:0 !important; color:#8f1019; }
        .bulk-drop-title { color:#650912; font-size:.95rem; font-weight:600; word-break:break-all; }
        .bulk-drop-hint { font-size:.8rem; }
        .bulk-actions { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:10px; }
        html body.admin-body-layout .bulk-upload-button { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:44px; padding:0 20px; border-radius:8px; font-weight:600; white-space:nowrap; }
        html body.admin-body-layout .bulk-upload-template { color:#8f1019; font-size:.88rem; font-weight:600; text-decoration:underline; }
        @media (max-width:760px) { .student-toolbar { align-items:stretch; flex-direction:column; } .student-search-group { align-items:stretch; flex-direction:column; } html body.admin-body-layout .student-search { max-width:none; } .student-year-summary { gap:6px; } .student-year-count { padding:7px 9px; font-size:.78rem; } }
        @media (max-width:640px) { .student-pane { padding:16px; } .bulk-actions,.bulk-actions .bulk-upload-button { width:100%; } }

        /* ===== Dropzone: full-width layout with drag feedback ===== */
        html body.admin-body-layout .bulk-form { flex-direction:column; align-items:stretch; flex-wrap:nowrap; gap:14px; }
        html body.admin-body-layout .bulk-dropzone {
            flex:none; width:100%; box-sizing:border-box; min-height:150px;
            transition:transform .15s ease, background-color .15s ease, border-color .15s ease, box-shadow .15s ease;
        }
        html body.admin-body-layout .bulk-dropzone.is-drag {
            transform:scale(1.015); background:#fbeeee; border:2px solid #8f1019;
            box-shadow:0 8px 24px rgba(143,16,25,.18);
        }
        .bulk-dropzone.is-drag svg.icon-svg,
        .bulk-dropzone.is-drag .fa-upload { animation:dzBounce .7s ease-in-out infinite; }
        @keyframes dzBounce { 0%,100% { transform:translateY(0); } 50% { transform:translateY(-6px); } }
        html body.admin-body-layout .bulk-dropzone.is-invalid {
            border-color:#dc2626; background:#fdecee; animation:dzShake .4s;
        }
        .bulk-dropzone.is-invalid .bulk-drop-title { color:#b91c1c; }
        @keyframes dzShake { 0%,100% { transform:translateX(0); } 25% { transform:translateX(-6px); } 75% { transform:translateX(6px); } }
        html body.admin-body-layout .bulk-actions {
            flex-direction:row; align-items:center; justify-content:flex-start;
            flex-wrap:wrap; gap:10px 16px; width:100%;
        }
        @media (max-width:640px) {
            html body.admin-body-layout .bulk-actions { flex-direction:column; align-items:stretch; }
        }
        /* ===== Year filter: bilang laging nakikita (pill) ===== */
        html body.admin-body-layout button.student-year-count.year-filter {
            color:#1f1f1f !important; background:#fff !important; border:1px solid #d2d2d2 !important;
            transition:color .15s ease, background-color .15s ease, border-color .15s ease, box-shadow .15s ease, transform .15s ease;
        }
        html body.admin-body-layout button.student-year-count.year-filter:hover,
        html body.admin-body-layout button.student-year-count.year-filter.is-selected,
        html body.admin-body-layout button.student-year-count.year-filter.is-selected:hover {
            color:#fff !important; background:#8f1019 !important; border-color:#8f1019 !important;
            box-shadow:0 3px 8px rgba(143,16,25,.18);
        }
        html body.admin-body-layout .student-year-count strong {
            display:inline-flex; align-items:center; justify-content:center;
            min-width:24px; padding:1px 8px;
            color:#fff !important; background:#8f1019 !important;
            border-radius:999px; font-size:.78rem; font-weight:700; line-height:1.5;
            opacity:1 !important; visibility:visible !important;
        }
        html body.admin-body-layout button.student-year-count.year-filter:hover strong,
        html body.admin-body-layout button.student-year-count.year-filter.is-selected strong {
            color:#8f1019 !important; background:#fff !important;
        }
        html body.admin-body-layout .student-year-count.is-total strong {
            color:#8f1019 !important; background:#fff !important;
        }
        </style>
</head>
<body class="admin-body-layout">

    <div id="loading-overlay">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text" id="loaderText" style="margin-top: 25px; font-weight: 900; background: #000; color: #fff; padding: 8px 20px;">Processing Request...</div>
    </div>

    <div id="success-modal-new">
        <div class="success-card">
            <div class="circle-wrap" id="circleWrap">
                <svg class="circle-check" viewBox="0 0 100 100">
                    <circle class="circle-check-bg" cx="50" cy="50" r="45"/>
                    <polyline class="circle-check-tick" points="28,52 44,66 72,36"/>
                    <g class="circle-error-mark" style="display:none;">
                        <line x1="35" y1="35" x2="65" y2="65"/>
                        <line x1="65" y1="35" x2="35" y2="65"/>
                    </g>
                </svg>
            </div>
            <h2>Successful</h2>
            <p id="successMessage" style="font-weight: bold; margin-top: 15px; text-transform: uppercase;"></p>
        </div>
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
            <li><a href="student_list.php" class="active"><i class="fas fa-user-graduate"></i> Student List</a></li>
            <li><a href="logbook.php"><i class="fas fa-book"></i> E-Logbook</a></li>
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
            <h2 class="welcome-text">STUDENT MANAGEMENT</h2>
        </header>

        <div class="dashboard-container-admin student-page-container">
    <div class="dashboard-card-admin" id="mainCard">
        <div class="student-tabs" role="tablist" aria-label="Student management sections">
            <button type="button" class="student-tab is-active" id="tabStudents" role="tab" aria-selected="true" aria-controls="panelStudents">
                Registered Students
            </button>
            <button type="button" class="student-tab" id="tabUpload" role="tab" aria-selected="false" aria-controls="bulkStudentUpload" tabindex="-1">
                Upload Queue
                <?php if ($bulkUploadPreview): ?><span class="count-pill is-alert"><?php echo count($bulkUploadPreview); ?></span><?php endif; ?>
            </button>
        </div>

        <div class="student-pane" id="panelStudents" role="tabpanel" aria-labelledby="tabStudents">
            <div class="student-toolbar">
                <div class="student-search-group">
                    <label class="student-search" for="studentSearchInput">
                        <i class="fas fa-search" aria-hidden="true"></i>
                        <input type="text" id="studentSearchInput" placeholder="Search by name or contact number" autocomplete="off">
                    </label>
                    <div class="student-year-summary" aria-label="Filter students by year level">
                    <button type="button" class="student-year-count year-filter is-selected" data-year="" aria-pressed="true">All <strong id="countYearAll">0</strong></button>
                    <button type="button" class="student-year-count year-filter" data-year="1st Year" aria-pressed="false">1st Year <strong id="countYear1">0</strong></button>
                    <button type="button" class="student-year-count year-filter" data-year="2nd Year" aria-pressed="false">2nd Year <strong id="countYear2">0</strong></button>
                    <button type="button" class="student-year-count year-filter" data-year="3rd Year" aria-pressed="false">3rd Year <strong id="countYear3">0</strong></button>
                    <button type="button" class="student-year-count year-filter" data-year="4th Year" aria-pressed="false">4th Year <strong id="countYear4">0</strong></button>
                    <button type="button" class="student-year-count year-filter" data-year="Graduated" aria-pressed="false">Graduated <strong id="countYearGrad">0</strong></button>
                    </div>
                </div>
                <span class="student-year-count is-total" aria-label="Total students">Total <strong id="countAllStudents">0</strong></span>
            </div>
            <div class="table-wrapper">
                <table id="studentTable">
                    <thead><tr><th class="select-col"><input type="checkbox" id="selectAll" class="brutal-checkbox"></th><th>Student No.</th><th>Name</th><th>Contact Number</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php
                        $res = $conn->query("SELECT user_id, name, email, contact_number, gender, student_id, course, year_level, fb_name FROM users WHERE user_type='student' ORDER BY name ASC");
                        if (!$res) {
                            error_log('Student list query failed: ' . $conn->error);
                            http_response_code(500);
                            exit('Unable to load student records.');
                        }
                        while($row = $res->fetch_assoc()){
                            $row['year_level'] = sdf_normalize_year_level($row['year_level'] ?? '');
                            $json = json_encode($row, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                            if ($json === false) {
                                error_log('Student JSON encoding failed for user ID ' . (int)$row['user_id']);
                                continue;
                            }
                            $jsData = htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        ?>
                            <tr class="request-row" data-year-level="<?php echo htmlspecialchars($row['year_level'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                                <td class="select-col"><input type="checkbox" class="student-checkbox row-checkbox brutal-checkbox" value='<?php echo $jsData; ?>'></td>
                                <td><?php echo htmlspecialchars($row['student_id'] ?? '-'); ?></td>
                                <td class="student-display-name"><?php echo htmlspecialchars(sdf_format_student_name($row['name'])); ?></td>
                                <td><?php echo htmlspecialchars($row['contact_number'] ?? '-'); ?></td>
                                <td><div class="student-actions">
                                    <button type="button" class="student-action-button student-action-edit" data-user='<?php echo $jsData; ?>' title="Edit student" aria-label="Edit <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-edit" aria-hidden="true"></i></button>
                                    <button type="button" class="student-action-button student-action-delete" data-user-id="<?php echo (int)$row['user_id']; ?>" title="Delete student" aria-label="Delete <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-trash-alt" aria-hidden="true"></i></button>
                                </div></td>
                            </tr>
                        <?php } ?>
                        <tr id="noSearchResultsRow" class="search-empty-row" style="display:none;"><td colspan="5" style="text-align:center;padding:14px 12px;">No students found.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar">
                <div class="pagination-info" id="pageInfo">Showing 0 to 0 of 0</div>
                <div class="pagination-btns">
                    <button class="btn-pagi" id="prevBtn" disabled><i class="fas fa-arrow-left"></i> Previous</button>
                    <button class="btn-pagi" id="nextBtn" disabled>Next <i class="fas fa-arrow-right"></i></button>
                </div>
            </div>
        </div>

        <section class="student-pane bulk-upload-pane" id="bulkStudentUpload" role="tabpanel" aria-labelledby="tabUpload" hidden>
            <p class="bulk-sub">Create many student accounts at once from a CSV or Excel (.xlsx) file.</p>
            <details class="bulk-help">
                <summary>File requirements</summary>
                <p><strong>Remember:</strong> CSV files and every worksheet in an Excel workbook are scanned for a student header row, even when it appears below title or note rows. Each worksheet can use a different header row and column order. Required columns are <strong>Student ID, Gender, Course, Year Level, Email, and Contact Number</strong>, plus either <strong>Full Name</strong> or supported name-part columns. The optional <strong>Ext</strong> value is added after the name. Existing Student IDs update the matching account while preserving its password; new Student IDs create accounts with the Student ID as the initial password. Duplicate Student IDs and emails across worksheets are flagged before import. Use valid gender values, course acronyms (e.g., BSIT), and consistent year-level formats (e.g., 4th Year). Ensure all required fields are completed before importing.</p>
            </details>
            <?php foreach ($bulkUploadErrors as $bulkError): ?><?php if ($bulkError !== 'Fix all validation errors before importing. No accounts were created.'): ?><p class="bulk-import-error"><?php echo htmlspecialchars($bulkError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p><?php endif; ?><?php endforeach; ?>
            <form method="POST" enctype="multipart/form-data" class="bulk-form" id="bulkUploadForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <input type="hidden" name="MAX_FILE_SIZE" value="10485760">
                <label class="bulk-dropzone" for="studentFileInput">
                    <i class="fas fa-upload" aria-hidden="true"></i>
                    <span class="bulk-drop-title" id="bulkFileName">Choose a CSV or .xlsx file</span>
                    <span class="bulk-drop-hint">Drop a file here or click to browse. Maximum 10 MB. Supported formats: .xlsx and .csv.</span>
                    <input type="file" id="studentFileInput" name="student_file" accept=".csv,.xlsx" required>
                </label>
                <div class="bulk-actions">
                    <button class="bulk-upload-button" type="submit" name="preview_upload"><i class="fas fa-upload" aria-hidden="true"></i> Upload and Preview</button>
                </div>
            </form>
            <?php if ($bulkUploadPreview): $bulkValidCount = 0; foreach ($bulkUploadPreview as $bulkRow) if (!$bulkRow['errors']) $bulkValidCount++; ?>
                <form method="POST" id="bulkPreviewForm">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                    <div class="bulk-preview-toolbar">
                        <div>
                            <h3>Preview (<?php echo count($bulkUploadPreview); ?> records)</h3>
                            <p><?php echo $bulkValidCount; ?> valid, <?php echo count($bulkUploadPreview) - $bulkValidCount; ?> with errors.</p>
                            <div class="bulk-preview-legend" aria-label="Account status legend">
                                <span><i class="bulk-status-dot" style="color:#1f6b3f" aria-hidden="true"></i> New account</span>
                                <span><i class="bulk-status-dot" style="color:#805400" aria-hidden="true"></i> Existing account update</span>
                            </div>
                        </div>
                        <div class="bulk-preview-toolbar-actions">
                            <button class="bulk-upload-button bulk-preview-import" type="submit" name="import_selected_rows" aria-label="Import selected rows" title="Import selected rows" disabled>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12"></path><path d="m7 10 5 5 5-5"></path><path d="M5 17v3a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-3"></path></svg>
                            </button>
                            <button class="bulk-upload-button bulk-preview-edit-button" type="button" id="editSelectedPreviewRow" aria-label="Edit selected row" title="Select one row to edit" disabled>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"></path><path d="m16.5 3.5 4 4L9 19l-5 1 1-5z"></path></svg>
                            </button>
                            <button class="bulk-upload-button bulk-preview-delete" type="submit" name="delete_selected_rows" aria-label="Delete selected rows" title="Delete selected rows" disabled>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18"></path><path d="M8 6V4h8v2"></path><path d="m19 6-1 14H6L5 6"></path><path d="M10 11v5"></path><path d="M14 11v5"></path></svg>
                            </button>
                        </div>
                    </div>
                    <div class="bulk-import-table-wrap"><table class="bulk-preview-table">
                        <thead><tr><th><input class="bulk-preview-select" type="checkbox" id="selectAllPreviewRows" aria-label="Select all rows"></th><th>Student ID</th><th>Full Name</th><th>Gender</th><th>Email</th><th>Contact Number</th><th>Course</th><th>Year Level</th><th>Validation</th></tr></thead>
                        <tbody>
                        <?php foreach ($bulkUploadPreview as $previewIndex => $bulkRow): ?>
                            <tr>
                                <td><input class="bulk-preview-select" type="checkbox" name="selected_rows[]" value="<?php echo (int)$previewIndex; ?>" data-preview-index="<?php echo (int)$previewIndex; ?>" data-student-id="<?php echo htmlspecialchars($bulkRow['student_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-name="<?php echo htmlspecialchars($bulkRow['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-greeting-name="<?php echo htmlspecialchars($bulkRow['greeting_name'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-gender="<?php echo htmlspecialchars($bulkRow['gender'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-email="<?php echo htmlspecialchars($bulkRow['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-contact="<?php echo htmlspecialchars($bulkRow['contact'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-course="<?php echo htmlspecialchars($bulkRow['course'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" data-year-level="<?php echo htmlspecialchars($bulkRow['year_level'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" aria-label="Select <?php echo htmlspecialchars($bulkRow['line'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"></td>
                                <td>
                                    <?php $isExistingAccount = ($bulkRow['action'] ?? '') === 'Update existing'; ?>
                                    <span class="bulk-row-status <?php echo $isExistingAccount ? 'is-existing' : 'is-new'; ?>">
                                        <i class="bulk-status-dot" aria-hidden="true"></i>
                                        <?php echo htmlspecialchars($bulkRow['student_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                        &middot; <?php echo $isExistingAccount ? 'Existing' : 'New'; ?>
                                    </span>
                                </td>
                                <td><?php echo htmlspecialchars($bulkRow['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars(ucfirst($bulkRow['gender']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($bulkRow['email'] ?: '(none)', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($bulkRow['contact'] ?: '(none)', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($bulkRow['course'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($bulkRow['year_level'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                                <td class="bulk-validation <?php echo $bulkRow['errors'] ? 'has-errors' : 'is-ready'; ?>"><?php echo htmlspecialchars(implode(' ', $bulkRow['errors']) ?: 'Ready to import', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </form>
            <?php endif; ?>
        </section>
    </div>
</div>

    <div class="modal-overlay" id="previewEditModal" aria-hidden="true">
        <div class="custom-modal" style="width:min(560px, calc(100vw - 32px)); max-height:90vh; overflow:auto; box-sizing:border-box;">
            <h2 class="modal-title">Edit Preview Record</h2>
            <p class="modal-text" style="margin-bottom:18px;">Changes are saved to this upload preview only. The student account is updated after import.</p>
            <form method="POST" id="previewEditForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <input type="hidden" name="save_preview_edit" value="1">
                <input type="hidden" name="preview_index" id="editPreviewIndex">
                <div class="bulk-edit-grid">
                    <label>Student ID<input type="text" name="student_id" id="editPreviewStudentId" required pattern="[0-9]{2}-[0-9]{5}" maxlength="8" placeholder="YY-#####"></label>
                    <label>Full Name<input type="text" name="name" id="editPreviewName" required maxlength="150"></label>
                    <label>First Name for Welcome Notification<input type="text" name="greeting_name" id="editPreviewGreetingName" maxlength="100" required></label>
                    <label>Gender<select name="gender" id="editPreviewGender" required><option value="">Select gender</option><option value="male">Male</option><option value="female">Female</option></select></label>
                    <label>Email<input type="email" name="email" id="editPreviewEmail" required maxlength="150"></label>
                    <label>Contact Number<input type="text" name="contact" id="editPreviewContact" required maxlength="20"></label>
                    <label>Course<select name="course" id="editPreviewCourse" required>
                        <option value="">Select course</option><option>BSIT</option><option>BSHM</option><option>BSEd (English)</option><option>BSEd (Filipino)</option><option>BEEd</option><option>BSAIS</option><option>BSCrim</option><option>BSA (Animal Science)</option><option>BSA (Crop Science)</option><option>DAT</option>
                    </select></label>
                    <label>Year Level<select name="year_level" id="editPreviewYearLevel" required>
                        <option value="">Select year level</option><option>1st Year</option><option>2nd Year</option><option>3rd Year</option><option>4th Year</option><option>Graduated</option>
                    </select></label>
                </div>
                <div class="modal-btns">
                    <button type="submit" class="btn-confirm">Save Changes</button>
                    <button type="button" class="btn-cancel" id="cancelPreviewEdit">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="editModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 4000; justify-content: center; align-items: center; padding: 20px;">
        <div class="brutal-modal-content" style="max-width: 600px; width: 100%; background:#fff; border:5px solid #000; padding:20px; max-height: 90vh; overflow-y: auto; box-shadow: 12px 12px 0px #000;">
            <h2 style="margin-top: 0; text-transform: uppercase; border-bottom: 4px solid #000; padding-bottom: 10px; font-weight: 900;">Edit Student Info</h2>
            <form id="preSaveForm" style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 20px;">
                <input type="hidden" id="editUserId">
                <div style="grid-column: span 2;"><label style="font-weight: 900;">STUDENT ID</label><input type="text" id="editStudentId" class="brutal-input"></div>
                <div style="grid-column: span 2;"><label style="font-weight: 900;">FULL NAME</label><input type="text" id="editName" class="brutal-input" required></div>
                <div><label style="font-weight: 900;">EMAIL</label><input type="email" id="editEmail" class="brutal-input" required></div>
                <div><label style="font-weight: 900;">CONTACT</label><input type="text" id="editContact" class="brutal-input"></div>
                <div><label style="font-weight: 900;">COURSE</label>
                    <select id="editCourse" class="brutal-input">
                        <option value="">Select Course</option>
                        <option value="Bachelor of Science in Information Technology">BSIT</option>
                        <option value="Bachelor of Science in Computer Hospitality Management">BSHM</option>
                        <option value="Bachelor of Science in Education (Major in English)">BSEd (English)</option>
                        <option value="Bachelor of Science in Education (Major in Filipino)">BSEd (Filipino)</option>
                        <option value="Bachelor of Elementary Education">BEEd</option>
                        <option value="Bachelor of Science in Accountancy Information System">BSAIS</option>
                        <option value="Bachelor of Science in Criminology">BSCrim</option>
                        <option value="Bachelor of Science in Architecture (Major in Animal Science)">BSA (Animal Science)</option>
                        <option value="Bachelor of Science in Architecture (Major in Crop Science)">BSA (Crop Science)</option>
                        <option value="Diploma in Agricultural Technology">DAT</option>
                    </select>
                </div>
                <div><label style="font-weight: 900;">GENDER</label>
                    <select id="editGender" class="brutal-input">
                        <option value="male">Male</option>
                        <option value="female">Female</option>
                    </select>
                </div>
                <div><label style="font-weight: 900;">YEAR LEVEL</label>
                    <select id="editYearLevel" class="brutal-input">
                        <option value="1st Year">1st Year</option>
                        <option value="2nd Year">2nd Year</option>
                        <option value="3rd Year">3rd Year</option>
                        <option value="4th Year">4th Year</option>
                        <option value="Graduated">Graduated</option>
                    </select>
                </div>
                <div><label style="font-weight: 900;">NEW PASSWORD</label><input type="password" id="editPassword" placeholder="Leave blank" minlength="6" class="brutal-input"></div>
                <div style="grid-column: span 2; display: flex; gap: 15px; margin-top: 10px;">
                    <button type="button" class="modal-edit-btn" onclick="triggerFinalSign()" style="flex: 1; padding: 15px; background: #f1c40f; border: 3px solid #000; box-shadow: 4px 4px 0px #000; font-weight: 900; cursor: pointer; text-transform: uppercase;">UPDATE INFO</button>
                    <button type="button" class="modal-edit-btn" onclick="closeEditModal()" style="flex: 1; padding: 15px; background: #eee; border: 3px solid #000; box-shadow: 4px 4px 0px #000; font-weight: 900; cursor: pointer; text-transform: uppercase;">CANCEL</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal-overlay" id="finalConfirmModal">
        <div class="custom-modal">
            <i class="fas fa-floppy-disk modal-svg" style="color: #3498db; font-size: 3rem; margin-bottom: 10px;"></i>
            <h2 class="modal-title">Save Changes?</h2>
            <p class="modal-text">Are you sure you want to update this student's record?</p>
            <div class="modal-btns">
                <button type="button" class="btn-confirm" onclick="submitFinalForm()">SAVE</button>
                <button type="button" class="btn-cancel" onclick="closeFinalConfirmModal()">CANCEL</button>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="deleteConfirmModal">
        <div class="custom-modal">
            <i class="fas fa-triangle-exclamation modal-svg" style="color: #ff4757; font-size: 3rem; margin-bottom: 10px;"></i>
            <h2 class="modal-title">Delete Student?</h2>
            <p class="modal-text">Are you sure you want to delete this student?</p>
            <div class="modal-btns">
                <button type="button" class="btn-delete" id="confirmDeleteBtn">DELETE</button>
                <button type="button" class="btn-cancel" onclick="closeDeleteModal()">CANCEL</button>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="previewDeleteModal">
        <div class="custom-modal">
            <i class="fas fa-trash-can modal-svg" aria-hidden="true"></i>
            <h2 class="modal-title">Remove selected rows?</h2>
            <p class="modal-text">The selected rows will be removed from this preview. Your student records won't be affected.</p>
            <div class="modal-btns">
                <button type="button" class="btn-delete" id="confirmPreviewDelete">REMOVE</button>
                <button type="button" class="btn-cancel" id="cancelPreviewDelete">CANCEL</button>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="messageModal">
        <div class="custom-modal">
            <i class="fas fa-info-circle modal-svg" aria-hidden="true"></i>
            <h2 class="modal-title">NOTICE</h2>
            <p class="message-text" id="messageText">Please select only one user to edit.</p>
            <button type="button" class="btn-ok" id="messageOk">OK</button>
        </div>
    </div>

    <form id="hiddenSubmitForm" method="POST" style="display:none;">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="edit_student" value="1">
        <input type="hidden" name="user_id" id="finalUserId">
        <input type="hidden" name="student_id" id="finalStudentId">
        <input type="hidden" name="name" id="finalName">
        <input type="hidden" name="email" id="finalEmail">
        <input type="hidden" name="contact_number" id="finalContact">
        <input type="hidden" name="gender" id="finalGender">
        <input type="hidden" name="course" id="finalCourse">
        <input type="hidden" name="year_level" id="finalYearLevel">
        <input type="hidden" name="password" id="finalPassword">
    </form>
    <form id="hiddenDeleteForm" method="POST" style="display:none;">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="delete_user" id="deleteUserInput">
    </form>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script>
        let deleteUserId = null;

        // --- PAGINATION ---
        const PAGE_LIMIT = 50;
        let currentPage  = 1;
        let selectedYearFilter = '';

        function renderPage(page) {
            // Only paginate rows not hidden by search
            const rows  = $('#studentTable tbody tr.request-row:not(.search-hidden)').toArray();
            const total = rows.length;
            const start = (page - 1) * PAGE_LIMIT;
            const end   = Math.min(start + PAGE_LIMIT, total);
            // Hide all rows first to ensure search-hidden rows stay hidden
            $('#studentTable tbody tr.request-row').hide();
            rows.slice(start, end).forEach(row => $(row).show());

            $('#pageInfo').text(total === 0
                ? 'No students found'
                : `Showing ${start + 1} to ${end} of ${total}`
            );
            $('#prevBtn').prop('disabled', page <= 1);
            $('#nextBtn').prop('disabled', end >= total);
        }

        function resetPagination() {
            currentPage = 1;
            renderPage(currentPage);
        }

        function normalizeYearKey(value) {
            const year = (value || '').replace(/\s+/g, ' ').trim();
            return year === 'Alumni / Graduate' ? 'Graduated' : year;
        }

        function updateYearSummary() {
            const counts = { '1st Year': 0, '2nd Year': 0, '3rd Year': 0, '4th Year': 0, 'Graduated': 0 };
            const rows = $('#studentTable tbody tr.request-row');
            rows.each(function() {
                const yearLevel = normalizeYearKey($(this).attr('data-year-level'));
                if (Object.prototype.hasOwnProperty.call(counts, yearLevel)) counts[yearLevel]++;
            });
            $('#countYearAll').text(rows.length);
            $('#countYear1').text(counts['1st Year']);
            $('#countYear2').text(counts['2nd Year']);
            $('#countYear3').text(counts['3rd Year']);
            $('#countYear4').text(counts['4th Year']);
            $('#countYearGrad').text(counts['Graduated']);
            $('#countAllStudents').text(selectedYearFilter ? (counts[selectedYearFilter] || 0) : rows.length);
        }

        function showMessageModal(message) {
            $('#messageText').text(message);
            $('#messageModal').css('display', 'flex');
        }

        $(document).ready(function(){
            // Init pagination on load
            renderPage(currentPage);
            updateYearSummary();

            $('#messageOk').on('click', function() {
                $('#messageModal').hide();
            });

            $('#prevBtn').on('click', function() {
                if (currentPage > 1) { currentPage--; renderPage(currentPage); }
            });

            $('#nextBtn').on('click', function() {
                const total = $('#studentTable tbody tr.request-row:not(.search-hidden)').length;
                if (currentPage * PAGE_LIMIT < total) { currentPage++; renderPage(currentPage); }
            });

            // Success Modal Trigger
            <?php if($showUpdateInvalid): ?>
            showMessageModal('Please check the student ID, name, email, contact number, course, year level, and password fields, then try again.');
            <?php endif; ?>
            <?php if ($showBulkValidationPopup): ?>
            showMessageModal('Fix all validation errors before importing. No accounts were created.');
            <?php endif; ?>
            <?php if($showUpdateSuccess || $showDeleteSuccess): ?>
            (function() {
                const modal = document.getElementById('success-modal-new');
                const msg = document.getElementById('successMessage');
                msg.innerText = "<?php echo $showUpdateSuccess ? 'Student record updated.' : 'Student deleted successfully.'; ?>";
                modal.classList.remove('error-theme');
                modal.classList.add('is-animating');
                modal.style.display = 'flex';

                // Remove the one-time success flag so refresh won't show the modal again.
                if (window.history && window.history.replaceState) {
                    const cleanUrl = new URL(window.location.href);
                    cleanUrl.searchParams.delete('update');
                    cleanUrl.searchParams.delete('delete');
                    window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
                }
            })();
            <?php endif; ?>
            <?php if ($bulkSuccessModalMessage !== ''): ?>
            (function() {
                const modal = document.getElementById('success-modal-new');
                const msg = document.getElementById('successMessage');
                msg.textContent = <?php echo json_encode($bulkSuccessModalMessage, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
                modal.classList.remove('error-theme');
                modal.classList.add('is-animating');
                modal.style.display = 'flex';
            })();
            <?php endif; ?>

            // Sidebar Toggle
            $('#label-check').on('change', function() { $('#sidebar').toggleClass('active', this.checked); });
            $('.close-sidebar').on('click', function(e) {
                e.preventDefault();
                $('#sidebar').removeClass('active');
                $('#label-check').prop('checked', false);
            });

            // Mode Logic
            function enterMode(modeClass) {
                $('#mainCard').addClass('selection-mode');
                $('#mainCard').removeClass('edit-mode-active delete-mode-active');
                $('#mainCard').addClass(modeClass);
            }

            $("#globalEditBtn").click(function(){
                if(!$('#mainCard').hasClass('edit-mode-active')) {
                    enterMode('edit-mode-active');
                } else {
                    let checked = $(".student-checkbox:checked");
                    if(checked.length === 1) {
                        openEditModal(JSON.parse(checked.val()));
                    } else if(checked.length > 1) {
                        showMessageModal("Please select only one item to edit.");
                    } else {
                        showMessageModal("Please select one student to edit.");
                    }
                }
            });

            // Row action icons open the existing edit and delete flows.
            $("#studentTable tbody").on("click", ".student-action-edit", function(e){
                e.stopPropagation();
                openEditModal(JSON.parse($(this).attr('data-user')));
            });

            $("#studentTable tbody").on("click", ".student-action-delete", function(e){
                e.stopPropagation();
                deleteUserId = $(this).data('user-id');
                $("#deleteConfirmModal").css("display", "flex");
            });

            // Confirm Delete
            $("#confirmDeleteBtn").click(function(){
                $("#deleteConfirmModal").hide();
                $("#loaderText").text("Deleting Student...");
                $("#loading-overlay").css("display", "flex");
                $("#deleteUserInput").val(deleteUserId);
                $("#hiddenDeleteForm").submit();
            });

            // Table Selection
            $('#selectAll').on('change', function() {
                const isChecked = $(this).prop('checked');
                $('.student-checkbox:visible').prop('checked', isChecked);
                $('.request-row:visible').toggleClass('selected-row', isChecked);
            });

            $("#studentTable tbody").on("click", "tr.request-row", function(e){
                if($('#mainCard').hasClass('selection-mode')){
                    let cb = $(this).find(".student-checkbox");
                    if(!$(e.target).is(':checkbox')) cb.prop('checked', !cb.prop('checked'));
                    $(this).toggleClass('selected-row', cb.prop('checked'));
                }
            });

            // Year buttons and search combine to filter the registered students.
            function applyStudentFilters() {
                const value = $('#studentSearchInput').val().toLowerCase();
                $('#studentTable tbody tr.request-row').each(function() {
                    const matchesSearch = $(this).text().toLowerCase().indexOf(value) > -1;
                    const matchesYear = !selectedYearFilter || normalizeYearKey($(this).attr('data-year-level')) === selectedYearFilter;
                    $(this).toggleClass('search-hidden', !(matchesSearch && matchesYear));
                });
                resetPagination();
                const visible = $('#studentTable tbody tr.request-row:not(.search-hidden)').length;
                $('#noSearchResultsRow').toggle(visible === 0);
            }
            $('#studentSearchInput').on('input', applyStudentFilters);
            $('.year-filter').on('click', function() {
                selectedYearFilter = $(this).attr('data-year') || '';
                $('.year-filter').each(function() {
                    const active = (($(this).attr('data-year') || '') === selectedYearFilter);
                    $(this).toggleClass('is-selected', active).attr('aria-pressed', active ? 'true' : 'false');
                });
                updateYearSummary();
                applyStudentFilters();
            });
        });

        function openEditModal(user) {
            const courseAliases = {
                'BSIT': 'Bachelor of Science in Information Technology',
                'BSHM': 'Bachelor of Science in Computer Hospitality Management',
                'BSEd (English)': 'Bachelor of Science in Education (Major in English)',
                'BSEd (Filipino)': 'Bachelor of Science in Education (Major in Filipino)',
                'BEEd': 'Bachelor of Elementary Education',
                'BSAIS': 'Bachelor of Science in Accountancy Information System',
                'BSCrim': 'Bachelor of Science in Criminology',
                'BSA (Animal Science)': 'Bachelor of Science in Architecture (Major in Animal Science)',
                'BSA (Crop Science)': 'Bachelor of Science in Architecture (Major in Crop Science)',
                'DAT': 'Diploma in Agricultural Technology'
            };
            const normalizeYearLevel = (value) => {
                const raw = (value || '').toString().trim();
                if (!raw) return '';
                const compact = raw.replace(/\s+/g, ' ').toLowerCase();
                const map = {
                    '1st': '1st Year',
                    '1st year': '1st Year',
                    '2nd': '2nd Year',
                    '2nd year': '2nd Year',
                    '3rd': '3rd Year',
                    '3rd year': '3rd Year',
                    '4th': '4th Year',
                    '4th year': '4th Year',
                    'graduate': 'Alumni / Graduate',
                    'alumni': 'Alumni / Graduate',
                    'alumni / graduate': 'Alumni / Graduate',
                    'graduate / alumni': 'Alumni / Graduate'
                };
                return map[compact] || raw;
            };
            $("#editUserId").val(user.user_id);
            $("#editStudentId").val(user.student_id);
            $("#editName").val(user.name);
            $("#editEmail").val(user.email);
            $("#editContact").val(user.contact_number);
            $("#editGender").val(user.gender || "male");
            $("#editCourse").val(courseAliases[user.course] || user.course);
            $("#editYearLevel").val(normalizeYearLevel(user.year_level));
            $("#editModal").css("display", "flex");
        }

        function triggerFinalSign() { $("#finalConfirmModal").css("display", "flex"); }
        function closeEditModal() {
            $("#editModal").hide();
            $("#finalConfirmModal").hide();
            resetMode();
        }
        function closeFinalConfirmModal() {
            $("#finalConfirmModal").hide();
            $("#editModal").hide();
            resetMode();
        }
        function resetMode() {
            $("#mainCard").removeClass("selection-mode edit-mode-active delete-mode-active");
            $(".student-checkbox").prop("checked", false);
            $(".request-row").removeClass("selected-row");
            $("#selectAll").prop("checked", false);
            deleteUserId = null;
        }
        function closeDeleteModal() {
            $("#deleteConfirmModal").hide();
            resetMode();
        }
        
        function submitFinalForm() {
            $("#finalConfirmModal").hide();
            $("#editModal").hide();
            $("#loaderText").text("Saving Changes...");
            $("#loading-overlay").css("display", "flex");
            $("#finalUserId").val($("#editUserId").val());
            $("#finalStudentId").val($("#editStudentId").val());
            $("#finalName").val($("#editName").val().toLocaleUpperCase());
            $("#finalEmail").val($("#editEmail").val());
            $("#finalContact").val($("#editContact").val());
            $("#finalGender").val($("#editGender").val());
            $("#finalCourse").val($("#editCourse").val());
            $("#finalYearLevel").val($("#editYearLevel").val());
            $("#finalPassword").val($("#editPassword").val());
            $("#hiddenSubmitForm").submit();
        }
        // ---- Tabs ----
const tabButtons = { students: document.getElementById('tabStudents'), upload: document.getElementById('tabUpload') };
const tabPanels  = { students: document.getElementById('panelStudents'), upload: document.getElementById('bulkStudentUpload') };

function showTab(name) {
    Object.keys(tabButtons).forEach(function (key) {
        const active = key === name;
        tabButtons[key].classList.toggle('is-active', active);
        tabButtons[key].setAttribute('aria-selected', active ? 'true' : 'false');
        tabButtons[key].tabIndex = active ? 0 : -1;
        tabPanels[key].hidden = !active;
    });
    if (window.history && window.history.replaceState) {
        window.history.replaceState(null, '', name === 'upload' ? '#bulk-upload' : window.location.pathname + window.location.search);
    }
}
tabButtons.students.addEventListener('click', function () { showTab('students'); });
tabButtons.upload.addEventListener('click', function () { showTab('upload'); });
Object.keys(tabButtons).forEach(function (key) {
    tabButtons[key].addEventListener('keydown', function (event) {
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
            const next = key === 'students' ? 'upload' : 'students';
            showTab(next);
            tabButtons[next].focus();
        }
    });
});
showTab(<?php echo $openUploadTab ? "'upload'" : "(window.location.hash === '#bulk-upload' ? 'upload' : 'students')"; ?>);

// ---- Dropzone ----
const fileInput = document.getElementById('studentFileInput');
const dropzone = document.querySelector('.bulk-dropzone');
if (fileInput && dropzone) {
    const fileNameLabel = document.getElementById('bulkFileName');
    const defaultLabel = 'Choose a CSV or .xlsx file';
    const allowedType = /\.(csv|xlsx)$/i;
    const maxBytes = 10 * 1024 * 1024;

    function syncFileName() {
        const hasFile = fileInput.files.length > 0;
        fileNameLabel.textContent = hasFile ? fileInput.files[0].name : defaultLabel;
        dropzone.classList.toggle('has-file', hasFile);
        dropzone.classList.remove('is-invalid');
    }
    function rejectFile(message) {
        fileInput.value = '';
        dropzone.classList.remove('has-file', 'is-invalid');
        void dropzone.offsetWidth;
        dropzone.classList.add('is-invalid');
        fileNameLabel.textContent = message;
        window.setTimeout(syncFileName, 1500);
    }
    function acceptFile(file) {
        if (!allowedType.test(file.name)) {
            rejectFile('Invalid file. Choose a CSV or .xlsx file.');
            return;
        }
        if (file.size > maxBytes) {
            rejectFile('File is too large. Maximum size is 10 MB.');
            return;
        }
        const transfer = new DataTransfer();
        transfer.items.add(file);
        fileInput.files = transfer.files;
        syncFileName();
    }

    fileInput.addEventListener('change', function () {
        if (fileInput.files.length) acceptFile(fileInput.files[0]);
        else syncFileName();
    });
    ['dragenter', 'dragover'].forEach(function (name) {
        dropzone.addEventListener(name, function (event) {
            event.preventDefault();
            dropzone.classList.add('is-drag');
        });
    });
    ['dragleave', 'dragend'].forEach(function (name) {
        dropzone.addEventListener(name, function (event) {
            if (!event.relatedTarget || !dropzone.contains(event.relatedTarget)) dropzone.classList.remove('is-drag');
        });
    });
    dropzone.addEventListener('drop', function (event) {
        event.preventDefault();
        dropzone.classList.remove('is-drag');
        if (event.dataTransfer && event.dataTransfer.files.length) acceptFile(event.dataTransfer.files[0]);
    });
    window.addEventListener('dragover', function (event) { event.preventDefault(); });
    window.addEventListener('drop', function (event) { event.preventDefault(); });
    document.getElementById('bulkUploadForm').addEventListener('submit', function () {
        $('#loaderText').text('Reading file...');
        $('#loading-overlay').css('display', 'flex');
    });
}

// ---- Preview: selection, import, delete ----
const previewForm = document.getElementById('bulkPreviewForm');
const previewEditModal = document.getElementById('previewEditModal');
const previewEditForm = document.getElementById('previewEditForm');
function openPreviewEdit(record) {
    document.getElementById('editPreviewIndex').value = record.previewIndex || '';
    document.getElementById('editPreviewStudentId').value = record.studentId || '';
    document.getElementById('editPreviewName').value = record.name || '';
    document.getElementById('editPreviewGreetingName').value = record.greetingName || '';
    document.getElementById('editPreviewGender').value = record.gender || '';
    document.getElementById('editPreviewEmail').value = record.email || '';
    document.getElementById('editPreviewContact').value = record.contact || '';
    document.getElementById('editPreviewCourse').value = record.course || '';
    document.getElementById('editPreviewYearLevel').value = record.yearLevel || '';
    previewEditModal.style.display = 'flex';
    previewEditModal.setAttribute('aria-hidden', 'false');
    document.getElementById('editPreviewStudentId').focus();
}
function closePreviewEditModal() {
    if (!previewEditModal) return;
    previewEditModal.style.display = 'none';
    previewEditModal.setAttribute('aria-hidden', 'true');
}
document.getElementById('cancelPreviewEdit').addEventListener('click', closePreviewEditModal);
previewEditModal.addEventListener('click', function (event) {
    if (event.target === previewEditModal) closePreviewEditModal();
});
previewEditForm.addEventListener('submit', function () {
    $('#loaderText').text('Updating preview...');
    $('#loading-overlay').css('display', 'flex');
});
if (previewForm) {
    const selectAllPreviewRows = document.getElementById('selectAllPreviewRows');
    const previewRowChecks = Array.from(previewForm.querySelectorAll('input[name="selected_rows[]"]'));
    const importButton = previewForm.querySelector('button[name="import_selected_rows"]');
    const editSelectedButton = document.getElementById('editSelectedPreviewRow');
    const deleteButton = previewForm.querySelector('button[name="delete_selected_rows"]');
    const deleteModal = document.getElementById('previewDeleteModal');

    function updatePreviewSelection() {
        const selectedCount = previewRowChecks.filter(function (c) { return c.checked; }).length;
        importButton.disabled = selectedCount === 0;
        editSelectedButton.disabled = selectedCount !== 1;
        editSelectedButton.title = selectedCount === 1 ? 'Edit selected row' : 'Select one row to edit';
        deleteButton.disabled = selectedCount === 0;
        selectAllPreviewRows.checked = previewRowChecks.length > 0 && selectedCount === previewRowChecks.length;
        selectAllPreviewRows.indeterminate = selectedCount > 0 && selectedCount < previewRowChecks.length;
    }
    selectAllPreviewRows.addEventListener('change', function () {
        previewRowChecks.forEach(function (c) { c.checked = selectAllPreviewRows.checked; });
        updatePreviewSelection();
    });
    previewRowChecks.forEach(function (c) { c.addEventListener('change', updatePreviewSelection); });
    editSelectedButton.addEventListener('click', function () {
        const selected = previewRowChecks.filter(function (checkbox) { return checkbox.checked; });
        if (selected.length !== 1) return;
        const checkbox = selected[0];
        openPreviewEdit({
            previewIndex: checkbox.dataset.previewIndex,
            studentId: checkbox.dataset.studentId,
            name: checkbox.dataset.name,
            greetingName: checkbox.dataset.greetingName,
            gender: checkbox.dataset.gender,
            email: checkbox.dataset.email,
            contact: checkbox.dataset.contact,
            course: checkbox.dataset.course,
            yearLevel: checkbox.dataset.yearLevel
        });
    });

    deleteButton.addEventListener('click', function (event) {
        event.preventDefault();
        deleteModal.style.display = 'flex';
    });
    document.getElementById('cancelPreviewDelete').addEventListener('click', function () {
        deleteModal.style.display = 'none';
    });
    document.getElementById('confirmPreviewDelete').addEventListener('click', function () {
        const flag = document.createElement('input');
        flag.type = 'hidden';
        flag.name = 'delete_selected_rows';
        flag.value = '1';
        previewForm.appendChild(flag);
        deleteModal.style.display = 'none';
        $('#loaderText').text('Removing rows...');
        $('#loading-overlay').css('display', 'flex');
        previewForm.submit();
    });

    previewForm.addEventListener('submit', function (event) {
        if (event.submitter && event.submitter.name === 'import_selected_rows') {
            $('#loaderText').text('Importing students...');
            $('#loading-overlay').css('display', 'flex');
        }
    });
}
    </script>
</body>
</html>
