<?php
session_start();
date_default_timezone_set('Asia/Manila');
include "config/db.php";

$current_user = $_SESSION['user'] ?? null;
if (!$current_user) {
    header("Location: login.php");
    exit();
}

$is_admin = isset($current_user['user_type']) && $current_user['user_type'] === 'admin';
$back_fallback = $is_admin ? 'admin.php' : 'dashboard.php';
$request_id = isset($_GET['request_id']) ? (int)$_GET['request_id'] : 0;
$receipt_input = isset($_GET['file']) ? (string)$_GET['file'] : '';
$receipt_path = sdf_receipt_primary_path($receipt_input);
$download = isset($_GET['download']) && $_GET['download'] == '1';
$raw = isset($_GET['raw']) && $_GET['raw'] == '1';
$request = null;

if ($request_id <= 0 && $receipt_path !== '') {
    $request_id = sdf_extract_request_id_from_receipt_path($receipt_path);
}

if ($request_id > 0) {
    $stmt = $conn->prepare(
        "SELECT r.request_id, r.user_id, r.request_date, r.expected_release_at, r.due_date, r.document, r.amount, r.purpose, " .
        "r.receipt AS request_receipt, " .
        "t.receipt AS transaction_receipt " .
        "FROM requests r " .
        "LEFT JOIN transactions t ON r.request_id = t.request_id " .
        "WHERE r.request_id = ? " .
        "LIMIT 1"
    );
    if ($stmt) {
        $stmt->bind_param("i", $request_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $request = $result ? $result->fetch_assoc() : null;
        $stmt->close();
    }

    if (!$request) {
        http_response_code(404);
        echo 'Request not found.';
        exit();
    }

    if (!$is_admin && (int)$request['user_id'] !== (int)$current_user['user_id']) {
        http_response_code(403);
        echo 'Unauthorized Access';
        exit();
    }

    if ($receipt_path === '') {
        $receipt_source = !empty($request['request_receipt'])
            ? $request['request_receipt']
            : (!empty($request['transaction_receipt']) ? $request['transaction_receipt'] : '');
        $receipt_path = sdf_receipt_primary_path($receipt_source);
    }

    if (!$is_admin && $receipt_path !== '') {
        $owned_receipts = array_merge(
            sdf_receipt_paths($request['request_receipt'] ?? ''),
            sdf_receipt_paths($request['transaction_receipt'] ?? ''),
            sdf_receipt_files_for_request_id($request_id)
        );
        $normalized_receipt_path = str_replace('\\', '/', ltrim($receipt_path, "/\\"));
        $receipt_belongs_to_request = false;
        foreach ($owned_receipts as $owned_receipt) {
            $normalized_owned_receipt = str_replace('\\', '/', ltrim(sdf_receipt_primary_path($owned_receipt), "/\\"));
            if ($normalized_owned_receipt === $normalized_receipt_path) {
                $receipt_belongs_to_request = true;
                break;
            }
        }
        if (!$receipt_belongs_to_request) {
            http_response_code(403);
            echo 'Unauthorized Access';
            exit();
        }
    }
} elseif (!$is_admin) {
    // A receipt without a matching request can only be opened by an admin.
    http_response_code(403);
    echo 'Unauthorized Access';
    exit();
}

function sdf_safe_receipt_target($receipt_path) {
    $receipt_path = trim((string)$receipt_path);
    if ($receipt_path === '') {
        return [false, '', ''];
    }

    $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($receipt_path, "/\\"));
    $base_dir = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'receipts');
    if ($base_dir === false) {
        return [false, '', ''];
    }

    $absolute = realpath(__DIR__ . DIRECTORY_SEPARATOR . $relative);
    if ($absolute === false) {
        return [false, '', ''];
    }

    $base_dir = rtrim(str_replace('\\', '/', $base_dir), '/');
    $absolute_norm = str_replace('\\', '/', $absolute);
    if (strpos($absolute_norm, $base_dir . '/') !== 0 && $absolute_norm !== $base_dir) {
        return [false, '', ''];
    }

    return [true, $absolute, basename($absolute)];
}

function sdf_detect_mime_type($file_path) {
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)@finfo_file($finfo, $file_path);
            finfo_close($finfo);
        }
    }

    if ($mime !== '') {
        return $mime;
    }

    $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
    return match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'svg' => 'image/svg+xml',
        'pdf' => 'application/pdf',
        default => 'application/octet-stream',
    };
}

[$ok, $absolute_path, $filename] = sdf_safe_receipt_target($receipt_path);
if (!$ok) {
    http_response_code(404);
    echo 'Receipt file not found.';
    exit();
}

$mime = sdf_detect_mime_type($absolute_path);
$is_image = str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml';
$is_pdf = $mime === 'application/pdf';
$display_filename = sdf_receipt_display_name($filename);

if ($download || $raw) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($absolute_path));
    header('X-Content-Type-Options: nosniff');

    $disposition = $download ? 'attachment' : 'inline';
    header('Content-Disposition: ' . $disposition . '; filename="' . basename($display_filename) . '"');
    readfile($absolute_path);
    exit();
}

$request_query = $request_id > 0 ? 'request_id=' . $request_id . '&' : '';
$view_url = 'student_view_receipt.php?' . $request_query . 'file=' . rawurlencode($receipt_path) . '&raw=1';
$download_url = 'student_view_receipt.php?' . $request_query . 'file=' . rawurlencode($receipt_path) . '&download=1';
$file_label = htmlspecialchars($display_filename);
$uploaded_at = sdf_receipt_upload_timestamp($receipt_path);
$submitted_timestamp = !empty($request['request_date']) ? strtotime((string)$request['request_date']) : ($uploaded_at > 0 ? $uploaded_at : null);
$submitted_label = $submitted_timestamp ? date('F d, Y h:i A', $submitted_timestamp) : 'N/A';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SDF</title>
    <link rel="stylesheet" href="assets/style.css?v=20261102-student-receipt">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        :root { --rc-maroon:#7a1220; --rc-maroon-dark:#5f0d18; --rc-blue:#1f6feb; --rc-border:#e3e5ea; --rc-text:#1f2430; --rc-muted:#6b7280; }
        .rc-body { margin:0; background:#f4f5f7; color:var(--rc-text); font-family:Arial,sans-serif; }
        .rc-page { min-height:100vh; display:flex; justify-content:center; padding:20px; box-sizing:border-box; }
        .rc-card { width:min(90vw,1150px); height:calc(100vh - 40px); background:#fff; border:1px solid var(--rc-border); border-radius:12px; padding:20px; box-sizing:border-box; display:flex; flex-direction:column; min-height:0; }
        .rc-head { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; padding-bottom:14px; margin-bottom:14px; border-bottom:1px solid #eceef2; }
        .rc-title { margin:0; font-size:1.25rem; font-weight:700; color:var(--rc-maroon); }
        .rc-meta { margin:4px 0 0; font-size:.9rem; color:var(--rc-muted); word-break:break-word; }
        .rc-actions { display:flex; gap:8px; flex:none; }
        .rc-btn { width:40px; height:40px; border-radius:10px; border:1px solid #d9dce3; background:#fff; color:var(--rc-blue); display:inline-flex; align-items:center; justify-content:center; font-size:1rem; cursor:pointer; text-decoration:none; padding:0; transition:background .15s ease,color .15s ease,border-color .15s ease,transform .15s ease,box-shadow .15s ease; }
        .rc-btn i { display:block; line-height:1; }
        html body .rc-btn .icon-svg.action-icon { width:18px !important; height:18px !important; max-width:18px !important; max-height:18px !important; margin:0 !important; }
        .rc-btn:hover { background:#eef4ff; border-color:#b9c9e2; transform:translateY(-2px); box-shadow:0 4px 10px rgba(31,36,48,.14); }
        .rc-btn.is-loading { pointer-events:none; opacity:.6; }
        .rc-viewer { flex:1 1 auto; min-height:0; background:#eef0f4; border:1px solid var(--rc-border); border-radius:10px; overflow:auto; display:flex; align-items:flex-start; justify-content:center; }
        .rc-viewer iframe { width:100%; height:100%; border:0; background:#fff; }
        .rc-viewer img { max-width:100%; height:auto; display:block; margin:auto; background:#fff; }
        .rc-viewer--image { overflow:hidden; align-items:center; }
        .rc-viewer--image img { width:auto; height:auto; max-width:100%; max-height:100%; flex:none; object-fit:contain; }
        .rc-empty { margin:auto; padding:24px; text-align:center; color:var(--rc-muted); }
        .rc-back { align-self:flex-start; margin-top:14px; display:inline-flex; align-items:center; gap:8px; padding:10px 18px; border:1px solid #d9dce3; border-radius:10px; background:#fff; color:var(--rc-maroon); font-weight:700; font-size:.9rem; text-decoration:none; cursor:pointer; }
        .rc-back:hover { background:#fdf2f3; border-color:var(--rc-maroon); }
        .rc-loader { position:fixed; inset:0; background:rgba(244,245,247,.9); display:none; flex-direction:column; align-items:center; justify-content:center; z-index:100000; }
        .rc-loader.show { display:flex; }
        .rc-loader-text { margin-top:18px; padding:8px 18px; border-radius:999px; background:var(--rc-maroon); color:#fff; font-weight:700; font-size:.85rem; }
        @media (max-width:640px) { .rc-page { min-height:100vh; padding:10px; } .rc-card { width:100%; height:calc(100vh - 20px); padding:14px; } .rc-head { flex-direction:column; } }
    </style>
</head>
<body class="rc-body">
    <div class="rc-page">
        <div class="rc-card">
            <div class="rc-head">
                <div>
                    <h1 class="rc-title">View Receipt</h1>
                    <p class="rc-meta"><?php echo $file_label; ?></p>
                    <?php if ($request): ?>
                        <p class="rc-meta"><strong>Date Submitted:</strong> <?php echo htmlspecialchars($submitted_label); ?></p>
                    <?php endif; ?>
                </div>
                <div class="rc-actions">
                    <a class="rc-btn" id="downloadBtn" href="<?php echo htmlspecialchars($download_url); ?>" title="Download receipt" aria-label="Download receipt">
                        <i class="fas fa-download" aria-hidden="true"></i>
                    </a>
                </div>
            </div>

            <div class="rc-viewer<?php echo $is_image ? ' rc-viewer--image' : ''; ?>">
                <?php if ($is_pdf): ?>
                    <iframe src="<?php echo htmlspecialchars($view_url); ?>" title="Receipt PDF"></iframe>
                <?php elseif ($is_image): ?>
                    <img src="<?php echo htmlspecialchars($view_url); ?>" alt="Receipt image">
                <?php else: ?>
                    <p class="rc-empty">This receipt type cannot be previewed here. Use the download button instead.</p>
                <?php endif; ?>
            </div>

            <a class="rc-back" id="backBtn" href="<?php echo htmlspecialchars($back_fallback); ?>">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back
            </a>
        </div>
    </div>

    <div class="rc-loader" id="receiptLoaderOverlay" aria-hidden="true">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="rc-loader-text">Loading Receipt...</div>
    </div>

    <script>
        (function () {
            const loader = document.getElementById('receiptLoaderOverlay');
            const downloadBtn = document.getElementById('downloadBtn');

            function showLoader() {
                if (!loader) return;
                loader.classList.add('show');
                loader.setAttribute('aria-hidden', 'false');
                document.body.style.cursor = 'progress';
            }

            function hideLoader() {
                if (!loader) return;
                loader.classList.remove('show');
                loader.setAttribute('aria-hidden', 'true');
                document.body.style.cursor = '';
            }

            document.getElementById('backBtn').addEventListener('click', function (event) {
                event.preventDefault();
                const sameSite = document.referrer && new URL(document.referrer).origin === location.origin;
                if (sameSite && history.length > 1) history.back();
                else location.href = <?php echo json_encode($back_fallback); ?>;
            });

            if (downloadBtn) {
                downloadBtn.addEventListener('click', function (e) {
                    const href = this.getAttribute('href');
                    if (!href || href === '#') {
                        e.preventDefault();
                        return;
                    }
                    e.preventDefault();
                    this.classList.add('is-loading');
                    showLoader();
                    window.requestAnimationFrame(function () {
                        window.requestAnimationFrame(function () {
                            window.location.href = href;
                        });
                    });
                    window.setTimeout(function () {
                        hideLoader();
                        downloadBtn.classList.remove('is-loading');
                    }, 1500);
                });
            }
        })();
    </script>
</body>
</html>
