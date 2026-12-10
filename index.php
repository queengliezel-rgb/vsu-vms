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

// Search and filter inputs
$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status_filter'] ?? '');

$total_registered = (int)$pdo->query("SELECT COUNT(*) FROM visitors")->fetchColumn();
$currently_inside = (int)$pdo->query("SELECT COUNT(*) FROM visitor_logs WHERE status = 'Inside'")->fetchColumn();

// Build query with latest log per visitor to avoid duplicate rows & excessive memory usage
$query = "SELECT v.visitor_id, v.full_name, v.contact_no, v.address, v.sex, v.email, v.profile_pic, 
                 v.office_to_visit, v.purpose, COALESCE(v.is_restricted, 0) AS is_restricted, v.restriction_reason,
                 l.id AS log_id, l.check_in, l.check_out, l.status 
          FROM visitors v 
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
    $query .= " AND (v.full_name LIKE ? OR v.visitor_id LIKE ? OR v.office_to_visit LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($status_filter === 'Inside') {
    $query .= " AND l.status = 'Inside'";
} elseif ($status_filter === 'Checked Out') {
    $query .= " AND l.status = 'Checked Out'";
} elseif ($status_filter === 'Registered Only') {
    $query .= " AND l.status IS NULL AND COALESCE(v.is_restricted, 0) = 0";
} elseif ($status_filter === 'Restricted') {
    $query .= " AND COALESCE(v.is_restricted, 0) = 1";
}

$query .= " ORDER BY v.id DESC";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU Visitor Management System - Dashboard</title>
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

        .navbar-vsu .nav-btn-compact i {
            font-size: 0.75rem;
        }

        .navbar-vsu .admin-label-single {
            font-size: 0.8rem;
            font-weight: 600;
            color: #fff;
            white-space: nowrap;
        }

        .row-restricted {
            background-color: #fff5f5 !important;
        }

        @media (max-width: 575.98px) {
            .filter-form {
                width: 100%;
                flex-wrap: wrap;
            }
            .filter-form .filter-select {
                width: 100% !important;
            }
            .header-actions {
                width: 100%;
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
            }
            .header-actions .btn {
                flex: 1 1 auto;
            }
        }

        @media print {
            .no-print { display: none !important; }
            body { background-color: #fff !important; }
            .card { border: none !important; box-shadow: none !important; }
        }
    </style>
</head>
<body>

<!-- NAVIGATION BAR -->
<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-3 mb-lg-4 no-print">
  <div class="container">
    <a class="navbar-brand fw-bold fs-6" href="index.php">
        <i class="fa-solid fa-university text-warning me-2"></i>Visayas State University - Visitor System
    </a>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#adminNavbar" aria-controls="adminNavbar" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="adminNavbar">
        <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-1 gap-lg-2 mt-3 mt-lg-0">
            <span class="admin-label-single text-center text-lg-start me-lg-1">
                <i class="fa-solid fa-user-shield text-warning me-1"></i>Admin
            </span>
            <a href="admin_gate_logs.php" class="btn btn-outline-light nav-btn-compact">
                <i class="fa-solid fa-clock-rotate-left"></i><span>Gate Logs</span>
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
        <p class="text-muted">Visitor Log Summary &amp; Official Report</p>
        <hr>
    </div>

    <?php if ($flash_success): ?>
        <div class="alert alert-success alert-dismissible fade show no-print small" role="alert">
            <i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($flash_success) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
        <div class="alert alert-danger alert-dismissible fade show no-print small" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($flash_error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- METRIC CARDS -->
    <div class="row g-3 mb-4 no-print">
        <div class="col-12 col-md-6">
            <div class="card bg-primary text-white p-3 shadow-sm border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h3 class="fw-bold mb-0"><?= $total_registered ?></h3>
                        <p class="mb-0 small opacity-75">Total Registered Visitors</p>
                    </div>
                    <i class="fa-solid fa-users fa-2x opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6">
            <div class="card bg-success text-white p-3 shadow-sm border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h3 class="fw-bold mb-0"><?= $currently_inside ?></h3>
                        <p class="mb-0 small opacity-75">Visitors Currently Inside Campus</p>
                    </div>
                    <i class="fa-solid fa-building-user fa-2x opacity-50"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- TABLE SECTION WITH SEARCH & FILTER -->
    <div class="card shadow-sm border-0 rounded-4 mb-4">
        <div class="card-header bg-white py-3 d-flex flex-column flex-xl-row justify-content-between align-items-stretch align-items-xl-center gap-3">
            <h5 class="mb-0 fw-bold text-success fs-6 fs-sm-5">
                <i class="fa-solid fa-clipboard-list me-2"></i>Visitor Logs &amp; Reports
            </h5>
            
            <!-- Search & Filter Form -->
            <form method="GET" class="d-flex gap-2 filter-form no-print">
                <input type="text" name="search" class="form-control form-control-sm" placeholder="Search name, ID, office..." value="<?= htmlspecialchars($search) ?>">
                <select name="status_filter" class="form-select form-select-sm filter-select" style="width: 155px;">
                    <option value="">All Status</option>
                    <option value="Inside" <?= $status_filter === 'Inside' ? 'selected' : '' ?>>Inside</option>
                    <option value="Checked Out" <?= $status_filter === 'Checked Out' ? 'selected' : '' ?>>Checked Out</option>
                    <option value="Registered Only" <?= $status_filter === 'Registered Only' ? 'selected' : '' ?>>Registered Only</option>
                    <option value="Restricted" <?= $status_filter === 'Restricted' ? 'selected' : '' ?>>Restricted</option>
                </select>
                <button type="submit" class="btn btn-success btn-sm" title="Apply Filter"><i class="fa-solid fa-filter"></i></button>
                <a href="index.php" class="btn btn-outline-secondary btn-sm" title="Reset"><i class="fa-solid fa-rotate"></i></a>
            </form>

            <div class="header-actions no-print">
                <a href="admin_gate_logs.php" class="btn btn-outline-success btn-sm">
                    <i class="fa-solid fa-clock-rotate-left me-1"></i> Gate Visit Logs
                </a>
                <a href="visitor_records.php" class="btn btn-outline-primary btn-sm">
                    <i class="fa-solid fa-qrcode me-1"></i> View QR Passes
                </a>
                <button type="button" onclick="window.print()" class="btn btn-outline-secondary btn-sm">
                    <i class="fa-solid fa-print me-1"></i> Print Report
                </button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-striped table-hover align-middle mb-0">
                    <thead class="table-dark small">
                        <tr>
                            <th>#</th>
                            <th>Photo</th>
                            <th class="text-nowrap">Visitor ID</th>
                            <th class="text-nowrap">Name</th>
                            <th class="text-nowrap">Office Visited</th>
                            <th>Purpose</th>
                            <th class="text-nowrap">Check-In Time</th>
                            <th>Status</th>
                            <th class="no-print text-center text-nowrap">Action</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                        <?php if (count($logs) > 0): ?>
                            <?php 
                            $no = 1;
                            foreach ($logs as $log): 
                                $raw_pic = (string)($log['profile_pic'] ?? '');
                                $pic = "uploads/default.png";

                                if (strpos($raw_pic, 'data:image/') === 0) {
                                    // Guard against oversized base64 strings exhausting PHP memory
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
                                <td class="fw-bold"><?= $no++ ?></td>
                                <td>
                                    <img src="<?= htmlspecialchars($pic) ?>" class="rounded-circle border" width="38" height="38" style="object-fit: cover;">
                                </td>
                                <td class="font-monospace text-nowrap"><?= htmlspecialchars($log['visitor_id']) ?></td>
                                <td class="fw-semibold text-nowrap">
                                    <?= htmlspecialchars($log['full_name']) ?>
                                    <?php if ($is_restricted): ?>
                                        <i class="fa-solid fa-ban text-danger ms-1" title="Restricted: <?= htmlspecialchars($log['restriction_reason'] ?? 'Watchlisted') ?>"></i>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($log['office_to_visit']) ?></td>
                                <td><?= htmlspecialchars($log['purpose']) ?></td>
                                <td class="text-nowrap"><?= $log['check_in'] ? htmlspecialchars($log['check_in']) : '<span class="text-muted fst-italic">Not yet checked in</span>' ?></td>
                                <td class="text-nowrap">
                                    <?php if ($is_restricted): ?>
                                        <span class="badge bg-danger"><i class="fa-solid fa-ban me-1"></i>Restricted</span>
                                    <?php elseif ($log['status'] === 'Inside'): ?>
                                        <span class="badge bg-success">Inside</span>
                                    <?php elseif ($log['status'] === 'Checked Out'): ?>
                                        <span class="badge bg-secondary">Checked Out</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Registered Only</span>
                                    <?php endif; ?>
                                </td>
                                <td class="no-print text-center text-nowrap">
                                    <!-- View Profile Button (shared modal) -->
                                    <button type="button"
                                            class="btn btn-info btn-sm text-white me-1 btn-view-profile"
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
                                        <i class="fa-solid fa-eye"></i>
                                    </button>

                                    <?php if ($is_restricted): ?>
                                        <!-- Unrestrict / Lift Restriction Button -->
                                        <a href="index.php?unrestrict_visitor_id=<?= urlencode($log['visitor_id']) ?>"
                                           class="btn btn-outline-success btn-sm"
                                           title="Lift Campus Restriction"
                                           onclick="return confirm('Lift campus restriction for <?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?> (<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>)?');">
                                            <i class="fa-solid fa-circle-check me-1"></i>Unrestrict
                                        </a>
                                    <?php else: ?>
                                        <!-- Restrict Visitor Button -->
                                        <button type="button"
                                                class="btn btn-outline-danger btn-sm btn-restrict-visitor"
                                                data-bs-toggle="modal"
                                                data-bs-target="#restrictVisitorModal"
                                                data-id="<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>"
                                                data-name="<?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>"
                                                title="Restrict Visitor">
                                            <i class="fa-solid fa-ban me-1"></i>Restrict
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="9" class="text-center p-4 text-muted">No visitor records found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- SHARED VISITOR PROFILE MODAL -->
<div class="modal fade" id="viewProfileModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-success text-white" id="profileModalHeader">
        <h5 class="modal-title"><i class="fa-solid fa-id-card me-2"></i>Visitor Profile Details</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body text-center p-4">
          <img src="uploads/default.png" id="profileModalPic" class="rounded-circle border mb-3 shadow-sm" width="110" height="110" style="object-fit: cover;">
          <h4 class="fw-bold mb-1" id="profileModalName"></h4>
          <p class="text-muted font-monospace small mb-2" id="profileModalId"></p>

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
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- RESTRICT VISITOR MODAL -->
<div class="modal fade" id="restrictVisitorModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title fw-bold"><i class="fa-solid fa-ban me-2"></i>Restrict Visitor Access</h5>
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
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-danger btn-sm fw-semibold">
            <i class="fa-solid fa-ban me-1"></i>Confirm Restriction
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Bootstrap JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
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

            document.getElementById('profileModalPic').src = this.getAttribute('data-pic') || 'uploads/default.png';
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
