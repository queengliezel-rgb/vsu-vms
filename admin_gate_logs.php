<?php
ob_start();
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

// 1. Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// 2. Restrict access: Only admins can view this report
if (($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: guard_scan.php");
    exit;
}

// Filters & pagination inputs
$search        = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status_filter'] ?? '');
$date_filter   = trim($_GET['date_filter'] ?? '');
$per_page      = (int)($_GET['per_page'] ?? 15);
if (!in_array($per_page, [10, 15, 25, 50, 100], true)) {
    $per_page = 15;
}
$page = max(1, (int)($_GET['page'] ?? 1));

// Summary Metrics
$today_visits     = (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs WHERE DATE(check_in) = CURDATE()")->fetchColumn();
$currently_inside = (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs WHERE status = 'Inside'")->fetchColumn();
$checked_out_all  = (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs WHERE status = 'Checked Out'")->fetchColumn();

// Base query for every individual visit entry (chronological gate log history)
$baseFrom = "FROM visitor_logs l
             INNER JOIN visitors v ON l.visitor_id = v.visitor_id
             WHERE 1=1";

$params = [];

if ($search !== '') {
    $baseFrom .= " AND (v.full_name LIKE ? OR l.visitor_id LIKE ? OR v.office_to_visit LIKE ? OR v.purpose LIKE ?)";
    $like      = "%$search%";
    $params[]  = $like;
    $params[]  = $like;
    $params[]  = $like;
    $params[]  = $like;
}

if ($status_filter === 'Inside' || $status_filter === 'Checked Out') {
    $baseFrom .= " AND l.status = ?";
    $params[]  = $status_filter;
}

if ($date_filter !== '') {
    $baseFrom .= " AND DATE(l.check_in) = ?";
    $params[]  = $date_filter;
}

$countStmt = $pdo->prepare("SELECT COUNT(*) {$baseFrom}");
$countStmt->execute($params);
$total_entries = (int)$countStmt->fetchColumn();
$total_pages   = max(1, (int)ceil($total_entries / $per_page));
if ($page > $total_pages) {
    $page = $total_pages;
}
$offset = ($page - 1) * $per_page;

$query = "SELECT l.id AS log_id, l.visitor_id, l.check_in, l.check_out, l.status,
                 v.full_name, v.contact_no, v.email, v.sex, v.address,
                 v.office_to_visit, v.purpose, v.profile_pic,
                 COALESCE(v.is_restricted, 0) AS is_restricted, v.restriction_reason
          {$baseFrom}
          ORDER BY l.check_in DESC, l.id DESC
          LIMIT {$per_page} OFFSET {$offset}";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$visit_logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

function buildGateLogsUrl(array $overrides = []): string
{
    $base = [
        'search'        => $_GET['search'] ?? '',
        'status_filter' => $_GET['status_filter'] ?? '',
        'date_filter'   => $_GET['date_filter'] ?? '',
        'per_page'      => $_GET['per_page'] ?? 15,
        'page'          => $_GET['page'] ?? 1,
    ];
    foreach ($overrides as $k => $v) {
        $base[$k] = $v;
    }
    $queryStr = http_build_query(array_filter($base, fn($v) => $v !== '' && $v !== null));
    return 'admin_gate_logs.php' . ($queryStr !== '' ? '?' . $queryStr : '');
}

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
    <title>VSU VMS - Admin Gate Visit Logs</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vsu-green: #0f5132;
            --vsu-gold: #ffc107;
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

        .navbar-vsu .nav-btn-compact {
            padding: 4px 9px;
            font-size: 0.76rem;
            line-height: 1.2;
            border-radius: 6px;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
        }

        .navbar-vsu .admin-label-single {
            font-size: 0.8rem;
            font-weight: 600;
            color: #fff;
            white-space: nowrap;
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

        .logs-table {
            min-width: 860px;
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

        @media print {
            .no-print { display: none !important; }
            body { background-color: #fff !important; }
            .main-card { border: none !important; box-shadow: none !important; }
            .logs-table { min-width: 0 !important; }
        }
    </style>
</head>
<body>

<!-- NAVIGATION BAR -->
<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4 no-print">
  <div class="container">
    <a class="navbar-brand fw-bold fs-6" href="index.php">
        <i class="fa-solid fa-university text-warning me-2"></i>VSU Visitor System
    </a>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#adminNavbar" aria-controls="adminNavbar" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="adminNavbar">
        <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-1 gap-lg-2 mt-3 mt-lg-0">
            <span class="admin-label-single text-center text-lg-start me-lg-1">
                <i class="fa-solid fa-user-shield text-warning me-1"></i>Admin
            </span>
            <a href="index.php" class="btn btn-outline-light nav-btn-compact">
                <i class="fa-solid fa-arrow-left"></i><span>Dashboard</span>
            </a>
            <a href="manage_guards.php" class="btn btn-outline-light nav-btn-compact">
                <i class="fa-solid fa-user-lock"></i><span>Manage Guards</span>
            </a>
            <a href="visitor_records.php" class="btn btn-outline-light nav-btn-compact">
                <i class="fa-solid fa-qrcode"></i><span>QR Directory</span>
            </a>
            <a href="register.php" class="btn btn-light nav-btn-compact">
                <i class="fa-solid fa-user-plus"></i><span>Register Visitor</span>
            </a>
            <a href="audit_logs.php" class="btn btn-warning nav-btn-compact text-dark fw-semibold">
                <i class="fa-solid fa-shield-halved"></i><span>Audit &amp; Backups</span>
            </a>
            <a href="logout.php" class="btn btn-danger nav-btn-compact" onclick="return confirm('Are you sure you want to log out?');">
                <i class="fa-solid fa-right-from-bracket"></i><span>Logout</span>
            </a>
        </div>
    </div>
  </div>
</nav>

<div class="container mb-5 px-3 px-sm-4">
    <div class="d-none d-print-block text-center mb-4">
        <h3 class="fw-bold mb-0">VISAYAS STATE UNIVERSITY</h3>
        <p class="text-muted">Official Gate Visit History &amp; Attendance Log</p>
        <hr class="section-divider my-3">
    </div>

    <!-- SUMMARY METRIC CARDS -->
    <div class="row g-3 mb-4 no-print">
        <div class="col-12 col-md-4">
            <div class="card bg-primary text-white p-3 shadow-sm border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h3 class="fw-bold mb-0"><?= $today_visits ?></h3>
                        <p class="mb-0 small opacity-75">Gate Visits Today</p>
                    </div>
                    <i class="fa-solid fa-calendar-day fa-2x opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card bg-success text-white p-3 shadow-sm border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h3 class="fw-bold mb-0"><?= $currently_inside ?></h3>
                        <p class="mb-0 small opacity-75">Currently Inside Campus</p>
                    </div>
                    <i class="fa-solid fa-building-user fa-2x opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card bg-secondary text-white p-3 shadow-sm border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h3 class="fw-bold mb-0"><?= $checked_out_all ?></h3>
                        <p class="mb-0 small opacity-75">Completed Check-Outs</p>
                    </div>
                    <i class="fa-solid fa-door-open fa-2x opacity-50"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- GATE VISIT LOGS TABLE -->
    <div class="main-card">
        <div class="bg-white py-3 px-3 px-sm-4 d-flex flex-column flex-xl-row justify-content-between align-items-stretch align-items-xl-center gap-3">
            <div>
                <h5 class="mb-0 fw-bold text-success fs-6 fs-sm-5">
                    <i class="fa-solid fa-clock-rotate-left me-2"></i>Gate Visit Records (Check-In &amp; Check-Out History)
                </h5>
            </div>

            <!-- Search, Status & Date Filter -->
            <form method="GET" class="d-flex flex-wrap gap-2 no-print">
                <input type="hidden" name="per_page" value="<?= $per_page ?>">
                <input type="text" name="search" class="form-control form-control-sm" style="width: 190px;" placeholder="Name, ID, office..." value="<?= htmlspecialchars($search) ?>">
                <select name="status_filter" class="form-select form-select-sm" style="width: 140px;">
                    <option value="">All Status</option>
                    <option value="Inside" <?= $status_filter === 'Inside' ? 'selected' : '' ?>>Inside</option>
                    <option value="Checked Out" <?= $status_filter === 'Checked Out' ? 'selected' : '' ?>>Checked Out</option>
                </select>
                <input type="date" name="date_filter" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($date_filter) ?>" title="Filter by Check-In Date">
                <button type="submit" class="btn btn-success btn-sm" title="Apply Filter"><i class="fa-solid fa-filter"></i></button>
                <a href="admin_gate_logs.php" class="btn btn-outline-secondary btn-sm" title="Reset"><i class="fa-solid fa-rotate"></i></a>
            </form>

            <div class="no-print">
                <button type="button" onclick="window.print()" class="btn btn-outline-secondary btn-sm">
                    <i class="fa-solid fa-print me-1"></i> Print Report
                </button>
            </div>
        </div>

        <hr class="section-divider">

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 logs-table">
                <thead class="table-dark small">
                    <tr>
                        <th>#</th>
                        <th>Photo</th>
                        <th class="text-nowrap">Visitor ID</th>
                        <th class="text-nowrap">Visitor Name</th>
                        <th class="text-nowrap">Office Visited</th>
                        <th>Purpose</th>
                        <th class="text-nowrap">Check-In Time</th>
                        <th class="text-nowrap">Check-Out Time</th>
                        <th>Status</th>
                        <th class="no-print text-center">Details</th>
                    </tr>
                </thead>
                <tbody class="small">
                    <?php if (count($visit_logs) > 0): ?>
                        <?php
                        $no = $offset + 1;
                        foreach ($visit_logs as $row):
                            $raw_pic = (string)($row['profile_pic'] ?? '');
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
                            $is_restricted = ((int)($row['is_restricted'] ?? 0) === 1);
                        ?>
                        <tr>
                            <td class="fw-bold"><?= $no++ ?></td>
                            <td>
                                <img src="<?= htmlspecialchars($pic) ?>" class="rounded-circle border" width="36" height="36" style="object-fit: cover;">
                            </td>
                            <td class="font-monospace text-nowrap"><?= htmlspecialchars($row['visitor_id']) ?></td>
                            <td class="fw-semibold text-nowrap">
                                <?= htmlspecialchars($row['full_name']) ?>
                                <?php if ($is_restricted): ?>
                                    <i class="fa-solid fa-ban text-danger ms-1" title="Restricted Visitor"></i>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($row['office_to_visit']) ?></td>
                            <td><?= htmlspecialchars($row['purpose']) ?></td>
                            <td class="text-nowrap"><?= htmlspecialchars($row['check_in'] ?? '—') ?></td>
                            <td class="text-nowrap">
                                <?= $row['check_out'] ? htmlspecialchars($row['check_out']) : '<span class="text-success fst-italic">Still on campus</span>' ?>
                            </td>
                            <td class="text-nowrap">
                                <?php if ($is_restricted): ?>
                                    <span class="status-pill pill-restricted"><span class="status-dot"></span>Restricted</span>
                                <?php elseif (($row['status'] ?? '') === 'Inside'): ?>
                                    <span class="status-pill pill-inside"><span class="status-dot"></span>Inside</span>
                                <?php else: ?>
                                    <span class="status-pill pill-checked-out"><span class="status-dot"></span>Checked Out</span>
                                <?php endif; ?>
                            </td>
                            <td class="no-print text-center">
                                <button type="button"
                                        class="btn btn-info btn-sm text-white btn-view-visit"
                                        data-bs-toggle="modal"
                                        data-bs-target="#visitDetailModal"
                                        data-pic="<?= htmlspecialchars($pic, ENT_QUOTES) ?>"
                                        data-name="<?= htmlspecialchars($row['full_name'], ENT_QUOTES) ?>"
                                        data-id="<?= htmlspecialchars($row['visitor_id'], ENT_QUOTES) ?>"
                                        data-contact="<?= htmlspecialchars($row['contact_no'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-email="<?= htmlspecialchars($row['email'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-address="<?= htmlspecialchars($row['address'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-office="<?= htmlspecialchars($row['office_to_visit'], ENT_QUOTES) ?>"
                                        data-purpose="<?= htmlspecialchars($row['purpose'], ENT_QUOTES) ?>"
                                        data-checkin="<?= htmlspecialchars($row['check_in'] ?? 'N/A', ENT_QUOTES) ?>"
                                        data-checkout="<?= htmlspecialchars($row['check_out'] ?? 'Still inside campus', ENT_QUOTES) ?>"
                                        data-status="<?= htmlspecialchars($row['status'] ?? '', ENT_QUOTES) ?>"
                                        title="View Visit Record">
                                    <i class="fa-solid fa-eye"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="10" class="text-center p-4 text-muted">No gate visit records found.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <hr class="section-divider no-print">

        <!-- PAGINATION FOOTER -->
        <div class="px-3 px-sm-4 py-3 bg-white d-flex flex-column flex-md-row justify-content-between align-items-center gap-3 small text-muted no-print">
            <?php
            $startEntry = $total_entries > 0 ? $offset + 1 : 0;
            $endEntry   = min($total_entries, $offset + count($visit_logs));
            ?>
            <div>
                Showing <strong class="text-dark"><?= $startEntry ?>–<?= $endEntry ?></strong> of <strong class="text-dark"><?= $total_entries ?></strong> entries
            </div>

            <div class="d-flex flex-wrap justify-content-center align-items-center gap-3">
                <form method="GET" action="admin_gate_logs.php" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
                    <input type="hidden" name="status_filter" value="<?= htmlspecialchars($status_filter) ?>">
                    <input type="hidden" name="date_filter" value="<?= htmlspecialchars($date_filter) ?>">
                    <span>Rows per page</span>
                    <select name="per_page" class="form-select form-select-sm" style="width: 72px;" onchange="this.form.submit()">
                        <?php foreach ([10, 15, 25, 50, 100] as $opt): ?>
                            <option value="<?= $opt ?>" <?= $per_page === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>

                <div class="d-flex align-items-center gap-1">
                    <a href="<?= htmlspecialchars(buildGateLogsUrl(['page' => max(1, $page - 1)])) ?>" class="page-btn <?= $page <= 1 ? 'disabled' : '' ?>" aria-label="Previous page">
                        <i class="fa-solid fa-chevron-left" style="font-size: 0.7rem;"></i>
                    </a>
                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                        <?php if ($p === 1 || $p === $total_pages || ($p >= $page - 1 && $p <= $page + 1)): ?>
                            <a href="<?= htmlspecialchars(buildGateLogsUrl(['page' => $p])) ?>" class="page-btn <?= $p === $page ? 'active-page' : '' ?>"><?= $p ?></a>
                        <?php elseif ($p === 2 && $page > 3): ?>
                            <span class="px-1">...</span>
                        <?php elseif ($p === $total_pages - 1 && $page < $total_pages - 2): ?>
                            <span class="px-1">...</span>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <a href="<?= htmlspecialchars(buildGateLogsUrl(['page' => min($total_pages, $page + 1)])) ?>" class="page-btn <?= $page >= $total_pages ? 'disabled' : '' ?>" aria-label="Next page">
                        <i class="fa-solid fa-chevron-right" style="font-size: 0.7rem;"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- SHARED VISIT DETAIL MODAL -->
<div class="modal fade" id="visitDetailModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-success text-white">
        <h5 class="modal-title"><i class="fa-solid fa-id-card me-2"></i>Gate Visit Details</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body text-center p-4">
          <img src="<?= htmlspecialchars($default_avatar) ?>" id="visitModalPic" class="rounded-circle border mb-3 shadow-sm" width="100" height="100" style="object-fit: cover;">
          <h4 class="fw-bold mb-1" id="visitModalName"></h4>
          <p class="text-muted font-monospace small mb-3" id="visitModalId"></p>

          <ul class="list-group list-group-flush text-start small">
              <li class="list-group-item"><strong>Status:</strong> <span id="visitModalStatus"></span></li>
              <li class="list-group-item"><strong>Check-In Time:</strong> <span id="visitModalCheckIn"></span></li>
              <li class="list-group-item"><strong>Check-Out Time:</strong> <span id="visitModalCheckOut"></span></li>
              <li class="list-group-item"><strong>Office Visited:</strong> <span id="visitModalOffice"></span></li>
              <li class="list-group-item"><strong>Purpose:</strong> <span id="visitModalPurpose"></span></li>
              <li class="list-group-item"><strong>Contact Number:</strong> <span id="visitModalContact"></span></li>
              <li class="list-group-item"><strong>Email:</strong> <span id="visitModalEmail"></span></li>
              <li class="list-group-item"><strong>Address:</strong> <span id="visitModalAddress"></span></li>
          </ul>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-view-visit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('visitModalPic').src = this.getAttribute('data-pic') || '';
            document.getElementById('visitModalName').textContent = this.getAttribute('data-name') || '';
            document.getElementById('visitModalId').textContent = this.getAttribute('data-id') || '';
            document.getElementById('visitModalStatus').textContent = this.getAttribute('data-status') || '';
            document.getElementById('visitModalCheckIn').textContent = this.getAttribute('data-checkin') || '';
            document.getElementById('visitModalCheckOut').textContent = this.getAttribute('data-checkout') || '';
            document.getElementById('visitModalOffice').textContent = this.getAttribute('data-office') || '';
            document.getElementById('visitModalPurpose').textContent = this.getAttribute('data-purpose') || '';
            document.getElementById('visitModalContact').textContent = this.getAttribute('data-contact') || 'N/A';
            document.getElementById('visitModalEmail').textContent = this.getAttribute('data-email') || 'N/A';
            document.getElementById('visitModalAddress').textContent = this.getAttribute('data-address') || 'N/A';
        });
    });
});
</script>
</body>
</html>
