<?php
declare(strict_types=1);

final class NotificationController
{
    public static function list(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $stmt = $pdo->prepare('SELECT id, type, message, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50');
        $stmt->execute([(int)$user['id']]);
        $rows = array_map(fn($r) => [
            'id' => (int)$r['id'],
            'type' => $r['type'],
            'text' => $r['message'],
            'read' => (bool)$r['is_read'],
            'time' => substr((string)$r['created_at'], 0, 16),
        ], $stmt->fetchAll());
        Response::ok(['notifications' => $rows]);
    }

    public static function markAllRead(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([(int)$user['id']]);
        Response::ok(['message' => 'Notifications marked as read.']);
    }
}
