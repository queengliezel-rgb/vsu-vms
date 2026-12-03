<?php
require_once 'config.php';

// Fetch all registered visitors ordered from newest to oldest
$visitors = $pdo->query("SELECT * FROM visitors ORDER BY id DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU Visitor Records & QR Codes</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        :root {
            --vsu-green: #0f5132;
            --vsu-gold: #ffc107;
            --bg-color: #f3f6f4;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
        }

        .navbar-vsu {
            background-color: var(--vsu-green);
        }

        .pass-card {
            border-radius: 14px;
            border: 1px solid #e9ecef;
        }

        .qr-holder img,
        .qr-holder canvas {
            display: block;
            margin: 0 auto;
        }

        @media (max-width: 575.98px) {
            .directory-header {
                flex-direction: column;
                align-items: flex-start !important;
                gap: 12px;
            }
            .directory-header .btn {
                width: 100%;
            }
        }

        @media print {
            .no-print { display: none !important; }
            body { background-color: #fff !important; }
            .card { border: 1px solid #ccc !important; page-break-inside: avoid; }
        }
    </style>
</head>
<body>

<!-- Navigation Bar (Scan Pass removed; mobile collapsible menu enabled) -->
<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4 no-print">
    <div class="container">
        <a class="navbar-brand fw-bold fs-6 fs-sm-5" href="index.php">
            <i class="fa-solid fa-university text-warning me-2"></i>Visayas State University - VMS
        </a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#qrDirectoryNavbar" aria-controls="qrDirectoryNavbar" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="qrDirectoryNavbar">
            <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-2 mt-3 mt-lg-0">
                <a href="index.php" class="btn btn-outline-light btn-sm">
                    <i class="fa-solid fa-gauge me-1"></i>Dashboard
                </a>
                <a href="register.php" class="btn btn-light btn-sm">
                    <i class="fa-solid fa-user-plus me-1"></i>Register Visitor
                </a>
            </div>
        </div>
    </div>
</nav>

<div class="container mb-5 px-3 px-sm-4">
    <div class="d-flex justify-content-between align-items-center mb-4 directory-header no-print">
        <h2 class="fw-bold text-dark mb-0 fs-3 fs-md-2">Registered Visitors &amp; QR Codes</h2>
        <button type="button" onclick="window.print()" class="btn btn-secondary">
            <i class="fa-solid fa-print me-1"></i>Print All Passes
        </button>
    </div>

    <div class="row g-3 g-md-4">
        <?php if (count($visitors) > 0): ?>
            <?php foreach ($visitors as $v): ?>
            <div class="col-12 col-md-6 col-lg-4">
                <div class="card pass-card shadow-sm text-center p-3 p-sm-4 h-100 bg-white">
                    <h6 class="fw-bold text-success mb-0">VISAYAS STATE UNIVERSITY</h6>
                    <small class="text-muted">VISITOR PASS</small>
                    
                    <!-- Profile Picture Display with Fallback -->
                    <div class="d-flex justify-content-center my-2">
                        <?php 
                        $pic = $v['profile_pic'] ?? '';
                        $is_base64 = (strpos($pic, 'data:image/') === 0);
                        $is_filename = (!empty($pic) && !$is_base64);
                        ?>

                        <?php if ($is_base64): ?>
                            <!-- Base64 Image (Webcam Capture / Stored Data URI) -->
                            <img src="<?= htmlspecialchars($pic) ?>" alt="Profile" class="rounded-circle border" width="70" height="70" style="object-fit: cover;">
                        <?php elseif ($is_filename): ?>
                            <!-- Legacy Filename Image -->
                            <img src="uploads/<?= htmlspecialchars($pic) ?>" alt="Profile" class="rounded-circle border" width="70" height="70" style="object-fit: cover;" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                            <div class="rounded-circle border bg-light text-success fw-bold align-items-center justify-content-center" style="width: 70px; height: 70px; font-size: 1.5rem; display: none;">
                                <?= strtoupper(substr($v['full_name'], 0, 1)) ?>
                            </div>
                        <?php else: ?>
                            <!-- Default Initial Fallback -->
                            <div class="rounded-circle border bg-light text-success fw-bold d-flex align-items-center justify-content-center" style="width: 70px; height: 70px; font-size: 1.5rem;">
                                <?= strtoupper(substr($v['full_name'], 0, 1)) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Centered QR Code Container -->
                    <div id="qr-<?= (int)$v['id'] ?>" class="qr-holder d-flex justify-content-center my-2"></div>
                    
                    <h5 class="card-title fw-bold text-dark mb-1"><?= htmlspecialchars($v['full_name']) ?></h5>
                    <p class="mb-1 text-muted small"><strong>ID:</strong> <span class="font-monospace"><?= htmlspecialchars($v['visitor_id']) ?></span></p>
                    <p class="mb-1 small"><strong>Contact:</strong> <?= htmlspecialchars($v['contact_no']) ?></p>
                    <p class="mb-1 small"><strong>Office:</strong> <?= htmlspecialchars($v['office_to_visit']) ?></p>
                    <p class="mb-2 small"><strong>Purpose:</strong> <?= htmlspecialchars($v['purpose']) ?></p>
                    
                    <div class="mt-auto pt-2 no-print">
                        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-success">
                            <i class="fa-solid fa-print me-1"></i>Print Pass
                        </button>
                    </div>
                </div>
            </div>

            <script>
                new QRCode(document.getElementById("qr-<?= (int)$v['id'] ?>"), {
                    text: "<?= htmlspecialchars($v['visitor_id'], ENT_QUOTES, 'UTF-8') ?>",
                    width: 110,
                    height: 110
                });
            </script>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="col-12">
                <div class="alert alert-info text-center">No visitor records found. Register a visitor first.</div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
