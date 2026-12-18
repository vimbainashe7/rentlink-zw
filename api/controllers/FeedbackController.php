<?php
declare(strict_types=1);

final class FeedbackController
{
    public static function submit(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['tenant', 'landlord']);
        Auth::rateLimit($pdo, 'pilot_feedback', 10, 600);
        $data = Response::body();

        $rating = (int)($data['rating'] ?? 0);
        if ($rating < 1 || $rating > 5) {
            Response::error('Please select a satisfaction rating between 1 and 5.', 422);
        }

        $propertyId = !empty($data['propertyId']) ? (int)$data['propertyId'] : null;
        $listingAccurate = isset($data['listingAccurate']) ? ($data['listingAccurate'] ? 1 : 0) : null;
        $avoidedTrips = max(0, min(20, (int)($data['avoidedUnnecessaryTrips'] ?? 0)));
        $comments = Response::cleanStr($data['comments'] ?? '', 1500);

        $stmt = $pdo->prepare(
            'INSERT INTO pilot_feedback (user_id, user_role, property_id, rating, listing_accurate, avoided_unnecessary_trips, comments)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int)$user['id'],
            $user['role'],
            $propertyId,
            $rating,
            $listingAccurate,
            $avoidedTrips,
            $comments,
        ]);
        $fid = (int)$pdo->lastInsertId();

        Audit::log($pdo, (int)$user['id'], "{$user['name']} ({$user['role']})", 'PILOT_FEEDBACK_SUBMITTED', "Rating {$rating}/5");
        Response::ok(['id' => $fid, 'message' => 'Thank you! Your feedback has been recorded.'], 201);
    }

    public static function list(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        if ($user['role'] === 'admin') {
            $rows = $pdo->query(
                'SELECT f.*, u.name AS user_name, p.title AS property_title
                 FROM pilot_feedback f
                 JOIN users u ON u.id = f.user_id
                 LEFT JOIN properties p ON p.id = f.property_id
                 ORDER BY f.id DESC LIMIT 100'
            )->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                'SELECT f.*, u.name AS user_name, p.title AS property_title
                 FROM pilot_feedback f
                 JOIN users u ON u.id = f.user_id
                 LEFT JOIN properties p ON p.id = f.property_id
                 WHERE f.user_id = ?
                 ORDER BY f.id DESC LIMIT 30'
            );
            $stmt->execute([(int)$user['id']]);
            $rows = $stmt->fetchAll();
        }
        Response::ok(['feedback' => $rows]);
    }
}
