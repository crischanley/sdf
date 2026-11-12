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
$back_fallback = $is_admin ? 'admin.php' : 'dashboard.php'; // change dashboard.php to your user page
$request_id = isset($_GET['request_id']) ? (int)$_GET['request_id'] : 0;
$receipt_input = isset($_GET['file']) ? (string)$_GET['file'] : '';
$receipt_path = sdf_receipt_primary_path($receipt_input);
$download = isset($_GET['download']) && $_GET['download'] == '1';
$raw = isset($_GET['raw']) && $_GET['raw'] == '1';
$request = null;

if ($request_id <= 0 && $receipt_path !== '') {
    $request_id = sdf_extract_request_id_from_receipt_path($receipt_path);
}

function sdf_fetch_request($conn, $id) {
    $stmt = $conn->prepare("
        SELECT r.request_id, r.user_id, r.status AS request_status,
               r.request_date, r.receipt AS request_receipt,
               t.receipt AS transaction_receipt
        FROM requests r
        LEFT JOIN transactions t ON r.request_id = t.request_id
        WHERE r.request_id = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return $row;
}

if ($request_id > 0) {
    $request = sdf_fetch_request($conn, $request_id);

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
} elseif (!$is_admin) {
    // A file with no matching request can only be opened by an admin.
    http_response_code(403);
    echo 'Unauthorized Access';
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_receipt'])) {
    $delete_request_id = isset($_POST['request_id']) ? (int)$_POST['request_id'] : $request_id;

    if ($delete_request_id <= 0) {
        http_response_code(400);
        echo 'Invalid request.';
        exit();
    }

    if (!$request || (int)$request['request_id'] !== $delete_request_id) {
        $request = sdf_fetch_request($conn, $delete_request_id);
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

    if (strcasecmp(trim((string)($request['request_status'] ?? '')), 'Released') === 0) {
        $_SESSION['receipt_delete_error'] = 'This receipt cannot be deleted because the request has already been released.';
        header('Location: view_receipt.php?request_id=' . $delete_request_id);
        exit();
    }

    sdf_delete_request_receipt_files(
        $delete_request_id,
        [
            $request['request_receipt'] ?? '',
            $request['transaction_receipt'] ?? '',
            $receipt_path,
        ]
    );

    $update_request = $conn->prepare("UPDATE requests SET receipt = NULL WHERE request_id = ?");
    if ($update_request) {
        $update_request->bind_param("i", $delete_request_id);
        $update_request->execute();
        $update_request->close();
    }

    $update_transaction = $conn->prepare("UPDATE transactions SET receipt = NULL WHERE request_id = ?");
    if ($update_transaction) {
        $update_transaction->bind_param("i", $delete_request_id);
        $update_transaction->execute();
        $update_transaction->close();
    }

    $_SESSION['receipt_delete_status'] = 'success';
    $_SESSION['receipt_delete_request_id'] = $delete_request_id;
    header("Location: admin.php");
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

$file_query = 'file=' . rawurlencode($receipt_path);
$id_query = $request_id > 0 ? 'request_id=' . $request_id . '&' : '';
$view_url = 'view_receipt.php?' . $id_query . $file_query . '&raw=1';
$download_url = 'view_receipt.php?' . $id_query . $file_query . '&download=1';
$file_label = htmlspecialchars($display_filename);

$uploaded_at = sdf_receipt_upload_timestamp($receipt_path);
$submitted_timestamp = !empty($request['request_date'])
    ? strtotime((string)$request['request_date'])
    : ($uploaded_at > 0 ? $uploaded_at : null);
$submitted_label = $submitted_timestamp ? date('F d, Y h:i A', $submitted_timestamp) : 'N/A';

$is_released = $request && strcasecmp(trim((string)($request['request_status'] ?? '')), 'Released') === 0;
$receipt_delete_error = $_SESSION['receipt_delete_error'] ?? '';
unset($_SESSION['receipt_delete_error']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Receipt | SDF</title>
    <link rel="stylesheet" href="assets/style.css?v=20261029-modal-unified">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <style>
        :root {
            --rc-maroon: #7a1220;
            --rc-maroon-dark: #5f0d18;
            --rc-blue: #1f6feb;
            --rc-border: #e3e5ea;
            --rc-text: #1f2430;
            --rc-muted: #6b7280;
        }
        .rc-body { margin: 0; background: #f4f5f7; color: var(--rc-text); font-family: Arial, sans-serif; }
        .rc-page { min-height: 100vh; display: flex; justify-content: center; padding: 20px; box-sizing: border-box; }
        .rc-card {
            width: min(90vw, 1150px); max-width: none; height: calc(100vh - 40px);
            background: #fff; border: 1px solid var(--rc-border); border-radius: 12px;
            padding: 20px; box-sizing: border-box; display: flex; flex-direction: column; min-height: 0;
        }
        .rc-head {
            display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
            padding-bottom: 14px; margin-bottom: 14px; border-bottom: 1px solid #eceef2;
        }
        .rc-title { margin: 0; font-size: 1.25rem; font-weight: 700; color: var(--rc-maroon); }
        .rc-meta { margin: 4px 0 0; font-size: .9rem; color: var(--rc-muted); word-break: break-word; }
        .rc-meta strong { color: var(--rc-text); font-weight: 600; }
        .rc-actions { display: flex; gap: 8px; flex: none; }
        .rc-btn {
            width: 40px; height: 40px; border-radius: 10px; border: 1px solid #d9dce3; background: #fff;
            color: var(--rc-blue); display: inline-flex; align-items: center; justify-content: center;
            font-size: 1rem; cursor: pointer; text-decoration: none; padding: 0;
            transition: background .15s ease, color .15s ease, border-color .15s ease, transform .15s ease, box-shadow .15s ease;
        }
        .rc-btn :is(i, svg) { display:block; width:18px; height:18px; max-width:18px; max-height:18px; margin:0; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
        html body .rc-btn .icon-svg.action-icon { width:18px !important; height:18px !important; max-width:18px !important; max-height:18px !important; margin:0 !important; }
        .rc-btn:hover { background: #eef4ff; border-color:#b9c9e2; transform:translateY(-2px); box-shadow:0 4px 10px rgba(31,36,48,.14); }
        .rc-btn--danger { background: var(--rc-maroon); border-color: var(--rc-maroon); color: #fff; }
        .rc-btn--danger:hover { background: var(--rc-maroon-dark); border-color:var(--rc-maroon-dark); }
        .rc-btn--locked { background: #eceef2; border-color: #d9dce3; color: var(--rc-muted); }
        .rc-btn--locked:hover { background: #e3e5ea; border-color:#c8cdd6; }
        .rc-btn.is-loading { pointer-events: none; opacity: .6; }
        .rc-viewer {
            flex: 1 1 auto; min-height: 0; background: #eef0f4; border: 1px solid var(--rc-border);
            border-radius: 10px; overflow: auto; display: flex; align-items: flex-start; justify-content: center;
        }
        .rc-viewer iframe { width: 100%; height: 100%; border: 0; background: #fff; }
        .rc-viewer img { max-width: 100%; height: auto; display: block; margin: auto; background: #fff; }
        .rc-viewer--image { overflow:hidden; align-items:center; }
        .rc-viewer--image img { width:auto; height:auto; max-width:100%; max-height:100%; flex:none; object-fit:contain; }
        .rc-empty { margin: auto; padding: 24px; text-align: center; color: var(--rc-muted); }
        .rc-back {
            align-self: flex-start; margin-top: 14px; display: inline-flex; align-items: center; gap: 8px;
            padding: 10px 18px; border: 1px solid #d9dce3; border-radius: 10px; background: #fff;
            color: var(--rc-maroon); font-weight: 700; font-size: .9rem; text-decoration: none; cursor: pointer;
        }
        .rc-back:hover { background: #fdf2f3; border-color: var(--rc-maroon); }
        .rc-delete-form { margin: 0; }

        .rc-overlay {
            position: fixed; inset: 0; background: rgba(15, 18, 28, .5); display: none;
            align-items: center; justify-content: center; z-index: 99999; padding: 16px;
        }
        .rc-modal {
            background: #fff; border-radius: 14px; width: min(100%, 420px); padding: 28px 26px;
            text-align: center; box-shadow: 0 20px 50px rgba(0, 0, 0, .25);
        }
        .rc-modal-icon { font-size: 2.6rem; color: var(--rc-maroon); margin-bottom: 12px; }
        .rc-modal h2 { margin: 0 0 8px; font-size: 1.2rem; color: var(--rc-text); }
        .rc-modal p { margin: 0 0 22px; color: var(--rc-muted); line-height: 1.5; font-size: .95rem; }
        .rc-modal-btns { display: flex; gap: 10px; }
        .rc-modal-btns button {
            flex: 1; padding: 11px; border-radius: 10px; font-weight: 700; cursor: pointer; font-size: .9rem;
            border: 1px solid #d9dce3; background: #fff; color: var(--rc-text);
        }
        .rc-modal-btns .rc-yes { background: var(--rc-maroon); border-color: var(--rc-maroon); color: #fff; }
        .rc-modal-btns .rc-yes:hover { background: var(--rc-maroon-dark); }
        #deleteConfirmModal .rc-modal { box-sizing:border-box; width:min(100%, 526px); padding:34px 30px 30px; border-radius:18px; }
        #deleteConfirmModal .rc-modal-icon { margin:0 0 18px; color:var(--rc-maroon); font-size:2.4rem; line-height:1; }
        #deleteConfirmModal .rc-modal h2 { margin:0 0 10px; color:var(--rc-maroon); font-size:1.35rem; font-weight:600; }
        #deleteConfirmModal .rc-modal p { margin:0 0 24px; color:var(--rc-muted); font-size:1rem; }
        #deleteConfirmModal .rc-modal-btns { gap:12px; }
        #deleteConfirmModal .rc-modal-btns button {
            min-height:53px; padding:10px 14px; display:inline-flex; align-items:center; justify-content:center; gap:8px;
            border:1px solid var(--rc-maroon); border-radius:9px; background:var(--rc-maroon); color:#fff;
            font-size:.98rem; font-weight:700;
        }
        #deleteConfirmModal .rc-modal-btns button:hover { background:var(--rc-maroon-dark); border-color:var(--rc-maroon-dark); }
        #deleteConfirmModal .rc-modal-btns svg.icon-svg.action-icon { width:16px !important; height:16px !important; max-width:16px !important; max-height:16px !important; margin:0 !important; color:inherit !important; }

        .rc-loader {
            position: fixed; inset: 0; background: rgba(244, 245, 247, .9); display: none;
            flex-direction: column; align-items: center; justify-content: center; z-index: 100000;
        }
        .rc-loader.show { display: flex; }
        .rc-loader-text {
            margin-top: 18px; padding: 8px 18px; border-radius: 999px;
            background: var(--rc-maroon); color: #fff; font-weight: 700; font-size: .85rem;
        }

        @media (max-width: 640px) {
            .rc-page { padding: 10px; }
            .rc-card { height: calc(100vh - 20px); padding: 14px; }
            .rc-head { flex-direction: column; }
        }
    </style>
</head>
<body class="rc-body">
    <div class="rc-page">
        <div class="rc-card">
            <div class="rc-head">
                <div>
                    <h1 class="rc-title">View Receipt</h1>
                    <p class="rc-meta"><?php echo $file_label; ?></p>
                    <p class="rc-meta"><strong>Date Submitted:</strong> <?php echo htmlspecialchars($submitted_label); ?></p>
                </div>
                <div class="rc-actions">
                    <a class="rc-btn" id="downloadBtn" href="<?php echo htmlspecialchars($download_url); ?>" title="Download receipt" aria-label="Download receipt">
                        <i class="fas fa-download" aria-hidden="true"></i>
                    </a>
                    <?php if ($request_id > 0): ?>
                    <form method="post" class="rc-delete-form" id="deleteReceiptForm">
                        <input type="hidden" name="delete_receipt" value="1">
                        <input type="hidden" name="request_id" value="<?php echo (int)$request_id; ?>">
                        <button type="button" id="deleteReceiptBtn"
                                class="rc-btn <?php echo $is_released ? 'rc-btn--locked' : 'rc-btn--danger'; ?>"
                                title="<?php echo $is_released ? 'Receipt protected' : 'Delete receipt'; ?>"
                                aria-label="<?php echo $is_released ? 'Receipt protected' : 'Delete receipt'; ?>">
                            <i class="fas <?php echo $is_released ? 'fa-lock' : 'fa-trash-can'; ?>" aria-hidden="true"></i>
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <div class="rc-viewer<?php echo $is_image ? ' rc-viewer--image' : ''; ?>">
                <?php if ($is_pdf): ?>
                    <iframe src="<?php echo htmlspecialchars($view_url); ?>" title="Receipt PDF"></iframe>
                <?php elseif ($is_image): ?>
                    <img src="<?php echo htmlspecialchars($view_url); ?>" alt="Receipt image">
                <?php else: ?>
                    <p class="rc-empty">This file type can't be previewed here. Use the download button instead.</p>
                <?php endif; ?>
            </div>

            <a class="rc-back" id="backBtn" href="<?php echo htmlspecialchars($back_fallback); ?>">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back
            </a>
        </div>
    </div>

    <div class="rc-overlay" id="deleteConfirmModal" aria-hidden="true">
        <div class="rc-modal" role="dialog" aria-labelledby="deleteTitle">
            <div class="rc-modal-icon"><i class="fas fa-trash-can"></i></div>
            <h2 id="deleteTitle">Delete receipt?</h2>
            <p>This permanently removes the uploaded receipt file from the system.</p>
            <div class="rc-modal-btns">
                <button type="button" class="rc-yes" id="confirmDeleteReceipt">Yes</button>
                <button type="button" id="cancelDeleteReceipt">No</button>
            </div>
        </div>
    </div>

    <div class="rc-overlay" id="receiptLockedModal" aria-hidden="true">
        <div class="rc-modal" role="dialog" aria-labelledby="lockedTitle">
            <div class="rc-modal-icon"><i class="fas fa-lock"></i></div>
            <h2 id="lockedTitle">Receipt protected</h2>
            <p>This receipt can't be deleted because the request has already been released.</p>
            <div class="rc-modal-btns">
                <button type="button" id="closeReceiptLockedModal">OK</button>
            </div>
        </div>
    </div>

    <div class="rc-loader" id="receiptLoaderOverlay" aria-hidden="true">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="rc-loader-text" id="receiptLoaderText">Deleting receipt...</div>
    </div>

    <script>
        (function () {
            const $ = (id) => document.getElementById(id);
            const loader = $('receiptLoaderOverlay');
            const loaderText = $('receiptLoaderText');
            const downloadBtn = $('downloadBtn');
            const deleteBtn = $('deleteReceiptBtn');
            const deleteForm = $('deleteReceiptForm');
            const deleteModal = $('deleteConfirmModal');
            const lockedModal = $('receiptLockedModal');
            const isReleased = <?php echo $is_released ? 'true' : 'false'; ?>;
            const deleteError = <?php echo json_encode($receipt_delete_error); ?>;
            const backFallback = <?php echo json_encode($back_fallback); ?>;

            function toggle(el, open) {
                if (!el) return;
                el.style.display = open ? 'flex' : 'none';
                el.setAttribute('aria-hidden', open ? 'false' : 'true');
            }

            function showLoader(text) {
                loaderText.textContent = text;
                loader.classList.add('show');
                loader.setAttribute('aria-hidden', 'false');
            }

            function hideLoader() {
                loader.classList.remove('show');
                loader.setAttribute('aria-hidden', 'true');
            }

            $('backBtn').addEventListener('click', function (e) {
                e.preventDefault();
                const sameSite = document.referrer && new URL(document.referrer).origin === location.origin;
                if (sameSite && history.length > 1) {
                    history.back();
                } else {
                    location.href = backFallback;
                }
            });

            if (downloadBtn) {
                downloadBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    const href = this.getAttribute('href');
                    this.classList.add('is-loading');
                    showLoader('Preparing download...');
                    requestAnimationFrame(function () {
                        window.location.href = href;
                    });
                    // A file download keeps the page open, so hide the loader afterwards.
                    setTimeout(function () {
                        hideLoader();
                        downloadBtn.classList.remove('is-loading');
                    }, 1500);
                });
            }

            if (deleteBtn) {
                deleteBtn.addEventListener('click', function () {
                    toggle(isReleased ? lockedModal : deleteModal, true);
                });
            }

            $('cancelDeleteReceipt').addEventListener('click', function () { toggle(deleteModal, false); });
            $('closeReceiptLockedModal').addEventListener('click', function () { toggle(lockedModal, false); });

            $('confirmDeleteReceipt').addEventListener('click', function () {
                toggle(deleteModal, false);
                showLoader('Deleting receipt...');
                requestAnimationFrame(function () {
                    requestAnimationFrame(function () { deleteForm.submit(); });
                });
            });

            [deleteModal, lockedModal].forEach(function (overlay) {
                overlay.addEventListener('click', function (e) {
                    if (e.target === overlay) toggle(overlay, false);
                });
            });

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    toggle(deleteModal, false);
                    toggle(lockedModal, false);
                }
            });

            if (deleteError) toggle(lockedModal, true);
        })();
    </script>
</body>
</html>
