<?php
ob_start();
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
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
    <title>VSU VisitTrack - Manage Security Guards</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background-color: #f3f6f4; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .navbar-vsu { background-color: #0f5132; }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark navbar-vsu shadow-sm mb-4">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php">
        <i class="fa-solid fa-university text-warning me-2"></i>VSU VisitTrack - Guard Management
    </a>
    <div class="ms-auto d-flex gap-2">
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fa-solid fa-arrow-left me-1"></i> Dashboard</a>
        <a href="audit_logs.php" class="btn btn-warning btn-sm text-dark fw-semibold"><i class="fa-solid fa-shield-halved me-1"></i> Audit &amp; Backups</a>
    </div>
  </div>
</nav>

<div class="container mb-5">
    <?php if ($success): ?>
        <div class="alert alert-success small"><i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger small"><i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- CREATE Guard Form -->
        <div class="col-md-4">
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <h5 class="fw-bold text-success mb-3"><i class="fa-solid fa-user-plus me-2"></i>Add Security Guard</h5>
                <form method="POST">
                    <input type="hidden" name="action" value="create_guard">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Guard Username *</label>
                        <input type="text" name="username" class="form-control form-control-sm" placeholder="e.g., guard2" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Password (min 8 chars) *</label>
                        <input type="password" name="password" minlength="8" class="form-control form-control-sm" required>
                    </div>
                    <button type="submit" class="btn btn-success btn-sm w-100 fw-semibold">Create Guard Account</button>
                </form>
            </div>
        </div>

        <!-- READ / UPDATE / DELETE Guard Table -->
        <div class="col-md-8">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0 fw-bold text-success"><i class="fa-solid fa-user-shield me-2"></i>Security Guard Accounts</h5>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-dark">
                                <tr>
                                    <th>#</th>
                                    <th>Username</th>
                                    <th>Role</th>
                                    <th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($guards) > 0): ?>
                                    <?php $i = 1; foreach ($guards as $g): ?>
                                        <tr>
                                            <td class="fw-bold"><?= $i++ ?></td>
                                            <td class="fw-semibold"><?= htmlspecialchars($g['username']) ?></td>
                                            <td><span class="badge bg-primary">guard</span></td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-warning btn-sm text-dark" data-bs-toggle="modal" data-bs-target="#editGuard<?= (int)$g['id'] ?>">
                                                    <i class="fa-solid fa-pen-to-square"></i> Edit
                                                </button>
                                                <a href="manage_guards.php?delete_id=<?= (int)$g['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Delete guard account <?= htmlspecialchars($g['username'], ENT_QUOTES) ?>?');">
                                                    <i class="fa-solid fa-trash"></i> Delete
                                                </a>
                                            </td>
                                        </tr>

                                        <!-- Edit Guard Modal -->
                                        <div class="modal fade" id="editGuard<?= (int)$g['id'] ?>" tabindex="-1" aria-hidden="true">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <form method="POST" class="modal-content">
                                                    <div class="modal-header bg-warning text-dark">
                                                        <h5 class="modal-title fw-bold">Edit Guard Account</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body small">
                                                        <input type="hidden" name="action" value="update_guard">
                                                        <input type="hidden" name="guard_id" value="<?= (int)$g['id'] ?>">
                                                        <div class="mb-3">
                                                            <label class="form-label fw-semibold">Username *</label>
                                                            <input type="text" name="username" class="form-control form-control-sm" value="<?= htmlspecialchars($g['username']) ?>" required>
                                                        </div>
                                                        <div class="mb-2">
                                                            <label class="form-label fw-semibold">New Password (leave blank to keep current)</label>
                                                            <input type="password" name="new_password" minlength="8" class="form-control form-control-sm">
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                        <button type="submit" class="btn btn-success btn-sm fw-semibold">Save Changes</button>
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
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
