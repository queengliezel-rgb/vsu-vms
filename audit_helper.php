<?php
function logAuditEvent(PDO $pdo, string $action, string $details = ''): void
{
    $userId   = $_SESSION['user_id'] ?? null;
    $username = $_SESSION['username'] ?? 'system';
    $role     = $_SESSION['role'] ?? 'unknown';
    $ip       = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    $stmt = $pdo->prepare(
        "INSERT INTO audit_logs (user_id, username, role, action, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$userId, $username, $role, $action, $details, $ip]);
}
