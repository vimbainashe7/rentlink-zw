<?php
declare(strict_types=1);

final class AuthController
{
    public static function csrf(): never
    {
        Response::ok(['csrfToken' => Auth::csrfToken()]);
    }

    public static function me(PDO $pdo): never
    {
        $user = Auth::currentUser($pdo);
        Response::ok([
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
        ]);
    }

    public static function login(PDO $pdo): never
    {
        Auth::rateLimit($pdo, 'login', 15, 300);
        $data = Response::body();
        $email = strtolower(Response::cleanStr($data['email'] ?? '', 160));
        $password = (string)($data['password'] ?? '');

        if ($email === '' || $password === '') {
            Response::error('Email and password are required.', 422);
        }

        $stmt = $pdo->prepare('SELECT id, email, password_hash, status FROM users WHERE LOWER(email) = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, (string)$row['password_hash'])) {
            Audit::log($pdo, null, 'Auth Guard', 'LOGIN_FAILED', $email);
            Response::error('Invalid email or password.', 401);
        }

        if ($row['status'] === 'Suspended') {
            Audit::log($pdo, (int)$row['id'], 'Auth Guard', 'SUSPENDED_LOGIN_BLOCKED', $email);
            Response::error('This account is suspended. Contact RentLink Support.', 403);
        }

        $upd = $pdo->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?');
        $upd->execute([(int)$row['id']]);

        Auth::loginUser((int)$row['id']);
        $user = Auth::fetchUserById($pdo, (int)$row['id']);
        Audit::log($pdo, (int)$user['id'], "{$user['name']} ({$user['role']})", 'USER_LOGIN', $user['email']);

        Response::ok([
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
        ]);
    }

    public static function register(PDO $pdo): never
    {
        Auth::rateLimit($pdo, 'register', 10, 600);
        $data = Response::body();

        $roleSlug = strtolower(Response::cleanStr($data['role'] ?? 'tenant', 20));
        // Admins can NEVER self-register
        if (!in_array($roleSlug, ['tenant', 'landlord'], true)) {
            Response::error('Self-registration is only permitted for tenant or landlord accounts.', 403);
        }

        $name = Response::cleanStr($data['name'] ?? '', 140);
        $email = strtolower(Response::cleanStr($data['email'] ?? '', 160));
        $phone = Response::cleanStr($data['phone'] ?? '', 40);
        $password = (string)($data['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Valid full name and email address are required.', 422);
        }
        if (strlen($phone) < 7) {
            Response::error('A valid phone number is required.', 422);
        }
        if (strlen($password) < 6 || strlen($password) > 72) {
            Response::error('Password must be between 6 and 72 characters.', 422);
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ?');
        $dup->execute([$email]);
        if ($dup->fetch()) {
            Response::error('An account with this email already exists.', 409);
        }

        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE slug = ?');
        $roleStmt->execute([$roleSlug]);
        $roleId = (int)$roleStmt->fetchColumn();

        $pdo->beginTransaction();
        try {
            $pubId = ($roleSlug === 'landlord' ? 'u_lan_' : 'u_ten_') . bin2hex(random_bytes(5));
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $avatar = $roleSlug === 'landlord'
                ? 'https://i.pravatar.cc/60?img=22'
                : 'https://i.pravatar.cc/60?img=25';

            $ins = $pdo->prepare(
                "INSERT INTO users (public_id, role_id, name, email, phone, password_hash, status, avatar_url, privacy_consent_at, is_demo)
                 VALUES (?, ?, ?, ?, ?, ?, 'Active', ?, CURRENT_TIMESTAMP, 0)"
            );
            $ins->execute([$pubId, $roleId, $name, $email, $phone, $hash, $avatar]);
            $uid = (int)$pdo->lastInsertId();

            if ($roleSlug === 'tenant') {
                $tp = $pdo->prepare(
                    "INSERT INTO tenant_profiles (user_id, occupation, income_bracket, household_size, preferred_suburbs, move_in_date)
                     VALUES (?, '', '$500 – $1,200 / month', '1 adult', 'Harare', '2027-01-01')"
                );
                $tp->execute([$uid]);
                Audit::log($pdo, $uid, $name, 'TENANT_REGISTERED', $email);
            } else {
                $biz = Response::cleanStr($data['businessName'] ?? $name, 160);
                $ownerType = Response::cleanStr($data['ownerType'] ?? 'Property Owner', 80);
                $lp = $pdo->prepare(
                    "INSERT INTO landlord_profiles (user_id, business_name, owner_type, verification_status, verification_doc)
                     VALUES (?, ?, ?, 'Pending', '')"
                );
                $lp->execute([$uid, $biz, $ownerType]);
                Audit::log($pdo, $uid, $name, 'LANDLORD_REGISTERED', "{$biz} ({$ownerType})");
                Audit::notifyAdmins($pdo, "New landlord registered awaiting verification: {$name} ({$biz})", 'verification');
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Could not complete registration.', 500);
        }

        Auth::loginUser($uid);
        $user = Auth::fetchUserById($pdo, $uid);
        Response::ok([
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
        ], 201);
    }

    public static function logout(PDO $pdo): never
    {
        $user = Auth::currentUser($pdo);
        if ($user) {
            Audit::log($pdo, (int)$user['id'], "{$user['name']} ({$user['role']})", 'USER_LOGOUT', $user['email']);
        }
        Auth::destroySession();
        Response::ok(['message' => 'Signed out successfully.']);
    }

    public static function updateProfile(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $data = Response::body();

        $name = Response::cleanStr($data['name'] ?? $user['name'], 140);
        $phone = Response::cleanStr($data['phone'] ?? $user['phone'], 40);
        if ($name === '') {
            Response::error('Name is required.', 422);
        }

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare('UPDATE users SET name = ?, phone = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $upd->execute([$name, $phone, (int)$user['id']]);

            if ($user['role'] === 'tenant') {
                $prof = is_array($data['profile'] ?? null) ? $data['profile'] : $data;
                $occ = Response::cleanStr($prof['occupation'] ?? '', 120);
                $inc = Response::cleanStr($prof['incomeBracket'] ?? '', 80);
                $house = Response::cleanStr($prof['householdSize'] ?? '', 60);
                $subs = Response::cleanStr($prof['preferredSuburbs'] ?? '', 255);
                $move = Response::cleanStr($prof['moveInDate'] ?? '', 20);

                $sql = Database::driver() === 'mysql'
                    ? 'INSERT INTO tenant_profiles (user_id, occupation, income_bracket, household_size, preferred_suburbs, move_in_date)
                       VALUES (?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE occupation=VALUES(occupation), income_bracket=VALUES(income_bracket), household_size=VALUES(household_size), preferred_suburbs=VALUES(preferred_suburbs), move_in_date=VALUES(move_in_date)'
                    : 'INSERT OR REPLACE INTO tenant_profiles (user_id, occupation, income_bracket, household_size, preferred_suburbs, move_in_date)
                       VALUES (?, ?, ?, ?, ?, ?)';
                $pdo->prepare($sql)->execute([(int)$user['id'], $occ, $inc, $house, $subs, $move ?: null]);
            } elseif ($user['role'] === 'landlord') {
                $biz = Response::cleanStr($data['businessName'] ?? ($user['businessName'] ?? ''), 160);
                $pdo->prepare('UPDATE landlord_profiles SET business_name = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ?')
                    ->execute([$biz, (int)$user['id']]);
            }

            Audit::log($pdo, (int)$user['id'], $name, 'PROFILE_UPDATED', $user['email']);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('Failed to update profile.', 500);
        }

        Response::ok(['user' => Auth::fetchUserById($pdo, (int)$user['id'])]);
    }

    public static function changePassword(PDO $pdo): never
    {
        $user = Auth::requireAuth($pdo);
        $data = Response::body();

        $newPw = (string)($data['newPassword'] ?? '');
        $confirmPw = (string)($data['confirmPassword'] ?? $newPw);
        if (strlen($newPw) < 6) {
            Response::error('New password must be at least 6 characters.', 422);
        }
        if ($newPw !== $confirmPw) {
            Response::error('Passwords do not match.', 422);
        }

        // Optional current password verification if supplied
        if (!empty($data['currentPassword'])) {
            $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
            $stmt->execute([(int)$user['id']]);
            $hash = (string)$stmt->fetchColumn();
            if (!password_verify((string)$data['currentPassword'], $hash)) {
                Response::error('Current password is incorrect.', 401);
            }
        }

        $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([password_hash($newPw, PASSWORD_BCRYPT), (int)$user['id']]);
        Audit::log($pdo, (int)$user['id'], $user['name'], 'PASSWORD_UPDATED', $user['email']);

        Response::ok(['message' => 'Password updated successfully.']);
    }
}
