<?php
ob_start();
session_start();

date_default_timezone_set('Asia/Manila');

require_once 'config.php';
require_once 'audit_helper.php';

if (isset($pdo) && $pdo instanceof PDO) {
    $pdo->exec("SET time_zone = '+08:00'");
}

// 1. Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// 2. Restrict access: Only admins can view the dashboard
if (($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: guard_scan.php");
    exit;
}

// Ensure restriction columns exist in visitors table (safe auto-migration)
try {
    $colCheck = $pdo->query("SHOW COLUMNS FROM visitors LIKE 'is_restricted'")->fetch();
    if (!$colCheck) {
        $pdo->exec("ALTER TABLE visitors 
                    ADD COLUMN is_restricted TINYINT(1) NOT NULL DEFAULT 0,
                    ADD COLUMN restriction_reason VARCHAR(255) DEFAULT NULL");
    }
} catch (PDOException $e) {
    // Ignore if already exists or handled manually
}

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Handle RESTRICT Visitor (Campus Watchlist / Entry Restriction)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restrict_visitor') {
    $visitor_id = trim($_POST['visitor_id'] ?? '');
    $reason     = trim($_POST['restriction_reason'] ?? '');

    if ($visitor_id === '' || $reason === '') {
        $_SESSION['flash_error'] = "Please provide a valid reason for restricting this visitor.";
    } else {
        $v_stmt = $pdo->prepare("SELECT full_name FROM visitors WHERE visitor_id = ? LIMIT 1");
        $v_stmt->execute([$visitor_id]);
        $v_row = $v_stmt->fetch(PDO::FETCH_ASSOC);

        if ($v_row) {
            $stmt = $pdo->prepare("UPDATE visitors SET is_restricted = 1, restriction_reason = ? WHERE visitor_id = ?");
            if ($stmt->execute([$reason, $visitor_id])) {
                logAuditEvent(
                    $pdo,
                    'ADMIN_RESTRICT_VISITOR',
                    "Restricted visitor {$v_row['full_name']} ({$visitor_id}). Reason: {$reason}"
                );
                $_SESSION['flash_success'] = "Visitor {$v_row['full_name']} ({$visitor_id}) has been restricted from campus entry.";
            } else {
                $_SESSION['flash_error'] = "Failed to restrict visitor.";
            }
        }
    }

    ob_end_clean();
    header("Location: index.php");
    exit;
}

// Handle UNRESTRICT Visitor (Lift Campus Restriction)
if (isset($_GET['unrestrict_visitor_id'])) {
    $unrestrict_vid = trim($_GET['unrestrict_visitor_id']);

    $v_stmt = $pdo->prepare("SELECT full_name FROM visitors WHERE visitor_id = ? LIMIT 1");
    $v_stmt->execute([$unrestrict_vid]);
    $v_row = $v_stmt->fetch(PDO::FETCH_ASSOC);

    if ($v_row) {
        $stmt = $pdo->prepare("UPDATE visitors SET is_restricted = 0, restriction_reason = NULL WHERE visitor_id = ?");
        if ($stmt->execute([$unrestrict_vid])) {
            logAuditEvent(
                $pdo,
                'ADMIN_UNRESTRICT_VISITOR',
                "Lifted campus restriction for visitor {$v_row['full_name']} ({$unrestrict_vid})."
            );
            $_SESSION['flash_success'] = "Campus restriction lifted for {$v_row['full_name']} ({$unrestrict_vid}).";
        }
    }

    ob_end_clean();
    header("Location: index.php");
    exit;
}

// Admin is not allowed to check out visitors from the dashboard
if (isset($_GET['logout_id'])) {
    $_SESSION['flash_error'] = "Visitor check-out is not allowed for admin.";
    ob_end_clean();
    header("Location: index.php");
    exit;
}

// Search, filter & pagination inputs
$search        = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status_filter'] ?? '');
$per_page      = (int)($_GET['per_page'] ?? 10);
if (!in_array($per_page, [10, 15, 25, 50], true)) {
    $per_page = 10;
}
$page = max(1, (int)($_GET['page'] ?? 1));

$total_registered = (int)$pdo->query("SELECT COUNT(*) FROM visitors")->fetchColumn();
$currently_inside = (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs WHERE status = 'Inside'")->fetchColumn();

// Build query with latest log per visitor to avoid duplicate rows & excessive memory usage
$baseFrom = "FROM visitors v 
             LEFT JOIN visitor_logs l ON l.id = (
                 SELECT l2.id
                 FROM visitor_logs l2
                 WHERE l2.visitor_id = v.visitor_id
                 ORDER BY l2.id DESC
                 LIMIT 1
             )
             WHERE 1=1";

$params = [];

if ($search !== '') {
    $baseFrom .= " AND (v.full_name LIKE ? OR v.visitor_id LIKE ? OR v.office_to_visit LIKE ? OR v.purpose LIKE ?)";
    $like      = "%$search%";
    $params[]  = $like;
    $params[]  = $like;
    $params[]  = $like;
    $params[]  = $like;
}

if ($status_filter === 'Inside') {
    $baseFrom .= " AND l.status = 'Inside'";
} elseif ($status_filter === 'Checked Out') {
    $baseFrom .= " AND l.status = 'Checked Out'";
} elseif ($status_filter === 'Registered Only') {
    $baseFrom .= " AND l.status IS NULL AND COALESCE(v.is_restricted, 0) = 0";
} elseif ($status_filter === 'Restricted') {
    $baseFrom .= " AND COALESCE(v.is_restricted, 0) = 1";
}

$countStmt = $pdo->prepare("SELECT COUNT(*) {$baseFrom}");
$countStmt->execute($params);
$total_entries = (int)$countStmt->fetchColumn();
$total_pages   = max(1, (int)ceil($total_entries / $per_page));
if ($page > $total_pages) {
    $page = $total_pages;
}
$offset = ($page - 1) * $per_page;

$query = "SELECT v.visitor_id, v.full_name, v.contact_no, v.address, v.sex, v.email, v.profile_pic, 
                 v.office_to_visit, v.purpose, COALESCE(v.is_restricted, 0) AS is_restricted, v.restriction_reason,
                 l.id AS log_id, l.check_in, l.check_out, l.status 
          {$baseFrom}
          ORDER BY v.id DESC
          LIMIT {$per_page} OFFSET {$offset}";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

function buildDashboardUrl(array $overrides = []): string
{
    $base = [
        'search'        => $_GET['search'] ?? '',
        'status_filter' => $_GET['status_filter'] ?? '',
        'per_page'      => $_GET['per_page'] ?? 10,
        'page'          => $_GET['page'] ?? 1,
    ];
    foreach ($overrides as $k => $v) {
        $base[$k] = $v;
    }
    $queryStr = http_build_query(array_filter($base, fn($v) => $v !== '' && $v !== null));
    return 'index.php' . ($queryStr !== '' ? '?' . $queryStr : '');
}

// Clean SVG avatar fallback if photo is missing
$default_avatar = 'data:image/svg+xml;utf8,' . rawurlencode(
    '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80" viewBox="0 0 80 80">' .
    '<rect width="80" height="80" rx="40" fill="#e9f2ed"/>' .
    '<circle cx="40" cy="30" r="14" fill="#6c8b7b"/>' .
    '<path d="M16 70c2-14 14-20 24-20s22 6 24 20" fill="#6c8b7b"/>' .
    '</svg>'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU Visitor System - Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vsu-green: #0f5132;
            --vsu-soft: #eef5f1;
            --bg-color: #f6f8f7;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: #1f2937;
            margin: 0;
            overflow-x: hidden;
        }

        .navbar-vsu {
            background-color: var(--vsu-green);
        }

        .navbar-vsu .nav-link {
            color: rgba(255, 255, 255, 0.85);
            font-weight: 500;
            padding: 0.45rem 0.75rem;
            border-radius: 8px;
            transition: background-color 0.15s ease, color 0.15s ease;
        }

        .navbar-vsu .nav-link:hover {
            color: #fff;
            background-color: rgba(255, 255, 255, 0.1);
        }

        .stat-card {
            background: #ffffff;
            border: 1px solid #e5e9e7;
            border-radius: 14px;
            padding: 1.15rem 1.35rem;
            box-shadow: 0 2px 8px rgba(15, 81, 50, 0.04);
        }

        .stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            flex-shrink: 0;
        }

        .main-card {
            background: #ffffff;
            border: 1px solid #e5e9e7;
            border-radius: 16px;
            box-shadow: 0 4px 16px rgba(15, 81, 50, 0.04);
            overflow: hidden;
        }

        .section-divider {
            border: 0;
            border-top: 1px solid #e5e9e7;
            margin: 0;
        }

        .directory-table {
            min-width: 780px;
        }

        .table thead th {
            background-color: #f8faf9;
            color: #4b5563;
            font-weight: 600;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            border-bottom: 1px solid #e5e9e7;
            padding: 0.85rem 0.75rem;
        }

        .table tbody td {
            padding: 0.8rem 0.75rem;
            border-bottom: 1px solid #edf0ef;
        }

        .table tbody tr:last-child td {
            border-bottom: none;
        }

        .row-restricted {
            background-color: #fff8f8 !important;
        }

        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
            line-height: 1.2;
            white-space: nowrap;
        }

        .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            display: inline-block;
        }

        .pill-restricted {
            background-color: #fdecea;
            color: #b02a37;
            border: 1px solid #f5c2c7;
        }
        .pill-restricted .status-dot {
            background-color: #dc3545;
        }

        .pill-inside {
            background-color: #e8f5ee;
            color: #157347;
            border: 1px solid #b7e1c8;
        }
        .pill-inside .status-dot {
            background-color: #198754;
        }

        .pill-checked-out {
            background-color: #f1f3f5;
            color: #495057;
            border: 1px solid #dee2e6;
        }
        .pill-checked-out .status-dot {
            background-color: #6c757d;
        }

        .pill-registered {
            background-color: #fff8e6;
            color: #8a5a00;
            border: 1px solid #ffe5a3;
        }
        .pill-registered .status-dot {
            background-color: #e0a800;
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

        .btn-ghost {
            background: transparent;
            border: 1px solid #dee2e6;
            color: #495057;
        }

        .btn-ghost:hover {
            background: #f1f3f5;
            color: #212529;
        }

        .search-box-wrap {
            width: 240px;
        }

        .status-select-wrap {
            width: 150px;
        }

        @media (max-width: 575.98px) {
            .filter-form {
                flex-direction: column;
                align-items: stretch !important;
                width: 100%;
            }
            .search-box-wrap,
            .status-select-wrap {
                width: 100% !important;
            }
            .toolbar-actions {
                width: 100%;
                justify-content: flex-end;
            }
        }

        @media print {
            .no-print { display: none !important; }
            body { background-color: #fff !important; }
            .main-card { border: none !important; box-shadow: none !important; }
            .directory-table { min-width: 0 !important; }
        }
    </style>
</head>
<body>

<!-- MINIMALIST TOP NAVIGATION -->
<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-4 no-print">
  <div class="container">
    <a class="navbar-brand fw-bold fs-6" href="index.php">
        <i class="fa-solid fa-university text-warning me-2"></i>VSU Visitor System
    </a>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#adminNavbar" aria-controls="adminNavbar" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="adminNavbar">
        <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-1 mt-2 mt-lg-0 small">
            <li class="nav-item"><a class="nav-link" href="admin_gate_logs.php">Gate Logs</a></li>
            <li class="nav-item"><a class="nav-link" href="visitor_records.php">QR Directory</a></li>
            <li class="nav-item"><a class="nav-link" href="manage_guards.php">Guards</a></li>
            <li class="nav-item"><a class="nav-link" href="audit_logs.php">Audit &amp; Backups</a></li>
            <li class="nav-item ms-lg-2 my-1 my-lg-0">
                <a href="register.php" class="btn btn-warning btn-sm fw-semibold text-dark px-3 rounded-3">
                    <i class="fa-solid fa-plus me-1"></i>Register
                </a>
            </li>
            <li class="nav-item dropdown ms-lg-1">
                <a class="nav-link dropdown-toggle fw-semibold text-white" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="fa-solid fa-user-shield text-warning me-1"></i>Admin
                </a>
                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0 small">
                    <li>
                        <a class="dropdown-item text-danger" href="logout.php" onclick="return confirm('Are you sure you want to log out?');">
                            <i class="fa-solid fa-right-from-bracket me-2"></i>Logout
                        </a>
                    </li>
                </ul>
            </li>
        </ul>
    </div>
  </div>
</nav>

<div class="container mb-5 px-3 px-sm-4">
    <div class="d-none d-print-block text-center mb-4">
        <h3 class="fw-bold mb-0">VISAYAS STATE UNIVERSITY</h3>
        <p class="text-muted">Visitor Log Summary &amp; Official Report</p>
        <hr>
    </div>

    <?php if ($flash_success): ?>
        <div class="alert alert-success alert-dismissible fade show no-print small border-0 shadow-sm rounded-3" role="alert">
            <i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($flash_success) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
        <div class="alert alert-danger alert-dismissible fade show no-print small border-0 shadow-sm rounded-3" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($flash_error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- SOFT MINIMALIST METRIC CARDS -->
    <div class="row g-3 mb-4 no-print">
        <div class="col-12 col-md-6">
            <div class="stat-card d-flex justify-content-between align-items-center gap-3">
                <div>
                    <div class="text-muted small mb-1">Total Registered Visitors</div>
                    <h3 class="fw-bold mb-0 text-dark"><?= $total_registered ?></h3>
                </div>
                <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                    <i class="fa-solid fa-users"></i>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6">
            <div class="stat-card d-flex justify-content-between align-items-center gap-3">
                <div>
                    <div class="text-muted small mb-1">Visitors Currently Inside Campus</div>
                    <h3 class="fw-bold mb-0 text-success"><?= $currently_inside ?></h3>
                </div>
                <div class="stat-icon bg-success bg-opacity-10 text-success">
                    <i class="fa-solid fa-building-user"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- VISITOR DIRECTORY TABLE -->
    <div class="main-card mb-4">
        <div class="bg-white py-3 px-3 px-sm-4 d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
            <h5 class="mb-0 fw-semibold text-dark fs-6">
                Visitor Directory
            </h5>

            <!-- Minimalist Search, Auto-Filter & Print -->
            <div class="d-flex flex-column flex-sm-row align-items-stretch align-items-sm-center gap-2 no-print w-100 w-lg-auto justify-content-lg-end">
                <form method="GET" action="index.php" id="visitorFilterForm" class="d-flex align-items-center gap-2 filter-form">
                    <input type="hidden" name="per_page" value="<?= $per_page ?>">
                    <div class="input-group input-group-sm flex-nowrap search-box-wrap">
                        <span class="input-group-text bg-white border-end-0 text-muted"><i class="fa-solid fa-magnifying-glass"></i></span>
                        <input type="text" id="visitorSearchInput" name="search" class="form-control border-start-0" placeholder="Search name, ID, office, purpose..." value="<?= htmlspecialchars($search) ?>" autocomplete="off">
                    </div>
                    <select name="status_filter" class="form-select form-select-sm rounded-3 status-select-wrap" onchange="this.form.submit()">
                        <option value="">All Status</option>
                        <option value="Inside" <?= $status_filter === 'Inside' ? 'selected' : '' ?>>Inside</option>
                        <option value="Checked Out" <?= $status_filter === 'Checked Out' ? 'selected' : '' ?>>Checked Out</option>
                        <option value="Registered Only" <?= $status_filter === 'Registered Only' ? 'selected' : '' ?>>Registered Only</option>
                        <option value="Restricted" <?= $status_filter === 'Restricted' ? 'selected' : '' ?>>Restricted</option>
                    </select>
                </form>

                <div class="d-flex align-items-center gap-2 toolbar-actions">
                    <?php if ($search !== '' || $status_filter !== ''): ?>
                        <a href="index.php" class="btn btn-ghost btn-sm rounded-3" title="Reset Filters">
                            <i class="fa-solid fa-xmark"></i>
                        </a>
                    <?php endif; ?>
                    <button type="button" onclick="window.print()" class="btn btn-ghost btn-sm rounded-3" title="Print Report">
                        <i class="fa-solid fa-print"></i>
                    </button>
                </div>
            </div>
        </div>

        <hr class="section-divider">

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 directory-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Visitor</th>
                        <th class="text-nowrap">Visitor ID</th>
                        <th class="text-nowrap">Office Visited</th>
                        <th>Purpose</th>
                        <th class="text-nowrap">Last Check-In</th>
                        <th>Status</th>
                        <th class="no-print text-end text-nowrap">Action</th>
                    </tr>
                </thead>
                <tbody class="small">
                    <?php if (count($logs) > 0): ?>
                        <?php 
                        $no = $offset + 1;
                        foreach ($logs as $log): 
                            $raw_pic = (string)($log['profile_pic'] ?? '');
                            $pic = $default_avatar;

                            if (strpos($raw_pic, 'data:image/') === 0) {
                                if (strlen($raw_pic) <= 1500000) {
                                    $pic = $raw_pic;
                                }
                            } elseif ($raw_pic !== '') {
                                $pic_path = (strpos($raw_pic, 'uploads/') === 0) ? $raw_pic : "uploads/" . $raw_pic;
                                if (file_exists($pic_path)) {
                                    $pic = $pic_path;
                                }
                            }

                            $is_restricted = ((int)($log['is_restricted'] ?? 0) === 1);
                        ?>
                        <tr class="<?= $is_restricted ? 'row-restricted' : '' ?>">
                            <td class="text-muted"><?= $no++ ?></td>
                            <td class="text-nowrap">
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?= htmlspecialchars($pic) ?>" class="rounded-circle border" width="34" height="34" style="object-fit: cover;">
                                    <span class="fw-semibold text-dark"><?= htmlspecialchars($log['full_name']) ?></span>
                                </div>
                            </td>
                            <td class="font-monospace text-muted text-nowrap"><?= htmlspecialchars($log['visitor_id']) ?></td>
                            <td><?= htmlspecialchars($log['office_to_visit']) ?></td>
                            <td class="text-muted"><?= htmlspecialchars($log['purpose']) ?></td>
                            <td class="text-nowrap">
                                <?= $log['check_in'] ? htmlspecialchars($log['check_in']) : '<span class="text-muted fst-italic">Not yet checked in</span>' ?>
                            </td>
                            <td class="text-nowrap">
                                <?php if ($is_restricted): ?>
                                    <span class="status-pill pill-restricted"><span class="status-dot"></span>Restricted</span>
                                <?php elseif ($log['status'] === 'Inside'): ?>
                                    <span class="status-pill pill-inside"><span class="status-dot"></span>Inside</span>
                                <?php elseif ($log['status'] === 'Checked Out'): ?>
                                    <span class="status-pill pill-checked-out"><span class="status-dot"></span>Checked Out</span>
                                <?php else: ?>
                                    <span class="status-pill pill-registered"><span class="status-dot"></span>Registered Only</span>
                                <?php endif; ?>
                            </td>
                            <td class="no-print text-end text-nowrap">
                                <button type="button"
                                        class="btn btn-ghost btn-sm rounded-3 me-1 btn-view-profile"
                                        data-bs-toggle="modal"
                                        data-bs-target="#viewProfileModal"
                                        data-pic="<?= htmlspecialchars($pic, ENT_QUOTES) ?>"
                                        data-name="<?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>"
                                        data-id="<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>"
                                        data-restricted="<?= $is_restricted ? '1' : '0' ?>"
                                        data-reason="<?= htmlspecialchars($log['restriction_reason'] ?? 'Flagged by Administrator', ENT_QUOTES) ?>"
                                        data-contact="<?= htmlspecialchars($log['contact_no'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-email="<?= htmlspecialchars($log['email'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-sex="<?= htmlspecialchars($log['sex'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-address="<?= htmlspecialchars($log['address'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-office="<?= htmlspecialchars($log['office_to_visit'], ENT_QUOTES) ?>"
                                        data-purpose="<?= htmlspecialchars($log['purpose'], ENT_QUOTES) ?>"
                                        title="View Profile">
                                    <i class="fa-regular fa-eye"></i>
                                </button>

                                <?php if ($is_restricted): ?>
                                    <a href="index.php?unrestrict_visitor_id=<?= urlencode($log['visitor_id']) ?>"
                                       class="btn btn-outline-success btn-sm rounded-3"
                                       title="Lift Campus Restriction"
                                       onclick="return confirm('Lift campus restriction for <?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?> (<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>)?');">
                                        Unrestrict
                                    </a>
                                <?php else: ?>
                                    <button type="button"
                                            class="btn btn-outline-danger btn-sm rounded-3 btn-restrict-visitor"
                                            data-bs-toggle="modal"
                                            data-bs-target="#restrictVisitorModal"
                                            data-id="<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>"
                                            data-name="<?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>"
                                            title="Restrict Visitor">
                                        Restrict
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="8" class="text-center p-4 text-muted">No visitor records found.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <hr class="section-divider no-print">

        <!-- PAGINATION FOOTER -->
        <div class="px-3 px-sm-4 py-3 bg-white d-flex flex-column flex-md-row justify-content-between align-items-center gap-3 small text-muted no-print">
            <?php
            $startEntry = $total_entries > 0 ? $offset + 1 : 0;
            $endEntry   = min($total_entries, $offset + count($logs));
            ?>
            <div>
                Showing <strong class="text-dark"><?= $startEntry ?>–<?= $endEntry ?></strong> of <strong class="text-dark"><?= $total_entries ?></strong> entries
            </div>

            <div class="d-flex flex-wrap justify-content-center align-items-center gap-3">
                <form method="GET" action="index.php" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
                    <input type="hidden" name="status_filter" value="<?= htmlspecialchars($status_filter) ?>">
                    <span>Rows per page</span>
                    <select name="per_page" class="form-select form-select-sm" style="width: 72px;" onchange="this.form.submit()">
                        <?php foreach ([10, 15, 25, 50] as $opt): ?>
                            <option value="<?= $opt ?>" <?= $per_page === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>

                <div class="d-flex align-items-center gap-1">
                    <a href="<?= htmlspecialchars(buildDashboardUrl(['page' => max(1, $page - 1)])) ?>" class="page-btn <?= $page <= 1 ? 'disabled' : '' ?>" aria-label="Previous page">
                        <i class="fa-solid fa-chevron-left" style="font-size: 0.7rem;"></i>
                    </a>
                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                        <?php if ($p === 1 || $p === $total_pages || ($p >= $page - 1 && $p <= $page + 1)): ?>
                            <a href="<?= htmlspecialchars(buildDashboardUrl(['page' => $p])) ?>" class="page-btn <?= $p === $page ? 'active-page' : '' ?>"><?= $p ?></a>
                        <?php elseif ($p === 2 && $page > 3): ?>
                            <span class="px-1">...</span>
                        <?php elseif ($p === $total_pages - 1 && $page < $total_pages - 2): ?>
                            <span class="px-1">...</span>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <a href="<?= htmlspecialchars(buildDashboardUrl(['page' => min($total_pages, $page + 1)])) ?>" class="page-btn <?= $page >= $total_pages ? 'disabled' : '' ?>" aria-label="Next page">
                        <i class="fa-solid fa-chevron-right" style="font-size: 0.7rem;"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- SHARED VISITOR PROFILE MODAL -->
<div class="modal fade" id="viewProfileModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow">
      <div class="modal-header bg-success text-white" id="profileModalHeader">
        <h6 class="modal-title fw-semibold"><i class="fa-solid fa-id-card me-2"></i>Visitor Profile Details</h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body text-center p-4">
          <img src="<?= htmlspecialchars($default_avatar) ?>" id="profileModalPic" class="rounded-circle border mb-3 shadow-sm" width="96" height="96" style="object-fit: cover;">
          <h5 class="fw-bold mb-1" id="profileModalName"></h5>
          <p class="text-muted font-monospace small mb-3" id="profileModalId"></p>

          <div class="alert alert-danger py-2 px-3 small text-start mb-3 d-none" id="profileModalRestrictedAlert">
              <strong><i class="fa-solid fa-ban me-1"></i>Campus Entry Restricted:</strong>
              <span id="profileModalReason"></span>
          </div>

          <ul class="list-group list-group-flush text-start small">
              <li class="list-group-item"><strong>Contact Number:</strong> <span id="profileModalContact"></span></li>
              <li class="list-group-item"><strong>Email Address:</strong> <span id="profileModalEmail"></span></li>
              <li class="list-group-item"><strong>Sex:</strong> <span id="profileModalSex"></span></li>
              <li class="list-group-item"><strong>Address:</strong> <span id="profileModalAddress"></span></li>
              <li class="list-group-item"><strong>Office to Visit:</strong> <span id="profileModalOffice"></span></li>
              <li class="list-group-item"><strong>Purpose:</strong> <span id="profileModalPurpose"></span></li>
          </ul>
      </div>
      <div class="modal-footer border-top-0">
        <button type="button" class="btn btn-light btn-sm border" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- RESTRICT VISITOR MODAL -->
<div class="modal fade" id="restrictVisitorModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" action="index.php" class="modal-content border-0 shadow">
      <div class="modal-header bg-danger text-white">
        <h6 class="modal-title fw-semibold"><i class="fa-solid fa-ban me-2"></i>Restrict Visitor Access</h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body small">
          <input type="hidden" name="action" value="restrict_visitor">
          <input type="hidden" name="visitor_id" id="restrictVisitorIdHidden">

          <div class="alert alert-warning py-2 px-3 small mb-3">
              <i class="fa-solid fa-triangle-exclamation me-1"></i>
              Restricting this visitor preserves their historical log while flagging their account as restricted from campus entry.
          </div>

          <div class="mb-2">
              <label class="form-label fw-semibold">Visitor Name</label>
              <input type="text" id="restrictVisitorNameDisplay" class="form-control form-control-sm fw-semibold" disabled>
          </div>
          <div class="mb-2">
              <label class="form-label fw-semibold">Visitor ID</label>
              <input type="text" id="restrictVisitorIdDisplay" class="form-control form-control-sm font-monospace" disabled>
          </div>
          <div class="mb-2">
              <label class="form-label fw-semibold">Reason for Restriction <span class="text-danger">*</span></label>
              <select class="form-select form-select-sm mb-2" id="restrictReasonPreset">
                  <option value="">-- Select common reason or type below --</option>
                  <option value="Invalid or falsified identification details">Invalid or falsified identification details</option>
                  <option value="Violation of campus security policy">Violation of campus security policy</option>
                  <option value="Unauthorized entry / unverified appointment">Unauthorized entry / unverified appointment</option>
                  <option value="Disruptive behavior on campus premises">Disruptive behavior on campus premises</option>
              </select>
              <textarea name="restriction_reason" id="restrictReasonInput" class="form-control form-control-sm" rows="2" placeholder="Enter official reason for restricting this visitor..." required></textarea>
          </div>
      </div>
      <div class="modal-footer border-top-0">
        <button type="button" class="btn btn-light btn-sm border" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-danger btn-sm fw-semibold">
            Confirm Restriction
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Bootstrap JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const searchInput = document.getElementById('visitorSearchInput');
    const filterForm  = document.getElementById('visitorFilterForm');
    if (searchInput && filterForm) {
        let searchTimer = null;
        searchInput.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                filterForm.submit();
            }, 350);
        });
    }

    const presetSelect = document.getElementById('restrictReasonPreset');
    const reasonInput  = document.getElementById('restrictReasonInput');

    if (presetSelect && reasonInput) {
        presetSelect.addEventListener('change', function () {
            if (this.value) {
                reasonInput.value = this.value;
            }
        });
    }

    document.querySelectorAll('.btn-restrict-visitor').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const vid  = this.getAttribute('data-id') || '';
            const name = this.getAttribute('data-name') || '';
            document.getElementById('restrictVisitorIdHidden').value = vid;
            document.getElementById('restrictVisitorIdDisplay').value = vid;
            document.getElementById('restrictVisitorNameDisplay').value = name;
            if (presetSelect) presetSelect.value = '';
            if (reasonInput) reasonInput.value = '';
        });
    });

    document.querySelectorAll('.btn-view-profile').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const isRestricted = this.getAttribute('data-restricted') === '1';
            const header = document.getElementById('profileModalHeader');
            const alertBox = document.getElementById('profileModalRestrictedAlert');

            if (header) {
                header.classList.toggle('bg-danger', isRestricted);
                header.classList.toggle('bg-success', !isRestricted);
            }
            if (alertBox) {
                alertBox.classList.toggle('d-none', !isRestricted);
            }

            document.getElementById('profileModalPic').src = this.getAttribute('data-pic') || '';
            document.getElementById('profileModalName').textContent = this.getAttribute('data-name') || '';
            document.getElementById('profileModalId').textContent = this.getAttribute('data-id') || '';
            document.getElementById('profileModalReason').textContent = this.getAttribute('data-reason') || '';
            document.getElementById('profileModalContact').textContent = this.getAttribute('data-contact') || 'N/A';
            document.getElementById('profileModalEmail').textContent = this.getAttribute('data-email') || 'N/A';
            document.getElementById('profileModalSex').textContent = this.getAttribute('data-sex') || 'N/A';
            document.getElementById('profileModalAddress').textContent = this.getAttribute('data-address') || 'N/A';
            document.getElementById('profileModalOffice').textContent = this.getAttribute('data-office') || '';
            document.getElementById('profileModalPurpose').textContent = this.getAttribute('data-purpose') || '';
        });
    });
});
</script>
</body>
</html>
