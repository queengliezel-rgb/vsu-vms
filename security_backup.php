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

function vsuRecordAudit(PDO $pdo, string $action, string $details): void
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

function vsuGetBackupFolder(): string
{
    $dir = __DIR__ . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function vsuTableExists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?"
        );
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function vsuGetTableColumns(PDO $pdo, string $table): array
{
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['Field'])) {
                $cols[] = (string)$row['Field'];
            }
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function vsuSafeFetchRows(PDO $pdo, string $table, int $limit = 0): array
{
    if (!vsuTableExists($pdo, $table)) {
        return [];
    }
    try {
        $sql = "SELECT * FROM `{$table}` ORDER BY id ASC";
        if ($table === 'audit_logs' && $limit > 0) {
            $sql = "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT " . (int)$limit;
        }
        $stmt = $pdo->query($sql);
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        try {
            $stmt = $pdo->query("SELECT * FROM `{$table}`");
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e2) {
            return [];
        }
    }
}

function vsuBuildVisitorBackupPayload(PDO $pdo): array
{
    $visitors    = vsuSafeFetchRows($pdo, 'visitors');
    $visitorLogs = vsuSafeFetchRows($pdo, 'visitor_logs');
    $auditLogs   = vsuSafeFetchRows($pdo, 'audit_logs', 500);

    return [
        'system'         => 'VSU Visitor System',
        'exported_at'    => date('Y-m-d H:i:s'),
        'exported_by'    => $_SESSION['username'] ?? 'admin',
        'total_visitors' => count($visitors),
        'total_logs'     => count($visitorLogs),
        'visitors'       => $visitors,
        'visitor_logs'   => $visitorLogs,
        'audit_logs'     => $auditLogs,
    ];
}

function vsuCreateVisitorBackup(PDO $pdo, string $username): array
{
    $backupDir = vsuGetBackupFolder();
    if (!is_dir($backupDir) || !is_writable($backupDir)) {
        return [
            'ok'      => false,
            'message' => 'Hindi masulatan ang backups folder sa server. Gamitin muna ang Download upang may offline copy.',
        ];
    }

    $payload  = vsuBuildVisitorBackupPayload($pdo);
    $encoded  = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $filename = 'vsu_visitor_backup_' . date('Ymd_His') . '.bak';
    $filepath = $backupDir . '/' . $filename;

    if ($encoded === false || @file_put_contents($filepath, $encoded, LOCK_EX) === false) {
        return [
            'ok'      => false,
            'message' => 'Nabigo ang pag-save ng backup file sa server.',
        ];
    }

    vsuRecordAudit(
        $pdo,
        'SECURITY_BACKUP_CREATED',
        "Created visitor backup {$filename} ({$payload['total_visitors']} visitor(s), {$payload['total_logs']} gate log(s))."
    );

    return [
        'ok'      => true,
        'message' => "Na-save ang backup: {$filename} ({$payload['total_visitors']} visitor(s), {$payload['total_logs']} gate log(s)).",
    ];
}

function vsuRestoreMissingVisitorRows(PDO $pdo, string $table, array $rows, string $uniqueCol = ''): int
{
    if (empty($rows) || !vsuTableExists($pdo, $table)) {
        return 0;
    }

    $tableCols = vsuGetTableColumns($pdo, $table);
    if (empty($tableCols)) {
        return 0;
    }

    $hasId = in_array('id', $tableCols, true);
    $restoredCount = 0;

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }

        // Skip if unique identifier (like visitor_id) already exists in table
        if ($uniqueCol !== '' && in_array($uniqueCol, $tableCols, true) && !empty($row[$uniqueCol])) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$uniqueCol}` = ?");
            $chk->execute([(string)$row[$uniqueCol]]);
            if ((int)$chk->fetchColumn() > 0) {
                continue;
            }
        }

        // Skip if primary id already exists in table
        if ($hasId && isset($row['id']) && $row['id'] !== '' && is_numeric((string)$row['id'])) {
            $chkId = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `id` = ?");
            $chkId->execute([(int)$row['id']]);
            if ((int)$chkId->fetchColumn() > 0) {
                continue;
            }
        }

        $insertCols = [];
        $placeholders = [];
        $values = [];

        foreach ($row as $col => $val) {
            if (!in_array((string)$col, $tableCols, true)) {
                continue;
            }
            // Avoid forcing auto-increment id collisions unless missing
            if ((string)$col === 'id') {
                continue;
            }
            $insertCols[]   = "`{$col}`";
            $placeholders[] = '?';
            $values[]       = $val;
        }

        if (empty($insertCols)) {
            continue;
        }

        $sql  = "INSERT INTO `{$table}` (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $placeholders) . ")";
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($values)) {
            $restoredCount++;
        }
    }

    return $restoredCount;
}

function vsuRestoreFromBackupFile(PDO $pdo, string $rawFilename, string $username, string $role): array
{
    if ($role !== 'admin') {
        return ['ok' => false, 'message' => 'Admin access lamang ang maaaring mag-restore.'];
    }

    $safeName = basename($rawFilename);
    if ($safeName === '' || $safeName !== $rawFilename) {
        return ['ok' => false, 'message' => 'Hindi valid ang backup filename.'];
    }

    $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['bak', 'json'], true)) {
        return ['ok' => false, 'message' => '.bak at .json files lang ang maaaring i-restore.'];
    }

    $baseDir    = realpath(vsuGetBackupFolder());
    $targetPath = $baseDir ? ($baseDir . DIRECTORY_SEPARATOR . $safeName) : '';
    if ($baseDir === false || $targetPath === '' || !is_file($targetPath)) {
        return ['ok' => false, 'message' => 'Hindi mahanap ang backup file.'];
    }

    $realTarget = realpath($targetPath);
    if ($realTarget === false || strpos($realTarget, $baseDir . DIRECTORY_SEPARATOR) !== 0) {
        return ['ok' => false, 'message' => 'Hindi valid ang file path.'];
    }

    $rawJson = @file_get_contents($realTarget);
    $data    = $rawJson ? json_decode($rawJson, true) : null;
    if (!is_array($data)) {
        return ['ok' => false, 'message' => 'Sira o hindi valid ang laman ng backup file.'];
    }

    $visitors    = is_array($data['visitors'] ?? null) ? $data['visitors'] : [];
    $visitorLogs = is_array($data['visitor_logs'] ?? null) ? $data['visitor_logs'] : [];

    try {
        $pdo->beginTransaction();
        $restoredVisitors = vsuRestoreMissingVisitorRows($pdo, 'visitors', $visitors, 'visitor_id');
        $restoredLogs     = vsuRestoreMissingVisitorRows($pdo, 'visitor_logs', $visitorLogs, '');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'message' => 'May error habang nagre-restore ng records sa database.'];
    }

    vsuRecordAudit(
        $pdo,
        'SECURITY_BACKUP_RESTORED',
        "Restored from {$safeName}: +{$restoredVisitors} visitor(s), +{$restoredLogs} gate log(s)."
    );

    return [
        'ok'      => true,
        'message' => "Naibalik mula sa {$safeName}: {$restoredVisitors} visitor record(s) at {$restoredLogs} gate log(s).",
    ];
}

function vsuFormatBytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}

$backupDir = vsuGetBackupFolder();
$flash_msg = $_SESSION['backup_flash'] ?? '';
$flash_err = $_SESSION['backup_err'] ?? '';
unset($_SESSION['backup_flash'], $_SESSION['backup_err']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['backup_action'] ?? ''));

    if ($action === 'create_backup') {
        $res = vsuCreateVisitorBackup($pdo, $username);
        $_SESSION[$res['ok'] ? 'backup_flash' : 'backup_err'] = $res['message'];
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: security_backup.php');
        exit();
    }

    if ($action === 'restore_backup') {
        $res = vsuRestoreFromBackupFile($pdo, (string)($_POST['filename'] ?? ''), $username, $role);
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
            vsuRecordAudit($pdo, 'SECURITY_BACKUP_DELETED', "Deleted backup file {$safeName}.");
            $_SESSION['backup_flash'] = "Natanggal ang {$safeName}.";
        } else {
            $_SESSION['backup_err'] = 'Hindi matanggal ang napiling backup file.';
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
            $_SESSION['backup_err'] = 'Pumili ng valid na backup file (.bak o .json).';
        } elseif ((int)($file['size'] ?? 0) > $maxBytes) {
            $_SESSION['backup_err'] = 'Hindi dapat lumagpas sa 8 MB ang backup file.';
        } else {
            $origName = basename((string)($file['name'] ?? ''));
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['bak', 'json'], true)) {
                $_SESSION['backup_err'] = 'Allowed formats lang ang .bak at .json.';
            } else {
                $storedName = 'uploaded_' . date('Ymd_His') . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
                $destPath   = $backupDir . '/' . $storedName;
                if (@move_uploaded_file((string)$file['tmp_name'], $destPath)) {
                    vsuRecordAudit($pdo, 'SECURITY_BACKUP_UPLOADED', "Uploaded backup file {$storedName}.");
                    $_SESSION['backup_flash'] = "Na-upload ang {$storedName}. I-click ang Restore sa listahan para ibalik ang records.";
                } else {
                    $_SESSION['backup_err'] = 'Hindi na-save ang na-upload na backup file.';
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
        vsuRecordAudit($pdo, 'SECURITY_BACKUP_EXPORT', "Downloaded backup file {$safeName}.");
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
    $payload  = vsuBuildVisitorBackupPayload($pdo);
    $encoded  = (string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $filename = 'vsu_visitor_backup_' . date('Ymd_His') . '.bak';

    vsuRecordAudit(
        $pdo,
        'SECURITY_BACKUP_EXPORT',
        "Downloaded visitor backup {$filename} ({$payload['total_visitors']} visitor(s), {$payload['total_logs']} gate log(s))."
    );

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($encoded));
    echo $encoded;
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
            'sub_label' => str_starts_with($f, 'uploaded_') ? 'Uploaded backup file' : 'Visitor records & gate logs',
            'mtime'     => $mtime,
            'created'   => date('M j, Y g:i A', $mtime),
            'size'      => vsuFormatBytes((int)filesize($full)),
        ];
    }
}

usort($saved_backups, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
if (!empty($saved_backups)) {
    $last_backup_label = date('M j, g:i A', $saved_backups[0]['mtime']);
}

$rows_per_page = (int)($_GET['b_per_page'] ?? 10);
if (!in_array($rows_per_page, [10, 20, 50], true)) {
    $rows_per_page = 10;
}
$total_backups = count($saved_backups);
$b_page        = max(1, (int)($_GET['b_page'] ?? 1));
$b_total_pages = max(1, (int)ceil($total_backups / $rows_per_page));
if ($b_page > $b_total_pages) {
    $b_page = $b_total_pages;
}
$b_offset      = ($b_page - 1) * $rows_per_page;
$paged_backups = array_slice($saved_backups, $b_offset, $rows_per_page);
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
            <h4 class="fw-bold mb-1">Backup &amp; recovery</h4>
            <p class="mb-0 small opacity-75">
                Keep a safe copy of the VSU visitor data and bring it back if something goes wrong.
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
                                    <form method="POST" action="security_backup.php" class="d-inline" onsubmit="return confirm('Restore missing visitor records and logs from <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');">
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

        <div class="px-4 py-3 bg-white border-top d-flex flex-column flex-md-row justify-content-between align-items-center gap-3 small text-muted">
            <?php
            $startB = $total_backups > 0 ? $b_offset + 1 : 0;
            $endB   = min($total_backups, $b_offset + count($paged_backups));
            ?>
            <div>
                Showing <strong class="text-dark"><?= $startB ?>–<?= $endB ?></strong> of <strong class="text-dark"><?= $total_backups ?></strong> backups
            </div>

            <form method="GET" action="security_backup.php" class="d-flex align-items-center gap-2">
                <span>Rows per page</span>
                <select name="b_per_page" class="form-select form-select-sm" style="width: 72px;" onchange="this.form.submit()">
                    <?php foreach ([10, 20, 50] as $opt): ?>
                        <option value="<?= $opt ?>" <?= $rows_per_page === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <div class="card-backup p-4">
        <div class="fw-bold text-dark mb-2">Upload a backup from your computer</div>
        <form method="POST" action="security_backup.php" enctype="multipart/form-data">
            <input type="hidden" name="backup_action" value="upload_backup">
            <label class="form-label small text-muted">Backup file (.bak, .json)</label>
            <input type="file" name="backup_file" accept=".bak,.json" class="form-control form-control-sm mb-2">
            <div class="small text-muted mb-3">Up to 8 MB. After uploading, restore it from the list above.</div>
            <button type="submit" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-upload me-1"></i>Upload backup
            </button>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
