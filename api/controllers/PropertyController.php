<?php
declare(strict_types=1);

final class PropertyController
{
    private static function sanitizeMediaUrl(string $url): string
    {
        $u = trim($url);
        if ($u === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $u)) {
            return Response::cleanStr($u, 512);
        }
        if (preg_match('#^storage/uploads/properties/[a-zA-Z0-9._-]+$#', $u)) {
            return $u;
        }
        return '';
    }

    public static function hydrateProperty(PDO $pdo, array $row, bool $includeConfidence = true, bool $includePrivate = false): array
    {
        $pid = (int)$row['id'];

        $imgs = $pdo->prepare('SELECT image_url FROM property_images WHERE property_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC');
        $imgs->execute([$pid]);
        $imageUrls = array_column($imgs->fetchAll(), 'image_url');
        if (!$imageUrls) {
            $imageUrls = ['https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop'];
        }

        $vids = $pdo->prepare('SELECT id, video_url, title FROM property_videos WHERE property_id = ? ORDER BY id ASC');
        $vids->execute([$pid]);
        $videos = $vids->fetchAll();

        $amens = $pdo->prepare(
            'SELECT a.name FROM property_amenities pa JOIN amenities a ON a.id = pa.amenity_id WHERE pa.property_id = ? ORDER BY a.name ASC'
        );
        $amens->execute([$pid]);
        $amenities = array_column($amens->fetchAll(), 'name');

        $out = [
            'id' => $pid,
            'landlordId' => (int)$row['landlord_id'],
            'landlordPublicId' => $row['landlord_public_id'] ?? null,
            'landlordName' => $row['landlord_name'] ?? 'Landlord',
            'landlordAvatar' => $row['landlord_avatar'] ?: 'https://i.pravatar.cc/60?img=11',
            'landlordBusinessName' => $row['business_name'] ?? '',
            'landlordVerificationStatus' => $row['landlord_verification_status'] ?? 'Pending',
            'organisationId' => $row['organisation_id'] ? (int)$row['organisation_id'] : null,
            'organisationName' => $row['organisation_name'] ?? null,
            'organisationSlug' => $row['organisation_slug'] ?? null,
            'assignedStaffId' => $row['assigned_staff_id'] ? (int)$row['assigned_staff_id'] : null,
            'title' => $row['title'],
            'description' => $row['description'],
            'category' => $row['category'],
            'type' => $row['property_type'],
            'listingPurpose' => $row['listing_purpose'] ?? 'Rent',
            'price' => (float)$row['price'],
            'currency' => $row['currency'],
            'deposit' => (float)$row['deposit'],
            'additionalCharges' => $row['additional_charges'] ?? '',
            'province' => $row['province'],
            'city' => $row['city'],
            'suburb' => $row['suburb'],
            'address' => $row['address'],
            'coords' => [
                $row['latitude'] !== null ? (float)$row['latitude'] : -17.805,
                $row['longitude'] !== null ? (float)$row['longitude'] : 31.062,
            ],
            'beds' => (int)$row['bedrooms'],
            'baths' => (int)$row['bathrooms'],
            'areaSqm' => (float)$row['floor_area_sqm'],
            'landAreaSqm' => $row['land_area_sqm'] !== null ? (float)$row['land_area_sqm'] : null,
            'parking' => (int)$row['parking_bays'],
            'amenities' => $amenities,
            'water' => $row['water_supply'] ?? '',
            'power' => $row['power_backup'] ?? '',
            'security' => $row['security_features'] ?? '',
            'virtualTourUrl' => $row['virtual_tour_url'] ?? '',
            'availableDate' => $row['available_date'] ?? '',
            'viewingAvailability' => $row['viewing_availability'] ?? '',
            'publicationStatus' => $row['publication_status'],
            'occupancyStatus' => $row['occupancy_status'],
            'verificationStatus' => $row['verification_status'],
            'lastAvailabilityConfirmedAt' => $row['last_availability_confirmed_at'],
            'availabilityReconfirmationRequired' => (bool)$row['availability_reconfirmation_required'],
            'viewsCount' => (int)$row['views_count'],
            'images' => $imageUrls,
            'videos' => $videos,
            'isDemo' => (bool)($row['is_demo'] ?? false),
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];

        if ($includePrivate) {
            $out['verificationDoc'] = $row['verification_doc'] ?? '';
            $out['rejectionReason'] = $row['rejection_reason'] ?? null;
            $out['aiFlag'] = $row['ai_flag'];
        }

        if ($includeConfidence) {
            $out['confidence'] = Confidence::evaluateProperty($pdo, $row);
        }

        return $out;
    }

    private static function baseSelectSql(): string
    {
        return "SELECT p.*,
                       u.public_id AS landlord_public_id,
                       u.name AS landlord_name,
                       u.avatar_url AS landlord_avatar,
                       u.status AS landlord_status,
                       lp.business_name,
                       lp.verification_status AS landlord_verification_status,
                       o.name AS organisation_name,
                       o.slug AS organisation_slug
                FROM properties p
                JOIN users u ON u.id = p.landlord_id
                LEFT JOIN landlord_profiles lp ON lp.user_id = u.id
                LEFT JOIN organisations o ON o.id = p.organisation_id";
    }

    public static function list(PDO $pdo): never
    {
        $user = Auth::currentUser($pdo);
        $scope = Response::cleanStr($_GET['scope'] ?? 'public', 20);

        $where = [];
        $params = [];

        if ($scope === 'mine') {
            $u = Auth::requireRole($pdo, ['landlord', 'admin']);
            if ($u['role'] === 'landlord') {
                $orgIds = Auth::userOrgIds($u);
                if ($orgIds) {
                    $in = implode(',', array_fill(0, count($orgIds), '?'));
                    $where[] = "(p.landlord_id = ? OR p.assigned_staff_id = ? OR p.organisation_id IN ({$in}))";
                    $params[] = (int)$u['id'];
                    $params[] = (int)$u['id'];
                    foreach ($orgIds as $oid) {
                        $params[] = $oid;
                    }
                } else {
                    $where[] = '(p.landlord_id = ? OR p.assigned_staff_id = ?)';
                    $params[] = (int)$u['id'];
                    $params[] = (int)$u['id'];
                }
            }
        } elseif ($scope === 'admin') {
            Auth::requireRole($pdo, ['admin']);
        } else {
            // Public / Tenant available discovery: ONLY approved (Verified) & available listings
            $where[] = "p.publication_status = 'Published'";
            $where[] = "p.occupancy_status NOT IN ('Rented', 'Sold', 'Unavailable')";
            $where[] = "p.verification_status = 'Verified'";
            $where[] = "u.status = 'Active'";
        }

        // Optional filters
        $tab = Response::cleanStr($_GET['tab'] ?? '', 30);
        if ($tab === 'verified') {
            $where[] = "p.verification_status = 'Verified'";
        } elseif ($tab === 'mh') {
            $where[] = "o.slug = 'mashonaland-holdings'";
        } elseif ($tab === 'commercial') {
            $where[] = "(p.category = 'Commercial' OR p.property_type = 'Commercial')";
        }

        $loc = strtolower(Response::cleanStr($_GET['location'] ?? '', 100));
        if ($loc !== '' && !str_contains($loc, 'harare') && !str_contains($loc, 'zimbabwe')) {
            $where[] = '(LOWER(p.suburb) LIKE ? OR LOWER(p.city) LIKE ? OR LOWER(p.title) LIKE ? OR LOWER(p.address) LIKE ?)';
            $like = '%' . $loc . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $type = Response::cleanStr($_GET['type'] ?? '', 40);
        if ($type !== '' && strtolower($type) !== 'all') {
            $where[] = '(p.property_type = ? OR p.category = ?)';
            $params[] = $type;
            $params[] = $type;
        }

        $category = Response::cleanStr($_GET['category'] ?? '', 40);
        if ($category !== '' && strtolower($category) !== 'all') {
            $where[] = 'p.category = ?';
            $params[] = $category;
        }

        if (isset($_GET['minPrice']) && $_GET['minPrice'] !== '') {
            $where[] = 'p.price >= ?';
            $params[] = (float)$_GET['minPrice'];
        }
        if (isset($_GET['maxPrice']) && $_GET['maxPrice'] !== '') {
            $where[] = 'p.price <= ?';
            $params[] = (float)$_GET['maxPrice'];
        }
        if (isset($_GET['minBeds']) && $_GET['minBeds'] !== '' && $_GET['minBeds'] !== 'all') {
            $where[] = 'p.bedrooms >= ?';
            $params[] = (int)$_GET['minBeds'];
        }
        if (isset($_GET['minBaths']) && $_GET['minBaths'] !== '') {
            $where[] = 'p.bathrooms >= ?';
            $params[] = (int)$_GET['minBaths'];
        }
        if (isset($_GET['minSqm']) && $_GET['minSqm'] !== '') {
            $where[] = 'p.floor_area_sqm >= ?';
            $params[] = (float)$_GET['minSqm'];
        }
        if (isset($_GET['verificationStatus']) && $_GET['verificationStatus'] !== '' && $_GET['verificationStatus'] !== 'all') {
            $where[] = 'p.verification_status = ?';
            $params[] = Response::cleanStr($_GET['verificationStatus'], 30);
        }

        $sql = self::baseSelectSql();
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY p.id DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $includePrivate = in_array($scope, ['mine', 'admin'], true);
        $properties = [];
        foreach ($rows as $r) {
            $hydrated = self::hydrateProperty($pdo, $r, true, $includePrivate);
            // Exclude expired unconfirmed listings from public search beyond grace period
            if ($scope === 'public' && !empty($hydrated['confidence']['excludedForExpiry'])) {
                continue;
            }
            $properties[] = $hydrated;
        }

        // Log search history for logged-in tenants when filters are applied
        if ($user && $user['role'] === 'tenant' && $scope === 'public' && ($loc !== '' || $type !== '' || isset($_GET['maxPrice']))) {
            $sh = $pdo->prepare('INSERT INTO search_history (user_id, query_text, filters_json, results_count) VALUES (?, ?, ?, ?)');
            $sh->execute([
                (int)$user['id'],
                $loc ?: ($type ?: 'browse'),
                json_encode($_GET, JSON_UNESCAPED_UNICODE),
                count($properties),
            ]);
        }

        Response::ok(['properties' => $properties]);
    }

    public static function show(PDO $pdo, int $id): never
    {
        $stmt = $pdo->prepare(self::baseSelectSql() . ' WHERE p.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Property not found.', 404);
        }

        $user = Auth::currentUser($pdo);
        $isPublicVisible = $row['publication_status'] === 'Published'
            && !in_array($row['occupancy_status'], ['Rented', 'Sold', 'Unavailable'], true)
            && $row['verification_status'] === 'Verified'
            && $row['landlord_status'] === 'Active';

        $canManage = $user ? Auth::canManageProperty($user, $row) : false;
        if (!$isPublicVisible && !$canManage) {
            Response::error('This property listing is not publicly available.', 404);
        }

        // Record real property view
        $recordView = ($_GET['recordView'] ?? '1') !== '0';
        if ($recordView) {
            $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
            $pdo->prepare('INSERT INTO property_views (property_id, viewer_user_id, ip_hash) VALUES (?, ?, ?)')
                ->execute([$id, $user ? (int)$user['id'] : null, $ipHash]);
            $pdo->prepare('UPDATE properties SET views_count = views_count + 1 WHERE id = ?')->execute([$id]);
            $row['views_count'] = (int)$row['views_count'] + 1;
        }

        // Similar properties in same category/suburb
        $simStmt = $pdo->prepare(
            self::baseSelectSql() . " WHERE p.id != ? AND p.category = ? AND p.publication_status = 'Published'
                                      AND p.occupancy_status NOT IN ('Rented','Sold','Unavailable')
                                      AND p.verification_status = 'Verified'
                                      AND u.status = 'Active'
                                      ORDER BY (CASE WHEN p.suburb = ? THEN 0 ELSE 1 END), p.views_count DESC LIMIT 3"
        );
        $simStmt->execute([$id, $row['category'], $row['suburb']]);
        $similar = array_map(fn($r) => self::hydrateProperty($pdo, $r, false, false), $simStmt->fetchAll());

        Response::ok([
            'property' => self::hydrateProperty($pdo, $row, true, $canManage),
            'similar' => $similar,
        ]);
    }

    public static function create(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $data = Response::body();

        $title = Response::cleanStr($data['title'] ?? '', 180);
        $price = (float)($data['price'] ?? 0);
        if ($title === '' || $price <= 0) {
            Response::error('Property title and a valid monthly price are required.', 422);
        }

        $catVal = (string)($data['category'] ?? 'Residential');
        $category = in_array($catVal, ['Residential', 'Commercial'], true) ? $catVal : 'Residential';
        $type = Response::cleanStr($data['type'] ?? 'Apartment', 60);
        $currVal = (string)($data['currency'] ?? 'USD');
        $currency = in_array($currVal, ['USD', 'ZiG', 'ZAR'], true) ? $currVal : 'USD';
        $suburb = Response::cleanStr($data['suburb'] ?? 'Harare', 100);
        $city = Response::cleanStr($data['city'] ?? 'Harare', 80);
        $province = Response::cleanStr($data['province'] ?? 'Harare', 80);
        $address = Response::cleanStr($data['address'] ?? '', 255);
        $desc = Response::cleanStr($data['description'] ?? '', 4000);
        $doc = Response::cleanStr($data['verificationDoc'] ?? '', 255);
        $pubVal = (string)($data['publicationStatus'] ?? 'Published');
        $pubStatus = in_array($pubVal, ['Draft', 'Published', 'Paused'], true) ? $pubVal : 'Published';
        $purposeVal = (string)($data['listingPurpose'] ?? 'Rent');
        $listingPurpose = in_array($purposeVal, ['Rent', 'Sale'], true) ? $purposeVal : 'Rent';
        $occStatus = Response::cleanStr($data['occupancyStatus'] ?? 'Vacant', 40);

        $coords = is_array($data['coords'] ?? null) ? $data['coords'] : [-17.805, 31.062];
        $lat = isset($coords[0]) ? (float)$coords[0] : -17.805;
        $lng = isset($coords[1]) ? (float)$coords[1] : 31.062;

        // Rule-based screening flag (never self-verifies!)
        $settings = Confidence::getSettings($pdo);
        $aiFlag = null;
        if ($settings['aiModerationEnabled']) {
            if ($doc === '') {
                $aiFlag = 'Moderation Notice: Missing ownership/mandate document';
            } elseif ($currency === 'USD' && $price < 150) {
                $aiFlag = "High-Risk Alert: Rent (\${$price}) unusually low for {$suburb}";
            }
        }

        $orgIds = Auth::userOrgIds($user);
        $orgId = !empty($data['organisationId']) && in_array((int)$data['organisationId'], $orgIds, true)
            ? (int)$data['organisationId']
            : ($orgIds[0] ?? null);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO properties (
                    landlord_id, organisation_id, assigned_staff_id, title, description, category, property_type, listing_purpose,
                    price, currency, deposit, additional_charges, province, city, suburb, address, latitude, longitude,
                    bedrooms, bathrooms, floor_area_sqm, parking_bays, water_supply, power_backup, security_features,
                    virtual_tour_url, verification_doc, available_date, viewing_availability, publication_status,
                    occupancy_status, verification_status, ai_flag, last_availability_confirmed_at, availability_reconfirmation_required, is_demo
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, CURRENT_TIMESTAMP, 0, 0)"
            );
            $stmt->execute([
                (int)$user['id'],
                $orgId,
                (int)$user['id'],
                $title,
                $desc,
                $category,
                $type,
                $listingPurpose,
                $price,
                $currency,
                (float)($data['deposit'] ?? $price),
                Response::cleanStr($data['additionalCharges'] ?? '', 255),
                $province,
                $city,
                $suburb,
                $address,
                $lat,
                $lng,
                max(0, (int)($data['beds'] ?? 0)),
                max(0, (int)($data['baths'] ?? 1)),
                max(0, (float)($data['areaSqm'] ?? 0)),
                max(0, (int)($data['parking'] ?? 0)),
                Response::cleanStr($data['water'] ?? '', 255),
                Response::cleanStr($data['power'] ?? '', 255),
                Response::cleanStr($data['security'] ?? '', 255),
                self::sanitizeMediaUrl((string)($data['virtualTourUrl'] ?? '')),
                $doc,
                Response::cleanStr($data['availableDate'] ?? '', 20) ?: null,
                Response::cleanStr($data['viewingAvailability'] ?? '', 160),
                $pubStatus,
                $occStatus,
                $aiFlag,
            ]);
            $pid = (int)$pdo->lastInsertId();

            // Images (URL-scheme sanitized to prevent javascript:/data: XSS)
            $rawImages = is_array($data['images'] ?? null) ? $data['images'] : [];
            $images = array_values(array_filter(array_map(fn($u) => self::sanitizeMediaUrl((string)$u), $rawImages)));
            if (!$images) {
                $images = ['https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop'];
            }
            $imgStmt = $pdo->prepare('INSERT INTO property_images (property_id, image_url, is_primary, sort_order) VALUES (?, ?, ?, ?)');
            foreach ($images as $i => $url) {
                $imgStmt->execute([$pid, $url, $i === 0 ? 1 : 0, $i]);
            }

            // Amenities
            if (is_array($data['amenities'] ?? null)) {
                self::syncAmenities($pdo, $pid, $data['amenities']);
            }

            // Confidence dimensions (never self-verified)
            Confidence::ensureDimensions($pdo, $pid, $doc !== '', $desc !== '' && $address !== '');

            // Record initial availability confirmation
            $pdo->prepare('INSERT INTO availability_confirmations (property_id, confirmed_by, status_confirmed, notes) VALUES (?, ?, ?, ?)')
                ->execute([$pid, (int)$user['id'], 'Available', 'Initial listing submission']);

            Audit::log($pdo, (int)$user['id'], $user['name'], 'PROPERTY_SUBMITTED', "{$title} (#{$pid})");
            Audit::notifyAdmins($pdo, "New listing submitted by {$user['name']}: {$title}", 'moderation');

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to create property listing.', 500);
        }

        $row = $pdo->prepare(self::baseSelectSql() . ' WHERE p.id = ?');
        $row->execute([$pid]);
        Response::ok(['property' => self::hydrateProperty($pdo, $row->fetch(), true, true)], 201);
    }

    public static function update(PDO $pdo, int $id): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            Response::error('Property not found.', 404);
        }
        if (!Auth::canManageProperty($user, $existing)) {
            Audit::log($pdo, (int)$user['id'], $user['name'], 'UNAUTHORISED_PROPERTY_EDIT', "Property #{$id}");
            Response::error('Forbidden: you do not have permission to edit this property.', 403);
        }

        $data = Response::body();
        $title = isset($data['title']) ? Response::cleanStr($data['title'], 180) : $existing['title'];
        $price = isset($data['price']) ? (float)$data['price'] : (float)$existing['price'];
        $deposit = isset($data['deposit']) ? (float)$data['deposit'] : (float)$existing['deposit'];
        if ($title === '' || $price <= 0 || $deposit < 0) {
            Response::error('Valid title, positive price, and non-negative deposit are required.', 422);
        }
        $desc = isset($data['description']) ? Response::cleanStr($data['description'], 4000) : $existing['description'];
        $pubStatus = $existing['publication_status'];
        $occStatus = $existing['occupancy_status'];

        $allowedPub = ['Draft', 'Published', 'Paused', 'Rented', 'Sold', 'Unavailable'];
        $allowedOcc = ['Vacant', 'Occupied (Notice Given)', 'Viewing scheduled', 'Application in progress', 'Rented', 'Sold', 'Unavailable'];
        if (isset($data['publicationStatus']) && in_array($data['publicationStatus'], $allowedPub, true)) {
            $pubStatus = $data['publicationStatus'];
        }
        if (isset($data['occupancyStatus']) && in_array($data['occupancyStatus'], $allowedOcc, true)) {
            $occStatus = $data['occupancyStatus'];
            if ($occStatus === 'Rented') {
                $pubStatus = 'Rented';
            } elseif ($occStatus === 'Sold') {
                $pubStatus = 'Sold';
            } elseif ($occStatus === 'Vacant' && in_array($pubStatus, ['Rented', 'Sold'], true)) {
                $pubStatus = 'Published';
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE properties
                 SET title = ?, price = ?, deposit = ?, description = ?,
                     publication_status = ?, occupancy_status = ?,
                     water_supply = ?, power_backup = ?, security_features = ?,
                     verification_doc = ?, virtual_tour_url = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([
                $title,
                $price,
                $deposit,
                $desc,
                $pubStatus,
                $occStatus,
                isset($data['water']) ? Response::cleanStr($data['water'], 255) : $existing['water_supply'],
                isset($data['power']) ? Response::cleanStr($data['power'], 255) : $existing['power_backup'],
                isset($data['security']) ? Response::cleanStr($data['security'], 255) : $existing['security_features'],
                isset($data['verificationDoc']) ? Response::cleanStr($data['verificationDoc'], 255) : $existing['verification_doc'],
                isset($data['virtualTourUrl']) ? self::sanitizeMediaUrl((string)$data['virtualTourUrl']) : $existing['virtual_tour_url'],
                $id,
            ]);

            if (is_array($data['images'] ?? null) && count($data['images']) > 0) {
                $cleanImgs = array_values(array_filter(array_map(fn($u) => self::sanitizeMediaUrl((string)$u), $data['images'])));
                if ($cleanImgs) {
                    $pdo->prepare('DELETE FROM property_images WHERE property_id = ?')->execute([$id]);
                    $imgStmt = $pdo->prepare('INSERT INTO property_images (property_id, image_url, is_primary, sort_order) VALUES (?, ?, ?, ?)');
                    foreach ($cleanImgs as $i => $url) {
                        $imgStmt->execute([$id, $url, $i === 0 ? 1 : 0, $i]);
                    }
                }
            }

            if (is_array($data['amenities'] ?? null)) {
                self::syncAmenities($pdo, $id, $data['amenities']);
            }

            Audit::log($pdo, (int)$user['id'], $user['name'], 'PROPERTY_UPDATED', "{$title} (#{$id}) [{$pubStatus}/{$occStatus}]");
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to update property.', 500);
        }

        $row = $pdo->prepare(self::baseSelectSql() . ' WHERE p.id = ?');
        $row->execute([$id]);
        Response::ok(['property' => self::hydrateProperty($pdo, $row->fetch(), true, true)]);
    }

    public static function delete(PDO $pdo, int $id): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            Response::error('Property not found.', 404);
        }
        if (!Auth::canManageProperty($user, $existing)) {
            Audit::log($pdo, (int)$user['id'], $user['name'], 'UNAUTHORISED_PROPERTY_DELETE', "Property #{$id}");
            Response::error('Forbidden: you do not have permission to delete this property.', 403);
        }

        $pdo->prepare('DELETE FROM properties WHERE id = ?')->execute([$id]);
        Audit::log($pdo, (int)$user['id'], $user['name'], 'PROPERTY_DELETED', "{$existing['title']} (#{$id})");
        Response::ok(['deleted' => true, 'id' => $id]);
    }

    public static function confirmAvailability(PDO $pdo, int $id): never
    {
        $user = Auth::requireRole($pdo, ['landlord', 'admin']);
        $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            Response::error('Property not found.', 404);
        }
        if (!Auth::canManageProperty($user, $existing)) {
            Response::error('Forbidden.', 403);
        }

        $data = Response::body();
        $notes = Response::cleanStr($data['notes'] ?? 'Availability reconfirmed by advertiser', 255);

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE properties SET last_availability_confirmed_at = CURRENT_TIMESTAMP, availability_reconfirmation_required = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute([$id]);
            $pdo->prepare(
                'INSERT INTO availability_confirmations (property_id, confirmed_by, status_confirmed, notes) VALUES (?, ?, ?, ?)'
            )->execute([$id, (int)$user['id'], $existing['occupancy_status'], $notes]);

            $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
            $pdo->prepare("{$ignore} INTO property_verifications (property_id, dimension, status) VALUES (?, 'availability_confirmed', 'Verified')")->execute([$id]);
            $pdo->prepare(
                "UPDATE property_verifications SET status = 'Verified', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                 WHERE property_id = ? AND dimension = 'availability_confirmed'"
            )->execute([(int)$user['id'], $id]);

            Audit::log($pdo, (int)$user['id'], $user['name'], 'AVAILABILITY_CONFIRMED', "{$existing['title']} (#{$id})");
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to confirm availability.', 500);
        }

        $row = $pdo->prepare(self::baseSelectSql() . ' WHERE p.id = ?');
        $row->execute([$id]);
        Response::ok(['property' => self::hydrateProperty($pdo, $row->fetch(), true, true)]);
    }

    public static function toggleFavourite(PDO $pdo, int $propertyId): never
    {
        $user = Auth::requireRole($pdo, ['tenant']);
        $pCheck = $pdo->prepare("SELECT id FROM properties WHERE id = ? AND publication_status = 'Published' AND verification_status = 'Verified' AND occupancy_status NOT IN ('Rented','Sold','Unavailable')");
        $pCheck->execute([$propertyId]);
        if (!$pCheck->fetch()) {
            Response::error('Property is not available to save.', 404);
        }
        $check = $pdo->prepare('SELECT 1 FROM favourites WHERE user_id = ? AND property_id = ?');
        $check->execute([(int)$user['id'], $propertyId]);
        if ($check->fetch()) {
            $pdo->prepare('DELETE FROM favourites WHERE user_id = ? AND property_id = ?')
                ->execute([(int)$user['id'], $propertyId]);
            Response::ok(['saved' => false]);
        }
        $pdo->prepare('INSERT INTO favourites (user_id, property_id) VALUES (?, ?)')
            ->execute([(int)$user['id'], $propertyId]);
        Response::ok(['saved' => true]);
    }

    public static function listFavourites(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['tenant']);
        $stmt = $pdo->prepare(
            self::baseSelectSql() . ' JOIN favourites f ON f.property_id = p.id WHERE f.user_id = ? ORDER BY f.created_at DESC'
        );
        $stmt->execute([(int)$user['id']]);
        $list = array_map(fn($r) => self::hydrateProperty($pdo, $r, true), $stmt->fetchAll());
        Response::ok([
            'favouriteIds' => array_map(fn($p) => $p['id'], $list),
            'properties' => $list,
        ]);
    }

    public static function match(PDO $pdo): never
    {
        Auth::rateLimit($pdo, 'ai_match', 30, 300);
        $data = Response::body();
        $query = Response::cleanStr($data['query'] ?? '', 400);

        $stmt = $pdo->query(
            self::baseSelectSql() . " WHERE p.publication_status = 'Published'
                                      AND p.occupancy_status NOT IN ('Rented','Sold','Unavailable')
                                      AND p.verification_status = 'Verified'
                                      AND u.status = 'Active'
                                      ORDER BY p.id DESC"
        );
        $props = [];
        foreach ($stmt->fetchAll() as $r) {
            $h = self::hydrateProperty($pdo, $r, true);
            if (empty($h['confidence']['excludedForExpiry'])) {
                $props[] = $h;
            }
        }

        $result = Matching::matchProperties($props, $query);

        $user = Auth::currentUser($pdo);
        if ($user && $user['role'] === 'tenant' && $query !== '') {
            $pdo->prepare('INSERT INTO search_history (user_id, query_text, filters_json, results_count) VALUES (?, ?, ?, ?)')
                ->execute([(int)$user['id'], $query, json_encode($result['criteria']), count($result['matches'])]);
        }

        Response::ok($result);
    }

    public static function listingAssistant(PDO $pdo): never
    {
        Auth::requireRole($pdo, ['landlord', 'admin']);
        Auth::rateLimit($pdo, 'listing_assist', 20, 300);
        $data = Response::body();
        Response::ok(Matching::generateListingDescription($data));
    }

    public static function searchHistory(PDO $pdo): never
    {
        $user = Auth::requireRole($pdo, ['tenant']);
        $stmt = $pdo->prepare('SELECT id, query_text, filters_json, results_count, created_at FROM search_history WHERE user_id = ? ORDER BY id DESC LIMIT 20');
        $stmt->execute([(int)$user['id']]);
        Response::ok(['history' => $stmt->fetchAll()]);
    }

    private static function syncAmenities(PDO $pdo, int $propertyId, array $names): void
    {
        $pdo->prepare('DELETE FROM property_amenities WHERE property_id = ?')->execute([$propertyId]);
        $ignore = Database::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $insAmen = $pdo->prepare("{$ignore} INTO amenities (name, category) VALUES (?, 'Both')");
        $findAmen = $pdo->prepare('SELECT id FROM amenities WHERE name = ?');
        $link = $pdo->prepare("{$ignore} INTO property_amenities (property_id, amenity_id) VALUES (?, ?)");

        foreach ($names as $raw) {
            $name = Response::cleanStr($raw, 80);
            if ($name === '') {
                continue;
            }
            $insAmen->execute([$name]);
            $findAmen->execute([$name]);
            $aid = (int)$findAmen->fetchColumn();
            if ($aid > 0) {
                $link->execute([$propertyId, $aid]);
            }
        }
    }
}
