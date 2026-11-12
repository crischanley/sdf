<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="assets/style.css?v=20261029-reverted-ui">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script defer src="assets/action-icons.js?v=20261029-modal-refresh"></script>
    <title>SDF</title>
<style>
        body { display: block; min-height: 100vh; padding: 40px 20px; }
        .guide-page { box-sizing:border-box; width:min(100%, 860px); margin:0 auto; padding:22px 22px 20px; background:#fff; border:1px solid #e3e5ea; border-radius:14px; }
        .back-button { display: inline-flex; align-items: center; justify-content: center; gap: 10px; margin-top: 16px; padding: 11px 20px; background: #fff; border: 1px solid #d9dce3; border-radius: 13px; color: #8f1019; font-weight: 700; text-decoration: none; transition: background .15s ease, border-color .15s ease, transform .15s ease; }
        .back-button:hover { background: #fdf2f3; border-color: #8f1019; transform: translateY(-1px); }
        .pg-panel { max-height:none; overflow:visible; opacity:1; }
        .pg-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; }
        .pg-title { grid-column:1 / -1; margin:0 0 4px; color:#7a1220; text-align:center; font-size:1.25rem; font-weight:700; }
        .pg-card { display:flex; align-items:flex-start; gap:13px; min-width:0; padding:16px; background:#fff; border:1px solid #e3e5ea; border-radius:10px; }
        .pg-number { flex:0 0 34px; width:34px; height:34px; display:flex; align-items:center; justify-content:center; border-radius:50%; background:#7a1220; color:#fff; font-size:.9rem; font-weight:800; }
        .pg-card:last-child .pg-number { background:#2e9e5b; }
        .pg-copy { min-width:0; color:#414653; font-weight:400; line-height:1.5; font-size:.94rem; }
        .pg-copy strong { display:block; margin:0 0 5px; color:#1f2430; font-size:.98rem; font-weight:700; }
        .pg-role { display:inline-flex; margin-top:10px; padding:4px 9px; border-radius:999px; background:#f8eeee; color:#7a1220; font-size:.72rem; font-weight:700; }
        .pg-role--registrar { background:#f8eeee; color:#7a1220; }
        .pg-role--cashier { background:#fff4df; color:#805500; }
        .pg-role--system { background:#eaf1ff; color:#2456a6; }
        @media (max-width: 640px) { body { padding:20px 14px; } .guide-page { padding:16px 14px; } .pg-grid { grid-template-columns:1fr; gap:10px; } .pg-title { margin-bottom:4px; } .pg-card { padding:14px; } }
    </style>
</head>
<body>
<div class="student-page-brand">
    <img src="https://www.csu.edu.ph/img/csulogo.png" alt="Cagayan State University seal" onerror="this.hidden=true;">
    <span>Cagayan State University</span>
</div>
<main class="guide-page">
    <div class="pg-panel" id="processGuidePanel">
                    <div class="pg-grid">
                        <h3 class="pg-title">Document Request Process</h3>

                        <div class="pg-card">
                            <div class="pg-number">1</div>
                            <div class="pg-copy"><strong>Submit Request</strong>The student submits the required academic document request through the StudentDocuFlow system.<span class="pg-role">Student</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">2</div>
                            <div class="pg-copy"><strong>Registrar Reviews Request</strong>The Registrar reviews the submitted request and checks the provided information.<span class="pg-role pg-role--registrar">Registrar</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">3</div>
                            <div class="pg-copy"><strong>Proceed to Cashier</strong>Once instructed, the student proceeds to the Cashier to pay the required document fee.<span class="pg-role">Student</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">4</div>
                            <div class="pg-copy"><strong>Official Receipt</strong>The Cashier issues the official receipt after the payment has been completed.<span class="pg-role pg-role--cashier">Cashier</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">5</div>
                            <div class="pg-copy"><strong>Upload Receipt</strong>The student uploads the official Cashier receipt to StudentDocuFlow as proof of payment.<span class="pg-role">Student</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">6</div>
                            <div class="pg-copy"><strong>Payment Verification</strong>The Registrar verifies the uploaded official receipt before continuing the request process.<span class="pg-role pg-role--registrar">Registrar</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">7</div>
                            <div class="pg-copy"><strong>Document Processing</strong>The Registrar processes the requested academic document.<span class="pg-role pg-role--registrar">Registrar</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">8</div>
                            <div class="pg-copy"><strong>Ready for Release</strong>The system indicates that the requested document is ready to be claimed.<span class="pg-role pg-role--system">System</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">9</div>
                            <div class="pg-copy"><strong>E-Logbook Acknowledgement</strong>The Registrar verifies the recipient, records the recipient's signature and acknowledgement, and saves the release time.<span class="pg-role pg-role--registrar">Registrar</span></div>
                        </div>
                        <div class="pg-card">
                            <div class="pg-number">10</div>
                            <div class="pg-copy"><strong>Released</strong>The Registrar releases the requested document to the student.<span class="pg-role pg-role--registrar">Registrar</span></div>
                        </div>
                    </div>
                </div>
    <a class="back-button" href="dashboard.php"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</a>
</main>
</body>
</html>
