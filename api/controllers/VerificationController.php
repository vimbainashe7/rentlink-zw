<?php
declare(strict_types=1);

final class VerificationController
{
    public static function submitLandlordDoc(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['landlord']);
        $data = Response::body();
        $doc = Response::cleanStr($data['verificationDoc'] ?? '', 255);
        if ($doc === '') {
            Response::error('Verification document reference is required.', 422);
        }

        $pdo->prepare(
            "UPDATE landlord_profiles SET verification_doc = ?, verification_status = 'Pending', updated_at = CURRENT_TIMESTAMP WHERE user_id = ?"
        )->execute([$doc, (int)$user['id']]);

        Audit::log($pdo, (int)$user['id'], $user['name'], 'VERIFICATION_DOC_SUBMITTED', $doc);
        Audit::notifyAdmins($pdo, "Landlord {$user['name']} submitted verification document: {$doc}", 'verification');

        Response::ok(['user' => Auth::fetchUserById($pdo, (int)$user['id'])]);
    }

    public static function reviewLandlord(PDO $pdo, int $userId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $status = Response::cleanStr($data['status'] ?? '', 30);
        if (!in_array($status, ['Verified', 'Rejected', 'Requires update', 'Pending'], true)) {
            Response::error('Invalid verification status.', 422);
        }
        $notes = Response::cleanStr($data['notes'] ?? '', 500);

        $target = Auth::fetchUserById($pdo, $userId);
        if (!$target || $target['role'] !== 'landlord') {
            Response::error('Landlord account not found.', 404);
        }

        $pdo->prepare(
            'UPDATE landlord_profiles
             SET verification_status = ?, verification_notes = ?, verified_by = ?,
                 verified_at = CASE WHEN ? = \'Verified\' THEN CURRENT_TIMESTAMP ELSE verified_at END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE user_id = ?'
        )->execute([$status, $notes, (int)$admin['id'], $status, $userId]);

        // Also update advertiser_identity dimension ONLY (never auto-claims ownership_authority!)
        if ($status === 'Verified') {
            $pdo->prepare(
                "UPDATE property_verifications
                 SET status = 'Verified', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                 WHERE dimension = 'advertiser_identity' AND property_id IN (SELECT id FROM properties WHERE landlord_id = ?)"
            )->execute([(int)$admin['id'], $userId]);
        }

        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'LANDLORD_VERIFICATION_' . strtoupper(str_replace(' ', '_', $status)), $target['name']);
        Audit::notify($pdo, $userId, "Your landlord verification was marked {$status}." . ($notes ? " Notes: {$notes}" : ''), 'verification');

        Response::ok(['user' => Auth::fetchUserById($pdo, $userId)]);
    }

    public static function moderateProperty(PDO $pdo, int $propertyId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $status = Response::cleanStr($data['status'] ?? '', 30);
        if (!in_array($status, ['Verified', 'Rejected', 'Suspended', 'Requires update', 'Pending'], true)) {
            Response::error('Invalid moderation status.', 422);
        }
        $reason = Response::cleanStr($data['reason'] ?? '', 500);

        $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
        $stmt->execute([$propertyId]);
        $prop = $stmt->fetch();
        if (!$prop) {
            Response::error('Property not found.', 404);
        }

        $pdo->beginTransaction();
        try {
            $pubStatus = $prop['publication_status'];
            $aiFlag = $prop['ai_flag'];
            if ($status === 'Verified') {
                $aiFlag = null;
            } elseif ($status === 'Suspended') {
                $pubStatus = 'Paused';
            }

            $pdo->prepare(
                'UPDATE properties SET verification_status = ?, publication_status = ?, rejection_reason = ?, ai_flag = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute([$status, $pubStatus, $reason ?: null, $aiFlag, $propertyId]);

            // If dimension statuses are explicitly supplied, update them individually
            if (is_array($data['dimensions'] ?? null)) {
                foreach ($data['dimensions'] as $dim => $dimStatus) {
                    if (isset(Confidence::DIMENSIONS[$dim]) && in_array($dimStatus, Confidence::ALLOWED_STATUSES, true)) {
                        $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
                        $pdo->prepare("{$ignore} INTO property_verifications (property_id, dimension, status) VALUES (?, ?, ?)")
                            ->execute([$propertyId, $dim, $dimStatus]);
                        $pdo->prepare(
                            'UPDATE property_verifications SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                             WHERE property_id = ? AND dimension = ?'
                        )->execute([$dimStatus, (int)$admin['id'], $propertyId, $dim]);
                    }
                }
            } elseif ($status === 'Verified') {
                // Admin explicit full approval updates reviewed dimensions
                Confidence::ensureDimensions($pdo, $propertyId, !empty($prop['verification_doc']), true);
                $pdo->prepare(
                    "UPDATE property_verifications SET status = 'Verified', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                     WHERE property_id = ? AND dimension IN ('location_confirmed','photos_reviewed','details_completed','ownership_authority')"
                )->execute([(int)$admin['id'], $propertyId]);
            }

            Audit::log($pdo, (int)$admin['id'], $admin['name'], 'PROPERTY_' . strtoupper(str_replace(' ', '_', $status)), "{$prop['title']} (#{$propertyId})", $reason ? ['reason' => $reason] : null);
            Audit::notify($pdo, (int)$prop['landlord_id'], "Admin updated \"{$prop['title']}\" verification status to {$status}." . ($reason ? " Reason: {$reason}" : ''), 'moderation');
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to update property moderation status.', 500);
        }

        Response::ok(['message' => 'Property moderation status updated.']);
    }

    public static function updateDimension(PDO $pdo, int $propertyId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $data = Response::body();
        $dim = Response::cleanStr($data['dimension'] ?? '', 60);
        $status = Response::cleanStr($data['status'] ?? '', 30);
        $notes = Response::cleanStr($data['notes'] ?? '', 500);

        if (!isset(Confidence::DIMENSIONS[$dim]) || !in_array($status, Confidence::ALLOWED_STATUSES, true)) {
            Response::error('Invalid verification dimension or status.', 422);
        }

        $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $pdo->prepare("{$ignore} INTO property_verifications (property_id, dimension, status) VALUES (?, ?, ?)")
            ->execute([$propertyId, $dim, $status]);
        $pdo->prepare(
            'UPDATE property_verifications SET status = ?, notes = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE property_id = ? AND dimension = ?'
        )->execute([$status, $notes ?: null, (int)$admin['id'], $propertyId, $dim]);

        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'CONFIDENCE_DIMENSION_UPDATED', "Property #{$propertyId} {$dim} -> {$status}");
        Response::ok(['message' => 'Verification dimension updated.']);
    }

    public static function dismissAiFlag(PDO $pdo, int $propertyId): never
    {
        $admin = Auth::requireRole($pdo, ['admin']);
        $stmt = $pdo->prepare('SELECT title FROM properties WHERE id = ?');
        $stmt->execute([$propertyId]);
        $title = $stmt->fetchColumn();
        if (!$title) {
            Response::error('Property not found.', 404);
        }
        $pdo->prepare('UPDATE properties SET ai_flag = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$propertyId]);
        Audit::log($pdo, (int)$admin['id'], $admin['name'], 'AI_FLAG_DISMISSED', "{$title} (#{$propertyId})");
        Response::ok(['message' => 'Moderation flag dismissed.']);
    }
}
