<?php
declare(strict_types=1);

/**
 * RentLink Property Confidence System & Availability Reconfirmation Logic.
 * Never fabricates percentage scores or claims legal ownership verification
 * unless the corresponding database-backed dimension is actually Verified.
 */
final class Confidence
{
    public const DIMENSIONS = [
        'advertiser_identity' => 'Advertiser identity checked',
        'ownership_authority' => 'Ownership or authority to advertise reviewed',
        'location_confirmed' => 'Property location confirmed',
        'photos_reviewed' => 'Property photographs reviewed',
        'details_completed' => 'Property details completed',
        'availability_confirmed' => 'Availability recently confirmed',
    ];

    public const ALLOWED_STATUSES = [
        'Not submitted',
        'Pending review',
        'Verified',
        'Rejected',
        'Requires update',
    ];

    public static function getSettings(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT setting_key, setting_value FROM application_settings')->fetchAll();
        $map = [];
        foreach ($rows as $r) {
            $map[$r['setting_key']] = $r['setting_value'];
        }
        return [
            'confirmationDays' => max(1, (int)($map['availability_confirmation_days'] ?? 14)),
            'graceDays' => max(0, (int)($map['availability_grace_days'] ?? 7)),
            'requireAdminVerificationForBadge' => ($map['require_admin_verification_for_badge'] ?? '1') === '1',
            'aiModerationEnabled' => ($map['ai_moderation_enabled'] ?? '1') === '1',
            'viewingFeeCapUsd' => (int)($map['viewing_fee_cap_usd'] ?? 0),
            'documentRetentionDays' => max(7, (int)($map['document_retention_days'] ?? 90)),
        ];
    }

    public static function ensureDimensions(PDO $pdo, int $propertyId, bool $hasDoc = false, bool $hasDetails = true): void
    {
        $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $stmt = $pdo->prepare("{$ignore} INTO property_verifications (property_id, dimension, status) VALUES (?, ?, ?)");
        foreach (array_keys(self::DIMENSIONS) as $dim) {
            $initial = 'Not submitted';
            if ($dim === 'details_completed' && $hasDetails) {
                $initial = 'Pending review';
            } elseif ($dim === 'ownership_authority' && $hasDoc) {
                $initial = 'Pending review';
            } elseif ($dim === 'availability_confirmed') {
                $initial = 'Verified';
            }
            $stmt->execute([$propertyId, $dim, $initial]);
        }
    }

    public static function evaluateProperty(PDO $pdo, array $propRow): array
    {
        $settings = self::getSettings($pdo);
        $stmt = $pdo->prepare(
            'SELECT dimension, status, notes, reviewed_at, updated_at
             FROM property_verifications
             WHERE property_id = ?'
        );
        $stmt->execute([(int)$propRow['id']]);
        $byDim = [];
        foreach ($stmt->fetchAll() as $row) {
            $byDim[$row['dimension']] = $row;
        }

        // Evaluate availability confirmation age
        $lastConfirmed = $propRow['last_availability_confirmed_at'] ?? null;
        $daysSinceConfirmed = null;
        $requiresReconfirmation = (bool)($propRow['availability_reconfirmation_required'] ?? false);
        $excludedForExpiry = false;

        if ($lastConfirmed) {
            $ts = strtotime((string)$lastConfirmed);
            if ($ts !== false) {
                $daysSinceConfirmed = (int)floor((time() - $ts) / 86400);
                if ($daysSinceConfirmed > $settings['confirmationDays']) {
                    $requiresReconfirmation = true;
                }
                if ($daysSinceConfirmed > ($settings['confirmationDays'] + $settings['graceDays'])) {
                    $excludedForExpiry = true;
                }
            }
        } else {
            $requiresReconfirmation = true;
        }

        $checks = [];
        $verifiedCount = 0;
        $pendingCount = 0;
        foreach (self::DIMENSIONS as $key => $label) {
            $status = $byDim[$key]['status'] ?? 'Not submitted';
            if ($key === 'availability_confirmed' && $requiresReconfirmation && $status === 'Verified') {
                $status = 'Requires update';
            }
            if ($status === 'Verified') {
                $verifiedCount++;
            } elseif (in_array($status, ['Pending review', 'Requires update'], true)) {
                $pendingCount++;
            }
            $checks[] = [
                'dimension' => $key,
                'label' => $label,
                'status' => $status,
                'notes' => $byDim[$key]['notes'] ?? null,
                'reviewedAt' => $byDim[$key]['reviewed_at'] ?? null,
            ];
        }

        // Honest, non-fabricated summary label
        $summaryLabel = 'Unverified — checks pending';
        if ($verifiedCount === count(self::DIMENSIONS) && !$requiresReconfirmation) {
            $summaryLabel = 'All 6 confidence checks completed';
        } elseif ($verifiedCount >= 4) {
            $summaryLabel = "{$verifiedCount} of 6 confidence checks completed";
        } elseif ($verifiedCount > 0) {
            $summaryLabel = "Partial verification ({$verifiedCount} of 6 checks completed)";
        }

        return [
            'summaryLabel' => $summaryLabel,
            'verifiedChecksCount' => $verifiedCount,
            'totalChecksCount' => count(self::DIMENSIONS),
            'pendingChecksCount' => $pendingCount,
            'checks' => $checks,
            'lastAvailabilityConfirmedAt' => $lastConfirmed,
            'daysSinceConfirmed' => $daysSinceConfirmed,
            'requiresReconfirmation' => $requiresReconfirmation,
            'excludedForExpiry' => $excludedForExpiry,
            'confirmationPeriodDays' => $settings['confirmationDays'],
            'gracePeriodDays' => $settings['graceDays'],
            'lastUpdatedAt' => $propRow['updated_at'] ?? null,
        ];
    }
}
