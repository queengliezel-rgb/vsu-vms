<?php
ob_start();
session_start();

date_default_timezone_set('Asia/Manila');

require_once 'config.php';
require_once 'audit_helper.php';

if (isset($pdo) && $pdo instanceof PDO) {
    $pdo->exec("SET time_zone = '+08:00'");
}

if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'admin')) {
    header("Location: login.php");
    exit;
}

$success = '';
$error   = '';

// CREATE Guard Account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_guard') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = "Username and password are required.";
    } elseif (strlen($password) < 8) {
        $error = "Password must be at least 8 characters.";
    } else {
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $check->execute([$username]);
        if ($check->fetch()) {
            $error = "Username '{$username}' is already taken.";
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'guard')");
            if ($stmt->execute([$username, $hashed])) {
                logAuditEvent($pdo, 'ADMIN_CREATE_GUARD', "Created new security guard account: {$username}.");
                $success = "Guard account '{$username}' created successfully.";
            } else {
                $error = "Failed to create guard account.";
            }
        }
    }
}

// UPDATE Guard Account (Username & optional Password reset)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_guard') {
    $guard_id     = intval($_POST['guard_id'] ?? 0);
    $username     = trim($_POST['username'] ?? '');
    $new_password = $_POST['new_password'] ?? '';

    if ($guard_id <= 0 || $username === '') {
        $error = "Invalid guard account details.";
    } else {
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ? LIMIT 1");
        $check->execute([$username, $guard_id]);
        if ($check->fetch()) {
            $error = "Username '{$username}' is already used by another account.";
        } else {
            if ($new_password !== '') {
                if (strlen($new_password) < 8) {
                    $error = "New password must be at least 8 characters.";
                } else {
                    $hashed = password_hash($new_password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE users SET username = ?, password = ? WHERE id = ? AND role = 'guard'");
                    $stmt->execute([$username, $hashed, $guard_id]);
                    logAuditEvent($pdo, 'ADMIN_UPDATE_GUARD', "Updated guard #{$guard_id} ({$username}) including password reset.");
                    $success = "Guard account '{$username}' and password updated.";
                }
            } else {
                $stmt = $pdo->prepare("UPDATE users SET username = ? WHERE id = ? AND role = 'guard'");
                $stmt->execute([$username, $guard_id]);
                logAuditEvent($pdo, 'ADMIN_UPDATE_GUARD', "Updated guard #{$guard_id} username to '{$username}'.");
                $success = "Guard account '{$username}' updated.";
            }
        }
    }
}

// DELETE Guard Account
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $lookup = $pdo->prepare("SELECT username FROM users WHERE id = ? AND role = 'guard' LIMIT 1");
    $lookup->execute([$del_id]);
    $guard = $lookup->fetch(PDO::FETCH_ASSOC);

    if ($guard) {
        $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'guard'")->execute([$del_id]);
        logAuditEvent($pdo, 'ADMIN_DELETE_GUARD', "Deleted security guard account: {$guard['username']} (ID #{$del_id}).");
        $success = "Guard account '{$guard['username']}' deleted.";
    }
}

$guards = $pdo->query("SELECT id, username, role FROM users WHERE role = 'guard' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Guard Management - VSU Visitor System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vsu-green: #0f5132;
            --surface-bg: #f6f8f7;
            --border-soft: #e5e9e7;
        }

        body {
            background-color: var(--surface-bg);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: #1f2937;
            overflow-x: hidden;
        }

        .navbar-vsu {
            background-color: var(--vsu-green);
        }

        .minimal-card {
            background: #ffffff;
            border: 1px solid var(--border-soft);
            border-radius: 14px;
            box-shadow: 0 2px 10px rgba(15, 81, 50, 0.03);
        }

        .guard-table thead th {
            background-color: #f8faf9;
            color: #4b5563;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            border-top: 1px solid var(--border-soft);
            border-bottom: 1px solid var(--border-soft);
            padding: 0.8rem 1rem;
            white-space: nowrap;
        }

        .guard-table tbody td {
            padding: 0.85rem 1rem;
            border-bottom: 1px solid #eef1f0;
            vertical-align: middle;
            font-size: 0.88rem;
        }

        .guard-table tbody tr:last-child td {
            border-bottom: none;
        }

        .role-pill {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 600;
            background-color: #eef5f1;
            color: #0f5132;
            border: 1px solid #cfe3d8;
        }

        .btn-quiet {
            background: #ffffff;
            border: 1px solid #dce2df;
            color: #374151;
        }

        .btn-quiet:hover {
            background: #f8faf9;
            color: #0f5132;
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-4">
  <div class="container">
    <a class="navbar-brand fw-bold fs-6" href="index.php">
        <i class="fa-solid fa-university text-warning me-2"></i>VSU Visitor System
    </a>
    <div class="ms-auto d-flex gap-2">
        <a href="index.php" class="btn btn-outline-light btn-sm rounded-3"><i class="fa-solid fa-arrow-left me-1"></i> Dashboard</a>
        <a href="audit_logs.php" class="btn btn-warning btn-sm text-dark fw-semibold rounded-3"><i class="fa-solid fa-shield-halved me-1"></i> Audit &amp; Backups</a>
    </div>
  </div>
</nav>

<div class="container mb-5">
    <div class="mb-4">
        <h4 class="fw-bold text-dark mb-1">Guard Management</h4>
        <p class="text-muted small mb-0">Create and manage security guard accounts for campus gate scanning.</p>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success small rounded-3 border-0 shadow-sm"><i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger small rounded-3 border-0 shadow-sm"><i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="row g-4 align-items-start">
        <!-- CREATE Guard Form -->
        <div class="col-md-4">
            <div class="minimal-card p-4">
                <h6 class="fw-bold text-dark mb-3"><i class="fa-solid fa-user-plus text-success me-2"></i>Add Security Guard</h6>
                <form method="POST">
                    <input type="hidden" name="action" value="create_guard">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-secondary">Guard Username *</label>
                        <input type="text" name="username" class="form-control form-control-sm rounded-3" placeholder="e.g., guard2" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-secondary">Password (min 8 chars) *</label>
                        <input type="password" name="password" minlength="8" class="form-control form-control-sm rounded-3" required>
                    </div>
                    <button type="submit" class="btn btn-success btn-sm w-100 py-2 rounded-3 fw-semibold">Create Guard Account</button>
                </form>
            </div>
        </div>

        <!-- READ / UPDATE / DELETE Guard Table -->
        <div class="col-md-8">
            <div class="minimal-card overflow-hidden">
                <div class="bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center" style="border-color: var(--border-soft) !important;">
                    <h6 class="mb-0 fw-bold text-dark"><i class="fa-solid fa-user-shield text-success me-2"></i>Security Guard Accounts</h6>
                    <span class="text-muted small"><?= count($guards) ?> account(s)</span>
                </div>
                <div class="table-responsive">
                    <table class="table guard-table mb-0 small">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Username</th>
                                <th>Role</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($guards) > 0): ?>
                                <?php $i = 1; foreach ($guards as $g): ?>
                                    <tr>
                                        <td class="text-muted"><?= $i++ ?></td>
                                        <td class="fw-semibold text-dark"><?= htmlspecialchars($g['username']) ?></td>
                                        <td><span class="role-pill"><?= htmlspecialchars($g['role']) ?></span></td>
                                        <td class="text-end text-nowrap">
                                            <button type="button" class="btn btn-quiet btn-sm rounded-3 me-1" data-bs-toggle="modal" data-bs-target="#editGuard<?= (int)$g['id'] ?>">
                                                <i class="fa-solid fa-pen-to-square me-1"></i> Edit
                                            </button>
                                            <a href="?delete_id=<?= (int)$g['id'] ?>" class="btn btn-outline-danger btn-sm rounded-3" onclick="return confirm('Delete guard account <?= htmlspecialchars($g['username'], ENT_QUOTES) ?>?');">
                                                <i class="fa-solid fa-trash me-1"></i> Delete
                                            </a>
                                        </td>
                                    </tr>

                                    <!-- Edit Guard Modal -->
                                    <div class="modal fade" id="editGuard<?= (int)$g['id'] ?>" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog modal-dialog-centered">
                                            <form method="POST" class="modal-content border-0 shadow">
                                                <div class="modal-header bg-success text-white">
                                                    <h6 class="modal-title fw-semibold">Edit Guard Account</h6>
                                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body small p-4">
                                                    <input type="hidden" name="action" value="update_guard">
                                                    <input type="hidden" name="guard_id" value="<?= (int)$g['id'] ?>">
                                                    <div class="mb-3">
                                                        <label class="form-label fw-semibold">Username *</label>
                                                        <input type="text" name="username" class="form-control form-control-sm rounded-3" value="<?= htmlspecialchars($g['username']) ?>" required>
                                                    </div>
                                                    <div class="mb-0">
                                                        <label class="form-label fw-semibold">New Password (leave blank to keep current)</label>
                                                        <input type="password" name="new_password" minlength="8" class="form-control form-control-sm rounded-3">
                                                    </div>
                                                </div>
                                                <div class="modal-footer bg-light">
                                                    <button type="button" class="btn btn-quiet btn-sm rounded-3" data-bs-dismiss="modal">Cancel</button>
                                                    <button type="submit" class="btn btn-success btn-sm rounded-3 fw-semibold">Save Changes</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="4" class="text-center p-4 text-muted">No security guard accounts found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
