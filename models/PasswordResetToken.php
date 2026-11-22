<?php
/**
 * Password Reset Token Model
 * FIXED: Timezone issue for Asia/Manila
 */

class PasswordResetToken {
    private $conn;
    private $table = 'password_reset_tokens';

    public function __construct($pdo) {
        $this->conn = $pdo;
        
        // Set timezone to Asia/Manila (Philippines)
        date_default_timezone_set('Asia/Manila');
        
        // Also set MySQL timezone to match
        try {
            $this->conn->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
        }
    }

    /**
     * Create a new reset token
     */
    public function createResetToken(int $userId, string $token): ?array {
        $code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->conn->beginTransaction();
        try {
            $delete = $this->conn->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?');
            $delete->execute([$userId]);

            $insert = $this->conn->prepare("
                INSERT INTO password_reset_tokens (user_id, token, code, expires_at)
                VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))
            ");
            $insert->execute([$userId, $token, $code]);
            $this->conn->commit();
            return ['code' => $code];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log('Could not create a password reset token: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Verify reset code
     */
    public function verifyResetCode(string $token, string $code): ?array {
        if (!$this->conn->inTransaction()) {
            throw new LogicException('Reset code verification requires a transaction.');
        }

        $stmt = $this->conn->prepare(
            "SELECT id, user_id, code FROM password_reset_tokens
             WHERE token = ? AND is_used = 0 AND attempts < 5 AND expires_at > NOW()
             LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$token]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$result) {
            return null;
        }

        if (!hash_equals((string)$result['code'], $code)) {
            $update = $this->conn->prepare('UPDATE password_reset_tokens SET attempts = attempts + 1 WHERE id = ?');
            $update->execute([$result['id']]);
            return null;
        }

        return $result;
    }

    /**
     * Mark token as used
     */
    public function markTokenAsUsed($token) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET is_used = 1 
                      WHERE token = :token";
            
            $stmt = $this->conn->prepare($query);
            
            if (!$stmt) {
                return false;
            }
            
            $stmt->bindParam(':token', $token, PDO::PARAM_STR);
            
            return $stmt->execute();
            
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Get token details
     */
    public function getTokenByToken($token) {
        try {
            $current_time = date('Y-m-d H:i:s');
            
            $query = "SELECT * FROM " . $this->table . " 
                      WHERE token = :token 
                      AND is_used = 0 
                      AND expires_at > :current_time
                      LIMIT 1";
            
            $stmt = $this->conn->prepare($query);
            
            if (!$stmt) {
                return null;
            }
            
            $stmt->bindParam(':token', $token, PDO::PARAM_STR);
            $stmt->bindParam(':current_time', $current_time, PDO::PARAM_STR);
            $stmt->execute();
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            return $result ? $result : null;
            
        } catch (PDOException $e) {
            return null;
        }
    }

    /**
     * Delete expired tokens (cleanup)
     */
    public function deleteExpiredTokens() {
        try {
            $current_time = date('Y-m-d H:i:s');
            
            $query = "DELETE FROM " . $this->table . " 
                      WHERE expires_at < :current_time OR is_used = 1";
            
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':current_time', $current_time, PDO::PARAM_STR);
            
            return $stmt->execute();
            
        } catch (PDOException $e) {
            return false;
        }
    }
}
?>
