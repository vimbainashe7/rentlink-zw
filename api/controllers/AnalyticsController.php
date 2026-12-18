<?php
declare(strict_types=1);

final class AnalyticsController
{
    public static function landlord(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
        $since = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $orgIds = Auth::userOrgIds($user);
        $propFilter = '';
        $propParams = [];
        if ($user['role'] === 'landlord') {
            if ($orgIds) {
                $in = implode(',', array_fill(0, count($orgIds), '?'));
                $propFilter = "WHERE (p.landlord_id = ? OR p.assigned_staff_id = ? OR p.organisation_id IN ({$in}))";
                $propParams = array_merge([(int)$user['id'], (int)$user['id']], $orgIds);
            } else {
                $propFilter = 'WHERE (p.landlord_id = ? OR p.assigned_staff_id = ?)';
                $propParams = [(int)$user['id'], (int)$user['id']];
            }
        }

        $pStmt = $pdo->prepare("SELECT p.* FROM properties p {$propFilter} ORDER BY p.views_count DESC");
        $pStmt->execute($propParams);
        $props = $pStmt->fetchAll();
        $propIds = array_map(fn($p) => (int)$p['id'], $props);

        $summary = [
            'periodDays' => $days,
            'totalListings' => count($props),
            'activeListings' => 0,
            'pendingListings' => 0,
            'approvedListings' => 0,
            'unavailableListings' => 0,
            'requiringReconfirmation' => 0,
            'totalViews' => 0,
            'totalEnquiries' => 0,
            'newEnquiries' => 0,
            'unansweredEnquiries' => 0,
            'viewingRequests' => 0,
            'confirmedViewings' => 0,
            'completedViewings' => 0,
            'successfulLettings' => 0,
        ];

        $perProperty = [];
        $dailySeries = self::empty7DaySeries();

        if ($propIds) {
            $in = implode(',', array_fill(0, count($propIds), '?'));

            foreach ($props as $p) {
                $conf = Confidence::evaluateProperty($pdo, $p);
                if ($p['publication_status'] === 'Published' && !in_array($p['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true)) {
                    $summary['activeListings']++;
                }
                if ($p['verification_status'] === 'Pending') {
                    $summary['pendingListings']++;
                }
                if ($p['verification_status'] === 'Verified') {
                    $summary['approvedListings']++;
                }
                if (in_array($p['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true) || in_array($p['publication_status'], ['Paused', 'Rented', 'Sold', 'Unavailable'], true)) {
                    $summary['unavailableListings']++;
                }
                if ($p['occupancy_status'] === 'Rented' || $p['occupancy_status'] === 'Sold') {
                    $summary['successfulLettings']++;
                }
                if (!empty($conf['requiresReconfirmation'])) {
                    $summary['requiringReconfirmation']++;
                }
            }

            // Views in date range
            $vStmt = $pdo->prepare("SELECT property_id, viewed_at FROM property_views WHERE property_id IN ({$in}) AND viewed_at >= ?");
            $vStmt->execute(array_merge($propIds, [$since]));
            $viewsByProp = [];
            foreach ($vStmt->fetchAll() as $vr) {
                $pid = (int)$vr['property_id'];
                $viewsByProp[$pid] = ($viewsByProp[$pid] ?? 0) + 1;
                $summary['totalViews']++;
                $dayKey = substr((string)$vr['viewed_at'], 0, 10);
                if (isset($dailySeries[$dayKey])) {
                    $dailySeries[$dayKey]['count']++;
                }
            }

            // Enquiries in date range
            $eStmt = $pdo->prepare("SELECT property_id, status, first_response_at FROM enquiries WHERE property_id IN ({$in}) AND created_at >= ?");
            $eStmt->execute(array_merge($propIds, [$since]));
            $enqByProp = [];
            foreach ($eStmt->fetchAll() as $er) {
                $pid = (int)$er['property_id'];
                $enqByProp[$pid] = ($enqByProp[$pid] ?? 0) + 1;
                $summary['totalEnquiries']++;
                if ($er['status'] === 'New') {
                    $summary['newEnquiries']++;
                }
                if (empty($er['first_response_at']) && in_array($er['status'], ['New', 'Received'], true)) {
                    $summary['unansweredEnquiries']++;
                }
            }

            // Viewings in date range
            $vaStmt = $pdo->prepare("SELECT property_id, status FROM viewing_appointments WHERE property_id IN ({$in}) AND created_at >= ?");
            $vaStmt->execute(array_merge($propIds, [$since]));
            $vaByProp = [];
            foreach ($vaStmt->fetchAll() as $var) {
                $pid = (int)$var['property_id'];
                $vaByProp[$pid] = ($vaByProp[$pid] ?? 0) + 1;
                $summary['viewingRequests']++;
                if ($var['status'] === 'Confirmed') {
                    $summary['confirmedViewings']++;
                }
                if ($var['status'] === 'Completed') {
                    $summary['completedViewings']++;
                }
            }

            foreach ($props as $p) {
                $pid = (int)$p['id'];
                $perProperty[] = [
                    'id' => $pid,
                    'title' => $p['title'],
                    'suburb' => $p['suburb'],
                    'views' => $viewsByProp[$pid] ?? 0,
                    'enquiries' => $enqByProp[$pid] ?? 0,
                    'viewingRequests' => $vaByProp[$pid] ?? 0,
                    'verificationStatus' => $p['verification_status'],
                    'occupancyStatus' => $p['occupancy_status'],
                ];
            }
        }

        $funnel = self::computeFunnel($summary);
        $pilotKpis = self::computePilotKpis($pdo, $props, $summary);

        Response::ok([
            'summary' => $summary,
            'funnel' => $funnel,
            'pilotKpis' => $pilotKpis,
            'dailyViews' => array_values($dailySeries),
            'properties' => $perProperty,
        ]);
    }

    public static function admin(PDO $pdo): never
    {
        Auth::requireRole($pdo, ['admin']);
        $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
        $since = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $totalUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $activeTenants = (int)$pdo->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='tenant' AND u.status='Active'")->fetchColumn();
        $activeLandlords = (int)$pdo->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='landlord' AND u.status='Active'")->fetchColumn();
        $totalListings = (int)$pdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
        $verifiedListings = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE verification_status='Verified'")->fetchColumn();
        $pendingListings = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE verification_status='Pending'")->fetchColumn();
        $openReports = (int)$pdo->query("SELECT COUNT(*) FROM property_reports WHERE status NOT IN ('Resolved','Dismissed')")->fetchColumn();

        $viewsStmt = $pdo->prepare('SELECT viewed_at FROM property_views WHERE viewed_at >= ?');
        $viewsStmt->execute([$since]);
        $dailySeries = self::empty7DaySeries();
        $totalViews = 0;
        foreach ($viewsStmt->fetchAll() as $vr) {
            $totalViews++;
            $dayKey = substr((string)$vr['viewed_at'], 0, 10);
            if (isset($dailySeries[$dayKey])) {
                $dailySeries[$dayKey]['count']++;
            }
        }

        $enqStmt = $pdo->prepare('SELECT COUNT(*) FROM enquiries WHERE created_at >= ?');
        $enqStmt->execute([$since]);
        $totalEnquiries = (int)$enqStmt->fetchColumn();

        $vaStmt = $pdo->prepare('SELECT status, COUNT(*) AS c FROM viewing_appointments WHERE created_at >= ? GROUP BY status');
        $vaStmt->execute([$since]);
        $viewingRequests = 0;
        $completedViewings = 0;
        foreach ($vaStmt->fetchAll() as $r) {
            $viewingRequests += (int)$r['c'];
            if ($r['status'] === 'Completed') {
                $completedViewings += (int)$r['c'];
            }
        }
        $successfulLettings = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE occupancy_status IN ('Rented','Sold')")->fetchColumn();

        $summary = [
            'periodDays' => $days,
            'totalUsers' => $totalUsers,
            'activeTenants' => $activeTenants,
            'activeLandlords' => $activeLandlords,
            'totalListings' => $totalListings,
            'verifiedListings' => $verifiedListings,
            'pendingListings' => $pendingListings,
            'openReports' => $openReports,
            'totalViews' => $totalViews,
            'totalEnquiries' => $totalEnquiries,
            'viewingRequests' => $viewingRequests,
            'completedViewings' => $completedViewings,
            'successfulLettings' => $successfulLettings,
        ];

        $allProps = $pdo->query('SELECT * FROM properties')->fetchAll();
        $pilotKpis = self::computePilotKpis($pdo, $allProps, $summary);

        Response::ok([
            'summary' => $summary,
            'funnel' => $funnel ?? self::computeFunnel($summary),
            'pilotKpis' => $pilotKpis,
            'dailyViews' => array_values($dailySeries),
        ]);
    }

    private static function computePilotKpis(PDO $pdo, array $props, array $summary): array
    {
        $totalActive = 0;
        $completeListings = 0;
        $accurateAvailability = 0;

        $imgCountStmt = $pdo->prepare('SELECT COUNT(*) FROM property_images WHERE property_id = ?');
        foreach ($props as $p) {
            $isActive = $p['publication_status'] === 'Published'
                && !in_array($p['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true);
            if (!$isActive) {
                continue;
            }
            $totalActive++;
            $imgCountStmt->execute([(int)$p['id']]);
            $imgCount = (int)$imgCountStmt->fetchColumn();

            $isComplete = trim((string)$p['title']) !== ''
                && trim((string)$p['description']) !== ''
                && (float)$p['price'] > 0
                && trim((string)$p['address']) !== ''
                && trim((string)$p['water_supply']) !== ''
                && trim((string)$p['power_backup']) !== ''
                && trim((string)$p['security_features']) !== ''
                && $imgCount >= 2;
            if ($isComplete) {
                $completeListings++;
            }

            $conf = Confidence::evaluateProperty($pdo, $p);
            if (empty($conf['requiresReconfirmation'])) {
                $accurateAvailability++;
            }
        }

        // Satisfaction & avoided trips from pilot_feedback
        $fb = $pdo->query(
            "SELECT user_role, COUNT(*) AS cnt, AVG(rating) AS avg_rating, SUM(avoided_unnecessary_trips) AS avoided_sum
             FROM pilot_feedback GROUP BY user_role"
        )->fetchAll();

        $tenantSat = null;
        $landlordSat = null;
        $feedbackCount = 0;
        $reportedAvoidedTrips = 0;
        foreach ($fb as $row) {
            $feedbackCount += (int)$row['cnt'];
            $reportedAvoidedTrips += (int)($row['avoided_sum'] ?? 0);
            if ($row['user_role'] === 'tenant') {
                $tenantSat = round((float)$row['avg_rating'], 1);
            } elseif ($row['user_role'] === 'landlord') {
                $landlordSat = round((float)$row['avg_rating'], 1);
            }
        }

        // Average enquiry response time (minutes) where first_response_at is recorded
        $avgRespMin = null;
        $enqRows = $pdo->query('SELECT created_at, first_response_at FROM enquiries WHERE first_response_at IS NOT NULL')->fetchAll();
        if ($enqRows) {
            $totalMin = 0.0;
            $valid = 0;
            foreach ($enqRows as $er) {
                $t1 = strtotime((string)$er['created_at']);
                $t2 = strtotime((string)$er['first_response_at']);
                if ($t1 && $t2 && $t2 >= $t1) {
                    $totalMin += ($t2 - $t1) / 60.0;
                    $valid++;
                }
            }
            if ($valid > 0) {
                $avgRespMin = round($totalMin / $valid, 1);
            }
        }

        return [
            'successfulEnquiries' => (int)($summary['totalEnquiries'] ?? 0),
            'avgEnquiryResponseMinutes' => $avgRespMin,
            'listingCompletenessPct' => $totalActive > 0 ? round(($completeListings / $totalActive) * 100, 1) : null,
            'completeListingsCount' => $completeListings,
            'activeListingsCount' => $totalActive,
            'availabilityAccuracyPct' => $totalActive > 0 ? round(($accurateAvailability / $totalActive) * 100, 1) : null,
            'confirmedAvailableCount' => $accurateAvailability,
            'reportedAvoidedTrips' => $reportedAvoidedTrips,
            'tenantSatisfactionAvg' => $tenantSat,
            'landlordSatisfactionAvg' => $landlordSat,
            'totalFeedbackResponses' => $feedbackCount,
        ];
    }

    private static function computeFunnel(array $s): array
    {
        $views = (int)($s['totalViews'] ?? 0);
        $enq = (int)($s['totalEnquiries'] ?? 0);
        $vreq = (int)($s['viewingRequests'] ?? 0);
        $comp = (int)($s['completedViewings'] ?? 0);
        $lets = (int)($s['successfulLettings'] ?? 0);

        return [
            'views' => $views,
            'enquiries' => $enq,
            'viewingRequests' => $vreq,
            'completedViewings' => $comp,
            'successfulLettings' => $lets,
            'rates' => [
                'viewToEnquiryPct' => $views > 0 ? round(($enq / $views) * 100, 1) : null,
                'enquiryToViewingPct' => $enq > 0 ? round(($vreq / $enq) * 100, 1) : null,
                'viewingToCompletedPct' => $vreq > 0 ? round(($comp / $vreq) * 100, 1) : null,
                'completedToLettingPct' => $comp > 0 ? round(($lets / $comp) * 100, 1) : null,
            ],
        ];
    }

    private static function empty7DaySeries(): array
    {
        $series = [];
        for ($i = 6; $i >= 0; $i--) {
            $ts = strtotime("-{$i} days");
            $key = date('Y-m-d', $ts);
            $series[$key] = [
                'date' => $key,
                'label' => date('D', $ts),
                'count' => 0,
            ];
        }
        return $series;
    }
}
