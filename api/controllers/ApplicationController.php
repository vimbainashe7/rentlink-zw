<?php
declare(strict_types=1);

final class ApplicationController
{
    public static function list(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $params = [];
        $where = '';

        if ($user['role'] === 'tenant') {
            $where = 'WHERE a.tenant_id = ?';
            $params[] = (int)$user['id'];
        } elseif ($user['role'] === 'landlord') {
            $orgIds = Auth::userOrgIds($user);
            if ($orgIds) {
                $in = implode(',', array_fill(0, count($orgIds), '?'));
                $where = "WHERE (a.landlord_id = ? OR p.organisation_id IN ({$in}))";
                $params[] = (int)$user['id'];
                foreach ($orgIds as $oid) {
                    $params[] = $oid;
                }
            } else {
                $where = 'WHERE a.landlord_id = ?';
                $params[] = (int)$user['id'];
            }
        }

        $sql = "SELECT a.*, p.title AS property_title, t.name AS tenant_name, l.name AS landlord_name
                FROM rental_applications a
                JOIN properties p ON p.id = a.property_id
                JOIN users t ON t.id = a.tenant_id
                JOIN users l ON l.id = a.landlord_id
                {$where}
                ORDER BY a.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = array_map(fn($r) => [
            'id' => (int)$r['id'],
            'publicId' => $r['public_id'],
            'propertyId' => (int)$r['property_id'],
            'propertyTitle' => $r['property_title'],
            'tenantId' => (int)$r['tenant_id'],
            'tenantName' => $r['tenant_name'],
            'landlordId' => (int)$r['landlord_id'],
            'landlordName' => $r['landlord_name'],
            'moveInDate' => $r['move_in_date'] ?? '',
            'incomeBracket' => $r['income_bracket'] ?? '',
            'householdSize' => $r['household_size'] ?? '',
            'notes' => $r['notes'] ?? '',
            'status' => $r['status'],
            'createdAt' => substr((string)$r['created_at'], 0, 10),
        ], $stmt->fetchAll());

        Response::ok(['applications' => $rows]);
    }

    public static function create(PDO $pdo): never
    {
        $tenant = Auth::requireRole($pdo, ['tenant']);
        $data = Response::body();
        $propertyId = (int)($data['propertyId'] ?? 0);

        $stmt = $pdo->prepare('SELECT id, title, landlord_id, publication_status, verification_status, occupancy_status FROM properties WHERE id = ?');
        $stmt->execute([$propertyId]);
        $prop = $stmt->fetch();
        if (!$prop || $prop['publication_status'] !== 'Published' || $prop['verification_status'] !== 'Verified' || in_array($prop['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true)) {
            Response::error('This property is not available for applications.', 404);
        }

        $prof = $tenant['profile'] ?? [];
        $pubId = 'app_' . bin2hex(random_bytes(5));
        $pdo->prepare(
            "INSERT INTO rental_applications (public_id, property_id, tenant_id, landlord_id, move_in_date, income_bracket, household_size, notes, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Submitted')"
        )->execute([
            $pubId,
            $propertyId,
            (int)$tenant['id'],
            (int)$prop['landlord_id'],
            Response::cleanStr($data['moveInDate'] ?? ($prof['moveInDate'] ?? '2027-01-01'), 20) ?: null,
            Response::cleanStr($data['incomeBracket'] ?? ($prof['incomeBracket'] ?? 'Disclosed in Passport'), 80),
            Response::cleanStr($data['householdSize'] ?? ($prof['householdSize'] ?? '1 adult'), 60),
            Response::cleanStr($data['notes'] ?? ('Submitted via Tenant Readiness Passport (' . ($prof['occupation'] ?: 'Tenant') . ').'), 1000),
        ]);
        $aid = (int)$pdo->lastInsertId();

        Audit::notify($pdo, (int)$prop['landlord_id'], "New rental application from {$tenant['name']} for {$prop['title']}.", 'application');
        Audit::log($pdo, (int)$tenant['id'], $tenant['name'], 'APPLICATION_SUBMITTED', $prop['title']);
        Response::ok(['id' => $aid, 'publicId' => $pubId], 201);
    }

    public static function updateStatus(PDO $pdo, int $id): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $data = Response::body();
        $status = Response::cleanStr($data['status'] ?? '', 30);
        if (!in_array($status, ['Under Review', 'Approved', 'Declined'], true)) {
            Response::error('Invalid application status.', 422);
        }

        $stmt = $pdo->prepare('SELECT a.*, p.title AS property_title, p.organisation_id FROM rental_applications a JOIN properties p ON p.id = a.property_id WHERE a.id = ?');
        $stmt->execute([$id]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if (!Auth::canManageProperty($user, ['landlord_id' => $app['landlord_id'], 'assigned_staff_id' => null, 'organisation_id' => $app['organisation_id']])) {
            Response::error('Forbidden.', 403);
        }

        $pdo->prepare('UPDATE rental_applications SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$status, $id]);
        Audit::notify($pdo, (int)$app['tenant_id'], "Your rental application for {$app['property_title']} was marked {$status}.", 'application');
        Audit::log($pdo, (int)$user['id'], $user['name'], 'APPLICATION_' . strtoupper(str_replace(' ', '_', $status)), "{$app['property_title']} (#{$id})");

        Response::ok(['status' => $status]);
    }
}
