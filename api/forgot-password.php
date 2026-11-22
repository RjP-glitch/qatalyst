<?php

require_once dirname(__DIR__) . '/config/security.php';
require_once __DIR__ . '/Response.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
setCorsHeaders();
setSecurityHeaders();
handlePreflight();

function consumeResetRequest(PDO $pdo, string $key, int $limit, int $windowSeconds): bool
{
    $insert = $pdo->prepare("
        INSERT INTO password_reset_request_limits (bucket, expires_at, requests)
        VALUES (?, DATE_ADD(NOW(), INTERVAL ? SECOND), 0)
        ON DUPLICATE KEY UPDATE bucket = bucket
    ");
    $insert->execute([$key, $windowSeconds]);

    $update = $pdo->prepare("
        UPDATE password_reset_request_limits
        SET requests = IF(expires_at <= NOW(), 1, requests + 1),
            expires_at = IF(expires_at <= NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), expires_at)
        WHERE bucket = ? AND (expires_at <= NOW() OR requests < ?)
    ");
    $update->execute([$windowSeconds, $key, $limit]);
    return $update->rowCount() === 1;
}

$response = new Response();
$pdo = null;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $response->error('Method not allowed.', [], 405);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $response->error('Enter a valid email address.', [], 400);
    }

    require_once dirname(__DIR__) . '/config/database.php';
    require_once dirname(__DIR__) . '/config/audit_log.php';
    require_once dirname(__DIR__) . '/models/User.php';
    require_once dirname(__DIR__) . '/models/PasswordResetToken.php';

    $pdo = getDB();
    if (random_int(1, 100) === 1) {
        $pdo->exec('DELETE FROM password_reset_request_limits WHERE expires_at <= NOW() ORDER BY expires_at LIMIT 200');
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $pdo->beginTransaction();
    $allowed = consumeResetRequest($pdo, hash('sha256', 'ip:' . $ip), 20, 900)
        && consumeResetRequest($pdo, hash('sha256', 'email:' . strtolower($email)), 1, 60);
    $pdo->commit();
    if (!$allowed) {
        $response->error('Too many requests. Please wait before requesting another code.', [], 429);
    }

    $user = (new User($pdo))->getUserByEmail($email);
    $token = bin2hex(random_bytes(50));
    $reset = $user ? (new PasswordResetToken($pdo))->createResetToken((int)$user['id'], $token) : null;

    // Finish the public response before SMTP when the server supports it.
    $notify = static function () use ($pdo, $user, $reset): void {
        $sent = false;
        if ($reset) {
            try {
                require_once dirname(__DIR__) . '/helpers/EmailHelper.php';
                $sent = (new EmailHelper())->sendPasswordResetCode($user['email'], $reset['code'], $user['full_name'] ?? 'User');
            } catch (Throwable $e) {
                error_log('Password reset email delivery failed.');
            }
        }

        auditLog([
            'pdo' => $pdo,
            'user_id' => $user ? (int)$user['id'] : null,
            'role' => (string)($user['role'] ?? 'unknown'),
            'action' => 'password_reset_request',
            'module' => 'auth',
            'status' => $sent ? 'success' : 'failed',
            'description' => $sent ? 'Password reset code issued and email sent' : 'Password reset email was not sent',
        ]);
    };

    if (function_exists('fastcgi_finish_request')) {
        register_shutdown_function(static function () use ($notify): void {
            fastcgi_finish_request();
            $notify();
        });
    } else {
        $notify();
    }

    $response->success(['token' => $token], 'If an account exists, a verification code will be sent to that email.');
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Password reset request failed: ' . $e->getMessage());
    $response->error('Unable to process the request. Please try again.', [], 500);
}
