<?php
ob_start();
session_start();

require_once 'config.php';
require_once 'audit_helper.php';

// 1. Restrict access strictly to logged-in admins
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

if (($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: guard_scan.php");
    exit;
}

// 2. Handle security backup export download
if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    $visitors = $pdo->query("SELECT * FROM visitors ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $logs     = $pdo->query("SELECT * FROM visitor_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    logAuditEvent(
        $pdo,
        'SECURITY_BACKUP_EXPORT',
        'Exported visitors (' . count($visitors) . ') and visitor_logs (' . count($logs) . ') snapshot.'
    );

    $backupPayload = [
        'system'       => 'VSU Visitor Management System',
        'exported_at'  => date('c'),
        'exported_by'  => $_SESSION['username'] ?? 'admin',
        'visitors'     => $visitors,
        'visitor_logs' => $logs,
    ];

    ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="vsu_vms_backup_' . date('Y-m-d_His') . '.json"');
    echo json_encode($backupPayload, JSON_PRETTY_PRINT);
    exit;
}

// 3. Fetch latest audit log entries
$auditStmt = $pdo->query("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 100");
$auditLogs = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Logs &amp; Security Backups - VSU VMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vsu-green: #0f5132;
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
    </style>
</head>
<body>

    <!-- Top Navigation Bar -->
    <nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4">
        <div class="container">
            <a class="navbar-brand fw-bold fs-6 fs-sm-5" href="index.php">
                <i class="fa-solid fa-shield-halved text-warning me-2"></i>VSU VMS - Admin Security
            </a>
            <button
                class="navbar-toggler border-0"
                type="button"
                data-bs-toggle="collapse"
                data-bs-target="#adminSecNav"
                aria-controls="adminSecNav"
                aria-expanded="false"
                aria-label="Toggle navigation"
            >
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="adminSecNav">
                <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-2 mt-3 mt-lg-0">
                    <a href="index.php" class="btn btn-outline-light btn-sm">
                        <i class="fa-solid fa-gauge me-1"></i>Dashboard
                    </a>
                    <a href="visitor_records.php" class="btn btn-outline-light btn-sm">
                        <i class="fa-solid fa-qrcode me-1"></i>QR Directory
                    </a>
                    <a
                        href="logout.php"
                        class="btn btn-danger btn-sm"
                        onclick="return confirm('Are you sure you want to log out?');"
                    >
                        <i class="fa-solid fa-right-from-bracket me-1"></i>Logout
                    </a>
                </div>
            </div>
        </div>
    </nav>

    <div class="container mb-5 px-3 px-sm-4">
        <!-- Security Backup Card -->
        <div class="card shadow-sm border-0 rounded-4 mb-4">
            <div class="card-body p-3 p-sm-4 d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                <div>
                    <h5 class="fw-bold text-success mb-1">
                        <i class="fa-solid fa-database me-2"></i>Security Data Backup
                    </h5>
                    <p class="text-muted small mb-0">
                        Download a JSON backup of visitor records and gate logs. Because Render instances use ephemeral local storage, save backups to your computer or cloud storage and schedule regular database backups.
                    </p>
                </div>
                <a href="admin_security.php?action=download_backup" class="btn btn-success btn-sm px-3 py-2 text-nowrap">
                    <i class="fa-solid fa-download me-1"></i>Download Backup (.JSON)
                </a>
            </div>
        </div>

        <!-- Audit Logs Table Card -->
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold text-success fs-6 fs-sm-5">
                    <i class="fa-solid fa-clock-rotate-left me-2"></i>System Audit Logs
                </h5>
                <span class="badge bg-secondary">Last 100 Events</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle mb-0 small">
                        <thead class="table-dark">
                            <tr>
                                <th>#</th>
                                <th class="text-nowrap">Timestamp</th>
                                <th class="text-nowrap">User</th>
                                <th>Role</th>
                                <th class="text-nowrap">Action</th>
                                <th>Details</th>
                                <th class="text-nowrap">IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($auditLogs) > 0): ?>
                                <?php $i = 1; ?>
                                <?php foreach ($auditLogs as $entry): ?>
                                    <tr>
                                        <td class="fw-bold"><?= $i++ ?></td>
                                        <td class="text-nowrap"><?= htmlspecialchars($entry['created_at'] ?? '') ?></td>
                                        <td class="fw-semibold text-nowrap"><?= htmlspecialchars($entry['username'] ?? '') ?></td>
                                        <td><span class="badge bg-success"><?= htmlspecialchars($entry['role'] ?? '') ?></span></td>
                                        <td class="font-monospace text-nowrap"><?= htmlspecialchars($entry['action'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($entry['details'] ?? '') ?></td>
                                        <td class="font-monospace text-nowrap"><?= htmlspecialchars($entry['ip_address'] ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="text-center p-4 text-muted">No audit log entries recorded yet.</td>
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
