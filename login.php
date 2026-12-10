<?php
ob_start();
session_start();
require_once 'config.php';

if (file_exists('audit_helper.php')) {
    require_once 'audit_helper.php';
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!isset($_SESSION['staff_login_attempts']) || !is_array($_SESSION['staff_login_attempts'])) {
    $_SESSION['staff_login_attempts'] = [];
}

$error = '';
$username_val = '';
$max_attempts = 5;
$lockout_seconds = 120;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_csrf = $_POST['csrf_token'] ?? '';
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $username_val = $username;

    $throttle_key = md5(strtolower($username) . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'local'));
    $now = time();
    $attempt = $_SESSION['staff_login_attempts'][$throttle_key] ?? ['count' => 0, 'locked_until' => 0];

    if (!empty($attempt['locked_until']) && $attempt['locked_until'] > $now) {
        $wait = (int)($attempt['locked_until'] - $now);
        $error = "Too many failed login attempts. Please try again in {$wait} second(s).";
    } elseif (!hash_equals($_SESSION['csrf_token'], (string)$submitted_csrf)) {
        $error = "Invalid session token. Please refresh and try again.";
    } elseif ($username === '' || $password === '') {
        $error = "Please enter both username and password.";
    } else {
        $stmt = $pdo->prepare("SELECT id, username, password, role FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        $stored_pw = (string)($user['password'] ?? '');
        $authenticated = false;

        if ($user && $stored_pw !== '') {
            if (password_verify($password, $stored_pw)) {
                $authenticated = true;
                if (password_needs_rehash($stored_pw, PASSWORD_DEFAULT)) {
                    $new_hash = password_hash($password, PASSWORD_DEFAULT);
                    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$new_hash, $user['id']]);
                }
            } elseif (
                !str_starts_with($stored_pw, '$2y$') &&
                !str_starts_with($stored_pw, '$2a$') &&
                !str_starts_with($stored_pw, '$argon2') &&
                hash_equals($stored_pw, $password)
            ) {
                // Legacy plaintext fallback: upgrade to bcrypt hash on successful sign-in
                $authenticated = true;
                $upgraded_hash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$upgraded_hash, $user['id']]);
            }
        }

        if ($authenticated) {
            unset($_SESSION['staff_login_attempts'][$throttle_key]);
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            $role = strtolower((string)($user['role'] ?? ''));
            $_SESSION['user_id']  = (int)$user['id'];
            $_SESSION['username'] = (string)$user['username'];
            $_SESSION['role']     = $role;

            if (function_exists('logAuditEvent')) {
                logAuditEvent($pdo, strtoupper($role ?: 'STAFF') . '_LOGIN', "Staff user '{$user['username']}' logged in.");
            }

            ob_end_clean();
            if ($role === 'guard') {
                header("Location: guard_scan.php");
            } else {
                header("Location: index.php");
            }
            exit;
        } else {
            $attempt['count'] = ((int)($attempt['count'] ?? 0)) + 1;
            if ($attempt['count'] >= $max_attempts) {
                $attempt['locked_until'] = $now + $lockout_seconds;
                $attempt['count'] = 0;
                $error = "Too many failed login attempts. Locked for {$lockout_seconds} seconds.";
            } else {
                $left = $max_attempts - $attempt['count'];
                $error = "Invalid username or password! ({$left} attempt(s) left)";
            }
            $_SESSION['staff_login_attempts'][$throttle_key] = $attempt;

            if (function_exists('logAuditEvent')) {
                logAuditEvent($pdo, 'FAILED_STAFF_LOGIN', "Failed login attempt for '{$username}'.");
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU VMS - Admin & Guard Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background-color: #f3f6f4; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; min-height: 100vh; display: flex; align-items: center; justify-content: center; margin: 0; padding: 16px; }
        .login-card { background: #ffffff; border-radius: 16px; box-shadow: 0 10px 30px rgba(0,0,0,0.05); width: 100%; max-width: 420px; padding: 35px 30px; border: 1px solid #e9ecef; }
        .brand-text { font-weight: 800; font-size: 0.95rem; color: #0f5132; letter-spacing: 0.5px; margin-bottom: 20px; display: flex; align-items: center; gap: 8px; }
        .brand-text span { color: #ffc107; }
        .login-title { font-weight: 700; color: #1a1a1a; font-size: 1.6rem; margin-bottom: 6px; }
        .login-subtitle { color: #6c757d; font-size: 0.88rem; margin-bottom: 25px; }
        .form-label { font-weight: 600; color: #333; font-size: 0.85rem; margin-bottom: 6px; }
        .form-control { padding: 11px 14px; border-radius: 8px; border: 1px solid #ced4da; font-size: 0.92rem; }
        .form-control:focus { border-color: #198754; box-shadow: 0 0 0 0.2rem rgba(25, 135, 84, 0.15); }
        .password-box { position: relative; }
        .password-box .form-control { padding-right: 42px; }
        .eye-toggle-btn { position: absolute; top: 50%; right: 10px; transform: translateY(-50%); background: transparent; border: none; color: #6c757d; padding: 4px 6px; cursor: pointer; }
        .eye-toggle-btn:hover { color: #0f5132; }
        .btn-green { background-color: #0f5132; color: #fff; font-weight: 700; padding: 12px; border-radius: 8px; border: none; width: 100%; transition: background-color 0.2s; }
        .btn-green:hover { background-color: #157347; color: #fff; }
        .link-green { color: #198754; font-weight: 600; text-decoration: none; }
        .link-green:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="login-card">
        <div class="brand-text">
            <i class="fa-solid fa-shield-halved text-success fs-5"></i> VSU <span>STAFF PORTAL</span>
        </div>
        <h1 class="login-title">Guard & Admin Login</h1>
        <p class="login-subtitle">Sign in with your system account credentials to access gate scanner and management portal.</p>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 px-3 mb-3 text-center small border-0 rounded-3">
                <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

            <div class="mb-3">
                <label class="form-label">Username</label>
                <input type="text" name="username" class="form-control" placeholder="Enter username" value="<?= htmlspecialchars($username_val) ?>" required>
            </div>
            
            <div class="mb-4">
                <label class="form-label">Password</label>
                <div class="password-box">
                    <input type="password" name="password" id="staffPassword" class="form-control" placeholder="Enter password" required>
                    <button type="button" class="eye-toggle-btn" id="toggleStaffPassword" aria-label="Show or hide password">
                        <i class="fa-solid fa-eye" id="staffPasswordIcon"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-green mb-3">
                <i class="fa-solid fa-right-to-bracket me-1"></i> Log in as Guard / Admin
            </button>
        </form>

        <div class="pt-3 border-top text-center">
            <span class="text-muted small">Are you a visitor?</span>
            <a href="visitor_login.php" class="link-green small ms-1">Go to Visitor Login</a>
        </div>
    </div>

    <script>
        document.getElementById('toggleStaffPassword')?.addEventListener('click', function () {
            const input = document.getElementById('staffPassword');
            const icon = document.getElementById('staffPasswordIcon');
            if (!input || !icon) return;
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            icon.classList.toggle('fa-eye', !show);
            icon.classList.toggle('fa-eye-slash', show);
        });
    </script>
</body>
</html>
