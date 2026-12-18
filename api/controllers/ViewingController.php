<?php
declare(strict_types=1);

final class ViewingController
{
    public static function list(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $params = [];
        $where = '';

        if ($user['role'] === 'tenant') {
            $where = 'WHERE v.tenant_id = ?';
            $params[] = (int)$user['id'];
        } elseif ($user['role'] === 'landlord') {
            $orgIds = Auth::userOrgIds($user);
            if ($orgIds) {
                $in = implode(',', array_fill(0, count($orgIds), '?'));
                $where = "WHERE (v.landlord_id = ? OR p.organisation_id IN ({$in}))";
                $params[] = (int)$user['id'];
                foreach ($orgIds as $oid) {
                    $params[] = $oid;
                }
            } else {
                $where = 'WHERE v.landlord_id = ?';
                $params[] = (int)$user['id'];
            }
        }

        $sql = "SELECT v.*,
                       p.title AS property_title, p.suburb AS property_suburb,
                       (SELECT image_url FROM property_images pi WHERE pi.property_id = p.id ORDER BY is_primary DESC, sort_order ASC LIMIT 1) AS property_image,
                       t.name AS tenant_name, tp.income_bracket AS tenant_income,
                       l.name AS landlord_name,
                       (SELECT outcome FROM viewing_outcomes vo WHERE vo.appointment_id = v.id ORDER BY vo.id DESC LIMIT 1) AS latest_outcome
                FROM viewing_appointments v
                JOIN properties p ON p.id = v.property_id
                JOIN users t ON t.id = v.tenant_id
                LEFT JOIN tenant_profiles tp ON tp.user_id = t.id
                JOIN users l ON l.id = v.landlord_id
                {$where}
                ORDER BY v.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(fn($r) => [
            'id' => (int)$r['id'],
            'publicId' => $r['public_id'],
            'propertyId' => (int)$r['property_id'],
            'propertyTitle' => $r['property_title'],
            'propertySuburb' => $r['property_suburb'],
            'propertyImage' => $r['property_image'] ?: 'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop',
            'tenantId' => (int)$r['tenant_id'],
            'tenantName' => $r['tenant_name'],
            'tenantIncome' => $r['tenant_income'] ?? '',
            'landlordId' => (int)$r['landlord_id'],
            'landlordName' => $r['landlord_name'],
            'date' => $r['preferred_date'],
            'time' => $r['preferred_time'],
            'status' => $r['status'],
            'notes' => $r['notes'] ?? '',
            'rejectionReason' => $r['rejection_reason'],
            'outcome' => $r['latest_outcome'],
            'createdAt' => $r['created_at'],
        ], $stmt->fetchAll());

        Response::ok(['viewings' => $rows]);
    }

    public static function create(PDO $pdo): never
    {
        $tenant = Auth::requireRole($pdo, ['tenant']);
        Auth::rateLimit($pdo, 'create_viewing', 15, 300);
        $data = Response::body();

        $propertyId = (int)($data['propertyId'] ?? 0);
        $date = Response::cleanStr($data['date'] ?? '', 20);
        $time = Response::cleanStr($data['time'] ?? '', 16);
        $notes = Response::cleanStr($data['notes'] ?? 'Requesting direct $0-fee viewing.', 1000);

        if ($propertyId <= 0 || $date === '' || $time === '') {
            Response::error('Property, preferred date, and preferred time are required.', 422);
        }

        $propStmt = $pdo->prepare('SELECT id, title, landlord_id, occupancy_status, publication_status, verification_status FROM properties WHERE id = ?');
        $propStmt->execute([$propertyId]);
        $prop = $propStmt->fetch();
        if (!$prop || $prop['publication_status'] !== 'Published' || $prop['verification_status'] !== 'Verified' || in_array($prop['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true)) {
            Response::error('This property is not available for viewing.', 404);
        }

        // Prevent conflicting confirmed appointments for the same property and time slot
        $conf = $pdo->prepare(
            "SELECT id FROM viewing_appointments WHERE property_id = ? AND preferred_date = ? AND preferred_time = ? AND status = 'Confirmed'"
        );
        $conf->execute([$propertyId, $date, $time]);
        if ($conf->fetch()) {
            Response::error('This time slot is already confirmed for another viewing. Please select another time.', 409);
        }

        // Link to existing enquiry if one exists
        $enqStmt = $pdo->prepare('SELECT id FROM enquiries WHERE property_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 1');
        $enqStmt->execute([$propertyId, (int)$tenant['id']]);
        $enqId = $enqStmt->fetchColumn() ?: null;

        $pubId = 'v_' . bin2hex(random_bytes(5));
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                "INSERT INTO viewing_appointments (public_id, property_id, enquiry_id, tenant_id, landlord_id, preferred_date, preferred_time, status, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'Requested', ?)"
            )->execute([$pubId, $propertyId, $enqId, (int)$tenant['id'], (int)$prop['landlord_id'], $date, $time, $notes]);
            $vid = (int)$pdo->lastInsertId();

            if ($enqId) {
                $pdo->prepare("UPDATE enquiries SET status = 'Viewing requested', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([(int)$enqId]);
            }

            Audit::notify($pdo, (int)$prop['landlord_id'], "{$tenant['name']} requested a $0-fee viewing for {$prop['title']} on {$date} at {$time}.", 'viewing');
            Audit::log($pdo, (int)$tenant['id'], $tenant['name'], 'VIEWING_REQUESTED', "{$prop['title']} ({$date} {$time})");
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Could not create viewing request.', 500);
        }

        Response::ok(['id' => $vid, 'publicId' => $pubId], 201);
    }

    public static function update(PDO $pdo, int $id): never
    {
        $user = Auth::requireAuth($pdo);
        $data = Response::body();

        $stmt = $pdo->prepare(
            'SELECT v.*, p.title AS property_title, p.organisation_id
             FROM viewing_appointments v
             JOIN properties p ON p.id = v.property_id
             WHERE v.id = ?'
        );
        $stmt->execute([$id]);
        $v = $stmt->fetch();
        if (!$v) {
            Response::error('Viewing appointment not found.', 404);
        }

        $status = Response::cleanStr($data['status'] ?? '', 30);
        $reason = Response::cleanStr($data['reason'] ?? '', 500);
        $newDate = Response::cleanStr($data['date'] ?? $v['preferred_date'], 20);
        $newTime = Response::cleanStr($data['time'] ?? $v['preferred_time'], 16);

        if ($user['role'] === 'tenant') {
            if ((int)$v['tenant_id'] !== (int)$user['id']) {
                Response::error('Forbidden.', 403);
            }
            if (!in_array($status, ['Cancelled', 'Reschedule requested'], true)) {
                Response::error('Tenants may only cancel or request rescheduling.', 403);
            }
            $pdo->prepare('UPDATE viewing_appointments SET status = ?, preferred_date = ?, preferred_time = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$status, $newDate, $newTime, $id]);
            Audit::notify($pdo, (int)$v['landlord_id'], "{$user['name']} marked viewing for {$v['property_title']} as {$status}.", 'viewing');
            Audit::log($pdo, (int)$user['id'], $user['name'], 'VIEWING_' . strtoupper(str_replace(' ', '_', $status)), $v['property_title']);
            Response::ok(['status' => $status]);
        }

        // Landlord / staff / admin
        if (!Auth::canManageProperty($user, ['landlord_id' => $v['landlord_id'], 'assigned_staff_id' => null, 'organisation_id' => $v['organisation_id']])) {
            Response::error('Forbidden.', 403);
        }

        $allowed = ['Confirmed', 'Rescheduled', 'Rejected', 'Completed', 'No-show', 'Cancelled'];
        if (!in_array($status, $allowed, true)) {
            Response::error('Invalid viewing status.', 422);
        }

        // Prevent double-booking on Confirmed
        if ($status === 'Confirmed') {
            $conf = $pdo->prepare(
                "SELECT id FROM viewing_appointments
                 WHERE property_id = ? AND preferred_date = ? AND preferred_time = ? AND status = 'Confirmed' AND id != ?"
            );
            $conf->execute([(int)$v['property_id'], $newDate, $newTime, $id]);
            if ($conf->fetch()) {
                Response::error('Conflict: another viewing is already confirmed for this property at that date and time.', 409);
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE viewing_appointments
                 SET status = ?, preferred_date = ?, preferred_time = ?, rejection_reason = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([$status, $newDate, $newTime, $reason ?: $v['rejection_reason'], $id]);

            if ($status === 'Completed' && !empty($data['outcome'])) {
                $allowedOut = ['Interested', 'Application submitted', 'Let agreed', 'Not suitable', 'Listing mismatch', 'No-show'];
                $out = in_array($data['outcome'], $allowedOut, true) ? $data['outcome'] : 'Interested';
                $matched = isset($data['matchedListing']) ? ($data['matchedListing'] ? 1 : 0) : 1;
                $pdo->prepare(
                    'INSERT INTO viewing_outcomes (appointment_id, recorded_by, outcome, matched_listing, notes) VALUES (?, ?, ?, ?, ?)'
                )->execute([$id, (int)$user['id'], $out, $matched, Response::cleanStr($data['outcomeNotes'] ?? '', 500)]);
            }

            Audit::notify($pdo, (int)$v['tenant_id'], "Your viewing for {$v['property_title']} ({$newDate} {$newTime}) was marked {$status}." . ($reason ? " Note: {$reason}" : ''), 'viewing');
            Audit::log($pdo, (int)$user['id'], $user['name'], 'VIEWING_' . strtoupper(str_replace([' ', '-'], '_', $status)), "{$v['property_title']} (#{$id})");
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to update viewing appointment.', 500);
        }

        Response::ok(['status' => $status]);
    }
}
