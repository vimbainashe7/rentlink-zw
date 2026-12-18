<?php
declare(strict_types=1);

/**
 * Idempotent database seeder for RentLink ZW.
 * Inserts roles, amenities, settings, and clearly-labelled demo records
 * (never overwrites existing non-demo user data).
 */
function seedRentLinkDatabase(PDO $pdo, string $driver = 'mysql'): void
{
    $ignore = $driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';

    // 1. Roles
    $roles = [
        ['tenant', 'Tenant', 'Prospective occupier browsing, enquiring, and booking viewings'],
        ['landlord', 'Landlord / Property Staff', 'Property owner or authorised organisation leasing representative'],
        ['admin', 'Administrator', 'Platform governance, verification, moderation, and audit oversight'],
    ];
    $stmt = $pdo->prepare("{$ignore} INTO roles (slug, name, description) VALUES (?, ?, ?)");
    foreach ($roles as $r) {
        $stmt->execute($r);
    }

    $roleMap = [];
    foreach ($pdo->query('SELECT id, slug FROM roles')->fetchAll() as $row) {
        $roleMap[$row['slug']] = (int)$row['id'];
    }

    // 2. Default application settings
    $settings = [
        'require_admin_verification_for_badge' => '1',
        'ai_moderation_enabled' => '1',
        'viewing_fee_cap_usd' => '0',
        'availability_confirmation_days' => '14',
        'availability_grace_days' => '7',
        'document_retention_days' => '90',
        'privacy_notice_version' => 'ZW-CDPA-2026-v1',
    ];
    $stmt = $pdo->prepare("{$ignore} INTO application_settings (setting_key, setting_value) VALUES (?, ?)");
    foreach ($settings as $k => $v) {
        $stmt->execute([$k, $v]);
    }

    // 3. Amenities
    $amenities = [
        ['Borehole', 'Both'],
        ['5kVA Solar', 'Residential'],
        ['3kVA Solar', 'Residential'],
        ['8kVA Solar', 'Residential'],
        ['Solar Corridor', 'Residential'],
        ['Walled & Gated', 'Residential'],
        ['Fibre Ready', 'Both'],
        ['24/7 Guard', 'Both'],
        ['Pet Friendly', 'Residential'],
        ['Generator Backup', 'Both'],
        ['Elevator', 'Commercial'],
        ['City Water + Tank', 'Both'],
        ['ZESA', 'Both'],
        ['City Water', 'Both'],
        ['Loading Bay', 'Commercial'],
        ['Parking Bays', 'Both'],
    ];
    $stmt = $pdo->prepare("{$ignore} INTO amenities (name, category) VALUES (?, ?)");
    foreach ($amenities as $a) {
        $stmt->execute($a);
    }
    $amenMap = [];
    foreach ($pdo->query('SELECT id, name FROM amenities')->fetchAll() as $row) {
        $amenMap[$row['name']] = (int)$row['id'];
    }

    // Check if demo users already exist (idempotent guard)
    $existingUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($existingUsers > 0) {
        return;
    }

    // 4. Organisations (multi-organisation design: Mashonaland Holdings is configured as an org, not hardcoded)
    $orgs = [
        [
            'mashonaland-holdings',
            'Mashonaland Holdings Limited',
            'ZW-MHL-1966',
            'leasing@mashhold.co.zw',
            '+263 24 270 0192',
            '4th Floor, Mashonaland House, Leopold Takawira St, Harare',
            'Active',
            json_encode(['pilot' => true, 'portfolioFocus' => ['Commercial', 'Retail', 'Industrial', 'Residential']]),
            1,
        ],
        [
            'moyo-direct-properties',
            'Moyo Direct Properties',
            'ZW-MDP-2019',
            'landlord@rentlink.co.zw',
            '+263 77 301 9900',
            '14 Piers Road, Borrowdale, Harare',
            'Active',
            json_encode(['pilot' => false, 'portfolioFocus' => ['Residential']]),
            1,
        ],
    ];
    $orgStmt = $pdo->prepare(
        "{$ignore} INTO organisations (slug, name, registration_number, contact_email, contact_phone, address, status, settings_json, is_demo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($orgs as $o) {
        $orgStmt->execute($o);
    }
    $orgMap = [];
    foreach ($pdo->query('SELECT id, slug FROM organisations')->fetchAll() as $row) {
        $orgMap[$row['slug']] = (int)$row['id'];
    }

    // 5. Demo Users (bcrypt hashed passwords)
    $users = [
        [
            'public_id' => 'u_ten_1',
            'role' => 'tenant',
            'name' => 'Vimbai Takawira',
            'email' => 'tenant@rentlink.co.zw',
            'phone' => '+263 77 210 4412',
            'password' => 'Tenant@123',
            'status' => 'Active',
            'admin_sub_role' => null,
            'avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=100&h=100&fit=crop&crop=faces',
            'profile' => [
                'occupation' => 'Operations Analyst',
                'income_bracket' => '$1,200 – $2,000 / month',
                'household_size' => '2 adults',
                'preferred_suburbs' => 'Avondale, Belgravia, Mount Pleasant',
                'move_in_date' => '2027-01-01',
            ],
        ],
        [
            'public_id' => 'u_ten_2',
            'role' => 'tenant',
            'name' => 'Tatenda Mupfumi',
            'email' => 'tatenda@example.zw',
            'phone' => '+263 71 450 8821',
            'password' => 'Tenant@123',
            'status' => 'Active',
            'admin_sub_role' => null,
            'avatar' => 'https://i.pravatar.cc/60?img=32',
            'profile' => [
                'occupation' => 'Civil Engineer',
                'income_bracket' => '$1,500 – $2,500 / month',
                'household_size' => '3 (family)',
                'preferred_suburbs' => 'Borrowdale, Greendale, Highlands',
                'move_in_date' => '2027-01-15',
            ],
        ],
        [
            'public_id' => 'u_lan_1',
            'role' => 'landlord',
            'name' => 'Tariro Moyo',
            'email' => 'landlord@rentlink.co.zw',
            'phone' => '+263 77 301 9900',
            'password' => 'Landlord@123',
            'status' => 'Active',
            'admin_sub_role' => null,
            'avatar' => 'https://i.pravatar.cc/60?img=11',
            'org' => ['slug' => 'moyo-direct-properties', 'org_role' => 'Org Admin'],
            'landlord' => [
                'business_name' => 'Moyo Direct Properties',
                'owner_type' => 'Property Owner',
                'verification_status' => 'Verified',
                'verification_doc' => 'Title Deed #TD-2019-4481.pdf',
            ],
        ],
        [
            'public_id' => 'u_lan_2',
            'role' => 'landlord',
            'name' => 'Mashonaland Holdings Leasing',
            'email' => 'mh@mashhold.co.zw',
            'phone' => '+263 24 270 0192',
            'password' => 'MashHold@123',
            'status' => 'Active',
            'admin_sub_role' => null,
            'avatar' => 'https://i.pravatar.cc/60?img=12',
            'org' => ['slug' => 'mashonaland-holdings', 'org_role' => 'Leasing Manager'],
            'landlord' => [
                'business_name' => 'Mashonaland Holdings Limited',
                'owner_type' => 'Institutional Landlord',
                'verification_status' => 'Verified',
                'verification_doc' => 'MH_Corporate_Mandate_ZB34.pdf',
            ],
        ],
        [
            'public_id' => 'u_lan_3',
            'role' => 'landlord',
            'name' => 'Anesu Chikore',
            'email' => 'anesu@example.zw',
            'phone' => '+263 78 511 2240',
            'password' => 'Landlord@123',
            'status' => 'Active',
            'admin_sub_role' => null,
            'avatar' => 'https://i.pravatar.cc/60?img=14',
            'landlord' => [
                'business_name' => 'Chikore Rentals',
                'owner_type' => 'Authorised Agent',
                'verification_status' => 'Pending',
                'verification_doc' => 'Mandate_Letter_Pending.pdf',
            ],
        ],
        [
            'public_id' => 'u_adm_1',
            'role' => 'admin',
            'name' => 'Rutendo Gondo',
            'email' => 'admin@rentlink.co.zw',
            'phone' => '+263 77 100 0001',
            'password' => 'Admin@123',
            'status' => 'Active',
            'admin_sub_role' => 'Super Admin',
            'avatar' => 'https://i.pravatar.cc/60?img=47',
        ],
    ];

    $userStmt = $pdo->prepare(
        "INSERT INTO users (public_id, role_id, name, email, phone, password_hash, status, admin_sub_role, avatar_url, privacy_consent_at, is_demo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 1)"
    );
    $tenStmt = $pdo->prepare(
        "INSERT INTO tenant_profiles (user_id, occupation, income_bracket, household_size, preferred_suburbs, move_in_date)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $lanStmt = $pdo->prepare(
        "INSERT INTO landlord_profiles (user_id, business_name, owner_type, verification_status, verification_doc, verified_at)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $orgUserStmt = $pdo->prepare(
        "{$ignore} INTO organisation_users (organisation_id, user_id, org_role) VALUES (?, ?, ?)"
    );

    $userIdMap = [];
    foreach ($users as $u) {
        $hash = password_hash($u['password'], PASSWORD_BCRYPT);
        $userStmt->execute([
            $u['public_id'],
            $roleMap[$u['role']],
            $u['name'],
            $u['email'],
            $u['phone'],
            $hash,
            $u['status'],
            $u['admin_sub_role'],
            $u['avatar'],
        ]);
        $uid = (int)$pdo->lastInsertId();
        $userIdMap[$u['public_id']] = $uid;

        if (!empty($u['profile'])) {
            $p = $u['profile'];
            $tenStmt->execute([$uid, $p['occupation'], $p['income_bracket'], $p['household_size'], $p['preferred_suburbs'], $p['move_in_date']]);
        }
        if (!empty($u['landlord'])) {
            $l = $u['landlord'];
            $verAt = $l['verification_status'] === 'Verified' ? date('Y-m-d H:i:s') : null;
            $lanStmt->execute([$uid, $l['business_name'], $l['owner_type'], $l['verification_status'], $l['verification_doc'], $verAt]);
        }
        if (!empty($u['org']) && isset($orgMap[$u['org']['slug']])) {
            $orgUserStmt->execute([$orgMap[$u['org']['slug']], $uid, $u['org']['org_role']]);
        }
    }

    // 6. Demo Properties (Residential + Commercial, including Mashonaland Holdings portfolio)
    $now = date('Y-m-d H:i:s');
    $staleDate = date('Y-m-d H:i:s', strtotime('-20 days'));
    $properties = [
        [
            'landlord' => 'u_lan_1',
            'org' => 'moyo-direct-properties',
            'title' => 'Borrowdale Garden Home',
            'type' => 'House',
            'category' => 'Residential',
            'suburb' => 'Borrowdale',
            'address' => '14 Piers Road, Borrowdale, Harare',
            'lat' => -17.756,
            'lng' => 31.088,
            'price' => 650,
            'deposit' => 650,
            'charges' => 'ZESA prepaid + City rates included',
            'beds' => 3,
            'baths' => 2,
            'sqm' => 180,
            'parking' => 2,
            'amenities' => ['Borehole', '5kVA Solar', 'Walled & Gated', 'Fibre Ready'],
            'water' => 'Dedicated borehole + 5,000L JoJo tank',
            'power' => '5kVA hybrid solar + ZESA prepaid',
            'security' => 'Electric fence, automated gate',
            'description' => 'Sunlit 3-bedroom family home in Borrowdale with reliable borehole water and 5kVA solar backup. Direct lease with owner—$0 viewing fee and 0% commission.',
            'tour' => 'https://rentlink.co.zw/tours/borrowdale-garden-home',
            'doc' => 'Deed_Borrowdale_Lot14.pdf',
            'avail' => '2027-01-01',
            'occ' => 'Vacant',
            'hours' => 'Mon–Sat, 09:00–17:00',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 14,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600566753190-17f0baa2a6c3?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600585154526-990dced4db0d?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_2',
            'org' => 'mashonaland-holdings',
            'title' => 'Avondale Courtyard Flat',
            'type' => 'Apartment',
            'category' => 'Residential',
            'suburb' => 'Avondale',
            'address' => 'Unit 6, King George Court, Avondale, Harare',
            'lat' => -17.798,
            'lng' => 31.036,
            'price' => 420,
            'deposit' => 420,
            'charges' => 'Levy included in monthly rent',
            'beds' => 2,
            'baths' => 1,
            'sqm' => 96,
            'parking' => 1,
            'amenities' => ['Borehole', 'Solar Corridor', '24/7 Guard', 'Fibre Ready'],
            'water' => 'Estate borehole + municipal backup',
            'power' => 'ZESA prepaid + solar common lighting',
            'security' => '24/7 security guard & access tag',
            'description' => 'Well-maintained 2-bedroom apartment in an institutional Mashonaland Holdings residential block. Transparent billing, direct corporate lease, and free scheduled viewings.',
            'tour' => 'https://rentlink.co.zw/tours/avondale-courtyard',
            'doc' => 'MH_Portfolio_Avondale_06.pdf',
            'avail' => '2027-01-01',
            'occ' => 'Vacant',
            'hours' => 'Mon–Fri, 08:30–16:30',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 21,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_1',
            'org' => 'moyo-direct-properties',
            'title' => 'Greendale Family House',
            'type' => 'House',
            'category' => 'Residential',
            'suburb' => 'Greendale',
            'address' => '22 Coronation Ave, Greendale, Harare',
            'lat' => -17.813,
            'lng' => 31.124,
            'price' => 580,
            'deposit' => 580,
            'charges' => 'Tenant pays ZESA & refuse',
            'beds' => 3,
            'baths' => 2,
            'sqm' => 210,
            'parking' => 2,
            'amenities' => ['Borehole', '3kVA Solar', 'Pet Friendly'],
            'water' => 'Prolific borehole + booster pump',
            'power' => '3kVA inverter + ZESA',
            'security' => 'Brick perimeter wall + sliding gate',
            'description' => 'Spacious 3-bedroom house in Greendale ideal for families seeking reliable water and quiet streets. Inspect full utilities before booking a free owner-led visit.',
            'tour' => 'https://rentlink.co.zw/tours/greendale-house',
            'doc' => 'Deed_Greendale_22.pdf',
            'avail' => '2027-01-10',
            'occ' => 'Vacant',
            'hours' => 'Tue–Sun, 10:00–16:00',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 11,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1600047509807-ba8f99d2cdde?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600566753086-00f18fb6b3ea?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_3',
            'org' => null,
            'title' => 'Mount Pleasant Garden Flat',
            'type' => 'Apartment',
            'category' => 'Residential',
            'suburb' => 'Mount Pleasant',
            'address' => '8 Arundel Road, Mount Pleasant, Harare',
            'lat' => -17.772,
            'lng' => 31.045,
            'price' => 350,
            'deposit' => 350,
            'charges' => '$25 water tank levy',
            'beds' => 2,
            'baths' => 1,
            'sqm' => 88,
            'parking' => 1,
            'amenities' => ['City Water + Tank', 'ZESA', 'Walled & Gated'],
            'water' => '2,500L gravity tank + council supply',
            'power' => 'ZESA prepaid meter',
            'security' => 'Walled complex with night guard',
            'description' => 'Neat 2-bedroom flat near Mount Pleasant shopping centre. Currently awaiting administrator ownership verification.',
            'tour' => '',
            'doc' => 'Mandate_Letter_Pending.pdf',
            'avail' => '2026-12-20',
            'occ' => 'Vacant',
            'hours' => 'Mon–Fri, 14:00–17:00',
            'pub' => 'Published',
            'ver' => 'Pending',
            'flag' => 'AI Notice: Authorisation letter awaiting admin review',
            'views' => 8,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1600566753086-00f18fb6b3ea?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Pending review',
                'ownership_authority' => 'Pending review',
                'location_confirmed' => 'Pending review',
                'photos_reviewed' => 'Pending review',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_2',
            'org' => 'mashonaland-holdings',
            'title' => 'Highlands Cluster Townhouse',
            'type' => 'Townhouse',
            'category' => 'Residential',
            'suburb' => 'Highlands',
            'address' => '3 Enterprise Close, Highlands, Harare',
            'lat' => -17.801,
            'lng' => 31.091,
            'price' => 850,
            'deposit' => 850,
            'charges' => 'Security & borehole levy included',
            'beds' => 4,
            'baths' => 3,
            'sqm' => 240,
            'parking' => 2,
            'amenities' => ['Borehole', '8kVA Solar', '24/7 Guard', 'Fibre Ready'],
            'water' => 'Complex borehole + 10,000L reserve',
            'power' => '8kVA solar system + backup generator',
            'security' => 'Boom gate, CCTV & 24/7 patrol',
            'description' => 'Executive 4-bedroom townhouse managed directly by Mashonaland Holdings. Full virtual tour and transparent lease terms upfront.',
            'tour' => 'https://rentlink.co.zw/tours/highlands-cluster',
            'doc' => 'MH_Portfolio_Highlands_03.pdf',
            'avail' => '2027-01-01',
            'occ' => 'Vacant',
            'hours' => 'Mon–Sat, 09:00–16:00',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 17,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1600607687920-4e2a09cf159d?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600566753190-17f0baa2a6c3?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_2',
            'org' => 'mashonaland-holdings',
            'title' => 'Zimre / CBD Office Suite 4B',
            'type' => 'Commercial',
            'category' => 'Commercial',
            'suburb' => 'Harare CBD',
            'address' => '4th Floor, Mashonaland House, Leopold Takawira St, Harare',
            'lat' => -17.831,
            'lng' => 31.049,
            'price' => 950,
            'deposit' => 950,
            'charges' => 'Operating costs $120/mo',
            'beds' => 0,
            'baths' => 2,
            'sqm' => 145,
            'parking' => 2,
            'amenities' => ['Generator Backup', 'Fibre Ready', '24/7 Guard', 'Elevator'],
            'water' => 'Building reserve tanks',
            'power' => 'Dedicated standby generator + ZESA',
            'security' => 'Lobby reception & biometric lift access',
            'description' => 'Prime Grade-A commercial office suite in Harare CBD managed by Mashonaland Holdings. Direct corporate leasing enquiry with zero broker commission.',
            'tour' => 'https://rentlink.co.zw/tours/cbd-suite-4b',
            'doc' => 'MH_Commercial_Suite4B.pdf',
            'avail' => '2026-12-15',
            'occ' => 'Vacant',
            'hours' => 'Mon–Fri, 08:00–16:30',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 15,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1497366216548-37526070297c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1497366811353-6870744d04b2?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1497215842964-222b430dc094?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_2',
            'org' => 'mashonaland-holdings',
            'title' => 'Pomona Commercial Retail & Warehouse Unit 12',
            'type' => 'Commercial',
            'category' => 'Commercial',
            'suburb' => 'Pomona',
            'address' => 'Unit 12, Pomona Commercial Centre, Borrowdale Road, Harare',
            'lat' => -17.742,
            'lng' => 31.066,
            'price' => 1450,
            'deposit' => 1450,
            'charges' => 'Operating levy $180/mo + metered ZESA',
            'beds' => 0,
            'baths' => 2,
            'sqm' => 280,
            'parking' => 6,
            'amenities' => ['Generator Backup', 'Borehole', '24/7 Guard', 'Loading Bay', 'Fibre Ready'],
            'water' => 'Commercial centre borehole + storage',
            'power' => '3-phase ZESA + standby generator',
            'security' => '24/7 manned boom gate & CCTV perimeter',
            'description' => 'Modern 280 m² retail and warehousing unit at Pomona Commercial Centre with roller shutter access, dedicated loading bay, and ample customer parking. Managed directly by Mashonaland Holdings.',
            'tour' => 'https://rentlink.co.zw/tours/pomona-unit-12',
            'doc' => 'MH_Pomona_Unit12_Mandate.pdf',
            'avail' => '2027-01-01',
            'occ' => 'Vacant',
            'hours' => 'Mon–Fri, 08:00–16:30',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 19,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1497366811353-6870744d04b2?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1497366216548-37526070297c?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Verified',
            ],
        ],
        [
            'landlord' => 'u_lan_1',
            'org' => 'moyo-direct-properties',
            'title' => 'Belgravia Studio Cottage',
            'type' => 'Apartment',
            'category' => 'Residential',
            'suburb' => 'Belgravia',
            'address' => '19 Cork Road, Belgravia, Harare',
            'lat' => -17.804,
            'lng' => 31.043,
            'price' => 390,
            'deposit' => 390,
            'charges' => 'Solar & borehole included',
            'beds' => 1,
            'baths' => 1,
            'sqm' => 52,
            'parking' => 1,
            'amenities' => ['Borehole', '5kVA Solar', 'Fibre Ready', '24/7 Guard'],
            'water' => 'Borehole water 24/7',
            'power' => 'Full solar backup included in rent',
            'security' => 'CCTV & electric fence',
            'description' => 'Self-contained studio cottage in Belgravia with borehole and full solar backup included. Ideal for professionals.',
            'tour' => '',
            'doc' => 'Deed_Belgravia_19.pdf',
            'avail' => '2027-01-01',
            'occ' => 'Vacant',
            'hours' => 'Daily by appointment',
            'pub' => 'Published',
            'ver' => 'Verified',
            'flag' => null,
            'views' => 12,
            'confirmed_at' => $staleDate,
            'images' => [
                'https://images.unsplash.com/photo-1502672260266-1c1ef2d93688?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Verified',
                'ownership_authority' => 'Verified',
                'location_confirmed' => 'Verified',
                'photos_reviewed' => 'Verified',
                'details_completed' => 'Verified',
                'availability_confirmed' => 'Requires update',
            ],
        ],
        [
            'landlord' => 'u_lan_3',
            'org' => null,
            'title' => 'Eastlea Bargain 3-Bed House',
            'type' => 'House',
            'category' => 'Residential',
            'suburb' => 'Eastlea',
            'address' => '41 Samora Machel East, Eastlea, Harare',
            'lat' => -17.826,
            'lng' => 31.078,
            'price' => 120,
            'deposit' => 120,
            'charges' => 'Cash upfront requested',
            'beds' => 3,
            'baths' => 2,
            'sqm' => 165,
            'parking' => 2,
            'amenities' => ['City Water', 'Walled & Gated'],
            'water' => 'Municipal supply',
            'power' => 'ZESA prepaid',
            'security' => 'Walled',
            'description' => '3-bedroom house in Eastlea at urgent below-market rate.',
            'tour' => '',
            'doc' => '',
            'avail' => '2026-12-12',
            'occ' => 'Vacant',
            'hours' => 'Call to arrange',
            'pub' => 'Paused',
            'ver' => 'Pending',
            'flag' => 'AI High-Risk Alert: Price ($120) is 72% below Eastlea 3-bed median; missing proof of ownership',
            'views' => 4,
            'confirmed_at' => $now,
            'images' => [
                'https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop',
                'https://images.unsplash.com/photo-1600566753086-00f18fb6b3ea?w=900&auto=format&fit=crop',
            ],
            'dims' => [
                'advertiser_identity' => 'Pending review',
                'ownership_authority' => 'Not submitted',
                'location_confirmed' => 'Not submitted',
                'photos_reviewed' => 'Pending review',
                'details_completed' => 'Requires update',
                'availability_confirmed' => 'Pending review',
            ],
        ],
    ];

    $propStmt = $pdo->prepare(
        "INSERT INTO properties (
            landlord_id, organisation_id, assigned_staff_id, title, description, category, property_type, listing_purpose,
            price, currency, deposit, additional_charges, province, city, suburb, address, latitude, longitude,
            bedrooms, bathrooms, floor_area_sqm, parking_bays, water_supply, power_backup, security_features,
            virtual_tour_url, verification_doc, available_date, viewing_availability, publication_status,
            occupancy_status, verification_status, ai_flag, last_availability_confirmed_at,
            availability_reconfirmation_required, views_count, is_demo
        ) VALUES (?, ?, ?, ?, ?, ?, ?, 'Rent', ?, 'USD', ?, ?, 'Harare', 'Harare', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)"
    );
    $imgStmt = $pdo->prepare("INSERT INTO property_images (property_id, image_url, is_primary, sort_order) VALUES (?, ?, ?, ?)");
    $paStmt = $pdo->prepare("{$ignore} INTO property_amenities (property_id, amenity_id) VALUES (?, ?)");
    $dimStmt = $pdo->prepare(
        "INSERT INTO property_verifications (property_id, dimension, status, reviewed_by, reviewed_at)
         VALUES (?, ?, ?, ?, ?)"
    );
    $pvStmt = $pdo->prepare("INSERT INTO property_views (property_id, viewer_user_id, viewed_at) VALUES (?, ?, ?)");

    $propIds = [];
    foreach ($properties as $idx => $p) {
        $lanId = $userIdMap[$p['landlord']];
        $orgId = $p['org'] ? ($orgMap[$p['org']] ?? null) : null;
        $reconfirm = ($p['confirmed_at'] === $staleDate) ? 1 : 0;
        $propStmt->execute([
            $lanId, $orgId, $lanId, $p['title'], $p['description'], $p['category'], $p['type'],
            $p['price'], $p['deposit'], $p['charges'], $p['suburb'], $p['address'], $p['lat'], $p['lng'],
            $p['beds'], $p['baths'], $p['sqm'], $p['parking'], $p['water'], $p['power'], $p['security'],
            $p['tour'], $p['doc'], $p['avail'], $p['hours'], $p['pub'], $p['occ'], $p['ver'], $p['flag'],
            $p['confirmed_at'], $reconfirm, $p['views'],
        ]);
        $pid = (int)$pdo->lastInsertId();
        $propIds[$idx + 1] = $pid;

        foreach ($p['images'] as $i => $url) {
            $imgStmt->execute([$pid, $url, $i === 0 ? 1 : 0, $i]);
        }
        foreach ($p['amenities'] as $aName) {
            if (isset($amenMap[$aName])) {
                $paStmt->execute([$pid, $amenMap[$aName]]);
            }
        }
        foreach ($p['dims'] as $dim => $st) {
            $revBy = $st === 'Verified' ? $userIdMap['u_adm_1'] : null;
            $revAt = $st === 'Verified' ? $now : null;
            $dimStmt->execute([$pid, $dim, $st, $revBy, $revAt]);
        }
        // Seed real property_views rows matching views_count over the last 7 days
        for ($v = 0; $v < $p['views']; $v++) {
            $daysAgo = $v % 7;
            $ts = date('Y-m-d H:i:s', strtotime("-{$daysAgo} days -{$v} hours"));
            $pvStmt->execute([$pid, $userIdMap['u_ten_1'], $ts]);
        }
    }

    // 7. Favourites
    $favStmt = $pdo->prepare("{$ignore} INTO favourites (user_id, property_id) VALUES (?, ?)");
    $favStmt->execute([$userIdMap['u_ten_1'], $propIds[2]]);
    $favStmt->execute([$userIdMap['u_ten_1'], $propIds[1]]);

    // 8. Enquiries & Messages
    $enqStmt = $pdo->prepare(
        "INSERT INTO enquiries (reference_code, property_id, tenant_id, landlord_id, assigned_staff_id, status, first_response_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $msgStmt = $pdo->prepare("INSERT INTO messages (enquiry_id, sender_id, body, is_read, created_at) VALUES (?, ?, ?, ?, ?)");

    $enqStmt->execute(['ENQ-2026-0001', $propIds[2], $userIdMap['u_ten_1'], $userIdMap['u_lan_2'], $userIdMap['u_lan_2'], 'Viewing requested', $now]);
    $enq1 = (int)$pdo->lastInsertId();
    $msgStmt->execute([$enq1, $userIdMap['u_lan_2'], 'Hello Vimbai! You are connected directly with Mashonaland Holdings Leasing for Avondale Courtyard Flat. Viewings are $0.', 1, date('Y-m-d H:i:s', strtotime('-2 days'))]);
    $msgStmt->execute([$enq1, $userIdMap['u_ten_1'], 'Thanks! Is the borehole running 24/7 and can I inspect on Dec 14?', 1, date('Y-m-d H:i:s', strtotime('-2 days +5 minutes'))]);
    $msgStmt->execute([$enq1, $userIdMap['u_lan_2'], 'Yes, 24/7 borehole supply plus council backup. Your viewing request for Dec 14 is confirmed.', 1, date('Y-m-d H:i:s', strtotime('-2 days +9 minutes'))]);

    $enqStmt->execute(['ENQ-2026-0002', $propIds[1], $userIdMap['u_ten_1'], $userIdMap['u_lan_1'], $userIdMap['u_lan_1'], 'Responded', $now]);
    $enq2 = (int)$pdo->lastInsertId();
    $msgStmt->execute([$enq2, $userIdMap['u_lan_1'], 'Hi Vimbai, Borrowdale Garden Home is available from Jan 1. Feel free to request a free viewing anytime.', 0, date('Y-m-d H:i:s', strtotime('-1 day'))]);

    // 9. Viewing Appointments
    $vaStmt = $pdo->prepare(
        "INSERT INTO viewing_appointments (public_id, property_id, enquiry_id, tenant_id, landlord_id, preferred_date, preferred_time, status, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $vaStmt->execute(['v1', $propIds[2], $enq1, $userIdMap['u_ten_1'], $userIdMap['u_lan_2'], '2026-12-18', '10:30', 'Confirmed', 'Meet Mashonaland Holdings caretaker at King George Court gate ($0 viewing fee).']);
    $vaStmt->execute(['v2', $propIds[1], $enq2, $userIdMap['u_ten_1'], $userIdMap['u_lan_1'], '2026-12-20', '14:30', 'Requested', 'Interested in inspecting the 5kVA solar setup and borehole pressure.']);

    // 10. Rental Applications
    $appStmt = $pdo->prepare(
        "INSERT INTO rental_applications (public_id, property_id, tenant_id, landlord_id, move_in_date, income_bracket, household_size, notes, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $appStmt->execute(['app1', $propIds[2], $userIdMap['u_ten_1'], $userIdMap['u_lan_2'], '2027-01-01', '$1,200 – $2,000 / month', '2 adults', 'Ready for 12-month corporate lease after viewing.', 'Under Review']);

    // 11. Reports
    $repStmt = $pdo->prepare(
        "INSERT INTO property_reports (public_id, property_id, reporter_id, category, details, status)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $repStmt->execute(['rep1', $propIds[9], $userIdMap['u_ten_2'], 'Suspicious Pricing / Missing Docs', 'Listing advertises a 3-bed house in Eastlea for $120/mo and asks for upfront cash.', 'Investigating']);

    // 12. Notifications
    $notStmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, is_read) VALUES (?, ?, ?, 0)");
    $notStmt->execute([$userIdMap['u_ten_1'], 'viewing', 'Mashonaland Holdings confirmed your viewing for Avondale Courtyard Flat.']);
    $notStmt->execute([$userIdMap['u_lan_1'], 'viewing', 'New free viewing request from Vimbai Takawira for Borrowdale Garden Home.']);
    $notStmt->execute([$userIdMap['u_lan_1'], 'availability', 'Belgravia Studio Cottage requires periodic availability reconfirmation.']);
    $notStmt->execute([$userIdMap['u_adm_1'], 'moderation', 'AI Monitoring flagged Eastlea Bargain 3-Bed House for anomalous pricing.']);

    // 13. Audit Logs
    $audStmt = $pdo->prepare("INSERT INTO audit_logs (actor_id, actor_label, action, target, ip_address) VALUES (?, ?, ?, ?, '127.0.0.1')");
    $audStmt->execute([$userIdMap['u_adm_1'], 'Rutendo Gondo (Admin)', 'VERIFICATION_APPROVED', 'Avondale Courtyard Flat (#2)']);
    $audStmt->execute([null, 'Rule-Based Moderation Engine', 'LISTING_FLAGGED', 'Eastlea Bargain 3-Bed House (#9)']);
    $audStmt->execute([$userIdMap['u_adm_1'], 'Rutendo Gondo (Admin)', 'LISTING_PAUSED', 'Eastlea Bargain 3-Bed House (#9)']);

    // 14. Seed Pilot Feedback (demo tenant & landlord satisfaction records)
    $fbStmt = $pdo->prepare(
        'INSERT INTO pilot_feedback (user_id, user_role, property_id, rating, listing_accurate, avoided_unnecessary_trips, comments)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $fbStmt->execute([$userIdMap['u_ten_1'], 'tenant', $propIds[2], 5, 1, 3, 'Utility checklist and borehole details saved me 3 wasted trips across Harare.']);
    $fbStmt->execute([$userIdMap['u_lan_2'], 'landlord', $propIds[2], 5, 1, 0, 'Direct enquiries arrived with clear tenant readiness details and fewer unqualified calls.']);
}
