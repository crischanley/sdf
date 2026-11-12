<?php
include "config/db.php";
$portalAdminName = 'Administrator';
$portalAdminResult = $conn->query("SELECT name FROM users WHERE user_type = 'admin' ORDER BY user_id ASC LIMIT 1");
if ($portalAdminResult && ($portalAdminRow = $portalAdminResult->fetch_assoc()) && trim((string)$portalAdminRow['name']) !== '') {
    $portalAdminName = trim((string)$portalAdminRow['name']);
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (isset($_SESSION['user'])) {
    $userType = $_SESSION['user']['user_type'] ?? '';
    if ($userType === 'admin') {
        header('Location: admin.php');
        exit();
    }
    if ($userType === 'student') {
        header('Location: dashboard.php');
        exit();
    }
    $_SESSION = [];
    session_destroy();
    session_start();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (isset($_POST['login'])) {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');
    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    if ($submittedToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid request. Please refresh the page and try again.');
    }
}

$loginSuccess = false;
$loginFailed  = false;
$loginErrorMessage = 'Invalid email/student ID or password.';
$targetPage   = "";
$pendingApprovalMarker = '__SDF_PENDING_APPROVAL__';

// ===== LOGIN LOGIC =====
if(isset($_POST['login'])){
    $identifier = trim((string)($_POST['login_id'] ?? ''));
    $login_password = (string)($_POST['login_pwd'] ?? '');
    if ($identifier === '' || $login_password === '') {
        $loginFailed = true;
        $loginErrorMessage = 'Please enter your email or student ID and password.';
    } elseif (strpos($identifier, '@') !== false && !filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
        $loginFailed = true;
        $loginErrorMessage = 'Please enter a valid email address.';
    } elseif (strpos($identifier, '@') === false && !preg_match('/^\d{2}-\d{5}$/', $identifier)) {
        $loginFailed = true;
        $loginErrorMessage = 'Student ID must use this format: YY-#####.';
    } else {
        $login_stmt = $conn->prepare("SELECT user_id, name, email, password, student_id, course, year_level, contact_number, fb_name, gender, user_type, created_at FROM users WHERE email = ? OR student_id = ? LIMIT 1");
        $login_stmt->bind_param('ss', $identifier, $identifier);
        $login_stmt->execute();
        $result = $login_stmt->get_result();
        if($result->num_rows > 0){
            $row = $result->fetch_assoc();
            $storedPassword = (string)($row['password'] ?? '');
            $isLegacyMd5 = preg_match('/^[a-f0-9]{32}$/i', $storedPassword) === 1;
            $passwordIsValid = $isLegacyMd5
                ? hash_equals(strtolower($storedPassword), md5($login_password))
                : password_verify($login_password, $storedPassword);
            if (!$passwordIsValid) {
                $loginFailed = true;
            } elseif ($row['user_type'] === 'student' && ($row['fb_name'] ?? '') === $pendingApprovalMarker) {
                $loginFailed = true;
                $loginErrorMessage = 'Your registration was received. Please wait for an administrator to approve your account.';
            } else {
                if ($isLegacyMd5) {
                    $upgradedPassword = password_hash($login_password, PASSWORD_DEFAULT);
                    if ($upgradedPassword !== false) {
                        $upgrade_stmt = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ? AND password = ?");
                        $upgrade_stmt->bind_param('sis', $upgradedPassword, $row['user_id'], $storedPassword);
                        $upgrade_stmt->execute();
                        $upgrade_stmt->close();
                        $row['password'] = $upgradedPassword;
                    }
                }
                if (!in_array($row['user_type'], ['admin', 'student'], true)) {
                    $loginFailed = true;
                    $loginErrorMessage = 'Invalid email/student ID or password.';
                } else {
                    session_regenerate_id(true);
                    unset($row['password']);
                    $_SESSION['user'] = $row;
                    $loginSuccess = true;
                    $targetPage = ($row['user_type'] === 'admin') ? 'admin.php' : 'dashboard.php';
                }
            }
        } else {
            $loginFailed = true;
        }
        $login_stmt->close();
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="assets/style.css?v=20261029-modal-fixes">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <title>SDF</title>
    <style>
        .bg-container { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 100vh; perspective: 1500px; padding: 20px; }
        .form-container { width: 420px; height: 340px; position: relative; transition: all 0.6s cubic-bezier(0.4, 0, 0.2, 1); transform-style: preserve-3d; }
        .form-container.signup-mode { height: 920px; }
        .form-inner { width: 100%; height: 100%; position: absolute; transform-style: preserve-3d; transition: transform 0.8s; }
        .form-face { position: absolute; width: 100%; height: 100%; backface-visibility: hidden; background: #fff; border: 4px solid #000; box-shadow: 12px 12px 0px #000; padding: 30px; box-sizing: border-box; display: flex; flex-direction: column; }
        .register-face { transform: rotateY(180deg); }

        /* TOGGLE */
        .switch-wrapper { display: flex; align-items: center; gap: 15px; }
        .switch-toggle { position: relative; display: inline-block; width: 50px; height: 24px; }
        .switch-toggle input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #ccc; transition: .4s; border: 2px solid #000; }
        .slider:before { position: absolute; content: ""; height: 14px; width: 14px; left: 3px; bottom: 3px; background-color: #000; transition: .4s; }
        input:checked + .slider { background-color: #ff4d4d; }
        input:checked + .slider:before { transform: translateX(26px); }
        #label-login.active, #label-signup.active { color: #000 !important; opacity: 1; }
        #label-login, #label-signup { transition: 0.3s; color: #888; }

        /* LOADER & MODAL */
        #loading-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(211,211,211,0.9); display: none; flex-direction: column; justify-content: center; align-items: center; z-index: 40000; }
        .loader-text { margin-top: 25px; font-weight: 900; text-transform: uppercase; background: #000; color: #fff; padding: 5px 15px; box-shadow: 4px 4px 0px #000; }

        #status-modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); display: none; justify-content: center; align-items: center; z-index: 50000; }
        .svg-box { width: 100px; height: 100px; margin: 0 auto 20px; position: relative; }
        .circular-loader { height: 100%; width: 100%; position: absolute; top: 0; left: 0; }
        .loader-path { fill: none; stroke-width: 4; stroke-linecap: round; stroke-dasharray: 126; stroke-dashoffset: 126; animation: drawCircle 1s ease-in-out forwards; }
        .success-theme .loader-path { stroke: #2ecc71; }
        .error-theme .loader-path { stroke: #ff4d4d; }
        .draw-icon { fill: none; stroke-width: 5; stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 100; stroke-dashoffset: 100; animation: drawIcon 0.5s ease-in-out 0.8s forwards; }
        .success-theme .draw-icon { stroke: #2ecc71; }
        .error-theme .draw-icon { stroke: #ff4d4d; }
        @keyframes drawCircle { to { stroke-dashoffset: 0; } }
        @keyframes drawIcon { to { stroke-dashoffset: 0; } }
        #modal-heading { background: #000; color: #fff; padding: 4px 12px; display: inline-block; text-transform: uppercase; margin-top: 10px; font-weight: 900; }
        .success-theme #modal-heading { box-shadow: 4px 4px 0px #2ecc71; }
        .error-theme #modal-heading { box-shadow: 4px 4px 0px #ff4d4d; }

        /* GENDER */
        .gender-container { display: flex; gap: 10px; margin: 10px 0; }
        .gender-option { flex: 1; cursor: pointer; }
        .gender-option input { display: none; }
        .brutal-gender-card { border: 3px solid #000; padding: 10px; background: #fff; box-shadow: 4px 4px 0px #000; text-align: center; font-weight: 900; display: flex; align-items: center; justify-content: center; gap: 8px; }
        #male:checked + .brutal-gender-card { background: #3498db; color: #fff; transform: translate(2px,2px); box-shadow: 0px 0px 0px #000; }
        #female:checked + .brutal-gender-card { background: #e84393; color: #fff; transform: translate(2px,2px); box-shadow: 0px 0px 0px #000; }

        /* INPUTS */
        .brutal-input { width: 100%; padding: 14px 18px; margin-bottom: 15px; border: 3px solid #000; border-radius: 0; box-shadow: 4px 4px 0px #000; font-size: 1rem; box-sizing: border-box; outline: none; background: #fff; }
        input.brutal-input { padding: 10px; font-family: Arial, Helvetica, sans-serif; font-weight: 700; }
        .brutal-input:focus { background: #e8f0fe; }
        select.brutal-input { appearance: none; background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='3' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 10px center; background-size: 1em; }

        .btn-main { width: 100%; padding: 12px 35px; background: #fff; border: 3px solid #000; border-radius: 0; box-shadow: 4px 4px 0px #000; font-size: 1rem; font-weight: 700; cursor: pointer; display: block; margin: 20px auto 0; transition: all 0.1s ease; text-transform: uppercase; letter-spacing: 1px; }
        .btn-main:hover:not(:disabled) { transform: translate(3px,3px); box-shadow: 2px 2px 0px #000; }
        .btn-main:active:not(:disabled) { transform: translate(3px,3px); box-shadow: 0px 0px 0px #000; }
        .btn-main:disabled { opacity: 0.4; cursor: not-allowed; filter: grayscale(1); }

        /* NOTICE MODAL */
        .notice-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.55); display: none; justify-content: center; align-items: center; z-index: 55000; }
        .notice-box { width: 420px; max-width: calc(100vw - 40px); background: #fff; border: 4px solid #000; box-shadow: 12px 12px 0px #000; padding: 34px 28px; text-align: center; }
        .notice-overlay.is-success .notice-box { animation: noticePopIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        @keyframes noticePopIn { from { transform: scale(0.7); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        @media (prefers-reduced-motion: reduce) { .notice-overlay.is-success .notice-box { animation-duration: 0.01ms; } }
        .notice-title { font-size: 1.6rem; font-weight: 900; text-transform: uppercase; margin-bottom: 16px; }
        .notice-text { font-weight: 900; line-height: 1.6; margin-bottom: 24px; text-transform: uppercase; white-space: pre-line; }
        .notice-btn { min-width: 92px; padding: 12px 24px; background: #2ecc71; border: 3px solid #000; box-shadow: 4px 4px 0px #000; font-weight: 900; text-transform: uppercase; cursor: pointer; }
        .login-page .notice-state-icon { display:block; width:64px; height:64px; margin:0 auto 14px; fill:none; stroke:#c62828; stroke-width:7; stroke-linecap:round; stroke-linejoin:round; }
        .login-page .notice-state-icon.success { stroke:#2e9e5b; }
        .login-page .notice-state-icon[hidden] { display:none !important; }

        /* CHECKBOX & STRENGTH */
        .animated-label { display: flex; align-items: center; cursor: pointer; margin: 12px 0; font-weight: 900; font-size: 0.85rem; text-transform: uppercase; user-select: none; }
        .animated-label input[type="checkbox"] { display: none; }
        .animated-label span::before { content: ''; display: inline-block; width: 20px; height: 20px; min-width: 20px; border: 3px solid #000; border-radius: 0; box-shadow: 3px 3px 0px #000; background: #fff; margin-right: 10px; }
        .animated-label input[type="checkbox"]:checked + span::before { content: "\2713"; background: #000; color: #fff; box-shadow: 0px 0px 0px #000; transform: translate(2px,2px); text-align: center; line-height: 17px; }
        .strength-bar { width: 100%; height: 10px; background: #e0e0e0; border: 2px solid #000; box-shadow: 2px 2px 0px #000; margin-bottom: 4px; }
        .strength-bar div { height: 100%; width: 0%; transition: width 0.3s ease; }

        input:-webkit-autofill,
        input:-webkit-autofill:hover,
        input:-webkit-autofill:focus,
        input:-webkit-autofill:active {
            -webkit-box-shadow: 0 0 0 30px white inset !important;
            box-shadow: 0 0 0 30px white inset !important;
        }

        /* Keep the original gray, black, and white login-page theme. */
        body.login-page { background-color: #e0e0e0; color: #000; }
        .login-page .switch-wrapper { border-color: #000; box-shadow: 6px 6px 0 #000; }
        .login-page .switch-wrapper:hover { box-shadow: 2px 2px 0 #000; }
        .login-page .form-face { background: #fff; border-color: #000; box-shadow: 12px 12px 0 #000; }

        /* TERMS AND CONDITIONS */
        .terms-container {
            margin-top: 12px;
            margin-bottom: 10px;
        }

        .terms-checkbox {
            margin: 8px 0;
            align-items: flex-start;
        }

        .terms-description {
            margin: 8px 0;
            font-size: 0.85rem;
            line-height: 1.6;
            font-weight: 600;
        }

        .terms-description a {
            color: #0056b3;
            text-decoration: underline;
            font-weight: 900;
        }

        .terms-description a:hover {
            color: #000;
        }

        /* Modern CSU university portal login and registration. */
        html body.login-page {
            min-height: 100vh;
            display: block;
            color: #28252b !important;
            background: #fff !important;
            font-family: Inter, "Segoe UI", Arial, sans-serif !important;
        }
        .login-page .bg-container {
            min-height: 100vh;
            justify-content: center;
            gap: 0;
            padding: 42px 18px;
            perspective: none;
        }
        .login-brand { color: #30262a; text-align: center; margin-bottom: 24px; }
        .login-brand-mark {
            width: 58px; height: 62px; margin: 0 auto 8px;
            display: grid; place-items: center;
            border: 0; border-radius: 0; background: transparent;
            color: #741019; font: 700 1.05rem Georgia, serif;
        }
        .login-brand-mark img { display: block; width: 100%; height: 100%; object-fit: contain; filter: drop-shadow(0 3px 5px rgba(0,0,0,.18)); }
        .login-brand-fallback { display: grid; place-items: center; width: 58px; height: 58px; border: 2px solid #8f1019; border-radius: 50%; color: #650912; background: #fff4dc; }
        .login-brand-fallback[hidden] { display: none; }
        .login-brand-name { margin: 0; color: #30262a !important; font-size: 1.22rem; font-weight: 650 !important; letter-spacing: .01em !important; }
        html body.login-page .login-brand-name { color: #30262a !important; }
        .login-brand-subtitle { margin: 5px 0 0; color: #71666a; font-size: .83rem; }
        .login-page .form-container {
            width: min(654px, calc(100vw - 36px)); max-width: 654px; height: auto;
            box-sizing: border-box; margin-inline: auto;
            position: relative; perspective: none; transform-style: flat; transition: none;
        }
        .login-page .form-container.signup-mode { width: min(560px, calc(100vw - 36px)); max-width: 560px; height: auto; }
        .login-page .form-inner {
            width: 100%; height: auto; position: relative;
            transform: none !important; transform-style: flat; transition: none;
        }
        .login-page .form-face,
        .login-page .login-page .form-face {
            width: 100%; height: auto; min-height: 0; box-sizing: border-box; position: relative;
            backface-visibility: visible; display: flex; overflow: visible;
            padding: 34px 30px 0; color: #292630 !important; background: #fff !important;
            border: 1px solid #e8e5e4 !important;
            border-radius: 4px !important; box-shadow: 0 18px 42px rgba(48,38,42,.18) !important;
        }
        .login-page .login-face { display: flex; }
        .login-page .login-face form { display: flex; flex: 1; flex-direction: column; }
        .login-page .login-face .form-title { margin-bottom: 18px; text-align: center; }
        .login-page .login-face .brutal-input { min-height: 60px; margin: 12px 0; }
        .login-page .login-face .brutal-input {
            padding: 16px 0;
            background: transparent !important;
            border: 0 !important;
            border-bottom: 1px solid #aaa !important;
            border-radius: 0 !important;
        }
        .login-page .login-face .brutal-input:focus {
            outline: none !important;
            border-bottom-color: #8f1019 !important;
        }
        .login-page .login-input-field > svg,
        .login-page .password-field > svg { display: none; }
        .login-page .login-input-field .brutal-input,
        .login-page .password-field .brutal-input { padding-left: 0; }
        .login-page .login-face .btn-main { margin: 22px 0 28px; }
        .login-page .login-developer {
            margin: auto -30px 0;
            padding: 22px 16px;
            color: #30262a;
            border-top: 1px solid #eee7e4;
            text-align: center;
            font-size: .9rem;
        }
        .login-page .login-developer strong { color: #3c3741; font-weight: 600; }
        .login-page .login-signup-link {
            margin-left: 6px; padding: 0; color: #8f1019 !important;
            background: transparent !important; border: 0 !important;
            box-shadow: none !important; font: inherit; font-weight: 600 !important;
            text-decoration: underline; cursor: pointer;
        }
        .login-page .login-input-field { position: relative; width: 100%; margin: 16px 0; }
        .login-page .login-input-field > svg,
        .login-page .password-field > svg { position: absolute; z-index: 1; top: 50%; left: 17px; width: 18px; height: 18px; color: #a3101b; transform: translateY(-50%); pointer-events: none; }
        .login-page .login-input-field .brutal-input { margin: 0; padding-left: 52px; }
        .login-page .password-field { position: relative; width: 100%; margin: 16px 0; }
        .login-page .password-field .brutal-input { margin: 0; padding-left: 52px; padding-right: 76px; }
        .login-page .password-toggle {
            position: absolute; top: 50%; right: 12px; transform: translateY(-50%);
            padding: 6px 8px; color: #78101a !important; background: transparent !important;
            border: 0 !important; border-radius: 5px !important; box-shadow: none !important;
            font-size: .85rem; font-weight: 600 !important; cursor: pointer;
        }
        html body.login-page button#toggleLoginPassword {
            z-index: 3; display: inline-flex; align-items: center; justify-content: center;
            min-width: 48px; height: 36px; padding: 6px 8px;
            color: #50586a !important; background: transparent !important;
            border: 0 !important; border-radius: 6px !important;
            box-shadow: none !important; font-size: .88rem !important;
            font-weight: 600 !important; line-height: 1 !important;
            text-transform: none !important; white-space: nowrap;
        }
        html body.login-page button#toggleLoginPassword:hover {
            color: #8f1019 !important; background: #f6f3f3 !important;
        }
        .login-page .password-toggle:hover { color: #4b0d14 !important; background: #f8eeee !important; transform: translateY(-50%) !important; }
        .login-page .register-face { display: none; transform: none !important; padding-bottom: 30px; }
        .login-page .form-container.signup-mode .login-face { display: none; }
        .login-page .form-container.signup-mode .register-face { display: flex; }
        .login-page .register-login-link {
            display: block; margin: 18px auto 0; color: #8f1019 !important;
            background: transparent !important; border: 0 !important;
            box-shadow: none !important; font-size: .9rem; font-weight: 600 !important;
            text-align: center; text-decoration: underline;
        }
        .login-page .form-face form { width: 100%; }
        .login-page .form-title {
            margin: 0 0 8px; color: #292630 !important; font-size: 1.65rem !important;
            font-weight: 650 !important; text-align: left; text-transform: none !important;
            letter-spacing: -.02em !important;
        }
        .login-page .form-title::after {
            content: "Sign in to your StudentDocuFlow account";
            display: block; margin-top: 7px; color: #777582;
            font-size: .9rem; font-weight: 400; letter-spacing: 0;
        }
        .login-page .register-face .form-title::after { content: "Create your student account"; }
        .login-page .brutal-input {
            width: 100%; min-height: 48px; margin: 8px 0;
            padding: 12px 14px; color: #302c35 !important; background: #fff !important;
            border: 1px solid #d9d6dc !important; border-radius: 8px !important;
            box-shadow: none !important; font-size: .95rem; font-weight: 400 !important;
        }
        .login-page .brutal-input:focus { border-color: #8f1019 !important; background: #fff !important; outline: 3px solid rgba(143,16,25,.11) !important; }
        .login-page .btn-main,.login-page .notice-btn {
            min-height: 48px; margin-top: 12px; padding: 12px 18px;
            color: #fff !important; background: #8f1019 !important;
            border: 1px solid #8f1019 !important; border-radius: 8px !important;
            box-shadow: none !important; font-size: .98rem; font-weight: 600 !important;
            letter-spacing: 0 !important; text-transform: none !important;
        }
        .login-page .btn-main:hover:not(:disabled),.login-page .notice-btn:hover { background: #710b14 !important; }
        .login-page .gender-container { gap: 10px; }
        .login-page .brutal-gender-card { min-height: 46px; padding: 10px; color: #514d56; background: #fff; border: 1px solid #d9d6dc !important; border-radius: 8px; box-shadow: none !important; font-weight: 500 !important; }
        .login-page #male:checked + .brutal-gender-card,.login-page #female:checked + .brutal-gender-card { color: #78101a !important; background: #fff5f4 !important; border-color: #a3101b !important; transform: none !important; box-shadow: none !important; }
        .login-page .animated-label { color: #514d56; font-weight: 500 !important; text-transform: none !important; }
        .login-page .animated-label span::before { border: 1px solid #aaa5ad !important; border-radius: 4px !important; box-shadow: none !important; }
        .animated-label input[type="checkbox"]:checked + span::before { content: "\2713"; background: #000; color: #fff; box-shadow: 0px 0px 0px #000; transform: translate(2px,2px); text-align: center; line-height: 17px; }
        .login-page .terms-description { color: #706c75; font-weight: 400 !important; }
        .login-page .terms-description a { color: #8f1019 !important; font-weight: 600 !important; }
        .login-page .strength-bar { height: 8px; border: 0 !important; border-radius: 999px; background: #eee !important; box-shadow: none !important; }
        .login-page .notice-box,.login-page #status-modal .form-face { color: #292630; background: #fff !important; border: 1px solid #e8e5e4 !important; border-radius: 14px !important; box-shadow: 0 14px 38px rgba(20,0,3,.2) !important; }
        .login-page .notice-success-icon[hidden] { display: none !important; }
        .login-page .notice-title,.login-page #modal-heading { color: #292630 !important; background: transparent !important; box-shadow: none !important; font-size: 1.3rem; font-weight: 600 !important; text-transform: none !important; }
        .login-page .notice-text,.login-page #modal-subtext { color: #625e67 !important; font-weight: 400 !important; text-transform: none !important; }
        .login-page #loading-overlay { background: rgba(255,255,255,.92) !important; }
        .login-page .loader-text { background: transparent !important; color: #650912 !important; border-radius: 0; box-shadow: none !important; font-weight: 500 !important; text-transform: none !important; }
        @media (max-width: 560px) {
            .login-page .bg-container { justify-content: flex-start; padding: 24px 12px; }
            .login-page .form-face { padding: 26px 20px 0; }
            .login-page .register-face { padding-bottom: 22px; }
            .login-page .login-developer { margin-right: -20px; margin-left: -20px; padding: 18px 12px; }
            .login-brand-mark { width: 54px; height: 58px; }
        }

        html body.login-page .login-face {
            border-top: 1px solid #e8e5e4 !important;
        }
        .login-page .login-input-field > svg,
        .login-page .password-field > svg {
            display: block !important;
        }
        .login-page .login-face .login-input-field .brutal-input,
        .login-page .login-face .password-field .brutal-input {
            padding-left: 52px;
        }
        .login-page .login-face .password-field .brutal-input { padding-left: 52px !important; }
        .login-page .password-field > svg { display: block !important; }
        .login-page input[type="password"]::-ms-reveal,
        .login-page input[type="password"]::-ms-clear { display: none; }

        /* Compact login result modal matching the admin success modal. */
        html body.login-page #status-modal.result-modal-active .brutal-modal {
            position: relative;
            box-sizing: border-box;
            width: min(340px, calc(100vw - 32px)) !important;
            max-width: 340px !important;
            height: auto !important;
            min-height: 0 !important;
            padding: 30px 24px 36px !important;
            display: flex;
            align-items: center;
            overflow: hidden;
            text-align: center;
            background: #fff !important;
            border: 1px solid #e8dfdc !important;
            border-radius: 12px !important;
            box-shadow: 0 14px 38px rgba(20,0,3,.2) !important;
        }
        html body.login-page #status-modal.result-modal-active .svg-box {
            width: 64px;
            height: 64px;
            margin: 0 auto 14px;
        }
        html body.login-page #status-modal.result-modal-active .circular-loader {
            width: 64px;
            height: 64px;
        }
        html body.login-page #status-modal.result-modal-active #modal-heading {
            display: block;
            width: 100%;
            margin: 0 !important;
            padding: 0 !important;
            color: #650912 !important;
            background: transparent !important;
            box-shadow: none !important;
            font-size: 1.2rem !important;
            font-weight: 600 !important;
            text-align: center;
            text-transform: none !important;
        }
        html body.login-page #status-modal.result-modal-active #modal-subtext {
            width: 100%;
            margin: 8px 0 0 !important;
            color: #71666a !important;
            font-size: .9rem !important;
            font-weight: 400 !important;
            line-height: 1.5;
            text-align: center;
        }
        /* Match the success ring and check animation used by student_list.php. */
        html body.login-page #status-modal.result-modal-active .svg-box .loader-path {
            stroke-dasharray: 283;
            stroke-dashoffset: 283;
        }
        html body.login-page #status-modal.result-modal-active.success-theme .loader-path,
        html body.login-page #status-modal.result-modal-active.success-theme .draw-icon {
            stroke: #2e9e5b;
        }
        html body.login-page #status-modal.result-modal-active.success-theme .loader-path {
            animation: loginSuccessCircle .6s ease forwards;
        }
        html body.login-page #status-modal.result-modal-active.success-theme #tick-icon {
            stroke-dasharray: 60;
            stroke-dashoffset: 60;
            animation: loginSuccessCheck .35s .45s ease forwards;
        }
        @keyframes loginSuccessCircle { to { stroke-dashoffset: 0; } }
        @keyframes loginSuccessCheck { to { stroke-dashoffset: 0; } }
        html body.login-page #status-modal.result-modal-active .brutal-modal::before,
        html body.login-page #status-modal.result-modal-active .brutal-modal::after {
            content: "";
            position: absolute;
            left: 0;
            bottom: 0;
            height: 4px;
        }
        html body.login-page #status-modal.result-modal-active .brutal-modal::before {
            width: 100%;
            background: #f1ebe8;
        }
        html body.login-page #status-modal.result-modal-active .brutal-modal::after {
            width: 0;
            background: #f4a51c;
            animation: loginStatusProgress 2.5s linear forwards;
        }
        html body.login-page #status-modal.result-modal-active.success-theme .brutal-modal::after {
            animation-duration: 2.5s !important;
        }
        html body.login-page #status-modal.result-modal-active.error-theme .brutal-modal::after {
            background: #c62834;
        }
        @keyframes loginStatusProgress { to { width: 100%; } }
    </style>
</head>
<body class="login-page">

<div id="loading-overlay">
    <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
    <div class="loader-text">Processing Request...</div>
</div>

<div id="status-modal">
    <div class="form-face brutal-modal">
        <div class="svg-box">
            <svg class="circular-loader" viewBox="0 0 100 100">
                <circle class="loader-path" cx="50" cy="50" r="45" />
                <polyline id="tick-icon" class="draw-icon" points="28,52 44,66 72,36" style="display:none;"/>
                <g id="x-icon" style="display:none;">
                    <line class="draw-icon" x1="35" y1="35" x2="65" y2="65" />
                    <line class="draw-icon" x1="65" y1="35" x2="35" y2="65" />
                </g>
            </svg>
        </div>
        <h2 id="modal-heading">WELCOME!</h2>
        <p id="modal-subtext">Redirecting...</p>
    </div>
</div>

<div class="notice-overlay" id="notice-modal">
    <div class="notice-box">
        <svg class="notice-state-icon success" id="notice-success-icon" viewBox="0 0 100 100" aria-hidden="true" hidden>
            <circle cx="50" cy="50" r="44"></circle>
            <polyline points="27,52 43,67 73,36"></polyline>
        </svg>
        <svg class="notice-state-icon error" id="notice-error-icon" viewBox="0 0 100 100" aria-hidden="true">
            <circle cx="50" cy="50" r="44"></circle>
            <line x1="50" y1="29" x2="50" y2="57"></line>
            <circle cx="50" cy="70" r="3"></circle>
        </svg>
        <div class="notice-title" id="notice-title">Notice</div>
        <p class="notice-text" id="notice-text"></p>
        <button type="button" class="notice-btn" id="notice-ok">OK</button>
    </div>
</div>

<div class="bg-container">
    <header class="login-brand">
        <div class="login-brand-mark">
            <span class="login-brand-fallback" hidden aria-hidden="true">CSU</span>
            <img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true; this.previousElementSibling.hidden=false;">
        </div>
        <h1 class="login-brand-name">Cagayan State University</h1>
        <p class="login-brand-subtitle">Student Document Request Portal</p>
    </header>
    <div class="form-container" id="main-container">
        <div class="form-inner" id="form-inner">

            <!-- LOGIN FACE -->
            <div class="form-face login-face">
                <form id="loginForm" method="POST" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                    <h2 class="form-title" style="font-size:2rem; font-weight:900; text-transform:uppercase;">Login</h2>
                    <div class="login-input-field">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="3.25"></circle><path d="M5.5 20v-1.5a6.5 6.5 0 0 1 13 0V20"></path></svg>
                        <input type="text" name="login_id" id="loginIdentifier" placeholder="Student ID or Email" required class="brutal-input" autocomplete="off" readonly>
                    </div>
                    <div class="password-field">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5.5" y="10" width="13" height="10" rx="2"></rect><path d="M8.5 10V7a3.5 3.5 0 0 1 7 0v3"></path><path d="M12 14v2"></path></svg>
                        <input type="password" name="login_pwd" id="loginPassword" placeholder="Password" required class="brutal-input" autocomplete="off" readonly>
                        <button type="button" class="password-toggle" id="toggleLoginPassword" aria-label="Show password" aria-pressed="false">Show</button>
                    </div>
                    <button type="submit" name="login" class="btn-main">Login</button>
                    <p class="login-developer">
                        Developer: <strong><?php echo htmlspecialchars($portalAdminName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                    </p>
                </form>
            </div>


        </div>
    </div>
</div>

<script>
    const overlay       = document.getElementById('loading-overlay');
    const modal         = document.getElementById('status-modal');
    const noticeModal   = document.getElementById('notice-modal');
    const noticeTitle   = document.getElementById('notice-title');
    const noticeText    = document.getElementById('notice-text');
    const noticeOk      = document.getElementById('notice-ok');
    const loginIdentifier = document.getElementById('loginIdentifier');
    const loginPassword = document.getElementById('loginPassword');
    const toggleLoginPassword = document.getElementById('toggleLoginPassword');

    [loginIdentifier, loginPassword].forEach(field => {
        field.addEventListener('focus', () => field.removeAttribute('readonly'), { once: true });
    });

    loginIdentifier.addEventListener('keydown', event => {
        if (event.key === 'Enter' && loginIdentifier.value.trim() !== '') {
            event.preventDefault();
            loginPassword.focus();
        }
    });

    toggleLoginPassword.addEventListener('click', () => {
        const showPassword = loginPassword.type === 'password';
        loginPassword.type = showPassword ? 'text' : 'password';
        toggleLoginPassword.textContent = showPassword ? 'Hide' : 'Show';
        toggleLoginPassword.setAttribute('aria-label', showPassword ? 'Hide password' : 'Show password');
        toggleLoginPassword.setAttribute('aria-pressed', String(showPassword));
    });

    function showNotice(title, message, focusTarget = null, isSuccess = false) {
        noticeModal.classList.toggle('is-success', isSuccess);
        document.getElementById('notice-success-icon').hidden = !isSuccess;
        document.getElementById('notice-error-icon').hidden = isSuccess;
        noticeTitle.textContent = title;
        noticeText.textContent  = message;
        noticeModal.style.display = 'flex';
        noticeOk.onclick = () => { noticeModal.style.display = 'none'; if(focusTarget) focusTarget.focus(); };
    }

    document.getElementById('loginForm').addEventListener('submit', function(event) {
        const identifierField = document.getElementById('loginIdentifier');
        const identifier = identifierField.value.trim();
        if (identifier.includes('@') && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(identifier)) {
            event.preventDefault();
            showNotice('Notice', 'PLEASE ENTER A VALID EMAIL ADDRESS.', identifierField);
            return;
        }
        if (!identifier.includes('@') && !/^\d{2}-\d{5}$/.test(identifier)) {
            event.preventDefault();
            showNotice('Notice', 'STUDENT ID FORMAT: 26-12345 (2 DIGITS, A HYPHEN, THEN 5 DIGITS).', identifierField);
            return;
        }
        overlay.style.display = 'flex';
    });

    function showStatus(type, head, sub, redirect = null) {
        overlay.style.display = 'none';
        modal.className = `result-modal-active ${type === 'success' ? 'success-theme' : 'error-theme'}`;
        document.getElementById('modal-heading').textContent = head;
        document.getElementById('modal-subtext').textContent = sub;
        document.getElementById('tick-icon').style.display = type === 'success' ? 'block' : 'none';
        document.getElementById('x-icon').style.display = type === 'error' ? 'block' : 'none';

        const modalBox = modal.querySelector('.brutal-modal');
        modalBox.onanimationend = null;
        modal.style.display = 'flex';

        if (redirect) {
            modal.dataset.resultModalRedirect = redirect;
            modalBox.onanimationend = function(event) {
                if (
                    event.target === modalBox &&
                    event.pseudoElement === '::after' &&
                    event.animationName === 'loginStatusProgress'
                ) {
                    modalBox.onanimationend = null;
                    delete modal.dataset.resultModalRedirect;
                    window.location.href = redirect;
                }
            };
        } else {
            delete modal.dataset.resultModalRedirect;
            setTimeout(() => {
                modal.style.display = 'none';
            }, 2500);
        }
    }

    <?php if($loginSuccess) echo "showStatus('success','Successful','Login successful.','$targetPage');"; ?>
    <?php if($loginFailed)  echo "showStatus('error','Login failed'," . json_encode($loginErrorMessage) . ");"; ?>
</script>
</body>
</html>
