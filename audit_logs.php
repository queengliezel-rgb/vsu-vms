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

function getBackupDir(): string
{
    $dir = __DIR__ . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

function formatBytesReadable(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}

function recordAudit(PDO $pdo, string $action, string $details): void
{
    if (function_exists('logAuditAction')) {
        logAuditAction(
            $pdo,
            (int)$_SESSION['user_id'],
            $_SESSION['username'] ?? 'admin',
            $_SESSION['role'] ?? 'admin',
            $action,
            $details
        );
    } elseif (function_exists('logAuditEvent')) {
        logAuditEvent($pdo, $action, $details);
    }
}

$backupDir = getBackupDir();
$flash_msg = $_SESSION['backup_flash'] ?? '';
$flash_err = $_SESSION['backup_err'] ?? '';
unset($_SESSION['backup_flash'], $_SESSION['backup_err']);

// 1. Create a new backup snapshot on the server
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['backup_action'] ?? '') === 'create_backup') {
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

    $filename = 'vsu_vms_backup_' . date('Ymd_His') . '.bak';
    $filepath = $backupDir . '/' . $filename;
    $encoded  = json_encode($backupData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    if ($encoded !== false && file_put_contents($filepath, $encoded) !== false) {
        recordAudit(
            $pdo,
            'SECURITY_BACKUP_CREATED',
            "Created security backup {$filename} (" . count($visitors) . " visitor(s), " . count($logs) . " gate log(s))."
        );
        $_SESSION['backup_flash'] = "Backup {$filename} created.";
    } else {
        $_SESSION['backup_err'] = "Unable to save backup file on the server.";
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header("Location: audit_logs.php?view=backups");
    exit();
}

// 2. Direct backup download (supports both ?action=download_backup and ?download_file=...)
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

    recordAudit(
        $pdo,
        'SECURITY_BACKUP_EXPORT',
        "Downloaded security backup containing " . count($visitors) . " visitor(s) and " . count($logs) . " gate log(s)."
    );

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

if (isset($_GET['download_file'])) {
    $safeName = basename((string)$_GET['download_file']);
    $fullPath = $backupDir . '/' . $safeName;

    if ($safeName !== '' && is_file($fullPath)) {
        recordAudit($pdo, 'SECURITY_BACKUP_EXPORT', "Downloaded security backup {$safeName}.");

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . filesize($fullPath));
        header('Pragma: no-cache');
        header('Expires: 0');
        readfile($fullPath);
        exit();
    }
}

// 3. Delete a stored backup file
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['backup_action'] ?? '') === 'delete_backup') {
    $safeName = basename((string)($_POST['filename'] ?? ''));
    $fullPath = $backupDir . '/' . $safeName;

    if ($safeName !== '' && is_file($fullPath) && @unlink($fullPath)) {
        recordAudit($pdo, 'SECURITY_BACKUP_DELETED', "Deleted backup file {$safeName}.");
        $_SESSION['backup_flash'] = "Removed {$safeName}.";
    } else {
        $_SESSION['backup_err'] = "Could not remove the selected backup file.";
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header("Location: audit_logs.php?view=backups");
    exit();
}

// 4. Upload a backup file from computer (up to 8 MB)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['backup_action'] ?? '') === 'upload_backup') {
    $file = $_FILES['backup_file'] ?? null;
    $maxBytes = 8 * 1024 * 1024;

    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $_SESSION['backup_err'] = "Please choose a valid backup file to upload.";
    } elseif ((int)($file['size'] ?? 0) > $maxBytes) {
        $_SESSION['backup_err'] = "Backup file must not exceed 8 MB.";
    } else {
        $origName = basename((string)($file['name'] ?? ''));
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExt = ['bak', 'sql', 'zip'];

        if (!in_array($ext, $allowedExt, true)) {
            $_SESSION['backup_err'] = "Unsupported file type. Allowed formats: .bak, .sql, .zip";
        } else {
            $storedName = 'uploaded_' . date('Ymd_His') . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
            $destPath = $backupDir . '/' . $storedName;

            if (move_uploaded_file((string)$file['tmp_name'], $destPath)) {
                recordAudit($pdo, 'SECURITY_BACKUP_UPLOADED', "Uploaded backup file {$storedName}.");
                $_SESSION['backup_flash'] = "Uploaded {$storedName}.";
            } else {
                $_SESSION['backup_err'] = "Failed to save uploaded backup file.";
            }
        }
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header("Location: audit_logs.php?view=backups");
    exit();
}

$view = ($_GET['view'] ?? 'audit') === 'backups' ? 'backups' : 'audit';

$action_filter = trim($_GET['action_filter'] ?? '');
$from_date     = trim($_GET['from_date'] ?? '');
$to_date       = trim($_GET['to_date'] ?? '');
$search_q      = trim($_GET['search'] ?? '');
$per_page      = (int)($_GET['per_page'] ?? 15);
if (!in_array($per_page, [15, 25, 50, 100], true)) {
    $per_page = 15;
}
$page = max(1, (int)($_GET['page'] ?? 1));

$distinct_actions = [];
$audit_logs     = [];
$total_entries  = 0;
$total_pages    = 1;
$offset         = 0;

if (tableExists($pdo, 'audit_logs')) {
    $distinct_actions = $pdo->query("SELECT DISTINCT action FROM audit_logs WHERE action IS NOT NULL AND action != '' ORDER BY action ASC")
        ->fetchAll(PDO::FETCH_COLUMN);

    $where  = ["1=1"];
    $params = [];

    if ($action_filter !== '') {
        $where[]  = "action = ?";
        $params[] = $action_filter;
    }
    if ($from_date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from_date)) {
        $where[]  = "DATE(created_at) >= ?";
        $params[] = $from_date;
    }
    if ($to_date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to_date)) {
        $where[]  = "DATE(created_at) <= ?";
        $params[] = $to_date;
    }
    if ($search_q !== '') {
        $where[]  = "(username LIKE ? OR action LIKE ? OR details LIKE ? OR role LIKE ?)";
        $like     = "%{$search_q}%";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE {$whereSql}");
    $countStmt->execute($params);
    $total_entries = (int)$countStmt->fetchColumn();
    $total_pages   = max(1, (int)ceil($total_entries / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_page;

    $dataSql = "SELECT * FROM audit_logs WHERE {$whereSql} ORDER BY created_at DESC, id DESC LIMIT {$per_page} OFFSET {$offset}";
    $dataStmt = $pdo->prepare($dataSql);
    $dataStmt->execute($params);
    $audit_logs = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
}

$saved_backups = [];
$last_backup_label = 'None yet';

if (is_dir($backupDir)) {
    $files = scandir($backupDir) ?: [];
    foreach ($files as $f) {
        if ($f === '.' || $f === '..') continue;
        $full = $backupDir . '/' . $f;
        if (!is_file($full)) continue;
        $mtime = (int)filemtime($full);
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        $subLabel = str_starts_with($f, 'uploaded_')
            ? 'Uploaded archive'
            : ($ext === 'sql' ? 'Database snapshot' : 'Visitor & gate records');

        $saved_backups[] = [
            'name'      => $f,
            'sub_label' => $subLabel,
            'mtime'     => $mtime,
            'created'   => date('M j, Y g:i A', $mtime),
            'size'      => formatBytesReadable((int)filesize($full)),
        ];
    }
    usort($saved_backups, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    if (!empty($saved_backups)) {
        $last_backup_label = date('M j, g:i A', $saved_backups[0]['mtime']);
    }
}

$backup_rows_per_page = (int)($_GET['b_per_page'] ?? 10);
if (!in_array($backup_rows_per_page, [10, 20, 50], true)) {
    $backup_rows_per_page = 10;
}
$total_backups = count($saved_backups);
$b_page = max(1, (int)($_GET['b_page'] ?? 1));
$b_total_pages = max(1, (int)ceil($total_backups / $backup_rows_per_page));
if ($b_page > $b_total_pages) {
    $b_page = $b_total_pages;
}
$b_offset = ($b_page - 1) * $backup_rows_per_page;
$paged_backups = array_slice($saved_backups, $b_offset, $backup_rows_per_page);

function formatAuditActionLabel(string $rawAction): string
{
    $clean = strtolower(str_replace('_', ' ', trim($rawAction)));
    return ucfirst($clean);
}

function getActionBadgeStyle(string $rawAction): string
{
    $upper = strtoupper($rawAction);
    if (str_contains($upper, 'BACKUP') || str_contains($upper, 'RESTRICT') || str_contains($upper, 'CREATE') || str_contains($upper, 'REGISTER')) {
        return 'background-color: #e8f5ee; color: #157347; border: 1px solid #b7e1c8;';
    }
    if (str_contains($upper, 'FAILED') || str_contains($upper, 'BLOCKED') || str_contains($upper, 'DELETE')) {
        return 'background-color: #fdecea; color: #b02a37; border: 1px solid #f5c2c7;';
    }
    return 'background-color: #f3f5f7; color: #374151; border: 1px solid #e2e6ea;';
}

function getActionDotColor(string $rawAction): string
{
    $upper = strtoupper($rawAction);
    if (str_contains($upper, 'BACKUP') || str_contains($upper, 'RESTRICT') || str_contains($upper, 'CREATE') || str_contains($upper, 'REGISTER')) {
        return '#198754';
    }
    if (str_contains($upper, 'FAILED') || str_contains($upper, 'BLOCKED') || str_contains($upper, 'DELETE')) {
        return '#dc3545';
    }
    return '#6b7280';
}

function buildAuditUrl(array $overrides = []): string
{
    $base = [
        'view'          => $_GET['view'] ?? 'audit',
        'action_filter' => $_GET['action_filter'] ?? '',
        'from_date'     => $_GET['from_date'] ?? '',
        'to_date'       => $_GET['to_date'] ?? '',
        'search'        => $_GET['search'] ?? '',
        'per_page'      => $_GET['per_page'] ?? 15,
        'page'          => $_GET['page'] ?? 1,
    ];
    foreach ($overrides as $k => $v) {
        $base[$k] = $v;
    }
    return 'audit_logs.php?' . http_build_query($base);
}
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
            color: #1f2937;
        }
        .vsu-navbar {
            background-color: #0f5132;
        }
        .card-audit {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 2px 12px rgba(15, 81, 50, 0.05);
            border: 1px solid #e5e9e7;
            overflow: hidden;
        }
        .filter-strip {
            background-color: #f8faf9;
            border-bottom: 1px solid #e5e9e7;
            padding: 16px 20px;
        }
        .filter-label {
            font-size: 0.78rem;
            font-weight: 600;
            color: #374151;
            margin-bottom: 5px;
            display: block;
        }
        .audit-table thead th {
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
        .audit-table tbody td {
            padding: 12px 16px;
            border-bottom: 1px solid #eef1f0;
            vertical-align: middle;
            font-size: 0.86rem;
        }
        .audit-table tbody tr:hover {
            background-color: #fafcfb;
        }
        .action-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 0.76rem;
            font-weight: 600;
            line-height: 1.4;
            white-space: nowrap;
        }
        .action-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            display: inline-block;
        }
        .page-btn {
            min-width: 30px;
            height: 30px;
            padding: 0 8px;
            border-radius: 6px;
            border: 1px solid #dee2e6;
            background: #fff;
            color: #374151;
            font-size: 0.8rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
        }
        .page-btn:hover:not(.disabled) {
            background-color: #f3f6f4;
            color: #0f5132;
        }
        .page-btn.active-page {
            background-color: #0f5132;
            border-color: #0f5132;
            color: #fff;
        }
        .page-btn.disabled {
            opacity: 0.45;
            pointer-events: none;
        }
        .backup-banner {
            background: linear-gradient(120deg, #0f5132 0%, #196944 100%);
            color: #fff;
            border-radius: 14px;
            padding: 22px 26px;
        }
        .backup-stat {
            background: #ffffff;
            border: 1px solid #e5e9e7;
            border-top: 3px solid #198754;
            border-radius: 12px;
            padding: 16px 20px;
        }
        .upload-dropzone {
            border: 1px solid #d5ddd8;
            border-radius: 10px;
            padding: 14px 16px;
            background-color: #fafcfb;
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
        <div class="card-audit">
            <form method="GET" action="audit_logs.php" class="filter-strip">
                <input type="hidden" name="view" value="audit">
                <input type="hidden" name="per_page" value="<?= $per_page ?>">

                <div class="row g-3 align-items-end">
                    <div class="col-12 col-sm-6 col-lg-3">
                        <label for="actionFilter" class="filter-label">Action</label>
                        <select id="actionFilter" name="action_filter" class="form-select form-select-sm rounded-2">
                            <option value="">All actions</option>
                            <?php foreach ($distinct_actions as $act): ?>
                                <option value="<?= htmlspecialchars((string)$act) ?>" <?= $action_filter === $act ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(formatAuditActionLabel((string)$act)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-6 col-sm-3 col-lg-2">
                        <label for="fromDate" class="filter-label">From</label>
                        <input type="date" id="fromDate" name="from_date" class="form-control form-control-sm rounded-2" value="<?= htmlspecialchars($from_date) ?>">
                    </div>

                    <div class="col-6 col-sm-3 col-lg-2">
                        <label for="toDate" class="filter-label">To</label>
                        <input type="date" id="toDate" name="to_date" class="form-control form-control-sm rounded-2" value="<?= htmlspecialchars($to_date) ?>">
                    </div>

                    <div class="col-12 col-sm-8 col-lg-3">
                        <label for="searchInput" class="filter-label">Search</label>
                        <input type="text" id="searchInput" name="search" class="form-control form-control-sm rounded-2" placeholder="User or details" value="<?= htmlspecialchars($search_q) ?>">
                    </div>

                    <div class="col-12 col-sm-4 col-lg-2 d-flex gap-2">
                        <button type="submit" class="btn btn-light btn-sm border fw-semibold px-3 w-100 rounded-2">
                            <i class="fa-solid fa-magnifying-glass me-1 text-secondary"></i> Filter
                        </button>
                        <?php if ($action_filter !== '' || $from_date !== '' || $to_date !== '' || $search_q !== ''): ?>
                            <a href="audit_logs.php?view=audit" class="btn btn-outline-secondary btn-sm rounded-2" title="Clear filters">
                                <i class="fa-solid fa-rotate-left"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table audit-table mb-0">
                    <thead>
                        <tr>
                            <th>Date and Time</th>
                            <th>User</th>
                            <th>Action</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($audit_logs)): ?>
                            <tr>
                                <td colspan="4" class="text-center text-muted py-5">No audit logs recorded yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($audit_logs as $log): ?>
                                <?php
                                $rawTs = (string)($log['created_at'] ?? '');
                                $tsUnix = $rawTs !== '' ? strtotime($rawTs) : false;
                                $dateLine = $tsUnix ? date('M j, Y', $tsUnix) : $rawTs;
                                $timeLine = $tsUnix ? date('h:i:s A', $tsUnix) : '';

                                $uname = trim((string)($log['username'] ?? 'System'));
                                $roleLabel = ucfirst(strtolower(trim((string)($log['role'] ?? 'User'))));
                                $rawAct = (string)($log['action'] ?? '');
                                $actLabel = formatAuditActionLabel($rawAct);
                                $badgeStyle = getActionBadgeStyle($rawAct);
                                $dotColor = getActionDotColor($rawAct);
                                ?>
                                <tr>
                                    <td class="text-nowrap">
                                        <div class="fw-medium text-dark" style="font-size: 0.82rem;"><?= htmlspecialchars($dateLine) ?></div>
                                        <?php if ($timeLine !== ''): ?>
                                            <div class="text-muted" style="font-size: 0.75rem;"><?= htmlspecialchars($timeLine) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <div class="fw-bold text-dark" style="font-size: 0.85rem;"><?= htmlspecialchars($uname) ?></div>
                                        <div class="text-muted" style="font-size: 0.76rem;"><?= htmlspecialchars($roleLabel) ?></div>
                                    </td>
                                    <td class="text-nowrap">
                                        <span class="action-pill" style="<?= $badgeStyle ?>">
                                            <span class="action-dot" style="background-color: <?= $dotColor ?>;"></span>
                                            <?= htmlspecialchars($actLabel) ?>
                                        </span>
                                    </td>
                                    <td class="text-dark" style="font-size: 0.84rem;">
                                        <?= htmlspecialchars((string)($log['details'] ?? '')) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Footer Summary & Pagination Bar -->
            <div class="px-4 py-3 bg-white border-top d-flex flex-column flex-md-row justify-content-between align-items-center gap-3 small text-muted">
                <?php
                $startEntry = $total_entries > 0 ? $offset + 1 : 0;
                $endEntry   = min($total_entries, $offset + count($audit_logs));
                ?>
                <div>
                    Showing <strong class="text-dark"><?= $startEntry ?>–<?= $endEntry ?></strong> of <strong class="text-dark"><?= $total_entries ?></strong> entries
                </div>

                <div class="d-flex flex-wrap align-items-center gap-3">
                    <form method="GET" action="audit_logs.php" class="d-flex align-items-center gap-2">
                        <input type="hidden" name="view" value="audit">
                        <input type="hidden" name="action_filter" value="<?= htmlspecialchars($action_filter) ?>">
                        <input type="hidden" name="from_date" value="<?= htmlspecialchars($from_date) ?>">
                        <input type="hidden" name="to_date" value="<?= htmlspecialchars($to_date) ?>">
                        <input type="hidden" name="search" value="<?= htmlspecialchars($search_q) ?>">
                        <span>Rows per page</span>
                        <select name="per_page" class="form-select form-select-sm" style="width: 72px;" onchange="this.form.submit()">
                            <?php foreach ([15, 25, 50, 100] as $opt): ?>
                                <option value="<?= $opt ?>" <?= $per_page === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>

                    <div class="d-flex align-items-center gap-1">
                        <a href="<?= htmlspecialchars(buildAuditUrl(['page' => max(1, $page - 1)])) ?>" class="page-btn <?= $page <= 1 ? 'disabled' : '' ?>" aria-label="Previous page">
                            <i class="fa-solid fa-chevron-left" style="font-size: 0.7rem;"></i>
                        </a>
                        <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                            <?php if ($p === 1 || $p === $total_pages || ($p >= $page - 1 && $p <= $page + 1)): ?>
                                <a href="<?= htmlspecialchars(buildAuditUrl(['page' => $p])) ?>" class="page-btn <?= $p === $page ? 'active-page' : '' ?>"><?= $p ?></a>
                            <?php elseif ($p === 2 && $page > 3): ?>
                                <span class="px-1">...</span>
                            <?php elseif ($p === $total_pages - 1 && $page < $total_pages - 2): ?>
                                <span class="px-1">...</span>
                            <?php endif; ?>
                        <?php endfor; ?>
                        <a href="<?= htmlspecialchars(buildAuditUrl(['page' => min($total_pages, $page + 1)])) ?>" class="page-btn <?= $page >= $total_pages ? 'disabled' : '' ?>" aria-label="Next page">
                            <i class="fa-solid fa-chevron-right" style="font-size: 0.7rem;"></i>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <!-- SECURITY BACKUPS SECTION -->
        <?php if ($flash_msg !== ''): ?>
            <div class="alert alert-success py-2 px-3 small rounded-3 border-0 shadow-sm mb-3">
                <i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($flash_msg) ?>
            </div>
        <?php endif; ?>
        <?php if ($flash_err !== ''): ?>
            <div class="alert alert-danger py-2 px-3 small rounded-3 border-0 shadow-sm mb-3">
                <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($flash_err) ?>
            </div>
        <?php endif; ?>

        <div class="backup-banner d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-3 shadow-sm">
            <div>
                <h4 class="fw-bold mb-1">Security Backups</h4>
                <p class="mb-0 small opacity-75">
                    Save a snapshot of visitor records and gate logs so you can keep an offline copy anytime.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <form method="POST" action="audit_logs.php?view=backups" class="m-0">
                    <input type="hidden" name="backup_action" value="create_backup">
                    <button type="submit" class="btn btn-success fw-semibold px-3 py-2 rounded-3 border border-light border-opacity-25">
                        <i class="fa-solid fa-database me-2"></i>Back up now
                    </button>
                </form>
                <a href="audit_logs.php?view=backups&action=download_backup" class="btn btn-light fw-semibold px-3 py-2 rounded-3 text-dark">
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

        <div class="card-audit mb-4">
            <div class="px-4 py-3 bg-white border-bottom">
                <h6 class="mb-0 fw-bold text-dark">Saved backups</h6>
            </div>

            <div class="table-responsive">
                <table class="table audit-table mb-0">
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
                                <td colspan="4" class="text-center text-muted py-4">No saved backups yet. Click <strong>Back up now</strong> above to create one.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($paged_backups as $b): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold text-dark" style="font-size: 0.85rem;"><?= htmlspecialchars($b['name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.76rem;"><?= htmlspecialchars($b['sub_label']) ?></div>
                                    </td>
                                    <td class="text-nowrap text-muted small"><?= htmlspecialchars($b['created']) ?></td>
                                    <td class="text-nowrap text-muted small"><?= htmlspecialchars($b['size']) ?></td>
                                    <td class="text-nowrap text-end">
                                        <a href="audit_logs.php?download_file=<?= urlencode($b['name']) ?>" class="btn btn-outline-secondary btn-sm rounded-2 me-1">
                                            <i class="fa-solid fa-download me-1"></i>Download
                                        </a>
                                        <form method="POST" action="audit_logs.php?view=backups" class="d-inline" onsubmit="return confirm('Delete backup <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');">
                                            <input type="hidden" name="backup_action" value="delete_backup">
                                            <input type="hidden" name="filename" value="<?= htmlspecialchars($b['name']) ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm rounded-2">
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

            <div class="px-4 py-3 bg-white border-top d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2 small text-muted">
                <?php
                $bStart = $total_backups > 0 ? $b_offset + 1 : 0;
                $bEnd   = min($total_backups, $b_offset + count($paged_backups));
                ?>
                <div>Showing <strong class="text-dark"><?= $bStart ?>–<?= $bEnd ?></strong> of <strong class="text-dark"><?= $total_backups ?></strong> backups</div>
                <form method="GET" action="audit_logs.php" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="view" value="backups">
                    <span>Rows per page</span>
                    <select name="b_per_page" class="form-select form-select-sm" style="width: 72px;" onchange="this.form.submit()">
                        <?php foreach ([10, 20, 50] as $bOpt): ?>
                            <option value="<?= $bOpt ?>" <?= $backup_rows_per_page === $bOpt ? 'selected' : '' ?>><?= $bOpt ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
        </div>

        <div class="card-audit p-4">
            <h6 class="fw-bold text-dark mb-3">Upload a backup from your computer</h6>
            <form method="POST" action="audit_logs.php?view=backups" enctype="multipart/form-data">
                <input type="hidden" name="backup_action" value="upload_backup">
                <label class="form-label small fw-semibold text-muted">Backup file (.bak, .sql, .zip)</label>
                <div class="upload-dropzone mb-2">
                    <input type="file" name="backup_file" accept=".bak,.sql,.zip" class="form-control form-control-sm bg-white" required>
                </div>
                <div class="form-text small text-muted mb-3">Up to 8 MB. Uploaded files will appear in the saved backups list above.</div>
                <button type="submit" class="btn btn-outline-secondary btn-sm fw-semibold px-3 rounded-2">
                    <i class="fa-solid fa-upload me-1"></i>Upload backup
                </button>
            </form>
        </div>
    <?php endif; ?>
</div>

</body>
</html>
