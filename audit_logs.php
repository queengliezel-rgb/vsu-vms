<?php
ob_start();
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: login.php");
    exit();
}

function tableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

// Handle Security Backup Download (no .JSON extension or labels)
if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    $visitors = tableExists($pdo, 'visitors')
        ? $pdo->query("SELECT id, visitor_id, full_name, contact_no, purpose, office_to_visit, address, sex, email, created_at FROM visitors ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC)
        : [];

    $logs = tableExists($pdo, 'visitor_logs')
        ? $pdo->query("SELECT * FROM visitor_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC)
        : [];

    $backupData = [
        'exported_at'    => date('Y-m-d H:i:s'),
        'exported_by'    => $_SESSION['username'] ?? 'admin',
        'total_visitors' => count($visitors),
        'total_logs'     => count($logs),
        'visitors'       => $visitors,
        'visitor_logs'   => $logs,
    ];

    if (function_exists('logAuditAction')) {
        logAuditAction(
            $pdo,
            (int)$_SESSION['user_id'],
            $_SESSION['username'] ?? 'admin',
            $_SESSION['role'] ?? 'admin',
            'SECURITY_BACKUP_EXPORT',
            "Downloaded security backup containing " . count($visitors) . " visitor(s) and " . count($logs) . " gate log(s)."
        );
    } elseif (function_exists('logAuditEvent')) {
        logAuditEvent(
            $pdo,
            'SECURITY_BACKUP_EXPORT',
            "Downloaded security backup containing " . count($visitors) . " visitor(s) and " . count($logs) . " gate log(s)."
        );
    }

    $payload = json_encode($backupData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $filename = 'vsu_vms_security_backup_' . date('Ymd_His') . '.bak';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen((string)$payload));
    header('Pragma: no-cache');
    header('Expires: 0');

    echo $payload;
    exit();
}

$view = ($_GET['view'] ?? 'audit') === 'backups' ? 'backups' : 'audit';

$audit_logs = tableExists($pdo, 'audit_logs')
    ? $pdo->query("SELECT * FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$visitor_count = tableExists($pdo, 'visitors')
    ? (int)$pdo->query("SELECT COUNT(*) FROM visitors")->fetchColumn()
    : 0;

$log_count = tableExists($pdo, 'visitor_logs')
    ? (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs")->fetchColumn()
    : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU VisitTrack - <?= $view === 'backups' ? 'Security Backups' : 'Audit Logs' ?></title>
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
    <!-- Separate Navigation Between Audit Logs and Security Backups -->
    <ul class="nav nav-pills mb-3 gap-2">
        <li class="nav-item">
            <a href="audit_logs.php?view=audit" class="nav-link <?= $view === 'audit' ? 'active bg-success' : 'bg-white text-dark border' ?>">
                <i class="fa-solid fa-clipboard-list me-1"></i> Audit Logs
            </a>
        </li>
        <li class="nav-item">
            <a href="audit_logs.php?view=backups" class="nav-link <?= $view === 'backups' ? 'active bg-success' : 'bg-white text-dark border' ?>">
                <i class="fa-solid fa-database me-1"></i> Security Backups
            </a>
        </li>
    </ul>

    <?php if ($view === 'audit'): ?>
        <!-- AUDIT LOGS SECTION -->
        <div class="card-audit p-4">
            <div class="mb-4">
                <h4 class="fw-bold text-success mb-1">
                    <i class="fa-solid fa-shield-halved me-2"></i>Audit Logs
                </h4>
                <p class="text-muted small mb-0">
                    Track administrative and gate security actions across the system.
                </p>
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
    <?php else: ?>
        <!-- SECURITY BACKUPS SECTION -->
        <div class="card-audit p-4">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
                <div>
                    <h4 class="fw-bold text-success mb-1">
                        <i class="fa-solid fa-database me-2"></i>Security Backups
                    </h4>
                    <p class="text-muted small mb-0">
                        Export a point-in-time backup package of registered visitors and gate logs.
                    </p>
                </div>
                <a href="audit_logs.php?view=backups&action=download_backup" class="btn btn-success fw-semibold px-3 py-2">
                    <i class="fa-solid fa-download me-2"></i>Download Backup
                </a>
            </div>

            <div class="row g-3 small">
                <div class="col-md-6">
                    <div class="p-3 rounded-3 bg-light border">
                        <div class="text-muted">Registered Visitors</div>
                        <div class="fs-5 fw-bold text-dark"><?= $visitor_count ?></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="p-3 rounded-3 bg-light border">
                        <div class="text-muted">Gate Logs</div>
                        <div class="fs-5 fw-bold text-dark"><?= $log_count ?></div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

</body>
</html>
