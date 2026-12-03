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

// Handle security backup download and record audit event
if (isset($_GET['download_backup']) && $_GET['download_backup'] === '1') {
    $visitors_backup = $pdo->query("SELECT * FROM visitors ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $logs_backup     = $pdo->query("SELECT * FROM visitor_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    logAuditEvent(
        $pdo,
        'SECURITY_BACKUP_EXPORT',
        'Downloaded JSON backup containing ' . count($visitors_backup) . ' visitor(s) and ' . count($logs_backup) . ' gate log(s).'
    );

    $backup_payload = [
        'system'       => 'VSU Visitor Management System',
        'exported_at'  => date('c'),
        'exported_by'  => $_SESSION['username'] ?? 'admin',
        'visitors'     => $visitors_backup,
        'visitor_logs' => $logs_backup,
    ];

    ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="vsu_vms_backup_' . date('Y-m-d_His') . '.json"');
    echo json_encode($backup_payload, JSON_PRETTY_PRINT);
    exit;
}

// Handle visitor check-out action and record audit event
if (isset($_GET['logout_id'])) {
    $log_id = intval($_GET['logout_id']);

    $lookup_stmt = $pdo->prepare("SELECT visitor_id FROM visitor_logs WHERE id = ? AND status = 'Inside' LIMIT 1");
    $lookup_stmt->execute([$log_id]);
    $target_log = $lookup_stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("UPDATE visitor_logs SET check_out = NOW(), status = 'Checked Out' WHERE id = ? AND status = 'Inside'");
    $stmt->execute([$log_id]);

    if ($stmt->rowCount() > 0) {
        $logged_vid = $target_log['visitor_id'] ?? 'Unknown ID';
        logAuditEvent($pdo, 'VISITOR_CHECK_OUT', "Checked out visitor ID {$logged_vid} (Log #{$log_id}).");
    }

    ob_end_clean();
    header("Location: index.php");
    exit;
}

// Search and filter inputs
$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status_filter'] ?? '');

$total_registered = $pdo->query("SELECT COUNT(*) FROM visitors")->fetchColumn();
$currently_inside = $pdo->query("SELECT COUNT(*) FROM visitor_logs WHERE status = 'Inside'")->fetchColumn();

// Build query with search and filters
$query = "SELECT v.visitor_id, v.full_name, v.contact_no, v.address, v.sex, v.email, v.profile_pic, v.office_to_visit, v.purpose, l.id AS log_id, l.check_in, l.check_out, l.status 
          FROM visitors v 
          LEFT JOIN visitor_logs l ON v.visitor_id = l.visitor_id WHERE 1=1";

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
    $query .= " AND l.status IS NULL";
}

$query .= " ORDER BY v.id DESC";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Fetch recent audit logs for the security panel
$audit_stmt = $pdo->query("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 25");
$audit_logs = $audit_stmt->fetchAll(PDO::FETCH_ASSOC);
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
                gap: 8px;
            }
            .header-actions .btn {
                flex: 1;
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
    <a class="navbar-brand fw-bold fs-6 fs-sm-5" href="index.php">
        <i class="fa-solid fa-university text-warning me-2"></i>Visayas State University - Visitor System
    </a>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#adminNavbar" aria-controls="adminNavbar" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="adminNavbar">
        <div class="d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center ms-lg-auto gap-2 mt-3 mt-lg-0">
            <span class="text-white small text-center text-lg-start me-lg-2">
                <i class="fa-solid fa-user-shield me-1"></i> Admin: <?= htmlspecialchars($_SESSION['username'] ?? '') ?>
            </span>
            <a href="visitor_records.php" class="btn btn-outline-light btn-sm">
                <i class="fa-solid fa-qrcode me-1"></i> QR Directory
            </a>
            <a href="register.php" class="btn btn-light btn-sm">
                <i class="fa-solid fa-user-plus me-1"></i> Register Visitor
            </a>
            <a href="#security-audit-section" class="btn btn-warning btn-sm text-dark fw-semibold">
                <i class="fa-solid fa-shield-halved me-1"></i> Audit &amp; Backups
            </a>
            <a href="logout.php" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to log out?');">
                <i class="fa-solid fa-right-from-bracket me-1"></i> Logout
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

    <!-- METRIC CARDS -->
    <div class="row g-3 mb-4 no-print">
        <div class="col-12 col-md-6">
            <div class="card bg-primary text-white p-3 shadow-sm border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h3 class="fw-bold mb-0"><?= (int)$total_registered ?></h3>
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
                        <h3 class="fw-bold mb-0"><?= (int)$currently_inside ?></h3>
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
                <select name="status_filter" class="form-select form-select-sm filter-select" style="width: 150px;">
                    <option value="">All Status</option>
                    <option value="Inside" <?= $status_filter === 'Inside' ? 'selected' : '' ?>>Inside</option>
                    <option value="Checked Out" <?= $status_filter === 'Checked Out' ? 'selected' : '' ?>>Checked Out</option>
                    <option value="Registered Only" <?= $status_filter === 'Registered Only' ? 'selected' : '' ?>>Registered Only</option>
                </select>
                <button type="submit" class="btn btn-success btn-sm" title="Apply Filter"><i class="fa-solid fa-filter"></i></button>
                <a href="index.php" class="btn btn-outline-secondary btn-sm" title="Reset"><i class="fa-solid fa-rotate"></i></a>
            </form>

            <div class="header-actions no-print">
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
                                // Resolve profile picture path for Base64 data URIs and legacy filenames
                                $raw_pic = $log['profile_pic'] ?? '';
                                $is_base64 = (strpos($raw_pic, 'data:image/') === 0);

                                if ($is_base64) {
                                    $pic = $raw_pic;
                                } elseif (!empty($raw_pic)) {
                                    $pic_path = (strpos($raw_pic, 'uploads/') === 0) ? $raw_pic : "uploads/" . $raw_pic;
                                    $pic = file_exists($pic_path) ? $pic_path : "uploads/default.png";
                                } else {
                                    $pic = "uploads/default.png";
                                }
                                
                                // Safe ID variables for modal attributes
                                $modal_id = 'profileModal' . preg_replace('/[^a-zA-Z0-9_-]/', '', $log['visitor_id']);
                            ?>
                            <tr>
                                <td class="fw-bold"><?= $no++ ?></td>
                                <td>
                                    <img src="<?= htmlspecialchars($pic) ?>" class="rounded-circle border" width="38" height="38" style="object-fit: cover;">
                                </td>
                                <td class="font-monospace text-nowrap"><?= htmlspecialchars($log['visitor_id']) ?></td>
                                <td class="fw-semibold text-nowrap"><?= htmlspecialchars($log['full_name']) ?></td>
                                <td><?= htmlspecialchars($log['office_to_visit']) ?></td>
                                <td><?= htmlspecialchars($log['purpose']) ?></td>
                                <td class="text-nowrap"><?= $log['check_in'] ? htmlspecialchars($log['check_in']) : '<span class="text-muted fst-italic">Not yet checked in</span>' ?></td>
                                <td class="text-nowrap">
                                    <?php if ($log['status'] === 'Inside'): ?>
                                        <span class="badge bg-success">Inside</span>
                                    <?php elseif ($log['status'] === 'Checked Out'): ?>
                                        <span class="badge bg-secondary">Checked Out</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Registered Only</span>
                                    <?php endif; ?>
                                </td>
                                <td class="no-print text-center text-nowrap">
                                    <!-- View Profile Button Modal Trigger -->
                                    <button type="button" class="btn btn-info btn-sm text-white me-1" data-bs-toggle="modal" data-bs-target="#<?= $modal_id ?>" title="View Profile">
                                        <i class="fa-solid fa-eye"></i>
                                    </button>

                                    <?php if ($log['status'] === 'Inside'): ?>
                                        <a href="index.php?logout_id=<?= (int)$log['log_id'] ?>" 
                                           class="btn btn-danger btn-sm" 
                                           onclick="return confirm('Log out <?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>?');">
                                           Log Out
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>

                            <!-- Modal for Visitor Profile Details -->
                            <div class="modal fade" id="<?= $modal_id ?>" tabindex="-1" aria-hidden="true">
                              <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content">
                                  <div class="modal-header bg-success text-white">
                                    <h5 class="modal-title"><i class="fa-solid fa-id-card me-2"></i>Visitor Profile Details</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                  </div>
                                  <div class="modal-body text-center p-4">
                                      <img src="<?= htmlspecialchars($pic) ?>" class="rounded-circle border mb-3 shadow-sm" width="110" height="110" style="object-fit: cover;">
                                      <h4 class="fw-bold mb-1"><?= htmlspecialchars($log['full_name']) ?></h4>
                                      <p class="text-muted font-monospace small mb-3"><?= htmlspecialchars($log['visitor_id']) ?></p>
                                      
                                      <ul class="list-group list-group-flush text-start small">
                                          <li class="list-group-item"><strong>Contact Number:</strong> <?= htmlspecialchars($log['contact_no'] ?? 'N/A') ?></li>
                                          <li class="list-group-item"><strong>Email Address:</strong> <?= htmlspecialchars($log['email'] ?? 'N/A') ?></li>
                                          <li class="list-group-item"><strong>Sex:</strong> <?= htmlspecialchars($log['sex'] ?? 'N/A') ?></li>
                                          <li class="list-group-item"><strong>Address:</strong> <?= htmlspecialchars($log['address'] ?? 'N/A') ?></li>
                                          <li class="list-group-item"><strong>Office to Visit:</strong> <?= htmlspecialchars($log['office_to_visit']) ?></li>
                                          <li class="list-group-item"><strong>Purpose:</strong> <?= htmlspecialchars($log['purpose']) ?></li>
                                      </ul>
                                  </div>
                                  <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                                  </div>
                                </div>
                              </div>
                            </div>
                            <!-- End Modal -->

                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="9" class="text-center p-4 text-muted">No visitor records found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- AUDIT LOGS & SECURITY BACKUPS SECTION -->
    <div id="security-audit-section" class="card shadow-sm border-0 rounded-4 no-print">
        <div class="card-header bg-white py-3 d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-2">
            <div>
                <h5 class="mb-0 fw-bold text-success fs-6 fs-sm-5">
                    <i class="fa-solid fa-shield-halved me-2"></i>Audit Logs &amp; Security Backups
                </h5>
                <small class="text-muted">Track administrative actions and export JSON snapshots of visitor &amp; gate log data.</small>
            </div>
            <a href="index.php?download_backup=1" class="btn btn-success btn-sm text-nowrap">
                <i class="fa-solid fa-download me-1"></i>Download Backup (.JSON)
            </a>
        </div>
        <div class="card-body p-0">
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
                            <th class="text-nowrap">IP Address</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($audit_logs) > 0): ?>
                            <?php $a_no = 1; foreach ($audit_logs as $entry): ?>
                                <tr>
                                    <td class="fw-bold"><?= $a_no++ ?></td>
                                    <td class="text-nowrap"><?= htmlspecialchars($entry['created_at']) ?></td>
                                    <td class="fw-semibold text-nowrap"><?= htmlspecialchars($entry['username']) ?></td>
                                    <td><span class="badge bg-success"><?= htmlspecialchars($entry['role']) ?></span></td>
                                    <td class="font-monospace text-nowrap"><?= htmlspecialchars($entry['action']) ?></td>
                                    <td><?= htmlspecialchars($entry['details'] ?? '') ?></td>
                                    <td class="font-monospace text-nowrap"><?= htmlspecialchars($entry['ip_address'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="text-center p-4 text-muted">No audit log events recorded yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Bootstrap JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
