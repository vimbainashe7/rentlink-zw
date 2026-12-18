<?php
declare(strict_types=1);

final class OrganisationController
{
    public static function list(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        if ($user['role'] === 'admin') {
            $rows = $pdo->query(
                'SELECT o.*,
                        (SELECT COUNT(*) FROM organisation_users ou WHERE ou.organisation_id = o.id) AS staff_count,
                        (SELECT COUNT(*) FROM properties p WHERE p.organisation_id = o.id) AS properties_count
                 FROM organisations o ORDER BY o.id ASC'
            )->fetchAll();
            Response::ok(['organisations' => $rows]);
        }

        if ($user['role'] === 'landlord') {
            $orgIds = Auth::userOrgIds($user);
            if (!$orgIds) {
                Response::ok(['organisations' => []]);
            }
            $in = implode(',', array_fill(0, count($orgIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM organisations WHERE id IN ({$in})");
            $stmt->execute($orgIds);
            Response::ok(['organisations' => $stmt->fetchAll()]);
        }

        Response::error('Forbidden.', 403);
    }

    public static function create(PDO $pdo): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $name = Response::cleanStr($data['name'] ?? '', 160);
        if ($name === '') {
            Response::error('Organisation name is required.', 422);
        }
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? 'org');
        $slug = trim($slug, '-') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);

        $stmt = $pdo->prepare(
            "INSERT INTO organisations (slug, name, registration_number, contact_email, contact_phone, address, status, is_demo)
             VALUES (?, ?, ?, ?, ?, ?, 'Active', 0)"
        );
        $stmt->execute([
            $slug,
            $name,
            Response::cleanStr($data['registrationNumber'] ?? '', 80),
            Response::cleanStr($data['contactEmail'] ?? '', 160),
            Response::cleanStr($data['contactPhone'] ?? '', 40),
            Response::cleanStr($data['address'] ?? '', 255),
        ]);
        $id = (int)$pdo->lastInsertId();
        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'ORGANISATION_CREATED', $name);

        Response::ok(['id' => $id, 'slug' => $slug], 201);
    }

    public static function assignStaff(PDO $pdo, int $orgId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $userId = (int)($data['userId'] ?? 0);
        $orgRole = Response::cleanStr($data['orgRole'] ?? 'Property Officer', 40);
        if (!in_array($orgRole, ['Org Admin', 'Leasing Manager', 'Property Officer'], true)) {
            $orgRole = 'Property Officer';
        }
        if ($userId <= 0) {
            Response::error('Valid userId is required.', 422);
        }

        $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $pdo->prepare("{$ignore} INTO organisation_users (organisation_id, user_id, org_role) VALUES (?, ?, ?)")
            ->execute([$orgId, $userId, $orgRole]);
        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'ORG_STAFF_ASSIGNED', "org#{$orgId} <- user#{$userId}");
        Response::ok(['message' => 'Staff assigned to organisation.']);
    }

    public static function staffList(PDO $pdo, int $orgId): never
    {
        $user = Auth::requireRole($pdo, ['admin', 'landlord']);
        if ($user['role'] === 'landlord' && !in_array($orgId, Auth::userOrgIds($user), true)) {
            Audit::log($pdo, (int)$user['id'], $user['name'], 'ORG_ISOLATION_BLOCKED', "Attempted org#{$orgId}");
            Response::error('Forbidden: you cannot access another organisation\'s records.', 403);
        }
        $stmt = $pdo->prepare(
            "SELECT u.id, u.public_id, u.name, u.email, u.phone, u.status, ou.org_role
             FROM organisation_users ou
             JOIN users u ON u.id = ou.user_id
             WHERE ou.organisation_id = ?"
        );
        $stmt->execute([$orgId]);
        Response::ok(['staff' => $stmt->fetchAll()]);
    }
}
