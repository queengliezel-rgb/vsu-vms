<?php
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: login.php");
    exit();
}

// Handle JSON Security Backup Download
if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    $visitors = $pdo->query("SELECT id, visitor_id, full_name, contact_no, purpose, office_to_visit, address, sex, email, created_at FROM visitors ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $logs = $pdo->query("SELECT * FROM visit_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $backupData = [
        'exported_at'  => date('Y-m-d H:i:s'),
        'exported_by'  => $_SESSION['username'] ?? 'admin',
        'total_visitors' => count($visitors),
        'total_logs'     => count($logs),
        'visitors'     => $visitors,
        'visit_logs'   => $logs,
    ];

    if (function_exists('logAuditAction')) {
        logAuditAction(
            $pdo,
            (int)$_SESSION['user_id'],
            $_SESSION['username'] ?? 'admin',
            $_SESSION['role'] ?? 'admin',
            'SECURITY_BACKUP_EXPORT',
            "Downloaded JSON backup containing " . count($visitors) . " visitor(s) and " . count($logs) . " gate log(s)."
        );
    }

    $filename = 'vsu_vms_backup_' . date('Ymd_His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo json_encode($backupData, JSON_PRETTY_PRINT);
    exit();
}

// Kunin ang lahat ng audit logs (pinakabago sa itaas)
$stmt = $pdo->query("SELECT * FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT 100");
$audit_logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU VisitTrack - Audit Logs & Security Backups</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body {
            background-color: #f3f6f4;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .vsu-navbar {
            background-color: #0f5132;
        }
        .card-audit {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.05);
            border: 1px solid #e9ecef;
        }
        .badge-role-admin {
            background-color: #198754;
            color: #fff;
        }
        .badge-role-guard {
            background-color: #0d6efd;
            color: #fff;
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark vsu-navbar px-4 py-3 mb-4 shadow-sm">
    <div class="container-fluid">
        <a class="navbar-brand fw-bold" href="index.php">
            VSU <span class="text-warning">VISITOR TRACK</span>
        </a>
        <div class="d-flex align-items-center gap-2">
            <a href="index.php" class="btn btn-outline-light btn-sm">
                <i class="fa-solid fa-arrow-left me-1"></i> Back to Dashboard
            </a>
            <a href="logout.php" class="btn btn-warning btn-sm fw-bold text-dark">
                <i class="fa-solid fa-right-from-bracket me-1"></i> Logout
            </a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <div class="card-audit p-4">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold text-success mb-1">
                    <i class="fa-solid fa-shield-halved me-2"></i>Audit Logs &amp; Security Backups
                </h4>
                <p class="text-muted small mb-0">
                    Track administrative actions and export JSON snapshots of visitor &amp; gate log data.
                </p>
            </div>
            <a href="audit_logs.php?action=download_backup" class="btn btn-success fw-semibold px-3 py-2">
                <i class="fa-solid fa-download me-2"></i>Download Backup (.JSON)
            </a>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>Timestamp</th>
                        <th>User</th>
                        <th>Role</th>
                        <th>Action</th>
                        <th>Details</th>
                        <th>IP Address</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($audit_logs)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">No audit logs recorded yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($audit_logs as $index => $log): ?>
                            <?php $role = strtolower($log['role'] ?? 'admin'); ?>
                            <tr>
                                <td class="fw-bold"><?= $index + 1 ?></td>
                                <td class="text-nowrap small"><?= htmlspecialchars($log['created_at'] ?? '') ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($log['username'] ?? '') ?></td>
                                <td>
                                    <span class="badge rounded-pill <?= $role === 'guard' ? 'badge-role-guard' : 'badge-role-admin' ?>">
                                        <?= htmlspecialchars($role) ?>
                                    </span>
                                </td>
                                <td class="font-monospace small fw-semibold"><?= htmlspecialchars($log['action'] ?? '') ?></td>
                                <td class="small"><?= htmlspecialchars($log['details'] ?? '') ?></td>
                                <td class="font-monospace small text-muted"><?= htmlspecialchars($log['ip_address'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

</body>
</html>
