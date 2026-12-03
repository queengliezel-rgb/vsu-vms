<?php
session_start();
require_once 'config.php';

// 1. Ensure the user is logged in as a guard or admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'guard' && $_SESSION['role'] !== 'admin')) {
    header("Location: login.php");
    exit;
}

// Handle quick check-out action from the guard report page
if (isset($_GET['checkout_id'])) {
    $log_id = intval($_GET['checkout_id']);
    $stmt = $pdo->prepare("UPDATE visitor_logs SET check_out = NOW(), status = 'Checked Out' WHERE id = ? AND status = 'Inside'");
    $stmt->execute([$log_id]);
    header("Location: guard_reports.php");
    exit;
}

// Fetch all visitor gate logs joined with visitor details
$query = "SELECT l.id AS log_id, v.visitor_id, v.full_name, v.office_to_visit, v.purpose, l.check_in, l.check_out, l.status 
          FROM visitor_logs l 
          JOIN visitors v ON l.visitor_id = v.visitor_id 
          ORDER BY l.id DESC";
$stmt = $pdo->query($query);
$logs = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Guard Gate Logs Report - VSU VMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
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

        @media (max-width: 575.98px) {
            .report-header {
                flex-direction: column;
                align-items: flex-start !important;
                gap: 10px;
            }
        }
    </style>
</head>
<body>

<!-- Navigation Bar -->
<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4">
    <div class="container">
        <a class="navbar-brand fw-bold fs-6 fs-sm-5" href="guard_scan.php">
            <i class="fa-solid fa-shield-halved text-warning me-2"></i>VSU Gate Security Portal
        </a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#guardReportsNavbar" aria-controls="guardReportsNavbar" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="guardReportsNavbar">
            <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-2 mt-3 mt-lg-0">
                <span class="text-white small text-center text-lg-start me-lg-2">
                    <i class="fa-solid fa-user-shield me-1"></i> Guard: <?= htmlspecialchars($_SESSION['username'] ?? '') ?>
                </span>
                <a href="guard_scan.php" class="btn btn-outline-light btn-sm">
                    <i class="fa-solid fa-qrcode me-1"></i> Scanner
                </a>
                <a href="logout.php" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to log out?');">
                    <i class="fa-solid fa-right-from-bracket me-1"></i> Logout
                </a>
            </div>
        </div>
    </div>
</nav>

<!-- Main Gate Logs Container -->
<div class="container mb-5 px-3 px-sm-4">
    <div class="card shadow-sm border-0 rounded-4">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center report-header">
            <h5 class="mb-0 fw-bold text-success fs-6 fs-sm-5">
                <i class="fa-solid fa-clipboard-user me-2"></i>Gate Access &amp; Visitor Logs Report
            </h5>
            <span class="badge bg-success px-3 py-2">Live Gate Record</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-striped table-hover align-middle mb-0">
                    <thead class="table-dark small">
                        <tr>
                            <th>#</th>
                            <th class="text-nowrap">Visitor ID</th>
                            <th class="text-nowrap">Visitor Name</th>
                            <th class="text-nowrap">Office Visited</th>
                            <th>Purpose</th>
                            <th class="text-nowrap">Check-In Time</th>
                            <th class="text-nowrap">Check-Out Time</th>
                            <th>Status</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                        <?php if (count($logs) > 0): ?>
                            <?php $no = 1; foreach ($logs as $log): ?>
                            <tr>
                                <td class="fw-bold"><?= $no++ ?></td>
                                <td class="font-monospace text-nowrap"><?= htmlspecialchars($log['visitor_id']) ?></td>
                                <td class="fw-semibold text-nowrap"><?= htmlspecialchars($log['full_name']) ?></td>
                                <td><?= htmlspecialchars($log['office_to_visit']) ?></td>
                                <td><?= htmlspecialchars($log['purpose']) ?></td>
                                <td class="text-nowrap"><?= htmlspecialchars($log['check_in']) ?></td>
                                <td class="text-nowrap"><?= $log['check_out'] ? htmlspecialchars($log['check_out']) : '<span class="text-muted fst-italic">Still Inside</span>' ?></td>
                                <td class="text-nowrap">
                                    <?php if ($log['status'] === 'Inside'): ?>
                                        <span class="badge bg-success">Inside</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Checked Out</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center text-nowrap">
                                    <?php if ($log['status'] === 'Inside'): ?>
                                        <a href="guard_reports.php?checkout_id=<?= $log['log_id'] ?>" 
                                           class="btn btn-danger btn-sm" 
                                           onclick="return confirm('Check out <?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>?');">
                                           Check Out
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">Done</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="text-center p-4 text-muted">No gate access logs found yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
