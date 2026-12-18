<?php
declare(strict_types=1);

final class AdminController
{
    public static function listUsers(PDO $pdo): never
    {
        Auth::requireRole($pdo, ['admin']);
        $rows = $pdo->query(
            "SELECT u.id, u.public_id, u.name, u.email, u.phone, u.status, u.admin_sub_role, u.avatar_url,
                    u.is_demo, u.created_at, r.slug AS role,
                    lp.business_name, lp.owner_type, lp.verification_status, lp.verification_doc,
                    tp.occupation, tp.income_bracket, tp.household_size, tp.preferred_suburbs, tp.move_in_date
             FROM users u
             JOIN roles r ON r.id = u.role_id
             LEFT JOIN landlord_profiles lp ON lp.user_id = u.id
             LEFT JOIN tenant_profiles tp ON tp.user_id = u.id
             ORDER BY u.id ASC"
        )->fetchAll();

        $users = array_map(fn($r) => Auth::formatUser($pdo, $r), $rows);
        Response::ok(['users' => $users]);
    }

    public static function updateUserStatus(PDO $pdo, int $userId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $status = Response::cleanStr($data['status'] ?? '', 20);
        if (!in_array($status, ['Active', 'Suspended'], true)) {
            Response::error('Status must be Active or Suspended.', 422);
        }

        $target = Auth::fetchUserById($pdo, $userId);
        if (!$target) {
            Response::error('User not found.', 404);
        }
        if ($target['role'] === 'admin') {
            Response::error('Administrator accounts cannot be suspended via this endpoint.', 403);
        }

        $pdo->prepare('UPDATE users SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$status, $userId]);
        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'USER_' . strtoupper($status), $target['email']);
        Response::ok(['user' => Auth::fetchUserById($pdo, $userId)]);
    }

    public static function listReports(PDO $pdo): never
    {
        Auth::requireRole($pdo, ['admin']);
        $rows = $pdo->query(
            "SELECT r.*, p.title AS property_title, p.verification_status AS property_verification_status,
                    u.name AS reporter_name
             FROM property_reports r
             LEFT JOIN properties p ON p.id = r.property_id
             JOIN users u ON u.id = r.reporter_id
             ORDER BY r.id DESC"
        )->fetchAll();
        $reports = array_map(fn($r) => [
            'id' => (int)$r['id'],
            'publicId' => $r['public_id'],
            'propertyId' => $r['property_id'] ? (int)$r['property_id'] : null,
            'propertyTitle' => $r['property_title'],
            'propertyVerificationStatus' => $r['property_verification_status'],
            'reporterId' => (int)$r['reporter_id'],
            'reporterName' => $r['reporter_name'],
            'category' => $r['category'],
            'details' => $r['details'],
            'status' => $r['status'],
            'createdAt' => substr((string)$r['created_at'], 0, 10),
        ], $rows);
        Response::ok(['reports' => $reports]);
    }

    public static function createReport(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        Auth::rateLimit($pdo, 'create_report', 10, 600);
        $data = Response::body();
        $details = Response::cleanStr($data['details'] ?? '', 2000);
        $category = Response::cleanStr($data['category'] ?? 'Suspicious Listing / Fee Demand', 120);
        $propertyId = !empty($data['propertyId']) ? (int)$data['propertyId'] : null;

        if ($details === '') {
            Response::error('Report details are required.', 422);
        }

        $pubId = 'rep_' . bin2hex(random_bytes(5));
        $pdo->prepare(
            "INSERT INTO property_reports (public_id, property_id, reporter_id, category, details, status)
             VALUES (?, ?, ?, ?, ?, 'Open')"
        )->execute([$pubId, $propertyId, (int)$user['id'], $category, $details]);
        $rid = (int)$pdo->lastInsertId();

        Audit::log($pdo, (int)$user['id'], $user['name'], 'REPORT_SUBMITTED', $category . ($propertyId ? " (Property #{$propertyId})" : ''));
        Audit::notifyAdmins($pdo, "New report submitted by {$user['name']}: {$category}", 'report');

        Response::ok(['id' => $rid, 'publicId' => $pubId], 201);
    }

    public static function resolveReport(PDO $pdo, int $reportId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $status = in_array($data['status'] ?? 'Resolved', ['Investigating', 'Resolved', 'Dismissed'], true)
            ? $data['status'] : 'Resolved';
        $notes = Response::cleanStr($data['notes'] ?? '', 500);

        $pdo->prepare('UPDATE property_reports SET status = ?, resolution_notes = ?, resolved_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$status, $notes ?: null, (int)$admin['id'], $reportId]);
        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'REPORT_' . strtoupper($status), "Report #{$reportId}");
        Response::ok(['status' => $status]);
    }

    public static function listAuditLogs(PDO $pdo): never
    {
        Auth::requireRole($pdo, ['admin']);
        $rows = $pdo->query('SELECT id, actor_label, action, target, ip_address, created_at FROM audit_logs ORDER BY id DESC LIMIT 150')->fetchAll();
        $logs = array_map(fn($r) => [
            'id' => (int)$r['id'],
            'actor' => $r['actor_label'],
            'action' => $r['action'],
            'target' => $r['target'],
            'ip' => $r['ip_address'],
            'time' => substr((string)$r['created_at'], 0, 16),
        ], $rows);
        Response::ok(['auditLogs' => $logs]);
    }

    public static function getSettings(PDO $pdo): never
    {
        Auth::requireRole($pdo, ['admin']);
        Response::ok(['settings' => Confidence::getSettings($pdo)]);
    }

    public static function updateSettings(PDO $pdo): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();

        $pairs = [];
        if (isset($data['aiModerationEnabled'])) {
            $pairs['ai_moderation_enabled'] = $data['aiModerationEnabled'] ? '1' : '0';
        }
        if (isset($data['requireAdminVerificationForBadge'])) {
            $pairs['require_admin_verification_for_badge'] = $data['requireAdminVerificationForBadge'] ? '1' : '0';
        }
        if (isset($data['confirmationDays'])) {
            $pairs['availability_confirmation_days'] = (string)max(1, min(90, (int)$data['confirmationDays']));
        }
        if (isset($data['graceDays'])) {
            $pairs['availability_grace_days'] = (string)max(0, min(60, (int)$data['graceDays']));
        }
        if (isset($data['documentRetentionDays'])) {
            $pairs['document_retention_days'] = (string)max(7, min(365, (int)$data['documentRetentionDays']));
        }

        $sql = Database::driver() === 'mysql'
            ? 'INSERT INTO application_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
            : 'INSERT OR REPLACE INTO application_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)';
        $stmt = $pdo->prepare($sql);
        foreach ($pairs as $k => $v) {
            $stmt->execute([$k, $v, (int)$admin['id']]);
        }

        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'SYSTEM_SETTINGS_UPDATED', json_encode($pairs));
        Response::ok(['settings' => Confidence::getSettings($pdo)]);
    }
}
