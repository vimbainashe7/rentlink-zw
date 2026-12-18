<?php
declare(strict_types=1);

final class EnquiryController
{
    public static function list(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $params = [];
        $where = '';

        if ($user['role'] === 'tenant') {
            $where = 'WHERE e.tenant_id = ?';
            $params[] = (int)$user['id'];
        } elseif ($user['role'] === 'landlord') {
            $orgIds = Auth::userOrgIds($user);
            if ($orgIds) {
                $in = implode(',', array_fill(0, count($orgIds), '?'));
                $where = "WHERE (e.landlord_id = ? OR e.assigned_staff_id = ? OR p.organisation_id IN ({$in}))";
                $params[] = (int)$user['id'];
                $params[] = (int)$user['id'];
                foreach ($orgIds as $oid) {
                    $params[] = $oid;
                }
            } else {
                $where = 'WHERE (e.landlord_id = ? OR e.assigned_staff_id = ?)';
                $params[] = (int)$user['id'];
                $params[] = (int)$user['id'];
            }
        }

        $sql = "SELECT e.*,
                       p.title AS property_title, p.price AS property_price, p.suburb AS property_suburb,
                       t.name AS tenant_name, t.avatar_url AS tenant_avatar, tp.occupation AS tenant_occupation,
                       l.name AS landlord_name, l.avatar_url AS landlord_avatar
                FROM enquiries e
                JOIN properties p ON p.id = e.property_id
                JOIN users t ON t.id = e.tenant_id
                LEFT JOIN tenant_profiles tp ON tp.user_id = t.id
                JOIN users l ON l.id = e.landlord_id
                {$where}
                ORDER BY e.updated_at DESC, e.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $msgStmt = $pdo->prepare('SELECT id, sender_id, body, is_read, created_at FROM messages WHERE enquiry_id = ? ORDER BY id ASC');
        $threads = [];
        foreach ($rows as $r) {
            $msgStmt->execute([(int)$r['id']]);
            $items = array_map(fn($m) => [
                'id' => (int)$m['id'],
                'senderId' => (int)$m['sender_id'],
                'text' => $m['body'],
                'isRead' => (bool)$m['is_read'],
                'time' => substr((string)$m['created_at'], 0, 16),
            ], $msgStmt->fetchAll());

            $threads[] = [
                'id' => (int)$r['id'],
                'referenceCode' => $r['reference_code'],
                'propertyId' => (int)$r['property_id'],
                'propertyTitle' => $r['property_title'],
                'propertyPrice' => (float)$r['property_price'],
                'propertySuburb' => $r['property_suburb'],
                'tenantId' => (int)$r['tenant_id'],
                'tenantName' => $r['tenant_name'],
                'tenantAvatar' => $r['tenant_avatar'] ?: 'https://i.pravatar.cc/60?img=25',
                'tenantOccupation' => $r['tenant_occupation'] ?? '',
                'landlordId' => (int)$r['landlord_id'],
                'landlordName' => $r['landlord_name'],
                'landlordAvatar' => $r['landlord_avatar'] ?: 'https://i.pravatar.cc/60?img=11',
                'status' => $r['status'],
                'createdAt' => $r['created_at'],
                'items' => $items,
            ];
        }

        Response::ok(['enquiries' => $threads]);
    }

    public static function create(PDO $pdo): never
    {
        $tenant = Auth::requireRole($pdo, ['tenant']);
        Auth::rateLimit($pdo, 'create_enquiry', 20, 300);
        $data = Response::body();

        $propertyId = (int)($data['propertyId'] ?? 0);
        $initialText = Response::cleanStr($data['message'] ?? '', 2000);

        $stmt = $pdo->prepare("SELECT id, title, landlord_id, assigned_staff_id, publication_status, verification_status, occupancy_status FROM properties WHERE id = ?");
        $stmt->execute([$propertyId]);
        $prop = $stmt->fetch();
        if (!$prop || $prop['publication_status'] !== 'Published' || $prop['verification_status'] !== 'Verified' || in_array($prop['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true)) {
            Response::error('This property is not available for enquiries.', 404);
        }

        // Reuse existing active enquiry thread between this tenant & property if one exists
        $ex = $pdo->prepare('SELECT id, reference_code FROM enquiries WHERE property_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 1');
        $ex->execute([$propertyId, (int)$tenant['id']]);
        $existing = $ex->fetch();
        if ($existing) {
            if ($initialText !== '') {
                $pdo->prepare('INSERT INTO messages (enquiry_id, sender_id, body) VALUES (?, ?, ?)')
                    ->execute([(int)$existing['id'], (int)$tenant['id'], $initialText]);
                $pdo->prepare('UPDATE enquiries SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$existing['id']]);
                Audit::notify($pdo, (int)$prop['landlord_id'], "New message from {$tenant['name']} regarding {$prop['title']}", 'enquiry');
            }
            Response::ok(['id' => (int)$existing['id'], 'referenceCode' => $existing['reference_code']]);
        }

        $ref = 'ENQ-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        $msgBody = $initialText !== ''
            ? $initialText
            : "Hi, I am interested in {$prop['title']} and would like to ask about availability and viewing ($0 fee).";

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                "INSERT INTO enquiries (reference_code, property_id, tenant_id, landlord_id, assigned_staff_id, status)
                 VALUES (?, ?, ?, ?, ?, 'New')"
            )->execute([
                $ref,
                $propertyId,
                (int)$tenant['id'],
                (int)$prop['landlord_id'],
                $prop['assigned_staff_id'] ? (int)$prop['assigned_staff_id'] : (int)$prop['landlord_id'],
            ]);
            $enqId = (int)$pdo->lastInsertId();

            $pdo->prepare('INSERT INTO messages (enquiry_id, sender_id, body) VALUES (?, ?, ?)')
                ->execute([$enqId, (int)$tenant['id'], $msgBody]);

            Audit::notify($pdo, (int)$prop['landlord_id'], "New enquiry ({$ref}) from {$tenant['name']} about {$prop['title']}", 'enquiry');
            Audit::log($pdo, (int)$tenant['id'], $tenant['name'], 'ENQUIRY_CREATED', "{$ref} for {$prop['title']}");
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to create enquiry.', 500);
        }

        Response::ok(['id' => $enqId, 'referenceCode' => $ref], 201);
    }

    public static function sendMessage(PDO $pdo, int $enquiryId): never
    {
        $user = Auth::requireAuth($pdo);
        $data = Response::body();
        $body = Response::cleanStr($data['text'] ?? '', 2000);
        if ($body === '') {
            Response::error('Message text cannot be empty.', 422);
        }

        $stmt = $pdo->prepare(
            'SELECT e.*, p.organisation_id, p.title AS property_title
             FROM enquiries e JOIN properties p ON p.id = e.property_id
             WHERE e.id = ?'
        );
        $stmt->execute([$enquiryId]);
        $enq = $stmt->fetch();
        if (!$enq) {
            Response::error('Enquiry conversation not found.', 404);
        }

        $isParticipant = (int)$enq['tenant_id'] === (int)$user['id']
            || (int)$enq['landlord_id'] === (int)$user['id']
            || ((int)($enq['assigned_staff_id'] ?? 0) === (int)$user['id'])
            || ($user['role'] === 'landlord' && !empty($enq['organisation_id']) && in_array((int)$enq['organisation_id'], Auth::userOrgIds($user), true));

        if (!$isParticipant && $user['role'] !== 'admin') {
            Audit::log($pdo, (int)$user['id'], $user['name'], 'UNAUTHORISED_CHAT_ACCESS', "Enquiry #{$enquiryId}");
            Response::error('Forbidden: you are not a participant in this conversation.', 403);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO messages (enquiry_id, sender_id, body) VALUES (?, ?, ?)')
                ->execute([$enquiryId, (int)$user['id'], $body]);

            // Update enquiry status & first_response_at when landlord/staff replies
            if ($user['role'] === 'landlord') {
                $pdo->prepare(
                    "UPDATE enquiries
                     SET status = CASE WHEN status IN ('New','Received','In progress') THEN 'Responded' ELSE status END,
                         first_response_at = COALESCE(first_response_at, CURRENT_TIMESTAMP),
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$enquiryId]);
                Audit::notify($pdo, (int)$enq['tenant_id'], "Reply from {$user['name']} on {$enq['property_title']} ({$enq['reference_code']})", 'enquiry');
            } else {
                $pdo->prepare('UPDATE enquiries SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$enquiryId]);
                Audit::notify($pdo, (int)$enq['landlord_id'], "New message from {$user['name']} on {$enq['property_title']} ({$enq['reference_code']})", 'enquiry');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to send message.', 500);
        }

        Response::ok(['message' => 'Message sent.'], 201);
    }

    public static function updateStatus(PDO $pdo, int $enquiryId): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $data = Response::body();
        $status = Response::cleanStr($data['status'] ?? '', 30);
        $allowed = ['New', 'Received', 'In progress', 'Responded', 'Viewing requested', 'Closed', 'Converted'];
        if (!in_array($status, $allowed, true)) {
            Response::error('Invalid enquiry status.', 422);
        }

        $stmt = $pdo->prepare('SELECT e.*, p.organisation_id FROM enquiries e JOIN properties p ON p.id = e.property_id WHERE e.id = ?');
        $stmt->execute([$enquiryId]);
        $enq = $stmt->fetch();
        if (!$enq) {
            Response::error('Enquiry not found.', 404);
        }
        if (!Auth::canManageProperty($user, ['landlord_id' => $enq['landlord_id'], 'assigned_staff_id' => $enq['assigned_staff_id'], 'organisation_id' => $enq['organisation_id']])) {
            Response::error('Forbidden.', 403);
        }

        $pdo->prepare('UPDATE enquiries SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$status, $enquiryId]);
        Audit::log($pdo, (int)$user['id'], $user['name'], 'ENQUIRY_STATUS_UPDATED', "{$enq['reference_code']} -> {$status}");
        Response::ok(['status' => $status]);
    }
}
