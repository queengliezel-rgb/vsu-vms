<?php
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

// 1. Verify that the user is logged in as a guard or admin
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// Ensure restriction columns exist safely if not yet created
try {
    $colCheck = $pdo->query("SHOW COLUMNS FROM visitors LIKE 'is_restricted'")->fetch();
    if (!$colCheck) {
        $pdo->exec("ALTER TABLE visitors 
                    ADD COLUMN is_restricted TINYINT(1) NOT NULL DEFAULT 0,
                    ADD COLUMN restriction_reason VARCHAR(255) DEFAULT NULL");
    }
} catch (PDOException $e) {
    // Ignore if already exists
}

$message = '';
$msg_type = '';
$scanned_visitor = null;
$is_restricted_scan = false;

// 2. Process check-in or check-out when a Visitor ID is scanned from the QR camera
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['visitor_id'])) {
    $visitor_id = trim($_POST['visitor_id']);

    if (!empty($visitor_id)) {
        // Look up the visitor record in the database including restriction status
        $stmt = $pdo->prepare("SELECT *, COALESCE(is_restricted, 0) AS is_restricted FROM visitors WHERE visitor_id = ? LIMIT 1");
        $stmt->execute([$visitor_id]);
        $visitor = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($visitor) {
            $scanned_visitor = $visitor;

            // Block entry/exit if the visitor is currently restricted by Admin
            if ((int)($visitor['is_restricted'] ?? 0) === 1) {
                $is_restricted_scan = true;
                $reason = trim((string)($visitor['restriction_reason'] ?? '')) ?: 'Restricted from campus entry by Admin.';

                logAuditEvent(
                    $pdo,
                    'GUARD_BLOCKED_RESTRICTED_SCAN',
                    "Blocked QR scan for RESTRICTED visitor {$visitor['full_name']} ({$visitor_id}). Reason: {$reason}"
                );

                $message = "RESTRICTED VISITOR: Access denied for " . htmlspecialchars($visitor['full_name']) .
                           " (" . htmlspecialchars($visitor_id) . ") — Reason: " . htmlspecialchars($reason);
                $msg_type = "danger";
            } else {
                // Check whether the visitor is currently marked as 'Inside'
                $check_status = $pdo->prepare("SELECT * FROM visitor_logs WHERE visitor_id = ? AND status = 'Inside' ORDER BY id DESC LIMIT 1");
                $check_status->execute([$visitor_id]);
                $active_log = $check_status->fetch();

                if ($active_log) {
                    // Record check-out if the visitor already has an active entry
                    $update_log = $pdo->prepare("UPDATE visitor_logs SET check_out = NOW(), status = 'Checked Out' WHERE id = ?");
                    $update_log->execute([$active_log['id']]);

                    // Record guard check-out in audit logs
                    logAuditEvent(
                        $pdo,
                        'GUARD_QR_CHECK_OUT',
                        "Checked out visitor {$visitor['full_name']} ({$visitor_id}) at gate scanner."
                    );
                    
                    $message = "Successfully Checked Out: " . htmlspecialchars($visitor['full_name']);
                    $msg_type = "warning";
                } else {
                    // Create a new check-in log if the visitor is not currently inside
                    $insert_log = $pdo->prepare("INSERT INTO visitor_logs (visitor_id, check_in, status) VALUES (?, NOW(), 'Inside')");
                    $insert_log->execute([$visitor_id]);

                    // Record guard check-in in audit logs
                    logAuditEvent(
                        $pdo,
                        'GUARD_QR_CHECK_IN',
                        "Checked in visitor {$visitor['full_name']} ({$visitor_id}) to {$visitor['office_to_visit']}."
                    );
                    
                    $message = "Successfully Checked In: " . htmlspecialchars($visitor['full_name']);
                    $msg_type = "success";
                }
            }
        } else {
            // Record failed/invalid QR scan attempt in audit logs
            logAuditEvent(
                $pdo,
                'GUARD_INVALID_QR_SCAN',
                "Scanned unrecognized Visitor ID: {$visitor_id}"
            );

            $message = "Error: Visitor ID not found in VSU records.";
            $msg_type = "danger";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU Guard Portal - Gate Scanner</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- FontAwesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- ZXing Library for QR Code Camera Scanning -->
    <script type="text/javascript" src="https://unpkg.com/@zxing/library@latest"></script>
    
    <style>
        :root {
            --vsu-green: #0f5132;
            --vsu-light-green: #198754;
            --vsu-gold: #ffc107;
            --vsu-gold-hover: #e0a800;
            --bg-color: #f3f6f4;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            margin: 0;
        }

        .navbar-vsu {
            background-color: var(--vsu-green);
        }

        .scanner-card {
            background: #ffffff;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            padding: 30px;
            border: 1px solid #e9ecef;
        }

        .scanner-card-restricted {
            border: 2px solid #dc3545 !important;
            background-color: #fff5f5 !important;
        }

        #video {
            width: 100%;
            max-width: 400px;
            border-radius: 12px;
            border: 3px solid var(--vsu-green);
            background: #000;
        }

        @media (max-width: 575.98px) {
            .scanner-card {
                padding: 20px 16px;
                border-radius: 14px;
            }
            #video {
                max-width: 100%;
            }
        }
    </style>
</head>
<body>

    <!-- Guard Navbar -->
    <nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4">
        <div class="container">
            <a class="navbar-brand fw-bold fs-6 fs-sm-5" href="guard_scan.php">
                <i class="fa-solid fa-shield-halved text-warning me-2"></i>VSU Gate Security Portal
            </a>
            <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#guardNavbar" aria-controls="guardNavbar" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="guardNavbar">
                <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-2 mt-3 mt-lg-0">
                    <span class="text-white small text-center text-lg-start me-lg-2">
                        <i class="fa-solid fa-user-shield me-1"></i> Guard: <?= htmlspecialchars($_SESSION['username'] ?? 'Security') ?>
                    </span>
                    <a href="guard_reports.php" class="btn btn-outline-light btn-sm">
                        <i class="fa-solid fa-clipboard-list me-1"></i> Gate Logs Report
                    </a>
                    <a href="logout.php" class="btn btn-danger btn-sm" onclick="return confirm('Log out from Guard Portal?');">
                        <i class="fa-solid fa-right-from-bracket me-1"></i> Logout
                    </a>
                </div>
            </div>
        </div>
    </nav>

    <div class="container my-auto py-3 py-md-4" style="max-width: 800px;">
        
        <div class="scanner-card text-center">
            <h2 class="fw-bold text-success mb-2 fs-3 fs-md-2">Gate QR Pass Scanner</h2>
            <p class="text-muted small mb-4">Scan the visitor's QR code using the camera to process entry or exit.</p>

            <?php if ($message): ?>
                <div class="alert alert-<?= $msg_type ?> py-3 px-3 mb-4 fw-bold rounded-3 shadow-sm">
                    <i class="fa-solid <?= $is_restricted_scan ? 'fa-ban' : 'fa-circle-info' ?> me-2"></i> <?= $message ?>
                </div>
            <?php endif; ?>

            <!-- Camera View -->
            <div class="mb-2">
                <video id="video" class="mx-auto shadow-sm d-block" playsinline muted></video>
                <div class="mt-3 d-flex flex-wrap justify-content-center gap-2">
                    <button type="button" id="startButton" class="btn btn-outline-success btn-sm px-4">
                        <i class="fa-solid fa-camera me-1"></i> Start Camera
                    </button>
                    <button type="button" id="resetButton" class="btn btn-outline-secondary btn-sm px-4">
                        <i class="fa-solid fa-camera-slash me-1"></i> Stop Camera
                    </button>
                </div>
            </div>

            <!-- Hidden form submitted automatically once a QR code is decoded -->
            <form method="POST" id="scanForm" class="d-none">
                <input type="hidden" name="visitor_id" id="visitor_id">
            </form>
        </div>

        <?php if ($scanned_visitor): ?>
            <!-- Recent Scanned Details -->
            <div class="scanner-card mt-4 <?= $is_restricted_scan ? 'scanner-card-restricted' : 'bg-light' ?>">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h5 class="fw-bold text-dark mb-0">
                        <i class="fa-solid fa-id-card <?= $is_restricted_scan ? 'text-danger' : 'text-success' ?> me-2"></i> Last Scanned Visitor Details
                    </h5>
                    <?php if ($is_restricted_scan): ?>
                        <span class="badge bg-danger px-3 py-2"><i class="fa-solid fa-ban me-1"></i>RESTRICTED</span>
                    <?php else: ?>
                        <span class="badge bg-success px-3 py-2"><i class="fa-solid fa-circle-check me-1"></i>CLEARED</span>
                    <?php endif; ?>
                </div>

                <?php if ($is_restricted_scan): ?>
                    <div class="alert alert-danger py-2 px-3 small mb-3">
                        <strong><i class="fa-solid fa-triangle-exclamation me-1"></i>Restriction Reason:</strong>
                        <?= htmlspecialchars($scanned_visitor['restriction_reason'] ?? 'Flagged by Administrator') ?>
                    </div>
                <?php endif; ?>

                <div class="row text-start small">
                    <div class="col-md-6 mb-2"><strong>Name:</strong> <?= htmlspecialchars($scanned_visitor['full_name']) ?></div>
                    <div class="col-md-6 mb-2"><strong>ID:</strong> <span class="font-monospace"><?= htmlspecialchars($scanned_visitor['visitor_id']) ?></span></div>
                    <div class="col-md-6 mb-2"><strong>Office Visited:</strong> <?= htmlspecialchars($scanned_visitor['office_to_visit']) ?></div>
                    <div class="col-md-6 mb-2"><strong>Purpose:</strong> <?= htmlspecialchars($scanned_visitor['purpose']) ?></div>
                </div>
            </div>
        <?php endif; ?>

    </div>

    <!-- Bootstrap Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <!-- ZXing Camera Scanner Logic (Back camera only on mobile view) -->
    <script>
        window.addEventListener('load', function () {
            const codeReader = new ZXing.BrowserQRCodeReader();
            const startBtn = document.getElementById('startButton');
            const resetBtn = document.getElementById('resetButton');
            const visitorInput = document.getElementById('visitor_id');
            const scanForm = document.getElementById('scanForm');
            let activeStream = null;
            let isSubmitting = false;

            // Detect mobile viewport or mobile device user agent
            function isMobileView() {
                return window.matchMedia('(max-width: 991.98px)').matches ||
                    /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);
            }

            // Stop active QR reader and release camera media tracks
            function stopScanner() {
                codeReader.reset();
                if (activeStream) {
                    activeStream.getTracks().forEach(track => track.stop());
                    activeStream = null;
                }
            }

            // Start scanner using rear/back camera on mobile and standard camera on desktop
            async function startCameraScanner() {
                const mobile = isMobileView();
                const constraints = mobile
                    ? {
                        video: {
                            facingMode: { exact: 'environment' }
                        },
                        audio: false
                    }
                    : {
                        video: true,
                        audio: false
                    };

                try {
                    activeStream = await navigator.mediaDevices.getUserMedia(constraints);
                    await codeReader.decodeFromStream(activeStream, 'video', (result) => {
                        if (result && !isSubmitting) {
                            isSubmitting = true;
                            const scannedText = result.getText().trim();
                            stopScanner();
                            visitorInput.value = scannedText;
                            scanForm.submit();
                        }
                    });
                } catch (err) {
                    // Fallback to non-strict environment facingMode on mobile browsers
                    if (mobile) {
                        try {
                            activeStream = await navigator.mediaDevices.getUserMedia({
                                video: { facingMode: 'environment' },
                                audio: false
                            });
                            await codeReader.decodeFromStream(activeStream, 'video', (result) => {
                                if (result && !isSubmitting) {
                                    isSubmitting = true;
                                    const scannedText = result.getText().trim();
                                    stopScanner();
                                    visitorInput.value = scannedText;
                                    scanForm.submit();
                                }
                            });
                            return;
                        } catch (fallbackErr) {
                            console.error(fallbackErr);
                            alert('Unable to open the back camera. Please ensure HTTPS is active and camera permissions are allowed.');
                            return;
                        }
                    }

                    // Desktop fallback using default video input device
                    codeReader.decodeOnceFromVideoDevice(undefined, 'video').then((result) => {
                        if (!isSubmitting) {
                            isSubmitting = true;
                            visitorInput.value = result.text.trim();
                            scanForm.submit();
                        }
                    }).catch((deviceErr) => {
                        console.error(deviceErr);
                        alert('Unable to access camera. Please check camera permissions.');
                    });
                }
            }

            startBtn.addEventListener('click', () => {
                isSubmitting = false;
                stopScanner();
                startCameraScanner();
            });

            resetBtn.addEventListener('click', () => {
                stopScanner();
            });
        });
    </script>
</body>
</html>
