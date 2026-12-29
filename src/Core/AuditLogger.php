<?php

declare(strict_types=1);

namespace App\Core;

class AuditLogger
{
    public static function log(
        string $action,
        ?int $userId = null,
        ?string $targetType = null,
        string|int|null $targetId = null,
        ?string $details = null
    ): void {
        $pdo = Database::getInstance()->getConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, target_type, target_id, details, ip_address)
             VALUES (:user_id, :action, :target_type, :target_id, :details, :ip_address)'
        );

        $stmt->execute([
            ':user_id' => $userId,
            ':action' => $action,
            ':target_type' => $targetType,
            ':target_id' => $targetId !== null ? (string) $targetId : null,
            ':details' => $details,
            ':ip_address' => is_string($ip) ? $ip : null,
        ]);
    }
}