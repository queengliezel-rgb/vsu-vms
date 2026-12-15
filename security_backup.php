<?php
ob_start();
session_start();

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/audit_helper.php';

if (isset($pdo) && $pdo instanceof PDO) {
    $pdo->exec("SET time_zone = '+08:00'");
}

if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'admin')) {
    header('Location: login.php');
    exit();
}

$username = trim((string)($_SESSION['username'] ?? 'admin'));
$role     = 'admin';

function recordSecurityAudit(PDO $pdo, string $action, string $details): void
{
    if (function_exists('logAuditAction')) {
        logAuditAction(
            $pdo,
            (int)$_SESSION['user_id'],
            (string)($_SESSION['username'] ?? 'admin'),
            (string)($_SESSION['role'] ?? 'admin'),
            $action,
            $details
        );
    } elseif (function_exists('logAuditEvent')) {
        logAuditEvent($pdo, $action, $details);
    }
}

function getSnapshotPath(): string
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $path = $dir . '/snapshot.json';
    if (!is_file($path)) {
        $initial = [
            'visitors'     => [],
            'visitor_logs' => [],
            'audit_logs'   => [],
        ];
        @file_put_contents($path, json_encode($initial, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    return $path;
}

function getBackupFolder(): string
{
    $dir = __DIR__ . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function normalizeRecordsAndHistory(array $rawData): array
{
    $visitors = is_array($rawData['visitors'] ?? null) ? array_values(array_filter($rawData['visitors'], 'is_array')) : [];
    $logs     = is_array($rawData['visitor_logs'] ?? null) ? array_values(array_filter($rawData['visitor_logs'], 'is_array')) : [];
    $audits   = is_array($rawData['audit_logs'] ?? null) ? array_values(array_filter($rawData['audit_logs'], 'is_array')) : [];

    return [
        'visitors'     => $visitors,
        'visitor_logs' => $logs,
        'audit_logs'   => $audits,
    ];
}

function readSnapshotFile(): array
{
    $raw  = @file_get_contents(getSnapshotPath());
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return [
            'visitors'     => [],
            'visitor_logs' => [],
            'audit_logs'   => [],
        ];
    }
    return normalizeRecordsAndHistory($data);
}

function writeSnapshotFile(array $data): bool
{
    $clean = normalizeRecordsAndHistory($data);
    $json  = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    return @file_put_contents(getSnapshotPath(), $json, LOCK_EX) !== false;
}

function appendFileAudit(string $username, string $role, string $action, string $details): void
{
    $snap = readSnapshotFile();
    array_unshift($snap['audit_logs'], [
        'created_at' => date('Y-m-d H:i:s'),
        'username'   => $username,
        'role'       => $role,
        'action'     => $action,
        'details'    => $details,
    ]);
    writeSnapshotFile($snap);
}

function buildRecordsAndHistoryExportJson(): string
{
    $snap    = readSnapshotFile();
    $payload = [
        'visitors'     => $snap['visitors'],
        'visitor_logs' => $snap['visitor_logs'],
        'audit_logs'   => $snap['audit_logs'],
    ];
    return (string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}

function createFileBackup(PDO $pdo, string $username, string $role): array
{
    $backupDir = getBackupFolder();
    if (!is_dir($backupDir) || !is_writable($backupDir)) {
        return ['ok' => false, 'message' => 'Backup folder is not writable. Use Download Backup to keep an offline copy.'];
    }

    $snap     = readSnapshotFile();
    $payload  = buildRecordsAndHistoryExportJson();
    $filename = 'vsu_vms_backup_' . date('Ymd_His') . '.bak';
    $filepath = $backupDir . '/' . $filename;

    if (@file_put_contents($filepath, $payload, LOCK_EX) === false) {
        return ['ok' => false, 'message' => 'Failed to save backup file on server. Use Download Backup instead.'];
    }

    $vCount = count($snap['visitors']);
    $lCount = count($snap['visitor_logs']);
    appendFileAudit($username, $role, 'SECURITY_BACKUP_CREATED', "Created records & history backup {$filename}.");
    recordSecurityAudit($pdo, 'SECURITY_BACKUP_CREATED', "Created backup {$filename} ({$vCount} visitor(s), {$lCount} gate log(s)).");

    return ['ok' => true, 'message' => "Backup saved: {$filename}"];
}

function restoreDeletedFromBackupFile(PDO $pdo, string $rawFilename, string $username, string $role): array
{
    if ($role !== 'admin') {
        return ['ok' => false, 'message' => 'Access denied: Admin privileges required.'];
    }

    $safeName = basename($rawFilename);
    if ($safeName === '' || $safeName !== $rawFilename) {
        return ['ok' => false, 'message' => 'Invalid backup filename.'];
    }

    $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['bak', 'json'], true)) {
        return ['ok' => false, 'message' => 'Only .bak and .json files can be restored.'];
    }

    $backupDir  = realpath(getBackupFolder());
    $targetPath = $backupDir ? ($backupDir . DIRECTORY_SEPARATOR . $safeName) : '';
    if ($backupDir === false || $targetPath === '' || !is_file($targetPath)) {
        return ['ok' => false, 'message' => 'Backup file not found.'];
    }

    $realTarget = realpath($targetPath);
    if ($realTarget === false || strpos($realTarget, $backupDir . DIRECTORY_SEPARATOR) !== 0) {
        return ['ok' => false, 'message' => 'Invalid backup file path.'];
    }

    $rawContent = @file_get_contents($realTarget);
    $backupData = $rawContent ? json_decode($rawContent, true) : null;
    if (!is_array($backupData)) {
        return ['ok' => false, 'message' => 'Backup file is invalid or corrupted.'];
    }

    $backup  = normalizeRecordsAndHistory($backupData);
    $current = readSnapshotFile();

    $visitorsById = [];
    foreach ($current['visitors'] as $v) {
        $vid = trim((string)($v['visitor_id'] ?? ''));
        if ($vid !== '') {
            $visitorsById[$vid] = $v;
        }
    }
    $restoredVisitors = 0;
    foreach ($backup['visitors'] as $bv) {
        $vid = trim((string)($bv['visitor_id'] ?? ''));
        if ($vid !== '' && !isset($visitorsById[$vid])) {
            $visitorsById[$vid] = $bv;
            $restoredVisitors++;
        }
    }
    $current['visitors'] = array_values($visitorsById);

    $seenLogs = [];
    foreach ($current['visitor_logs'] as $log) {
        $key = (isset($log['id']) && $log['id'] !== '')
            ? 'id:' . (string)$log['id']
            : 'hash:' . md5(json_encode($log));
        $seenLogs[$key] = true;
    }
    $restoredLogs = 0;
    foreach ($backup['visitor_logs'] as $blog) {
        $key = (isset($blog['id']) && $blog['id'] !== '')
            ? 'id:' . (string)$blog['id']
            : 'hash:' . md5(json_encode($blog));
        if (!isset($seenLogs[$key])) {
            $current['visitor_logs'][] = $blog;
            $seenLogs[$key] = true;
            $restoredLogs++;
        }
    }

    $seenAudits = [];
    foreach ($current['audit_logs'] as $audit) {
        $aKey = ((string)($audit['created_at'] ?? '')) . '|' .
                ((string)($audit['action'] ?? '')) . '|' .
                ((string)($audit['details'] ?? ''));
        $seenAudits[$aKey] = true;
    }
    $restoredAudits = 0;
    foreach ($backup['audit_logs'] as $baudit) {
        $aKey = ((string)($baudit['created_at'] ?? '')) . '|' .
                ((string)($baudit['action'] ?? '')) . '|' .
                ((string)($baudit['details'] ?? ''));
        if (!isset($seenAudits[$aKey])) {
            $current['audit_logs'][] = $baudit;
            $seenAudits[$aKey] = true;
            $restoredAudits++;
        }
    }

    if (!writeSnapshotFile($current)) {
        return ['ok' => false, 'message' => 'Failed to write restored records to snapshot file.'];
    }

    $detailMsg = "Restored from {$safeName}: +{$restoredVisitors} visitor(s), +{$restoredLogs} gate log(s), +{$restoredAudits} audit log(s).";
    appendFileAudit($username, 'admin', 'SECURITY_BACKUP_RESTORED', $detailMsg);
    recordSecurityAudit($pdo, 'SECURITY_BACKUP_RESTORED', $detailMsg);

    return [
        'ok'      => true,
        'message' => "Restored from {$safeName}: {$restoredVisitors} visitor(s), {$restoredLogs} gate log(s), and {$restoredAudits} audit log(s).",
    ];
}

function formatBackupSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}

$backupDir = getBackupFolder();
$flash_msg = $_SESSION['backup_flash'] ?? '';
$flash_err = $_SESSION['backup_err'] ?? '';
unset($_SESSION['backup_flash'], $_SESSION['backup_err']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['backup_action'] ?? ''));

    if ($action === 'create_backup') {
        $res = createFileBackup($pdo, $username, $role);
        $_SESSION[$res['ok'] ? 'backup_flash' : 'backup_err'] = $res['message'];
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: security_backup.php');
        exit();
    }

    if ($action === 'restore_backup') {
        $res = restoreDeletedFromBackupFile($pdo, (string)($_POST['filename'] ?? ''), $username, $role);
        $_SESSION[$res['ok'] ? 'backup_flash' : 'backup_err'] = $res['message'];
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: security_backup.php');
        exit();
    }

    if ($action === 'delete_backup') {
        $safeName = basename(trim((string)($_POST['filename'] ?? '')));
        $fullPath = $backupDir . '/' . $safeName;
        if ($safeName !== '' && is_file($fullPath) && @unlink($fullPath)) {
            appendFileAudit($username, $role, 'SECURITY_BACKUP_DELETED', "Deleted backup file {$safeName}.");
            recordSecurityAudit($pdo, 'SECURITY_BACKUP_DELETED', "Deleted backup file {$safeName}.");
            $_SESSION['backup_flash'] = "Removed {$safeName}.";
        } else {
            $_SESSION['backup_err'] = 'Could not remove the selected backup file.';
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: security_backup.php');
        exit();
    }

    if ($action === 'upload_backup') {
        $file     = $_FILES['backup_file'] ?? null;
        $maxBytes = 8 * 1024 * 1024;

        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $_SESSION['backup_err'] = 'Please choose a valid backup file to upload.';
        } elseif ((int)($file['size'] ?? 0) > $maxBytes) {
            $_SESSION['backup_err'] = 'Backup file must not exceed 8 MB.';
        } else {
            $origName = basename((string)($file['name'] ?? ''));
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['bak', 'json'], true)) {
                $_SESSION['backup_err'] = 'Unsupported file type. Allowed formats: .bak, .json';
            } else {
                $storedName = 'uploaded_' . date('Ymd_His') . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
                $destPath   = $backupDir . '/' . $storedName;
                if (@move_uploaded_file((string)$file['tmp_name'], $destPath)) {
                    appendFileAudit($username, $role, 'SECURITY_BACKUP_UPLOADED', "Uploaded backup file {$storedName}.");
                    recordSecurityAudit($pdo, 'SECURITY_BACKUP_UPLOADED', "Uploaded backup file {$storedName}.");
                    $_SESSION['backup_flash'] = "Uploaded {$storedName}.";
                } else {
                    $_SESSION['backup_err'] = 'Failed to save uploaded backup file.';
                }
            }
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: security_backup.php');
        exit();
    }
}

if (isset($_GET['download_file'])) {
    $safeName = basename(trim((string)$_GET['download_file']));
    $fullPath = $backupDir . '/' . $safeName;
    if ($safeName !== '' && is_file($fullPath)) {
        appendFileAudit($username, $role, 'SECURITY_BACKUP_EXPORT', "Downloaded security backup {$safeName}.");
        recordSecurityAudit($pdo, 'SECURITY_BACKUP_EXPORT', "Downloaded security backup {$safeName}.");
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . filesize($fullPath));
        readfile($fullPath);
        exit();
    }
}

if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    $snap     = readSnapshotFile();
    $payload  = buildRecordsAndHistoryExportJson();
    $filename = 'vsu_vms_security_backup_' . date('Ymd_His') . '.bak';
    $vCount   = count($snap['visitors']);
    $lCount   = count($snap['visitor_logs']);

    appendFileAudit($username, $role, 'SECURITY_BACKUP_EXPORT', "Downloaded records and history snapshot {$filename}.");
    recordSecurityAudit($pdo, 'SECURITY_BACKUP_EXPORT', "Downloaded backup {$filename} ({$vCount} visitor(s), {$lCount} gate log(s)).");

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($payload));
    echo $payload;
    exit();
}

$saved_backups     = [];
$last_backup_label = 'None yet';

if (is_dir($backupDir)) {
    foreach (scandir($backupDir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $full = $backupDir . '/' . $f;
        if (!is_file($full)) {
            continue;
        }
        $mtime = (int)filemtime($full);
        $saved_backups[] = [
            'name'      => $f,
            'sub_label' => str_starts_with($f, 'uploaded_') ? 'Uploaded archive' : 'Records & history snapshot',
            'mtime'     => $mtime,
            'created'   => date('M j, Y g:i A', $mtime),
            'size'      => formatBackupSize((int)filesize($full)),
        ];
    }
}

usort($saved_backups, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
if (!empty($saved_backups)) {
    $last_backup_label = date('M j, g:i A', $saved_backups[0]['mtime']);
}

$backup_rows_per_page = (int)($_GET['b_per_page'] ?? 10);
if (!in_array($backup_rows_per_page, [10, 20, 50], true)) {
    $backup_rows_per_page = 10;
}
$total_backups = count($saved_backups);
$b_page        = max(1, (int)($_GET['b_page'] ?? 1));
$b_total_pages = max(1, (int)ceil($total_backups / $backup_rows_per_page));
if ($b_page > $b_total_pages) {
    $b_page = $b_total_pages;
}
$b_offset      = ($b_page - 1) * $backup_rows_per_page;
$paged_backups = array_slice($saved_backups, $b_offset, $backup_rows_per_page);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup &amp; Recovery - VSU Visitor System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body {
            background-color: #f3f6f4;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            color: #1f2937;
            overflow-x: hidden;
        }
        .vsu-navbar {
            background-color: #0f5132;
        }
        .card-backup {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 4px 16px rgba(15, 81, 50, 0.04);
            border: 1px solid #e5e9e7;
            overflow: hidden;
        }
        .backup-banner {
            background: linear-gradient(120deg, #0f5132 0%, #196944 100%);
            color: #ffffff;
            border-radius: 16px;
            padding: 22px 26px;
        }
        .backup-stat {
            background: #ffffff;
            border: 1px solid #e5e9e7;
            border-top: 3px solid #198754;
            border-radius: 14px;
            padding: 16px 20px;
        }
        .backup-table thead th {
            background-color: #edf3ef;
            color: #1f2937;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            padding: 12px 16px;
            border-top: 1px solid #dce5df;
            border-bottom: 1px solid #dce5df;
            white-space: nowrap;
        }
        .backup-table tbody td {
            padding: 12px 16px;
            border-bottom: 1px solid #eef1f0;
            vertical-align: middle;
            font-size: 0.86rem;
        }
        .section-divider {
            border: 0;
            border-top: 1px solid #e5e9e7;
            margin: 0;
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark vsu-navbar px-4 py-3 mb-4 shadow-sm">
    <div class="container">
        <a class="navbar-brand fw-bold fs-6" href="index.php">
            <i class="fa-solid fa-university text-warning me-2"></i>VSU Visitor System
        </a>
        <div class="d-flex align-items-center gap-2">
            <a href="index.php" class="btn btn-outline-light btn-sm">
                <i class="fa-solid fa-arrow-left me-1"></i>Back to Dashboard
            </a>
            <a href="logout.php" class="btn btn-warning btn-sm fw-bold text-dark">
                <i class="fa-solid fa-right-from-bracket me-1"></i>Logout
            </a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <a href="audit_logs.php" class="btn btn-outline-success bg-white btn-sm fw-semibold px-3 py-2 rounded-3 shadow-sm">
            <i class="fa-solid fa-clipboard-list me-1"></i>Audit Logs
        </a>
        <a href="security_backup.php" class="btn btn-success btn-sm fw-semibold px-3 py-2 rounded-3 shadow-sm">
            <i class="fa-solid fa-database me-1"></i>Backup &amp; Recovery
        </a>
    </div>

    <?php if ($flash_msg !== ''): ?>
        <div class="alert alert-success py-2 px-3 small rounded-3 border-0 shadow-sm mb-3">
            <i class="fa-solid fa-circle-check me-1"></i><?= htmlspecialchars($flash_msg) ?>
        </div>
    <?php endif; ?>

    <?php if ($flash_err !== ''): ?>
        <div class="alert alert-danger py-2 px-3 small rounded-3 border-0 shadow-sm mb-3">
            <i class="fa-solid fa-triangle-exclamation me-1"></i><?= htmlspecialchars($flash_err) ?>
        </div>
    <?php endif; ?>

    <div class="backup-banner d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-3 shadow-sm">
        <div>
            <h4 class="fw-bold mb-1">Backup &amp; Recovery</h4>
            <p class="mb-0 small opacity-75">
                Save a snapshot of visitor records and history, and restore accidentally deleted entries anytime (Admin only).
            </p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="security_backup.php" class="m-0">
                <input type="hidden" name="backup_action" value="create_backup">
                <button type="submit" class="btn btn-success fw-semibold px-3 py-2 rounded-3 border border-light border-opacity-25">
                    <i class="fa-solid fa-database me-2"></i>Back up now
                </button>
            </form>
            <a href="security_backup.php?action=download_backup" class="btn btn-light fw-semibold px-3 py-2 rounded-3 text-dark">
                <i class="fa-solid fa-download me-2"></i>Download Backup
            </a>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-md-6">
            <div class="backup-stat">
                <div class="text-muted small mb-1">Last backup</div>
                <div class="fs-4 fw-bold text-dark"><?= htmlspecialchars($last_backup_label) ?></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="backup-stat">
                <div class="text-muted small mb-1">Files stored</div>
                <div class="fs-4 fw-bold text-dark"><?= $total_backups ?></div>
            </div>
        </div>
    </div>

    <div class="card-backup mb-4">
        <div class="px-4 py-3 bg-white">
            <h6 class="mb-0 fw-bold text-dark">Saved backups</h6>
        </div>
        <hr class="section-divider">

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
                <tbody>
                    <?php if (empty($paged_backups)): ?>
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">
                                No saved backups yet. Click <strong>Back up now</strong> above to create one.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($paged_backups as $b): ?>
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark" style="font-size: 0.85rem;"><?= htmlspecialchars($b['name']) ?></div>
                                    <div class="text-muted" style="font-size: 0.76rem;"><?= htmlspecialchars($b['sub_label']) ?></div>
                                </td>
                                <td class="text-nowrap"><?= htmlspecialchars($b['created']) ?></td>
                                <td class="text-nowrap"><?= htmlspecialchars($b['size']) ?></td>
                                <td class="text-end text-nowrap">
                                    <a href="security_backup.php?download_file=<?= urlencode($b['name']) ?>" class="btn btn-outline-secondary btn-sm me-1">
                                        <i class="fa-solid fa-download me-1"></i>Download
                                    </a>
                                    <form method="POST" action="security_backup.php" class="d-inline" onsubmit="return confirm('Restore deleted records and history from <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');">
                                        <input type="hidden" name="backup_action" value="restore_backup">
                                        <input type="hidden" name="filename" value="<?= htmlspecialchars($b['name'], ENT_QUOTES) ?>">
                                        <button type="submit" class="btn btn-outline-success btn-sm me-1">
                                            <i class="fa-solid fa-rotate-left me-1"></i>Restore
                                        </button>
                                    </form>
                                    <form method="POST" action="security_backup.php" class="d-inline" onsubmit="return confirm('Delete backup file <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');">
                                        <input type="hidden" name="backup_action" value="delete_backup">
                                        <input type="hidden" name="filename" value="<?= htmlspecialchars($b['name'], ENT_QUOTES) ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm">
                                            <i class="fa-regular fa-trash-can me-1"></i>Delete
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card-backup p-4">
        <div class="fw-bold text-dark mb-2">Upload a backup from your computer</div>
        <form method="POST" action="security_backup.php" enctype="multipart/form-data">
            <input type="hidden" name="backup_action" value="upload_backup">
            <label class="form-label small text-muted">Backup file (.bak, .json)</label>
            <input type="file" name="backup_file" accept=".bak,.json" class="form-control form-control-sm mb-2">
            <div class="small text-muted mb-3">Up to 8 MB. Uploaded files will appear in the saved backups list above.</div>
            <button type="submit" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-upload me-1"></i>Upload backup
            </button>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
