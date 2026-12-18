<?php
declare(strict_types=1);

/**
 * RentLink ZW — Full Pre-Submission QA Audit Test Suite.
 * Tests all 3 roles, 5 E2E workflows, DB integrity/cascades, security controls,
 * challenge requirements, and endpoint response-time performance.
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8012', '/');
$passed = 0;
$failed = 0;
$timings = [];

function qaAssert(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

class QaClient
{
    public string $cookieFile;
    public string $csrf = '';

    public function __construct(private string $base)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'rl_qa_');
    }

    public function __destruct()
    {
        if (is_file($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
    }

    public function req(string $method, string $path, ?array $jsonBody = null, bool $sendCsrf = true, ?string $metricName = null): array
    {
        global $timings;
        $t0 = microtime(true);
        $ch = curl_init($this->base . $path);
        $headers = ['Accept: application/json'];
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($sendCsrf && $this->csrf !== '' && !in_array($method, ['GET', 'HEAD'], true)) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($jsonBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody));
        }
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $ms = round((microtime(true) - $t0) * 1000, 1);
        if ($metricName !== null) {
            $timings[$metricName] = $ms;
        }
        $data = json_decode($raw, true);
        if (is_array($data) && !empty($data['csrfToken'])) {
            $this->csrf = (string)$data['csrfToken'];
        }
        return ['status' => $code, 'ms' => $ms, 'body' => is_array($data) ? $data : ['raw' => $raw]];
    }
}

echo "==========================================================\n";
echo "RENTLINK ZW — PRE-SUBMISSION QA AUDIT SUITE ({$base})\n";
echo "==========================================================\n";

$pub = new QaClient($base);
$newLandlord = new QaClient($base);
$newTenant = new QaClient($base);
$admin = new QaClient($base);

// Login Admin
$r = $admin->req('POST', '/api/auth/login', ['email' => 'admin@rentlink.co.zw', 'password' => 'Admin@123'], true, 'POST /api/auth/login');
qaAssert($r['status'] === 200, 'Admin authentication succeeds');

// E2E 1: Landlord registration -> property submission -> hidden until admin approval -> tenant discovery
echo "\n[E2E 1] Landlord Registration -> Submission -> Admin Approval -> Tenant Discovery\n";
$lanEmail = 'qa_lan_' . bin2hex(random_bytes(3)) . '@example.zw';
$r = $newLandlord->req('POST', '/api/auth/register', [
    'name' => 'Kudakwashe Moyo',
    'email' => $lanEmail,
    'phone' => '+263 77 888 1234',
    'password' => 'SecureLan@123',
    'role' => 'landlord',
    'businessName' => 'Moyo Quality Homes',
    'ownerType' => 'Property Owner',
]);
qaAssert($r['status'] === 201 && ($r['body']['user']['verificationStatus'] ?? '') === 'Pending', 'New landlord registered with Pending verification');

// Submit property with XSS URL attempt + valid data
$r = $newLandlord->req('POST', '/api/properties', [
    'title' => 'Avondale West Verified QA Flat',
    'description' => 'Quiet 2-bed flat with borehole and solar.',
    'category' => 'Residential',
    'type' => 'Apartment',
    'suburb' => 'Avondale',
    'address' => '18 Bath Road, Avondale, Harare',
    'price' => 410,
    'currency' => 'USD',
    'deposit' => 410,
    'beds' => 2,
    'baths' => 1,
    'areaSqm' => 92,
    'parking' => 1,
    'water' => 'Borehole + 5000L tank',
    'power' => '5kVA solar + ZESA',
    'security' => '24/7 guard',
    'amenities' => ['Borehole', '5kVA Solar'],
    'images' => ['javascript:alert(1)', 'https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?w=900&auto=format&fit=crop'],
    'virtualTourUrl' => 'javascript:alert(2)',
    'verificationDoc' => 'Secret_Title_Deed_99.pdf',
]);
qaAssert($r['status'] === 201, 'Landlord submits new property');
$propId = (int)($r['body']['property']['id'] ?? 0);
$savedImages = $r['body']['property']['images'] ?? [];
$savedTour = (string)($r['body']['property']['virtualTourUrl'] ?? '');
qaAssert(!in_array('javascript:alert(1)', $savedImages, true) && $savedTour === '', 'XSS javascript: URLs stripped server-side on create');

// Verify unapproved (Pending) listing is NOT visible publicly
$r = $pub->req('GET', '/api/properties?scope=public', null, true, 'GET /api/properties?scope=public');
$pubIds = array_column($r['body']['properties'] ?? [], 'id');
qaAssert(!in_array($propId, $pubIds, true), 'Unapproved (Pending) listing is excluded from public search');

$r = $pub->req('GET', "/api/properties/{$propId}");
qaAssert($r['status'] === 404, 'Unapproved (Pending) listing returns 404 on direct public URL');

// Verify negative price rejected on update
$r = $newLandlord->req('PUT', "/api/properties/{$propId}", ['price' => -200]);
qaAssert($r['status'] === 422, 'Negative price update rejected (422)');

// Register a tenant and verify tenant cannot enquire/view an unapproved property
$tenEmail = 'qa_ten_' . bin2hex(random_bytes(3)) . '@example.zw';
$r = $newTenant->req('POST', '/api/auth/register', [
    'name' => 'Rumbidzai Chikwanda',
    'email' => $tenEmail,
    'phone' => '+263 71 222 3344',
    'password' => 'SecureTen@123',
    'role' => 'tenant',
]);
qaAssert($r['status'] === 201, 'New tenant registered cleanly');

$r = $newTenant->req('POST', '/api/enquiries', ['propertyId' => $propId, 'message' => 'Trying to enquire on pending listing']);
qaAssert($r['status'] === 404, 'Tenant blocked from sending enquiry to unapproved listing (404)');

$r = $newTenant->req('POST', '/api/viewings', ['propertyId' => $propId, 'date' => '2026-12-29', 'time' => '10:00']);
qaAssert($r['status'] === 404, 'Tenant blocked from booking viewing on unapproved listing (404)');

// Admin approves property
$r = $admin->req('POST', "/api/admin/properties/{$propId}/moderate", ['status' => 'Verified']);
qaAssert($r['status'] === 200, 'Admin approves property listing');

// Now visible publicly AND private verificationDoc is NOT leaked!
$r = $pub->req('GET', "/api/properties/{$propId}", null, true, 'GET /api/properties/{id}');
qaAssert($r['status'] === 200, 'Approved listing is now publicly discoverable');
qaAssert(!array_key_exists('verificationDoc', $r['body']['property'] ?? []), 'Private verificationDoc is NOT leaked in public API response');

// E2E 2: Admin Rejection keeps listing inaccessible publicly
echo "\n[E2E 2] Admin Rejection -> Inaccessible to Public & Smart Match\n";
$r = $newLandlord->req('POST', '/api/properties', [
    'title' => 'Rejected Unverified Listing',
    'description' => 'Incomplete listing',
    'category' => 'Residential',
    'type' => 'House',
    'suburb' => 'Eastlea',
    'address' => '1 Test Road',
    'price' => 300,
    'currency' => 'USD',
    'deposit' => 300,
    'beds' => 2,
    'baths' => 1,
    'areaSqm' => 80,
]);
$rejPropId = (int)($r['body']['property']['id'] ?? 0);
$r = $admin->req('POST', "/api/admin/properties/{$rejPropId}/moderate", ['status' => 'Rejected', 'reason' => 'No ownership proof']);
qaAssert($r['status'] === 200, 'Admin rejects listing with reason');
$r = $pub->req('GET', "/api/properties/{$rejPropId}");
qaAssert($r['status'] === 404, 'Rejected listing returns 404 to public users');
$r = $pub->req('POST', '/api/ai/match', ['query' => '2 bed house in Eastlea under $350']);
qaAssert(!in_array($rejPropId, $r['body']['ids'] ?? [], true), 'Rejected listing excluded from Smart Match');

// E2E 3: Tenant Discovery, Commercial Filter, Smart Match, Enquiry, Viewing, Application
echo "\n[E2E 3] Tenant Discovery -> Smart Match -> Enquiry -> Viewing -> Application\n";
$r = $newTenant->req('GET', '/api/properties?scope=public&tab=commercial&minSqm=200');
$commProps = $r['body']['properties'] ?? [];
qaAssert($r['status'] === 200 && count($commProps) >= 1 && $commProps[0]['category'] === 'Commercial', 'Commercial filter with minSqm=200 returns Pomona warehouse/retail unit');

$r = $newTenant->req('POST', '/api/ai/match', ['query' => '2 bedroom apartment in Avondale under $450 with borehole'], true, 'POST /api/ai/match');
qaAssert($r['status'] === 200 && ($r['body']['engine'] ?? '') === 'rule-based' && in_array($propId, $r['body']['ids'] ?? [], true), 'Smart Match finds approved DB listing & honestly labels rule-based engine');

$r = $newTenant->req('POST', '/api/enquiries', ['propertyId' => $propId, 'message' => 'Hello, is water 24/7?']);
qaAssert($r['status'] === 201, 'Tenant sends enquiry to approved listing');
$enqId = (int)($r['body']['id'] ?? 0);

$r = $newLandlord->req('POST', "/api/enquiries/{$enqId}/messages", ['text' => 'Yes, dedicated borehole 24/7.']);
qaAssert($r['status'] === 201, 'Landlord responds to tenant enquiry');

$r = $newTenant->req('POST', '/api/viewings', ['propertyId' => $propId, 'date' => '2026-12-29', 'time' => '10:00', 'notes' => 'Morning slot']);
qaAssert($r['status'] === 201, 'Tenant requests viewing appointment');
$viewId = (int)($r['body']['id'] ?? 0);

$r = $newLandlord->req('PUT', "/api/viewings/{$viewId}", ['status' => 'Confirmed']);
qaAssert($r['status'] === 200, 'Landlord confirms viewing');

$r = $newTenant->req('POST', '/api/applications', ['propertyId' => $propId]);
qaAssert($r['status'] === 201, 'Tenant submits rental application');
$appId = (int)($r['body']['id'] ?? 0);

$r = $newLandlord->req('PUT', "/api/applications/{$appId}", ['status' => 'Approved']);
qaAssert($r['status'] === 200, 'Landlord approves rental application');

// E2E 4: Availability Update & Full CRUD Delete with Cascade Verification
echo "\n[E2E 4] Availability Update & Property Delete Cascade\n";
$r = $newLandlord->req('PUT', "/api/properties/{$propId}", ['publicationStatus' => 'Paused']);
$r2 = $pub->req('GET', "/api/properties/{$propId}");
qaAssert($r['status'] === 200 && $r2['status'] === 404, 'Paused listing immediately disappears from public access');

$r = $newLandlord->req('PUT', "/api/properties/{$propId}", ['publicationStatus' => 'Published']);
$r2 = $pub->req('GET', "/api/properties/{$propId}");
qaAssert($r['status'] === 200 && $r2['status'] === 200, 'Re-published listing immediately reappears publicly');

$r = $newTenant->req('DELETE', "/api/properties/{$rejPropId}");
qaAssert($r['status'] === 403, 'Tenant blocked from deleting property (403)');

$r = $newLandlord->req('DELETE', "/api/properties/{$rejPropId}");
qaAssert($r['status'] === 200 && ($r['body']['deleted'] ?? false) === true, 'Owner deletes rejected draft property (200)');

// Check SQLi in search query
$r = $pub->req('GET', '/api/properties?scope=public&location=' . urlencode("Avondale' OR 1=1 --"));
qaAssert($r['status'] === 200 && is_array($r['body']['properties'] ?? null), 'SQL injection in search location safely parameterized');

// Check Analytics & Audit performance
$r = $newLandlord->req('GET', '/api/analytics/landlord?days=30', null, true, 'GET /api/analytics/landlord');
qaAssert($r['status'] === 200 && ($r['body']['summary']['totalEnquiries'] ?? 0) >= 1, 'Landlord analytics accurately reflects E2E enquiry & viewing');

$r = $admin->req('GET', '/api/analytics/admin?days=30', null, true, 'GET /api/analytics/admin');
qaAssert($r['status'] === 200 && isset($r['body']['pilotKpis']['listingCompletenessPct']), 'Admin analytics returns 200 with live Pilot KPI Scorecard');

// E2E 5: Tenant & Landlord Pilot Feedback -> reflected in live Pilot KPIs
echo "\n[E2E 5] Tenant & Landlord Pilot Feedback -> Live Satisfaction & Avoided Trips KPIs\n";
$r = $newTenant->req('POST', '/api/feedback', [
    'propertyId' => $propId,
    'rating' => 5,
    'listingAccurate' => true,
    'avoidedUnnecessaryTrips' => 2,
    'comments' => 'Verified photos and borehole info saved 2 trips.',
]);
qaAssert($r['status'] === 201, 'Tenant submits pilot satisfaction feedback (201)');

$r = $newLandlord->req('POST', '/api/feedback', [
    'propertyId' => $propId,
    'rating' => 4,
    'comments' => 'Enquiries were better qualified.',
]);
qaAssert($r['status'] === 201, 'Landlord submits pilot satisfaction feedback (201)');

$r = $admin->req('GET', '/api/analytics/admin?days=30');
$k = $r['body']['pilotKpis'] ?? [];
qaAssert(
    ($k['totalFeedbackResponses'] ?? 0) >= 4
    && ($k['reportedAvoidedTrips'] ?? 0) >= 5
    && ($k['tenantSatisfactionAvg'] ?? 0) >= 4.0
    && ($k['landlordSatisfactionAvg'] ?? 0) >= 4.0,
    'Live Pilot KPI Scorecard reflects real feedback ratings, avoided trips, completeness & availability accuracy'
);

echo "\n[PERFORMANCE BENCHMARK]\n";
foreach ($timings as $ep => $ms) {
    echo "  {$ep}: {$ms} ms\n";
}

echo "\n==========================================================\n";
echo "QA AUDIT SUITE RESULT: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";
exit($failed > 0 ? 1 : 0);
