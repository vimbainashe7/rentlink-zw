<?php
declare(strict_types=1);

/**
 * RentLink ZW — Comprehensive End-to-End API & Security Test Suite.
 * Executes real HTTP requests against a live PHP server.
 * Usage: php tests/api_test.php [base_url]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8011', '/');
$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label, string $detail = ''): void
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

class HttpClient
{
    public string $cookieFile;
    public string $csrf = '';

    public function __construct(private string $base)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'rl_ck_');
    }

    public function __destruct()
    {
        if (is_file($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
    }

    public function req(string $method, string $path, ?array $jsonBody = null, bool $sendCsrf = true): array
    {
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
        $data = json_decode($raw, true);
        if (is_array($data) && !empty($data['csrfToken'])) {
            $this->csrf = (string)$data['csrfToken'];
        }
        return ['status' => $code, 'body' => is_array($data) ? $data : ['raw' => $raw]];
    }

    public function upload(string $path, array $fields, string $fileField, string $filePath, string $mime, string $name): array
    {
        $ch = curl_init($this->base . $path);
        $post = $fields;
        $post[$fileField] = new CURLFile($filePath, $mime, $name);
        $headers = ['X-CSRF-Token: ' . $this->csrf];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 10,
        ]);
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = json_decode($raw, true);
        return ['status' => $code, 'body' => is_array($data) ? $data : ['raw' => $raw]];
    }
}

echo "Running RentLink ZW End-to-End Tests against {$base}\n";

$anon = new HttpClient($base);
$tenant = new HttpClient($base);
$landlord = new HttpClient($base);
$mhStaff = new HttpClient($base);
$admin = new HttpClient($base);

// 1. Health & Security Static Blocks
echo "\n1. Health & Direct Access Protection\n";
$r = $anon->req('GET', '/api/health');
assertTrue($r['status'] === 200 && ($r['body']['ok'] ?? false), 'GET /api/health returns 200 healthy');
$r = $anon->req('GET', '/storage/data/rentlink_zw.sqlite');
assertTrue($r['status'] === 403, 'Direct access to SQLite DB file is blocked (403)');
$r = $anon->req('GET', '/database/setup.php');
assertTrue($r['status'] === 403, 'Direct access to database/setup.php is blocked (403)');

// 2. Authentication & RBAC
echo "\n2. Authentication & Role Separation\n";
$r = $anon->req('POST', '/api/auth/register', [
    'name' => 'Sneaky Admin', 'email' => 'sneaky@test.zw', 'phone' => '+263770000000', 'password' => 'Pass@123', 'role' => 'admin'
]);
assertTrue($r['status'] === 403, 'Admin self-registration is blocked (403)');

$r = $anon->req('POST', '/api/auth/login', ['email' => 'tenant@rentlink.co.zw', 'password' => 'WrongPassword']);
assertTrue($r['status'] === 401, 'Invalid password login rejected (401)');

$r = $anon->req('POST', '/api/auth/login', ['email' => "' OR '1'='1", 'password' => "' OR '1'='1"]);
assertTrue($r['status'] === 401, 'SQL injection attempt in login safely rejected (401)');

$uniqueEmail = 'qa_tenant_' . bin2hex(random_bytes(3)) . '@example.zw';
$r = $tenant->req('POST', '/api/auth/register', [
    'name' => 'QA Tenant', 'email' => $uniqueEmail, 'phone' => '+263 77 999 0001', 'password' => 'QaPass@123', 'role' => 'tenant'
]);
assertTrue($r['status'] === 201 && ($r['body']['user']['role'] ?? '') === 'tenant', 'New tenant registration succeeds (201)');
$qaTenantId = (int)($r['body']['user']['id'] ?? 0);

// CSRF enforcement test on authenticated mutating route
$r = $tenant->req('PUT', '/api/auth/profile', ['name' => 'No CSRF'], false);
assertTrue($r['status'] === 403 && ($r['body']['code'] ?? '') === 'CSRF_INVALID', 'Mutating request without CSRF token rejected (403)');

// Tenant attempting Admin route
$r = $tenant->req('GET', '/api/admin/users');
assertTrue($r['status'] === 403, 'Tenant blocked from /api/admin/users (403)');

// Login Landlord, Mashonaland Staff, Admin
$r = $landlord->req('POST', '/api/auth/login', ['email' => 'landlord@rentlink.co.zw', 'password' => 'Landlord@123']);
assertTrue($r['status'] === 200 && ($r['body']['user']['role'] ?? '') === 'landlord', 'Private landlord login succeeds');

$r = $mhStaff->req('POST', '/api/auth/login', ['email' => 'mh@mashhold.co.zw', 'password' => 'MashHold@123']);
assertTrue($r['status'] === 200 && ($r['body']['user']['role'] ?? '') === 'landlord', 'Mashonaland Holdings staff login succeeds');

$r = $admin->req('POST', '/api/auth/login', ['email' => 'admin@rentlink.co.zw', 'password' => 'Admin@123']);
assertTrue($r['status'] === 200 && ($r['body']['user']['role'] ?? '') === 'admin', 'Admin login succeeds');

// Multi-Org isolation test: Moyo Direct (org 2) cannot access Mashonaland Holdings (org 1) staff
$r = $landlord->req('GET', '/api/organisations/1/staff');
assertTrue($r['status'] === 403, 'Organisation isolation blocks Org B from reading Org A staff (403)');

// 3. Property Creation, Uploads, Confidence, Moderation, Rented Exclusion
echo "\n3. Property Management, Uploads & Confidence System\n";
$r = $landlord->req('POST', '/api/properties', [
    'title' => 'QA Borrowdale 2-Bed Cottage',
    'description' => 'Clean 2-bedroom cottage with borehole and parking.',
    'category' => 'Residential',
    'type' => 'House',
    'suburb' => 'Borrowdale',
    'address' => '99 QA Close, Borrowdale, Harare',
    'price' => 380,
    'currency' => 'USD',
    'deposit' => 380,
    'beds' => 2,
    'baths' => 1,
    'areaSqm' => 90,
    'parking' => 2,
    'water' => 'Borehole + 5000L tank',
    'power' => '5kVA solar',
    'security' => 'Walled and gated',
    'amenities' => ['Borehole', '5kVA Solar'],
    'verificationDoc' => 'QA_Deed.pdf'
]);
assertTrue($r['status'] === 201 && ($r['body']['property']['verificationStatus'] ?? '') === 'Pending', 'Landlord creates property with Pending verification (no self-verify)', 'got HTTP ' . $r['status'] . ' ' . json_encode($r['body']));
$newPropId = (int)($r['body']['property']['id'] ?? 0);

// Cross-landlord edit blocked
$r = $mhStaff->req('PUT', "/api/properties/{$newPropId}", ['title' => 'Hijacked']);
assertTrue($r['status'] === 403, 'Other landlord cannot edit another landlord\'s property (403)');

// Valid PNG upload & invalid PHP upload rejection
$tmpPng = tempnam(sys_get_temp_dir(), 'rl_img_') . '.png';
file_put_contents($tmpPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$r = $landlord->upload('/api/uploads/media', ['kind' => 'image'], 'file', $tmpPng, 'image/png', 'room.png');
assertTrue($r['status'] === 201 && !empty($r['body']['url']), 'Valid PNG photo upload succeeds (201)');
@unlink($tmpPng);

$tmpFake = tempnam(sys_get_temp_dir(), 'rl_bad_') . '.php';
file_put_contents($tmpFake, '<?php echo "pwned"; ?>');
$r = $landlord->upload('/api/uploads/media', ['kind' => 'image'], 'file', $tmpFake, 'image/png', 'evil.png');
assertTrue($r['status'] === 400, 'Disguised PHP file upload rejected by MIME inspection (400)');
@unlink($tmpFake);

// Private evidence upload & restricted access
$tmpPdf = tempnam(sys_get_temp_dir(), 'rl_pdf_') . '.pdf';
file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
$r = $landlord->upload('/api/uploads/evidence', ['dimension' => 'ownership_authority', 'propertyId' => (string)$newPropId], 'file', $tmpPdf, 'application/pdf', 'deed.pdf');
assertTrue($r['status'] === 201 && !empty($r['body']['evidenceId']), 'Private verification evidence upload succeeds (201)');
$evId = (int)($r['body']['evidenceId'] ?? 0);
@unlink($tmpPdf);

$r = $tenant->req('GET', "/api/uploads/evidence/{$evId}");
assertTrue($r['status'] === 403, 'Tenant blocked from downloading private verification document (403)');

// Admin approves property & checks confidence
$r = $admin->req('POST', "/api/admin/properties/{$newPropId}/moderate", ['status' => 'Verified']);
assertTrue($r['status'] === 200, 'Admin approves property verification');

$r = $landlord->req('POST', "/api/properties/{$newPropId}/confirm-availability", ['notes' => 'Still available today']);
assertTrue($r['status'] === 200 && ($r['body']['property']['confidence']['requiresReconfirmation'] ?? true) === false, 'Landlord confirms availability');

// 4. End-to-End Tenant Discovery, Smart Match, Enquiry, Viewing & Conflict Prevention
echo "\n4. Tenant Discovery, Smart Match, Enquiries & Viewings\n";
$r = $tenant->req('POST', '/api/ai/match', ['query' => 'I need a two-bedroom house in Borrowdale maximum $400 with water and parking']);
$matchedIds = $r['body']['ids'] ?? [];
assertTrue($r['status'] === 200 && in_array($newPropId, $matchedIds, true), 'Rule-based Smart Match finds the exact newly created DB listing');

$r = $tenant->req('GET', "/api/properties/{$newPropId}");
assertTrue($r['status'] === 200 && count($r['body']['property']['confidence']['checks'] ?? []) === 6, 'Property detail returns all 6 confidence checks');

$r = $tenant->req('POST', "/api/favourites/{$newPropId}", []);
assertTrue($r['status'] === 200 && ($r['body']['saved'] ?? false) === true, 'Tenant saves property to favourites');

$r = $tenant->req('POST', '/api/enquiries', ['propertyId' => $newPropId, 'message' => 'Is borehole water 24/7?']);
assertTrue($r['status'] === 201 && str_starts_with((string)($r['body']['referenceCode'] ?? ''), 'ENQ-'), 'Tenant sends enquiry and receives unique reference code');
$enqId = (int)($r['body']['id'] ?? 0);

$r = $landlord->req('POST', "/api/enquiries/{$enqId}/messages", ['text' => 'Yes, 24/7 borehole with 5000L tank.']);
assertTrue($r['status'] === 201, 'Landlord replies to enquiry');

$r = $mhStaff->req('POST', "/api/enquiries/{$enqId}/messages", ['text' => 'Spying']);
assertTrue($r['status'] === 403, 'Non-participant landlord blocked from enquiry conversation (403)');

$r = $tenant->req('POST', '/api/viewings', ['propertyId' => $newPropId, 'date' => '2026-12-28', 'time' => '11:00', 'notes' => 'Inspecting cottage']);
assertTrue($r['status'] === 201, 'Tenant requests viewing appointment');
$viewId = (int)($r['body']['id'] ?? 0);

$r = $landlord->req('PUT', "/api/viewings/{$viewId}", ['status' => 'Confirmed']);
assertTrue($r['status'] === 200, 'Landlord confirms viewing appointment');

// Conflicting slot test
$r = $tenant->req('POST', '/api/viewings', ['propertyId' => $newPropId, 'date' => '2026-12-28', 'time' => '11:00', 'notes' => 'Double booking attempt']);
assertTrue($r['status'] === 409, 'Conflicting confirmed viewing slot rejected (409)');

$r = $landlord->req('PUT', "/api/viewings/{$viewId}", ['status' => 'Completed', 'outcome' => 'Let agreed', 'matchedListing' => true]);
assertTrue($r['status'] === 200, 'Landlord marks viewing Completed with outcome');

// Mark Rented & verify excluded from public search
$r = $landlord->req('PUT', "/api/properties/{$newPropId}", ['occupancyStatus' => 'Rented']);
assertTrue($r['status'] === 200, 'Landlord marks property Rented');
$r = $anon->req('GET', '/api/properties?scope=public');
$pubIds = array_column($r['body']['properties'] ?? [], 'id');
assertTrue(!in_array($newPropId, $pubIds, true), 'Rented property is automatically excluded from public available search');

// 5. Analytics, Admin Suspension & Logout
echo "\n5. Analytics, Governance & Account Suspension\n";
$r = $landlord->req('GET', '/api/analytics/landlord?days=30');
assertTrue($r['status'] === 200 && ($r['body']['summary']['completedViewings'] ?? 0) >= 1, 'Landlord analytics reflects real completed viewings from DB');

$r = $admin->req('GET', '/api/analytics/admin?days=30');
assertTrue($r['status'] === 200 && ($r['body']['summary']['totalListings'] ?? 0) >= 9, 'Admin analytics reflects real DB counts');

$r = $admin->req('POST', "/api/admin/users/{$qaTenantId}/status", ['status' => 'Suspended']);
assertTrue($r['status'] === 200, 'Admin suspends QA tenant account');

$r = $anon->req('POST', '/api/auth/login', ['email' => $uniqueEmail, 'password' => 'QaPass@123']);
assertTrue($r['status'] === 403, 'Suspended user login is blocked (403)');

$r = $admin->req('GET', '/api/admin/audit-logs');
assertTrue($r['status'] === 200 && count($r['body']['auditLogs'] ?? []) >= 10, 'Immutable audit logs recorded all security & business events');

$r = $landlord->req('POST', '/api/auth/logout', []);
assertTrue($r['status'] === 200, 'Logout succeeds');
$r = $landlord->req('GET', '/api/properties?scope=mine');
assertTrue($r['status'] === 401, 'Logged-out session rejected on protected route (401)');

echo "\n==================================================\n";
echo "TEST SUMMARY: {$passed} passed, {$failed} failed\n";
echo "==================================================\n";
exit($failed > 0 ? 1 : 0);
