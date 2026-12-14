<?php
ob_start();
session_start();

require_once __DIR__ . '/file_backup_helper.php';
require_once __DIR__ . '/restore_handler.php';

// 1. Restrict access strictly to logged-in admins
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (strtolower(trim((string)($_SESSION['role'] ?? ''))) !== 'admin') {
    header('Location: guard_scan.php');
    exit;
}

$username  = trim((string)($_SESSION['username'] ?? 'admin'));
$role      = 'admin';
$backupDir = getBackupFolder();

$flashSuccess = $_SESSION['sec_flash_success'] ?? '';
$flashError   = $_SESSION['sec_flash_error'] ?? '';
unset($_SESSION['sec_flash_success'], $_SESSION['sec_flash_error']);

// 2. Handle POST actions (file-based records & history only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $secAction = trim((string)($_POST['sec_action'] ?? ''));

    if ($secAction === 'backup_now') {
        $res = createFileBackup($username, $role);
        if ($res['ok']) {
            $_SESSION['sec_flash_success'] = $res['message'];
        } else {
            $_SESSION['sec_flash_error'] = $res['message'];
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: admin_security.php');
        exit;
    }

    if ($secAction === 'restore_backup') {
        $res = handleAdminBackupRestore();
        if ($res['ok']) {
            $_SESSION['sec_flash_success'] = $res['message'];
        } else {
            $_SESSION['sec_flash_error'] = $res['message'];
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: admin_security.php');
        exit;
    }

    if ($secAction === 'delete_backup') {
        $safeName = basename(trim((string)($_POST['filename'] ?? '')));
        $target   = $backupDir . '/' . $safeName;

        if ($safeName !== '' && is_file($target) && @unlink($target)) {
            appendFileAudit($username, $role, 'SECURITY_BACKUP_DELETED', "Deleted backup file {$safeName}.");
            $_SESSION['sec_flash_success'] = "Deleted backup file: {$safeName}";
        } else {
            $_SESSION['sec_flash_error'] = 'Unable to delete the selected backup file.';
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: admin_security.php');
        exit;
    }

    if ($secAction === 'upload_backup' && isset($_FILES['backup_file'])) {
        $file = $_FILES['backup_file'];

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $origName = basename((string)$file['name']);
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $maxBytes = 8 * 1024 * 1024; // 8 MB

            if (!in_array($ext, ['bak', 'json'], true)) {
                $_SESSION['sec_flash_error'] = 'Only .bak and .json backup files are allowed.';
            } elseif (($file['size'] ?? 0) > $maxBytes) {
                $_SESSION['sec_flash_error'] = 'Backup file exceeds the 8 MB limit.';
            } else {
                $cleanName = preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
                $destPath  = $backupDir . '/' . $cleanName;

                if (move_uploaded_file($file['tmp_name'], $destPath)) {
                    appendFileAudit($username, $role, 'SECURITY_BACKUP_UPLOADED', "Uploaded backup file {$cleanName}.");
                    $_SESSION['sec_flash_success'] = "Uploaded backup file: {$cleanName}";
                } else {
                    $_SESSION['sec_flash_error'] = 'Failed to upload backup file.';
                }
            }
        } else {
            $_SESSION['sec_flash_error'] = 'Please choose a valid backup file to upload.';
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: admin_security.php');
        exit;
    }
}

// 3. Handle file download requests
if (isset($_GET['download'])) {
    $safeName = basename(trim((string)$_GET['download']));
    $target   = $backupDir . '/' . $safeName;

    if ($safeName !== '' && is_file($target)) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . filesize($target));
        readfile($target);
        exit;
    }
}

if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    $exportJson = buildRecordsAndHistoryExportJson();
    appendFileAudit($username, $role, 'SECURITY_BACKUP_EXPORT', 'Exported records and history snapshot.');

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="vsu_vms_backup_' . date('Y-m-d_His') . '.json"');
    echo $exportJson;
    exit;
}

// 4. Load saved backup files for display
$savedBackups = [];
foreach (scandir($backupDir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }

    $fullPath = $backupDir . '/' . $entry;
    if (is_file($fullPath)) {
        $savedBackups[] = [
            'name'    => $entry,
            'created' => date('M d, Y h:i A', filemtime($fullPath)),
            'size'    => number_format(filesize($fullPath) / 1024, 1) . ' KB',
            'ts'      => filemtime($fullPath),
        ];
    }
}

usort($savedBackups, fn($a, $b) => $b['ts'] <=> $a['ts']);

$lastBackup  = count($savedBackups) > 0 ? date('M d, h:i A', $savedBackups[0]['ts']) : 'None yet';
$filesStored = count($savedBackups);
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
        :root {
            --vsu-green: #0f5132;
            --bg-color: #f3f6f4;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            overflow-x: hidden;
        }

        .navbar-vsu {
            background-color: var(--vsu-green);
        }

        .hero-br {
            background: linear-gradient(90deg, #0f5132 0%, #196f46 100%);
            border-radius: 16px;
            color: #ffffff;
        }

        .card-br {
            background-color: #ffffff;
            border: 1px solid #e5e9e7;
            border-radius: 16px;
            box-shadow: 0 4px 16px rgba(15, 81, 50, 0.04);
        }

        .section-divider {
            border: 0;
            border-top: 1px solid #e5e9e7;
            margin: 0;
        }
    </style>
</head>
<body>

    <!-- Top Navigation Bar -->
    <nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4">
        <div class="container">
            <a class="navbar-brand fw-bold fs-6" href="index.php">
                <i class="fa-solid fa-university text-warning me-2"></i>VSU Visitor System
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
        <!-- Combined Backup & Recovery Button -->
        <div class="mb-3">
            <a href="admin_security.php" class="btn btn-success btn-sm fw-semibold px-3 py-2 rounded-3">
                <i class="fa-solid fa-database me-1"></i>Backup &amp; Recovery
            </a>
        </div>

        <!-- Flash Messages -->
        <?php if ($flashSuccess !== ''): ?>
            <div class="alert alert-success alert-dismissible fade show small border-0 shadow-sm rounded-3" role="alert">
                <i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($flashSuccess) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($flashError !== ''): ?>
            <div class="alert alert-danger alert-dismissible fade show small border-0 shadow-sm rounded-3" role="alert">
                <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($flashError) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Backup & Recovery Header Banner -->
        <div class="hero-br p-4 mb-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 shadow-sm">
            <div>
                <h4 class="fw-bold mb-1">Backup &amp; Recovery</h4>
                <p class="mb-0 small opacity-75">
                    Save a snapshot of visitor records and history, and restore accidentally deleted entries anytime (Admin only).
                </p>
            </div>

            <div class="d-flex flex-wrap gap-2">
                <form method="POST" class="m-0">
                    <input type="hidden" name="sec_action" value="backup_now">
                    <button type="submit" class="btn btn-success border border-light border-opacity-50 fw-semibold px-3 py-2">
                        <i class="fa-solid fa-database me-1"></i>Back up now
                    </button>
                </form>
                <a href="admin_security.php?action=download_backup" class="btn btn-light fw-semibold px-3 py-2 text-dark">
                    <i class="fa-solid fa-download me-1"></i>Download Backup
                </a>
            </div>
        </div>

        <!-- Summary Cards -->
        <div class="row g-3 mb-4">
            <div class="col-12 col-md-6">
                <div class="card-br p-3">
                    <div class="text-muted small">Last backup</div>
                    <div class="fs-4 fw-bold mt-1 text-dark"><?= htmlspecialchars($lastBackup) ?></div>
                </div>
            </div>
            <div class="col-12 col-md-6">
                <div class="card-br p-3">
                    <div class="text-muted small">Files stored</div>
                    <div class="fs-4 fw-bold mt-1 text-dark"><?= $filesStored ?></div>
                </div>
            </div>
        </div>

        <!-- Saved Backups Table -->
        <div class="card-br mb-4 overflow-hidden">
            <div class="p-3 px-sm-4 fw-semibold text-dark">Saved backups</div>
            <hr class="section-divider">

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>FILE</th>
                            <th>CREATED</th>
                            <th>SIZE</th>
                            <th class="text-end">ACTIONS</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($savedBackups) > 0): ?>
                            <?php foreach ($savedBackups as $b): ?>
                                <tr>
                                    <td class="fw-semibold text-dark"><?= htmlspecialchars($b['name']) ?></td>
                                    <td class="text-nowrap"><?= htmlspecialchars($b['created']) ?></td>
                                    <td class="text-nowrap"><?= htmlspecialchars($b['size']) ?></td>
                                    <td class="text-end text-nowrap">
                                        <a
                                            href="admin_security.php?download=<?= urlencode($b['name']) ?>"
                                            class="btn btn-outline-secondary btn-sm me-1"
                                        >
                                            <i class="fa-solid fa-download me-1"></i>Download
                                        </a>

                                        <form
                                            method="POST"
                                            class="d-inline"
                                            onsubmit="return confirm('Restore any deleted records or history from <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');"
                                        >
                                            <input type="hidden" name="sec_action" value="restore_backup">
                                            <input type="hidden" name="filename" value="<?= htmlspecialchars($b['name'], ENT_QUOTES) ?>">
                                            <button type="submit" class="btn btn-outline-success btn-sm me-1">
                                                <i class="fa-solid fa-rotate-left me-1"></i>Restore
                                            </button>
                                        </form>

                                        <form
                                            method="POST"
                                            class="d-inline"
                                            onsubmit="return confirm('Delete backup file <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>?');"
                                        >
                                            <input type="hidden" name="sec_action" value="delete_backup">
                                            <input type="hidden" name="filename" value="<?= htmlspecialchars($b['name'], ENT_QUOTES) ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                                <i class="fa-regular fa-trash-can me-1"></i>Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center py-4 text-muted">
                                    No saved backups yet. Click <strong>Back up now</strong> above to create one.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Upload Backup Card -->
        <div class="card-br p-3 p-sm-4">
            <div class="fw-semibold mb-2 text-dark">Upload a backup from your computer</div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="sec_action" value="upload_backup">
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
