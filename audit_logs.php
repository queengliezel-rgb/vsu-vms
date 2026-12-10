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

$visitor_count = tableExists($pdo, 'visitors')
    ? (int)$pdo->query("SELECT COUNT(*) FROM visitors")->fetchColumn()
    : 0;

$log_count = tableExists($pdo, 'visitor_logs')
    ? (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs")->fetchColumn()
    : 0;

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
