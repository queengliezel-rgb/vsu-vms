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

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Handle UPDATE Visitor Details (CRUD - Update)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_visitor') {
    $visitor_id      = trim($_POST['visitor_id'] ?? '');
    $full_name       = trim($_POST['full_name'] ?? '');
    $contact_no      = trim($_POST['contact_no'] ?? '');
    $email           = strtolower(trim($_POST['email'] ?? ''));
    $sex             = trim($_POST['sex'] ?? '');
    $address         = trim($_POST['address'] ?? '');
    $office_to_visit = trim($_POST['office_to_visit'] ?? '');
    $purpose         = trim($_POST['purpose'] ?? '');

    if ($visitor_id === '' || $full_name === '' || $contact_no === '' || $office_to_visit === '' || $purpose === '') {
        $_SESSION['flash_error'] = "Please fill in all required visitor fields.";
    } elseif (!preg_match('/^[0-9]{11}$/', $contact_no)) {
        $_SESSION['flash_error'] = "Contact number must be strictly 11 digits.";
    } else {
        $stmt = $pdo->prepare("UPDATE visitors 
                               SET full_name = ?, contact_no = ?, email = ?, sex = ?, address = ?, office_to_visit = ?, purpose = ? 
                               WHERE visitor_id = ?");
        if ($stmt->execute([$full_name, $contact_no, $email, $sex, $address, $office_to_visit, $purpose, $visitor_id])) {
            logAuditEvent($pdo, 'ADMIN_UPDATE_VISITOR', "Updated visitor profile for {$full_name} ({$visitor_id}).");
            $_SESSION['flash_success'] = "Visitor record ({$visitor_id}) updated successfully.";
        } else {
            $_SESSION['flash_error'] = "Failed to update visitor record.";
        }
    }

    ob_end_clean();
    header("Location: index.php");
    exit;
}

// Handle SAFE DELETE Visitor (CRUD - Delete, blocked if currently Inside)
if (isset($_GET['delete_visitor_id'])) {
    $del_vid = trim($_GET['delete_visitor_id']);

    $v_stmt = $pdo->prepare("SELECT full_name FROM visitors WHERE visitor_id = ? LIMIT 1");
    $v_stmt->execute([$del_vid]);
    $v_row = $v_stmt->fetch(PDO::FETCH_ASSOC);

    if ($v_row) {
        $active_check = $pdo->prepare("SELECT COUNT(*) FROM visitor_logs WHERE visitor_id = ? AND status = 'Inside'");
        $active_check->execute([$del_vid]);

        if ((int)$active_check->fetchColumn() > 0) {
            $_SESSION['flash_error'] = "Cannot delete visitor {$del_vid} while currently checked in inside campus.";
        } else {
            $pdo->prepare("DELETE FROM visitor_logs WHERE visitor_id = ?")->execute([$del_vid]);
            $pdo->prepare("DELETE FROM visitors WHERE visitor_id = ?")->execute([$del_vid]);

            logAuditEvent($pdo, 'ADMIN_DELETE_VISITOR', "Deleted visitor record {$v_row['full_name']} ({$del_vid}).");
            $_SESSION['flash_success'] = "Visitor record ({$del_vid}) has been deleted and recorded in audit logs.";
        }
    }

    ob_end_clean();
    header("Location: index.php");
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
        $_SESSION['flash_success'] = "Visitor {$logged_vid} checked out successfully.";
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
                                
                                $safe_vid = preg_replace('/[^a-zA-Z0-9_-]/', '', $log['visitor_id']);
                                $modal_id = 'profileModal' . $safe_vid;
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

                                    <!-- Edit Visitor Button (opens shared Edit Modal cleanly) -->
                                    <button type="button"
                                            class="btn btn-warning btn-sm text-dark me-1 btn-edit-visitor"
                                            data-bs-toggle="modal"
                                            data-bs-target="#editVisitorModal"
                                            data-id="<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>"
                                            data-name="<?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>"
                                            data-contact="<?= htmlspecialchars($log['contact_no'] ?? '', ENT_QUOTES) ?>"
                                            data-sex="<?= htmlspecialchars($log['sex'] ?? '', ENT_QUOTES) ?>"
                                            data-email="<?= htmlspecialchars($log['email'] ?? '', ENT_QUOTES) ?>"
                                            data-address="<?= htmlspecialchars($log['address'] ?? '', ENT_QUOTES) ?>"
                                            data-office="<?= htmlspecialchars($log['office_to_visit'], ENT_QUOTES) ?>"
                                            data-purpose="<?= htmlspecialchars($log['purpose'], ENT_QUOTES) ?>"
                                            title="Edit Visitor">
                                        <i class="fa-solid fa-pen-to-square"></i>
                                    </button>

                                    <?php if ($log['status'] === 'Inside'): ?>
                                        <a href="index.php?logout_id=<?= (int)$log['log_id'] ?>" 
                                           class="btn btn-danger btn-sm" 
                                           onclick="return confirm('Log out <?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?>?');">
                                           Log Out
                                        </a>
                                    <?php else: ?>
                                        <a href="index.php?delete_visitor_id=<?= urlencode($log['visitor_id']) ?>" 
                                           class="btn btn-outline-danger btn-sm" 
                                           title="Delete Visitor"
                                           onclick="return confirm('Delete visitor <?= htmlspecialchars($log['full_name'], ENT_QUOTES) ?> (<?= htmlspecialchars($log['visitor_id'], ENT_QUOTES) ?>)? This will be logged in Audit Logs.');">
                                           <i class="fa-solid fa-trash"></i>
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
</div>

<!-- SHARED EDIT VISITOR MODAL (Outside table-responsive so layout never clips) -->
<div class="modal fade" id="editVisitorModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" class="modal-content">
      <div class="modal-header bg-warning text-dark">
        <h5 class="modal-title fw-bold"><i class="fa-solid fa-pen-to-square me-2"></i>Edit Visitor Details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body small">
          <input type="hidden" name="action" value="edit_visitor">
          <input type="hidden" name="visitor_id" id="editVisitorIdHidden">

          <div class="mb-2">
              <label class="form-label fw-semibold">Visitor ID</label>
              <input type="text" id="editVisitorIdDisplay" class="form-control form-control-sm font-monospace" disabled>
          </div>
          <div class="mb-2">
              <label class="form-label fw-semibold">Full Name *</label>
              <input type="text" name="full_name" id="editFullName" class="form-control form-control-sm" required>
          </div>
          <div class="row g-2 mb-2">
              <div class="col-6">
                  <label class="form-label fw-semibold">Contact No (11 digits) *</label>
                  <input type="text" name="contact_no" id="editContactNo" maxlength="11" pattern="[0-9]{11}" class="form-control form-control-sm" required>
              </div>
              <div class="col-6">
                  <label class="form-label fw-semibold">Sex</label>
                  <select name="sex" id="editSex" class="form-select form-select-sm">
                      <option value="">Select</option>
                      <option value="Male">Male</option>
                      <option value="Female">Female</option>
                      <option value="Other">Other</option>
                  </select>
              </div>
          </div>
          <div class="mb-2">
              <label class="form-label fw-semibold">Email Address</label>
              <input type="email" name="email" id="editEmail" class="form-control form-control-sm">
          </div>
          <div class="mb-2">
              <label class="form-label fw-semibold">Address</label>
              <input type="text" name="address" id="editAddress" class="form-control form-control-sm">
          </div>
          <div class="row g-2">
              <div class="col-6">
                  <label class="form-label fw-semibold">Office to Visit *</label>
                  <input type="text" name="office_to_visit" id="editOffice" class="form-control form-control-sm" required>
              </div>
              <div class="col-6">
                  <label class="form-label fw-semibold">Purpose *</label>
                  <input type="text" name="purpose" id="editPurpose" class="form-control form-control-sm" required>
              </div>
          </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-success btn-sm fw-semibold">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Bootstrap JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-edit-visitor').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const vid = this.getAttribute('data-id') || '';
            document.getElementById('editVisitorIdHidden').value = vid;
            document.getElementById('editVisitorIdDisplay').value = vid;
            document.getElementById('editFullName').value = this.getAttribute('data-name') || '';
            document.getElementById('editContactNo').value = this.getAttribute('data-contact') || '';
            document.getElementById('editSex').value = this.getAttribute('data-sex') || '';
            document.getElementById('editEmail').value = this.getAttribute('data-email') || '';
            document.getElementById('editAddress').value = this.getAttribute('data-address') || '';
            document.getElementById('editOffice').value = this.getAttribute('data-office') || '';
            document.getElementById('editPurpose').value = this.getAttribute('data-purpose') || '';
        });
    });
});
</script>
</body>
</html>
