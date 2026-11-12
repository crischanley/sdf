<?php
include __DIR__ . '/config/db.php';

$adminContactNumber = '';
$adminContactStatement = $conn->prepare("SELECT contact_number FROM users WHERE user_type = 'admin' ORDER BY user_id ASC LIMIT 1");
$adminContactStatement->execute();
$adminContactResult = $adminContactStatement->get_result();
if ($adminContactRow = $adminContactResult->fetch_assoc()) {
    $adminContactNumber = trim((string)($adminContactRow['contact_number'] ?? ''));
}
$adminContactStatement->close();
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
    <style>
        html { scroll-behavior: smooth; }

        body.landing-page {
            min-height: 100vh;
            display: block;
            color: #30262a;
            background: #fff;
            font-family: Inter, "Segoe UI", Arial, sans-serif;
        }

        #loading-overlay {
            position: fixed;
            inset: 0;
            z-index: 40000;
            display: none;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, .92);
        }

        .landing-shell {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .landing-nav {
            width: min(1200px, calc(100% - 64px));
            min-height: 100px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 32px;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            color: #650912;
            text-decoration: none;
            font-size: 1rem;
            font-weight: 700;
            letter-spacing: -.02em;
        }

        .brand-mark {
            display: block;
            width: 42px;
            height: 42px;
            object-fit: contain;
        }

        .landing-links {
            display: flex;
            align-items: center;
            gap: clamp(20px, 3vw, 42px);
        }

        .landing-links a {
            color: #3b3033;
            font-size: .88rem;
            font-weight: 650;
            text-decoration: none;
            transition: color .2s ease;
        }

        .landing-links a:hover { color: #8f1019; }

        .landing-links .nav-cta {
            padding: 12px 20px;
            color: #fff;
            background: #8f1019;
            border-radius: 8px;
        }

        .landing-links .nav-cta:hover { color: #fff; background: #650912; }

        .hero {
            width: min(1200px, calc(100% - 64px));
            flex: 1;
            margin: 0 auto;
            padding: 34px 0 86px;
            display: grid;
            grid-template-columns: minmax(0, 1.08fr) minmax(340px, .92fr);
            align-items: center;
            gap: clamp(48px, 8vw, 110px);
        }

        html body.landing-page main.hero {
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
        }

        .hero-art {
            position: relative;
            min-height: 440px;
            display: grid;
            place-items: center;
            isolation: isolate;
        }

        .hero-art::before,
        .hero-art::after {
            content: "";
            position: absolute;
            z-index: -1;
            border-radius: 46% 54% 61% 39% / 48% 42% 58% 52%;
        }

        .hero-art::before {
            inset: 4% 8% 3% 2%;
            background: #fff4dc;
            transform: rotate(-8deg);
        }

        .hero-art::after {
            width: 150px;
            height: 150px;
            top: 2%;
            right: 1%;
            background: rgba(244, 165, 28, .18);
        }

        .portal-preview {
            width: min(100%, 510px);
            padding: 22px;
            background: #fff;
            border: 1px solid #e8dfdc;
            border-radius: 18px;
            box-shadow: 0 24px 70px rgba(76, 25, 29, .13) !important;
            transform: rotate(-2deg);
        }

        .preview-topbar {
            display: flex;
            align-items: center;
            gap: 7px;
            padding-bottom: 18px;
            border-bottom: 1px solid #eee7e4;
        }

        .preview-dot { width: 8px; height: 8px; border-radius: 50%; background: #eadfdb; }
        .preview-dot:first-child { background: #8f1019; }
        .preview-label { margin-left: auto; color: #71666a; font-size: .7rem; font-weight: 600; }

        .preview-content {
            display: grid;
            grid-template-columns: 118px 1fr;
            gap: 18px;
            padding-top: 20px;
        }

        .preview-sidebar {
            padding: 14px 10px;
            color: #fff;
            background: #650912;
            border-radius: 10px;
        }

        .preview-sidebar-mark {
            display: block;
            width: 30px;
            height: 30px;
            margin: 0 auto 22px;
            object-fit: contain;
        }

        .preview-menu {
            height: 7px;
            margin: 13px 4px;
            background: rgba(255, 255, 255, .35);
            border-radius: 8px;
        }

        .preview-menu.active { width: 72%; background: #f4a51c; }

        .preview-main { min-width: 0; }
        .preview-heading { margin: 2px 0 14px; color: #30262a; font-size: .95rem; font-weight: 700; }

        .progress-card {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 14px;
            background: #fff8eb;
            border: 1px solid #f3e5c9;
            border-radius: 10px;
        }

        .progress-ring {
            display: grid;
            width: 54px;
            height: 54px;
            flex: 0 0 auto;
            place-items: center;
            color: #8f1019;
            border: 5px solid #f4a51c;
            border-right-color: #f3e5c9;
            border-radius: 50%;
            font-size: .68rem;
            font-weight: 700;
        }

        .progress-lines { flex: 1; }
        .progress-lines strong { display: block; margin-bottom: 8px; font-size: .76rem; }
        .progress-lines span { display: block; width: 75%; height: 6px; background: #eadfdb; border-radius: 8px; }
        .progress-lines span + span { width: 48%; margin-top: 6px; }

        .request-heading {
            margin: 20px 0 9px;
            color: #30262a;
            font-size: .8rem;
            font-weight: 700;
        }

        .request-row {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 11px 0;
            border-top: 1px solid #f0e9e6;
        }

        .request-icon {
            display: grid;
            width: 32px;
            height: 36px;
            flex: 0 0 auto;
            place-items: center;
            color: #8f1019;
            background: #f9eeee;
            border-radius: 7px;
            font-size: .7rem;
            font-weight: 700;
        }

        .request-copy { flex: 1; min-width: 0; }
        .request-copy strong,.request-copy span { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .request-copy strong { font-size: .68rem; }
        .request-copy span { margin-top: 4px; color: #71666a; font-size: .6rem; }
        .request-status { padding: 5px 7px; color: #650912; background: #fff4dc; border-radius: 20px; font-size: .57rem; font-weight: 700; }

        .hero-copy { max-width: 470px; padding: 24px 0; }
        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            margin: 0 0 20px;
            color: #8f1019;
            font-size: .76rem;
            font-weight: 700;
            letter-spacing: .12em;
            text-transform: uppercase;
        }

        .eyebrow::before { content: ""; width: 24px; height: 2px; background: #f4a51c; }
        .hero-copy h1 { margin: 0; color: #30262a !important; font-size: clamp(2.7rem, 5vw, 4.4rem); font-weight: 750; line-height: 1.08; letter-spacing: -.055em; }
        .hero-copy h1 span { color: #8f1019 !important; }
        .hero-copy p { margin: 22px 0 30px; color: #71666a; font-size: 1.05rem; line-height: 1.75; }

        .hero-actions { display: flex; align-items: center; gap: 18px; flex-wrap: wrap; }
        .primary-cta {
            display: inline-flex;
            min-height: 52px;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 0 24px;
            color: #fff;
            background: #8f1019;
            border-radius: 8px;
            box-shadow: 0 8px 18px rgba(143, 16, 25, .17) !important;
            font-size: .95rem;
            font-weight: 650;
            text-decoration: none;
            transition: background .2s ease, box-shadow .2s ease;
        }

        html body.landing-page .hero-actions a.primary-cta,
        html body.landing-page .hero-actions a.primary-cta:visited {
            color: #fff !important;
            background: #8f1019 !important;
        }

        html body.landing-page .hero-actions a.primary-cta:hover,
        html body.landing-page .hero-actions a.primary-cta:focus-visible {
            color: #fff !important;
            background: #650912 !important;
        }

        .primary-cta:hover { box-shadow: 0 10px 22px rgba(143, 16, 25, .22) !important; }
        .primary-cta span { font-size: 1.2rem; line-height: 1; }
        .secondary-cta { color: #650912; font-size: .9rem; font-weight: 650; text-decoration: none; }
        .secondary-cta:hover { color: #8f1019; text-decoration: underline; }

        .hero-note { display: flex; align-items: center; gap: 10px; margin-top: 32px; color: #71666a; font-size: .82rem; }
            <div class="hero-note"><span class="hero-note-mark" aria-hidden="true">&#10003;</span> A simpler way to manage your document requests</div>

        #process-guide {
            scroll-margin-top: 28px;
            padding: 74px 32px 88px;
            background: #fbf8f6;
            border-top: 1px solid #eee7e4;
        }

        .process-guide-content { width: min(100%, 1060px); margin: 0 auto; }

        .process-guide-heading { max-width: 620px; margin: 0 auto 34px; text-align: center; }
        .process-guide-heading .eyebrow { margin-bottom: 14px; }
        .process-guide-heading h2 { margin: 0; color: #30262a; font-size: clamp(1.9rem, 4vw, 2.8rem); font-weight: 700; letter-spacing: -.04em; }
        .process-guide-heading p { margin: 12px 0 0; color: #71666a; font-size: 1rem; line-height: 1.65; }

        .process-guide-inner {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .process-step {
            display: flex;
            align-items: flex-start;
            gap: 15px;
            min-height: 112px;
            padding: 20px;
            background: #fff;
            border: 1px solid #e8dfdc;
            border-radius: 12px;
            box-shadow: 0 6px 18px rgba(48, 38, 42, .04);
        }

        .process-step-num {
            display: grid;
            width: 38px;
            height: 38px;
            flex: 0 0 38px;
            place-items: center;
            color: #650912;
            background: #fff4dc;
            border: 1px solid #f3e5c9;
            border-radius: 11px;
            font-size: .88rem;
            font-weight: 700;
        }

        .process-step-text { color: #71666a; font-size: .9rem; line-height: 1.6; }
        .process-step-text strong { display: block; margin: 1px 0 5px; color: #30262a; font-size: .96rem; font-weight: 650; }
        .process-guide-footer { margin-top: 30px; text-align: center; }
        .process-guide-footer a { color: #650912; font-size: .9rem; font-weight: 650; text-decoration: none; }
        .process-guide-footer a:hover { color: #8f1019; text-decoration: underline; }

        #contact {
            scroll-margin-top: 28px;
            padding: 68px 32px;
            background: #fff;
            border-top: 1px solid #eee7e4;
        }

        .contact-content { width: min(100%, 700px); margin: 0 auto; text-align: center; }
        .contact-content h2 { margin: 0; color: #30262a; font-size: clamp(1.8rem, 4vw, 2.5rem); font-weight: 700; letter-spacing: -.04em; }
        .contact-content p { margin: 12px 0 22px; color: #71666a; line-height: 1.65; }
        .admin-contact-link {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 14px 20px;
            color: #fff !important;
            background: #8f1019;
            border-radius: 8px;
            font-size: 1rem;
            font-weight: 650;
            text-decoration: none;
            transition: background .2s ease;
        }
        .admin-contact-link:hover { color: #fff !important; background: #650912; }
        .contact-unavailable { display: inline-block; padding: 14px 20px; color: #71666a; background: #fbf8f6; border: 1px solid #e8dfdc; border-radius: 8px; }

        @media (max-width: 760px) {
            .landing-nav,.hero { width: min(100% - 36px, 560px); }
            .landing-nav { min-height: 78px; }
            .landing-links { gap: 14px; }
            .landing-links a:not(.nav-cta) { display: none; }
            .landing-links .nav-cta { padding: 10px 15px; font-size: .82rem; }
            .hero { grid-template-columns: 1fr; gap: 22px; padding: 16px 0 52px; }
            .hero-art { min-height: 320px; order: 2; }
            .hero-copy { max-width: none; padding: 24px 0 0; }
            .hero-copy h1 { max-width: 500px; font-size: clamp(2.6rem, 11vw, 4rem); }
            .hero-copy p { font-size: .98rem; }
            .portal-preview { width: min(100%, 470px); padding: 16px; }
            .preview-content { grid-template-columns: 78px 1fr; gap: 12px; }
            #process-guide { padding: 56px 18px 64px; }
        }

        @media (max-width: 380px) {
            .landing-links .nav-cta { padding: 9px 11px; }
            .preview-content { grid-template-columns: 58px 1fr; gap: 9px; }
            .preview-sidebar { padding: 12px 6px; }
            .request-status { display: none; }
        }

        @media (max-width: 600px) {
            .process-guide-inner { grid-template-columns: 1fr; gap: 10px; }
            .process-step { min-height: 0; padding: 16px; }
        }

        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
        }
    </style>
</head>
<body class="landing-page">

<div class="landing-shell" id="home">
    <div id="loading-overlay" aria-live="polite">
        <?php include __DIR__ . '/assets/loading_indicator.php'; ?>
        <div class="loader-text">Please Wait...</div>
    </div>

    <header class="landing-nav">
        <a class="brand" href="index.php" aria-label="StudentDocuFlow home">
            <img class="brand-mark" src="assets/csu_logo.php" alt="Cagayan State University seal">
            <span>StudentDocuFlow</span>
        </a>
        <nav class="landing-links" aria-label="Main navigation">
            <a href="index.php">Home</a>
            <a href="#process-guide">How it works</a>
            <a href="#contact">Contact</a>
            <a class="nav-cta" href="login.php">Sign in</a>
        </nav>
    </header>

    <main class="hero">
        <div class="hero-art" aria-label="Preview of student document request dashboard">
            <div class="portal-preview">
                <div class="preview-topbar" aria-hidden="true">
                    <span class="preview-dot"></span><span class="preview-dot"></span><span class="preview-dot"></span>
                    <span class="preview-label">STUDENT PORTAL</span>
                </div>
                <div class="preview-content">
                    <aside class="preview-sidebar" aria-hidden="true">
                        <img class="preview-sidebar-mark" src="assets/csu_logo.php" alt="">
                        <div class="preview-menu active"></div>
                        <div class="preview-menu"></div>
                        <div class="preview-menu"></div>
                        <div class="preview-menu"></div>
                    </aside>
                    <div class="preview-main">
                        <div class="preview-heading">Good day, Student!</div>
                        <div class="progress-card">
                            <div class="progress-ring">75%</div>
                            <div class="progress-lines">
                                <strong>Request progress</strong>
                                <span></span><span></span>
                            </div>
                        </div>
                        <div class="request-heading">Recent requests</div>
                        <div class="request-row">
                            <div class="request-icon">DOC</div>
                            <div class="request-copy"><strong>Certificate of Grades</strong><span>Submitted for processing</span></div>
                            <span class="request-status">In progress</span>
                        </div>
                        <div class="request-row">
                            <div class="request-icon">DOC</div>
                            <div class="request-copy"><strong>Certificate of Enrollment</strong><span>Request received</span></div>
                            <span class="request-status">Received</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <section class="hero-copy">
            <div class="eyebrow">Cagayan State University</div>
            <h1>Your documents.<br><span>Made simpler.</span></h1>
            <p>Request and keep track of your school documents in one convenient place. StudentDocuFlow helps make every step clear and easy.</p>
            <div class="hero-actions">
                <a href="login.php" class="primary-cta" id="openBtn">Get started </a>
                <a href="#process-guide" class="secondary-cta">See how it works</a>
            </div>
            <div class="hero-note"><span class="hero-note-mark" aria-hidden="true">&#10003;</span> A simpler way to manage your document requests</div>
        </section>
    </main>

    <section id="process-guide" aria-labelledby="process-guide-title">
        <div class="process-guide-content">
            <div class="process-guide-heading">
                <div class="eyebrow">Clear from start to finish</div>
                <h2 id="process-guide-title">Document Request Process</h2>
                <p>Follow each step to submit your request, complete payment verification, and receive your document.</p>
            </div>
            <div class="process-guide-inner">
                <div class="process-step">
                    <div class="process-step-num">1</div>
                    <div class="process-step-text"><strong>Submit Request</strong>The student submits the required academic document request through the StudentDocuFlow system.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">2</div>
                    <div class="process-step-text"><strong>Registrar Reviews Request</strong>The Registrar reviews the submitted request and checks the provided information.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">3</div>
                    <div class="process-step-text"><strong>Proceed to Cashier</strong>Once instructed, the student proceeds to the Cashier to pay the required document fee.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">4</div>
                    <div class="process-step-text"><strong>Official Receipt</strong>The Cashier issues the official receipt after the payment has been completed.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">5</div>
                    <div class="process-step-text"><strong>Upload Receipt</strong>The student uploads the official Cashier receipt to StudentDocuFlow as proof of payment.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">6</div>
                    <div class="process-step-text"><strong>Payment Verification</strong>The Registrar verifies the uploaded official receipt before continuing the request process.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">7</div>
                    <div class="process-step-text"><strong>Document Processing</strong>The Registrar processes the requested academic document.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">8</div>
                    <div class="process-step-text"><strong>Ready for Release</strong>The system indicates that the requested document is ready to be claimed.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">9</div>
                    <div class="process-step-text"><strong>E-Logbook Acknowledgement</strong>The Registrar verifies the recipient, records the recipient's signature and acknowledgement, and saves the release time.</div>
                </div>
                <div class="process-step">
                    <div class="process-step-num">10</div>
                    <div class="process-step-text"><strong>Released</strong>The Registrar releases the requested document to the student.</div>
                </div>
            </div>
            <div class="process-guide-footer"><a href="#home">Back to top</a></div>
        </div>
    </section>

    <section id="contact" aria-labelledby="contact-title">
        <div class="contact-content">
            <div class="eyebrow">Need assistance?</div>
            <h2 id="contact-title">Contact the Administrator</h2>
            <p>For questions about your document request, contact the administrator using the number below.</p>
            <?php if ($adminContactNumber !== ''): ?>
                <a class="admin-contact-link" href="tel:<?= htmlspecialchars($adminContactNumber, ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas fa-phone action-icon" aria-hidden="true"></i>
                    <span><?= htmlspecialchars($adminContactNumber, ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            <?php else: ?>
                <span class="contact-unavailable">Admin contact number is not available.</span>
            <?php endif; ?>
            <div class="process-guide-footer"><a href="#home">Back to top</a></div>
        </div>
    </section>
</div>

<script>
    document.getElementById('openBtn').addEventListener('click', function(e) {
        e.preventDefault();
        document.getElementById('loading-overlay').style.display = 'flex';
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                window.location.href = 'login.php';
            });
        });
    });
</script>

</body>
</html>
