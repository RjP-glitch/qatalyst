<?php
/**
 * Verify 2FA Code API Endpoint
 * POST /api/verify-2fa.php
 *
 * Body: { "temp_token": "...", "code": "123456" }
 * On success → creates a real login_session and returns session_token.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

if (ob_get_level()) ob_end_clean();
ob_start();

// SECURITY: Secure CORS configuration
require_once dirname(__DIR__) . '/config/security.php';

header('Content-Type: application/json; charset=utf-8');
setCorsHeaders();
setSecurityHeaders();
handlePreflight();

$base_path = dirname(__DIR__);
require_once $base_path . '/config/database.php';
require_once $base_path . '/config/audit_log.php';

// ---------- helpers ----------
function jsonSuccess($data, $msg = 'Success') {
    ob_end_clean();
    http_response_code(200);
    echo json_encode(['success' => true, 'message' => $msg, 'data' => $data], JSON_UNESCAPED_SLASHES);
    exit;
}

function jsonError($msg, $code = 400) {
    ob_end_clean();
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonError('Method not allowed', 405);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $temp_token = is_string($input['temp_token'] ?? null) ? trim($input['temp_token']) : '';
    $code       = is_string($input['code'] ?? null) ? trim($input['code']) : '';

    // Allow resend with empty code
    $action = isset($input['action']) ? $input['action'] : '';
    if ($temp_token === '' || ($action !== 'resend' && !preg_match('/^[0-9]{6}$/D', $code))) {
        jsonError('Verification code is required');
    }

    $db = getDB();
    auditEnsureTable($db);

    // ---- action: resend ----
    if ($action === 'resend') {
        // Resend only within the original active challenge.
        $stmt = $db->prepare("
            SELECT tfc.id, tfc.user_id, u.email, u.full_name
            FROM two_factor_codes tfc
            INNER JOIN users u ON u.id = tfc.user_id
            WHERE tfc.temp_token = :token AND u.status = 'active' AND u.account_type = 'sdo_personnel'
            ORDER BY tfc.id DESC LIMIT 1
        ");
        $stmt->execute([':token' => $temp_token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            auditLog([
                'pdo' => $db,
                'role' => 'unknown',
                'action' => '2fa_resend',
                'module' => 'auth',
                'status' => 'failed',
                'description' => '2FA resend attempted with invalid or expired temp token',
            ]);
            jsonError('Invalid session. Please log in again.', 401);
        }

        $new_code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $stmt = $db->prepare("
            UPDATE two_factor_codes
            SET code = :code, created_at = NOW()
            WHERE id = :id AND is_used = 0 AND attempts < 5
              AND expires_at > NOW()
              AND created_at <= DATE_SUB(NOW(), INTERVAL 30 SECOND)
        ");
        $stmt->execute([':code' => $new_code, ':id' => $row['id']]);
        if ($stmt->rowCount() !== 1) {
            jsonError('Please wait before resending, or sign in again if the challenge has expired.', 429);
        }

        // Send email
        require_once $base_path . '/helpers/EmailHelper.php';
        $emailHelper = new EmailHelper();
        $emailHelper->sendVerificationCode($row['email'], $new_code, $row['full_name'] ?? 'User');

        auditLog([
            'pdo' => $db,
            'user_id' => (int)$row['user_id'],
            'role' => 'viewer',
            'action' => '2fa_resend',
            'module' => 'auth',
            'status' => 'success',
            'description' => '2FA verification code resent',
        ]);

        jsonSuccess(null, 'A new verification code has been sent to your email');
    }

    // ---- action: verify code ----
    $db->beginTransaction();
    $stmt = $db->prepare("
        SELECT tfc.*, (tfc.expires_at <= NOW()) AS expired, u.email, u.full_name, u.email_verified, u.role
        FROM two_factor_codes tfc
        INNER JOIN users u ON u.id = tfc.user_id
        WHERE tfc.temp_token = :token AND u.status = 'active' AND u.account_type = 'sdo_personnel'
        ORDER BY tfc.id DESC LIMIT 1 FOR UPDATE
    ");
    $stmt->execute([':token' => $temp_token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['is_used']) {
        $db->rollBack();
        auditLog([
            'pdo' => $db,
            'role' => 'unknown',
            'action' => '2fa_verify',
            'module' => 'auth',
            'status' => 'failed',
            'description' => '2FA verify attempted with invalid or expired temp token',
        ]);
        jsonError('Invalid or expired verification session. Please log in again.', 401);
    }

    // Check max attempts (5)
    if ($row['attempts'] >= 5) {
        $db->rollBack();
        auditLog([
            'pdo' => $db,
            'user_id' => (int)$row['user_id'],
            'role' => (string)($row['role'] ?? 'viewer'),
            'action' => '2fa_verify',
            'module' => 'auth',
            'status' => 'failed',
            'description' => '2FA verify blocked due to max attempts reached',
        ]);
        jsonError('Too many attempts. Please log in again.', 429);
    }

    if ($row['expired']) {
        $db->rollBack();
        auditLog([
            'pdo' => $db,
            'user_id' => (int)$row['user_id'],
            'role' => (string)($row['role'] ?? 'viewer'),
            'action' => '2fa_verify',
            'module' => 'auth',
            'status' => 'failed',
            'description' => '2FA verify failed because code expired',
        ]);
        jsonError('Verification code has expired. Please log in again.');
    }

    // Check code
    if (!hash_equals((string)$row['code'], $code)) {
        $db->prepare('UPDATE two_factor_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        $db->commit();
        $remaining = 4 - $row['attempts'];
        auditLog([
            'pdo' => $db,
            'user_id' => (int)$row['user_id'],
            'role' => (string)($row['role'] ?? 'viewer'),
            'action' => '2fa_verify',
            'module' => 'auth',
            'status' => 'failed',
            'description' => '2FA verify failed due to incorrect code',
        ]);
        jsonError("Invalid code. $remaining attempt(s) remaining.");
    }

    // ---- Code is correct — mark used, create session ----
    $db->prepare("UPDATE two_factor_codes SET is_used = 1 WHERE id = :id")
       ->execute([':id' => $row['id']]);

    // If email is not verified, issue a short-lived verify_token so the client
    // can complete email verification after 2FA.
    $verify_token = null;
    if (!(bool)$row['email_verified']) {
        $verify_token   = bin2hex(random_bytes(16));
        $verify_expires = date('Y-m-d H:i:s', strtotime('+15 minutes'));
        $db->prepare("UPDATE users SET verify_token = :token, verify_token_expires = :exp WHERE id = :id")
           ->execute([
               ':token' => $verify_token,
               ':exp'   => $verify_expires,
               ':id'    => (int)$row['user_id'],
           ]);
    }

    // Create real session
    $session_token = bin2hex(random_bytes(50));
    $ip_address    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $user_agent    = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    $expires_at    = date('Y-m-d H:i:s', strtotime('+24 hours'));

    $stmt = $db->prepare("
        INSERT INTO login_sessions (user_id, session_token, ip_address, user_agent, expires_at)
        VALUES (:uid, :token, :ip, :ua, :exp)
    ");
    $stmt->execute([
        ':uid'   => $row['user_id'],
        ':token' => $session_token,
        ':ip'    => $ip_address,
        ':ua'    => $user_agent,
        ':exp'   => $expires_at
    ]);
    $db->commit();

    // SECURITY: Set session token as HttpOnly cookie
    $is_secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie('session_token', $session_token, [
        'expires'  => strtotime('+24 hours'),
        'path'     => '/',
        'secure'   => $is_secure,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    auditLog([
        'pdo' => $db,
        'user_id' => (int)$row['user_id'],
        'role' => (string)($row['role'] ?? 'viewer'),
        'action' => '2fa_verify',
        'module' => 'auth',
        'status' => 'success',
        'description' => '2FA verified and login session created',
    ]);

    jsonSuccess([
        'user_id'        => (int)$row['user_id'],
        'email'          => $row['email'],
        'full_name'      => $row['full_name'] ?? 'User',
        'email_verified' => (bool)$row['email_verified'],
        'role'           => $row['role'] ?? 'viewer',
        'verify_token'   => $verify_token,
        'session_token'  => $session_token,
        'expires_at'     => $expires_at
    ], 'Verification successful');

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('2FA Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    jsonError('Unable to verify the code. Please try again.', 500);
}
