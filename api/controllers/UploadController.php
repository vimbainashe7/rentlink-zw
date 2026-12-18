<?php
declare(strict_types=1);

final class UploadController
{
    public static function uploadPropertyMedia(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        Auth::rateLimit($pdo, 'upload_media', 25, 300);

        $kind = Response::cleanStr($_POST['kind'] ?? 'image', 20);
        if (!in_array($kind, ['image', 'video'], true)) {
            Response::error('Media kind must be image or video.', 422);
        }
        if (empty($_FILES['file'])) {
            Response::error('No file uploaded.', 422);
        }

        $saved = Upload::handle($_FILES['file'], $kind);
        Audit::log($pdo, (int)$user['id'], $user['name'], 'MEDIA_UPLOADED', $saved['storedName']);

        Response::ok([
            'url' => $saved['publicUrl'],
            'filename' => $saved['originalName'],
            'mimeType' => $saved['mimeType'],
            'size' => $saved['size'],
        ], 201);
    }

    public static function uploadEvidence(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        Auth::rateLimit($pdo, 'upload_evidence', 15, 300);

        if (empty($_FILES['file'])) {
            Response::error('No evidence document uploaded.', 422);
        }
        $dimension = Response::cleanStr($_POST['dimension'] ?? 'ownership_authority', 60);
        $propertyId = !empty($_POST['propertyId']) ? (int)$_POST['propertyId'] : null;

        if ($propertyId !== null) {
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
            $stmt->execute([$propertyId]);
            $prop = $stmt->fetch();
            if (!$prop || !Auth::canManageProperty($user, $prop)) {
                Response::error('Forbidden: cannot attach evidence to this property.', 403);
            }
        }

        $saved = Upload::handle($_FILES['file'], 'document');
        $settings = Confidence::getSettings($pdo);
        $retentionUntil = date('Y-m-d', strtotime("+{$settings['documentRetentionDays']} days"));

        $stmt = $pdo->prepare(
            'INSERT INTO verification_evidence (user_id, property_id, dimension, original_filename, stored_filename, mime_type, file_size, retention_until)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int)$user['id'],
            $propertyId,
            $dimension,
            $saved['originalName'],
            $saved['storedName'],
            $saved['mimeType'],
            $saved['size'],
            $retentionUntil,
        ]);
        $eid = (int)$pdo->lastInsertId();

        if ($propertyId !== null && isset(Confidence::DIMENSIONS[$dimension])) {
            $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
            $pdo->prepare("{$ignore} INTO property_verifications (property_id, dimension, status) VALUES (?, ?, 'Pending review')")
                ->execute([$propertyId, $dimension]);
            $pdo->prepare(
                "UPDATE property_verifications SET status = 'Pending review', updated_at = CURRENT_TIMESTAMP WHERE property_id = ? AND dimension = ?"
            )->execute([$propertyId, $dimension]);
        }

        Audit::log($pdo, (int)$user['id'], $user['name'], 'EVIDENCE_UPLOADED', "{$dimension}: {$saved['originalName']} (retention until {$retentionUntil})");

        Response::ok([
            'evidenceId' => $eid,
            'originalName' => $saved['originalName'],
            'retentionUntil' => $retentionUntil,
        ], 201);
    }

    public static function downloadEvidence(PDO $pdo, int $evidenceId): never
    {
        // Strictly restricted to Administrators (and uploader)
        $user = Auth::requireRole($pdo, ['admin', 'landlord']);
        $stmt = $pdo->prepare('SELECT * FROM verification_evidence WHERE id = ?');
        $stmt->execute([$evidenceId]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Evidence document not found.', 404);
        }
        if ($user['role'] !== 'admin' && (int)$row['user_id'] !== (int)$user['id']) {
            Audit::log($pdo, (int)$user['id'], $user['name'], 'UNAUTHORISED_DOC_ACCESS', "Evidence #{$evidenceId}");
            Response::error('Forbidden: restricted verification document.', 403);
        }

        $path = Database::rootDir() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads'
            . DIRECTORY_SEPARATOR . 'private_docs' . DIRECTORY_SEPARATOR . basename((string)$row['stored_filename']);
        if (!is_file($path)) {
            Response::error('Stored file not found on disk.', 404);
        }

        Audit::log($pdo, (int)$user['id'], $user['name'], 'EVIDENCE_DOWNLOADED', "Evidence #{$evidenceId}");
        header('Content-Type: ' . $row['mime_type']);
        header('Content-Disposition: inline; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$row['original_filename']) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
