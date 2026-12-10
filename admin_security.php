<?php
ob_start();
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

// Restrict access strictly to logged-in admins
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

if (($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: guard_scan.php");
    exit;
}

// Store backups in a dedicated directory (safe for local/ephemeral hosts)
$backupDir = __DIR__ . '/backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0755, true);
}

$flashSuccess = $_SESSION['flash_success'] ?? '';
$flashError   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

function formatBytesSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}

function buildBackupSnapshot(PDO $pdo): array
{
    $visitors = $pdo->query("SELECT * FROM visitors ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $logs     = $pdo->query("SELECT * FROM visitor_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'system'       => 'VSU Visitor Management System',
        'exported_at'  => date('c'),
        'exported_by'  => $_SESSION['username'] ?? 'admin',
        'visitors'     => $visitors,
        'visitor_logs' => $logs,
    ];
}

// Handle "Back up now" (creates saved snapshot & triggers download)
if (isset($_GET['action']) && $_GET['action'] === 'backup_now') {
    try {
        $snapshot = buildBackupSnapshot($pdo);
        $jsonStr  = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $fileName = 'vsu_vms_backup_' . date('Ymd_His') . '.json';
        $fullPath = $backupDir . '/' . $fileName;

        if (is_dir($backupDir) && is_writable($backupDir)) {
            file_put_contents($fullPath, $jsonStr);
        }

        logAuditEvent(
            $pdo,
            'SECURITY_BACKUP_EXPORT',
            'Created and exported backup ' . $fileName . ' (' . count($snapshot['visitors']) . ' visitors, ' . count($snapshot['visitor_logs']) . ' gate logs).'
        );

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen((string)$jsonStr));
        echo $jsonStr;
        exit;
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = 'Could not generate backup right now.';
        header("Location: admin_security.php");
        exit;
    }
}

// Handle Download of a saved backup file
if (isset($_GET['action'], $_GET['file']) && $_GET['action'] === 'download_file') {
    $safeName = basename((string)$_GET['file']);
    $target   = $backupDir . '/' . $safeName;

    if ($safeName !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $safeName) && is_file($target)) {
        logAuditEvent($pdo, 'SECURITY_BACKUP_DOWNLOAD', 'Downloaded saved backup file: ' . $safeName);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . filesize($target));
        readfile($target);
        exit;
    }

    $_SESSION['flash_error'] = 'Backup file not found.';
    header("Location: admin_security.php");
    exit;
}

// Handle Delete of a saved backup file
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_backup') {
    $safeName = basename((string)($_POST['file'] ?? ''));
    $target   = $backupDir . '/' . $safeName;

    if ($safeName !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $safeName) && is_file($target) && @unlink($target)) {
        logAuditEvent($pdo, 'SECURITY_BACKUP_DELETE', 'Deleted backup file: ' . $safeName);
        $_SESSION['flash_success'] = 'Deleted ' . $safeName . '.';
    } else {
        $_SESSION['flash_error'] = 'Unable to delete backup file.';
    }

    header("Location: admin_security.php");
    exit;
}

// Handle Upload backup file from computer (up to 8 MB)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_backup') {
    $maxBytes = 8 * 1024 * 1024;
    if (!isset($_FILES['backup_file']) || ($_FILES['backup_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $_SESSION['flash_error'] = 'Please select a backup file to upload.';
    } elseif ((int)$_FILES['backup_file']['size'] > $maxBytes) {
        $_SESSION['flash_error'] = 'Backup file exceeds the 8 MB limit.';
    } else {
        $origName = basename((string)$_FILES['backup_file']['name']);
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['json', 'sql', 'bak'], true)) {
            $_SESSION['flash_error'] = 'Only .json, .sql, or .bak backup files are allowed.';
        } elseif (is_dir($backupDir) && is_writable($backupDir)) {
            $storedName = 'uploaded_' . date('Ymd_His') . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
            if (move_uploaded_file($_FILES['backup_file']['tmp_name'], $backupDir . '/' . $storedName)) {
                logAuditEvent($pdo, 'SECURITY_BACKUP_UPLOAD', 'Uploaded backup archive: ' . $storedName);
                $_SESSION['flash_success'] = 'Uploaded ' . $storedName . ' to saved backups.';
            } else {
                $_SESSION['flash_error'] = 'Failed to save uploaded backup file.';
            }
        } else {
            $_SESSION['flash_error'] = 'Backup folder is not writable on this server.';
        }
    }

    header("Location: admin_security.php");
    exit;
}

// Collect saved backup files
$savedBackups   = [];
$lastBackupTime = null;

if (is_dir($backupDir)) {
    foreach (scandir($backupDir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $backupDir . '/' . $item;
        if (is_file($path)) {
            $mtime = filemtime($path) ?: time();
            if ($lastBackupTime === null || $mtime > $lastBackupTime) {
                $lastBackupTime = $mtime;
            }
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            $savedBackups[] = [
                'name'        => $item,
                'description' => $ext === 'sql' ? 'Database snapshot' : 'Visitors & gate logs snapshot',
                'created_ts'  => $mtime,
                'created_str' => date('M j, g:i A', $mtime),
                'size_str'    => formatBytesSize((int)filesize($path)),
            ];
        }
    }
    usort($savedBackups, static fn($a, $b) => $b['created_ts'] <=> $a['created_ts']);
}

$perPage = (int)($_GET['per_page'] ?? 10);
if (!in_array($perPage, [5, 10, 20, 50], true)) {
    $perPage = 10;
}
$totalBackups = count($savedBackups);
$page         = max(1, (int)($_GET['page'] ?? 1));
$totalPages   = max(1, (int)ceil($totalBackups / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset       = ($page - 1) * $perPage;
$pagedBackups = array_slice($savedBackups, $offset, $perPage);

// Fetch latest audit log entries (IP address omitted)
$auditStmt = $pdo->query("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 100");
$auditLogs = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup &amp; Recovery - VSU VMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vsu-green: #0f5132;
            --vsu-accent: #198754;
            --bg-color: #f3f6f4;
        }
        body {
            background-color: var(--bg-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            color: #1f2937;
            margin: 0;
        }
        .navbar-vsu {
            background-color: var(--vsu-green);
        }
        .hero-banner {
            background: linear-gradient(120deg, #0b3d26 0%, #145c3a 55%, #1d734a 100%);
            border-radius: 14px;
            color: #fff;
            padding: 24px 28px;
        }
        .metric-box {
            background: #ffffff;
            border: 1px solid #e3e8e5;
            border-top: 3px solid var(--vsu-accent);
            border-radius: 12px;
            padding: 18px 22px;
        }
        .surface-card {
            background: #ffffff;
            border: 1px solid #e3e8e5;
            border-radius: 12px;
        }
        .backup-table thead th {
            background-color: #f5f8f6;
            color: #4b5563;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            border-bottom: 1px solid #e5e9e7;
            padding: 11px 16px;
        }
        .backup-table tbody td {
            padding: 13px 16px;
            border-bottom: 1px solid #eef2f0;
            vertical-align: middle;
        }
        .btn-action-soft {
            border: 1px solid #d1d5db;
            background: #fff;
            color: #1f2937;
            font-size: 0.8rem;
            font-weight: 500;
            padding: 5px 11px;
            border-radius: 7px;
        }
        .btn-action-soft:hover {
            background: #f8faf9;
            color: #0f5132;
        }
        .btn-delete-soft {
            border: 1px solid #f3c6cb;
            background: #fff;
            color: #c92a2a;
            font-size: 0.8rem;
            font-weight: 500;
            padding: 5px 11px;
            border-radius: 7px;
        }
        .btn-delete-soft:hover {
            background: #fff5f5;
            color: #a61e1e;
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold fs-6" href="index.php">
            <i class="fa-solid fa-shield-halved text-warning me-2"></i>VSU VMS - Backup &amp; Recovery
        </a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#adminSecNav" aria-controls="adminSecNav" aria-expanded="false" aria-label="Toggle navigation">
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
                <a href="logout.php" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to log out?');">
                    <i class="fa-solid fa-right-from-bracket me-1"></i>Logout
                </a>
            </div>
        </div>
    </div>
</nav>

<div class="container mb-5 px-3 px-sm-4">
    <?php if ($flashSuccess !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show small border-0 shadow-sm rounded-3" role="alert">
            <i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($flashSuccess) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($flashError !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show small border-0 shadow-sm rounded-3" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($flashError) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Top Banner -->
    <div class="hero-banner mb-3 d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
        <div>
            <h4 class="fw-bold mb-1">Backup &amp; recovery</h4>
            <p class="mb-0 small text-white-50">
                Keep a safe snapshot of VSU visitor records and gate logs, and store copies safely outside ephemeral hosting.
            </p>
        </div>
        <a href="admin_security.php?action=backup_now" class="btn btn-success fw-semibold px-3 py-2 text-nowrap border border-light border-opacity-25">
            <i class="fa-solid fa-database me-2"></i>Back up now
        </a>
    </div>

    <!-- Two Stat Cards -->
    <div class="row g-3 mb-4">
        <div class="col-12 col-md-6">
            <div class="metric-box">
                <div class="text-muted small mb-1">Last backup</div>
                <div class="fs-3 fw-bold text-dark">
                    <?= $lastBackupTime ? htmlspecialchars(date('M j, g:i A', $lastBackupTime)) : 'No backup yet' ?>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6">
            <div class="metric-box">
                <div class="text-muted small mb-1">Files stored</div>
                <div class="fs-3 fw-bold text-dark"><?= $totalBackups ?></div>
            </div>
        </div>
    </div>

    <!-- Saved Backups List -->
    <div class="surface-card mb-4 overflow-hidden">
        <div class="px-4 py-3 border-bottom bg-white">
            <h6 class="fw-bold mb-0 text-dark">Saved backups</h6>
        </div>
        <div class="table-responsive">
            <table class="table backup-table mb-0">
                <thead>
                    <tr>
                        <th>File</th>
                        <th>Created</th>
                        <th>Size</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody class="small">
                    <?php if (count($pagedBackups) > 0): ?>
                        <?php foreach ($pagedBackups as $b): ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($b['name']) ?></div>
                                    <div class="text-muted" style="font-size: 0.76rem;"><?= htmlspecialchars($b['description']) ?></div>
                                </td>
                                <td class="text-nowrap text-muted"><?= htmlspecialchars($b['created_str']) ?></td>
                                <td class="text-nowrap text-muted"><?= htmlspecialchars($b['size_str']) ?></td>
                                <td class="text-end text-nowrap">
                                    <a href="admin_security.php?action=download_file&amp;file=<?= urlencode($b['name']) ?>" class="btn btn-action-soft text-decoration-none me-1">
                                        <i class="fa-solid fa-download me-1"></i>Download
                                    </a>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Delete backup file <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');">
                                        <input type="hidden" name="action" value="delete_backup">
                                        <input type="hidden" name="file" value="<?= htmlspecialchars($b['name'], ENT_QUOTES) ?>">
                                        <button type="submit" class="btn-delete-soft">
                                            <i class="fa-regular fa-trash-can me-1"></i>Delete
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">
                                No saved backup files yet. Click <strong>Back up now</strong> above to create one.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="px-4 py-3 bg-white border-top d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2 small text-muted">
            <?php
            $startB = $totalBackups > 0 ? $offset + 1 : 0;
            $endB   = min($totalBackups, $offset + count($pagedBackups));
            ?>
            <div>Showing <strong><?= $startB ?>–<?= $endB ?></strong> of <strong><?= $totalBackups ?></strong> backups</div>
            <form method="GET" class="d-flex align-items-center gap-2">
                <span>Rows per page</span>
                <select name="per_page" class="form-select form-select-sm" style="width: 72px;" onchange="this.form.submit()">
                    <?php foreach ([5, 10, 20, 50] as $opt): ?>
                        <option value="<?= $opt ?>" <?= $perPage === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <!-- Upload Backup From Computer Card -->
    <div class="surface-card p-4 mb-4">
        <h6 class="fw-bold text-dark mb-3">Upload a backup from your computer</h6>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="upload_backup">
            <label for="backupFileInput" class="form-label small fw-semibold text-secondary">Backup file (.json, .sql, .bak)</label>
            <div class="mb-2">
                <input type="file" id="backupFileInput" name="backup_file" accept=".json,.sql,.bak" class="form-control form-control-sm" style="max-width: 460px;" required>
            </div>
            <div class="form-text small text-muted mb-3">Up to 8 MB. Uploaded files are added to the saved backups list above.</div>
            <button type="submit" class="btn btn-action-soft">
                <i class="fa-solid fa-upload me-1"></i>Upload backup
            </button>
        </form>
    </div>

    <!-- System Audit Logs (IP Address removed) -->
    <div class="surface-card overflow-hidden">
        <div class="px-4 py-3 border-bottom bg-white d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-bold text-success">
                <i class="fa-solid fa-clock-rotate-left me-2"></i>System Audit Logs
            </h6>
            <span class="badge bg-secondary">Last 100 Events</span>
        </div>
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
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($auditLogs) > 0): ?>
                        <?php $i = 1; foreach ($auditLogs as $entry): ?>
                            <tr>
                                <td class="fw-bold"><?= $i++ ?></td>
                                <td class="text-nowrap"><?= htmlspecialchars($entry['created_at']) ?></td>
                                <td class="fw-semibold text-nowrap"><?= htmlspecialchars($entry['username']) ?></td>
                                <td><span class="badge bg-success"><?= htmlspecialchars($entry['role']) ?></span></td>
                                <td class="font-monospace text-nowrap"><?= htmlspecialchars($entry['action']) ?></td>
                                <td><?= htmlspecialchars($entry['details'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="text-center p-4 text-muted">No audit log entries recorded yet.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
