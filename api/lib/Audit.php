<?php
declare(strict_types=1);

final class Audit
{
    public static function log(PDO $pdo, ?int $actorId, string $actorLabel, string $action, string $target, ?array $meta = null): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (actor_id, actor_label, action, target, ip_address, metadata_json)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $actorId,
            mb_substr($actorLabel, 0, 160),
            mb_substr($action, 0, 80),
            mb_substr($target, 0, 255),
            mb_substr((string)$ip, 0, 45),
            $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }

    public static function notify(PDO $pdo, int $userId, string $message, string $type = 'info'): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, type, message, is_read) VALUES (?, ?, ?, 0)'
        );
        $stmt->execute([$userId, mb_substr($type, 0, 40), mb_substr($message, 0, 512)]);
    }

    public static function notifyAdmins(PDO $pdo, string $message, string $type = 'moderation'): void
    {
        $rows = $pdo->query(
            "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'admin' AND u.status = 'Active'"
        )->fetchAll();
        foreach ($rows as $row) {
            self::notify($pdo, (int)$row['id'], $message, $type);
        }
    }
}
