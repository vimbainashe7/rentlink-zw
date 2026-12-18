<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Audit.php';

final class Auth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $lifetime = Env::int('SESSION_LIFETIME_SECONDS', 7200);
        $secure = Env::bool('SESSION_SECURE_COOKIE', false);

        session_name('RENTLINKSESSID');
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => '/',
            'httponly' => true,
            'secure' => $secure,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string)$lifetime);
        session_start();

        // Enforce session idle expiration
        if (!empty($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) > $lifetime) {
            self::destroySession();
            session_start();
            $_SESSION['expired'] = true;
        }
        $_SESSION['last_activity'] = time();

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return (string)$_SESSION['csrf_token'];
    }

    public static function verifyCsrf(): void
    {
        if (!Env::bool('CSRF_ENABLED', true)) {
            return;
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        self::startSession();
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        $expected = (string)($_SESSION['csrf_token'] ?? '');
        if ($expected === '' || !hash_equals($expected, (string)$sent)) {
            Response::error('Invalid or missing CSRF token. Refresh and try again.', 403, ['code' => 'CSRF_INVALID']);
        }
    }

    public static function loginUser(int $userId): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['last_activity'] = time();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    public static function destroySession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
        }
    }

    public static function currentUser(PDO $pdo): ?array
    {
        self::startSession();
        $uid = $_SESSION['user_id'] ?? null;
        if (!$uid) {
            return null;
        }
        $user = self::fetchUserById($pdo, (int)$uid);
        if (!$user) {
            self::destroySession();
            return null;
        }
        if ($user['status'] === 'Suspended') {
            self::destroySession();
            return null;
        }
        return $user;
    }

    public static function requireAuth(PDO $pdo): array
    {
        $user = self::currentUser($pdo);
        if (!$user) {
            $expired = !empty($_SESSION['expired']);
            Response::error(
                $expired ? 'Session expired. Please sign in again.' : 'Authentication required.',
                401,
                ['code' => $expired ? 'SESSION_EXPIRED' : 'AUTH_REQUIRED']
            );
        }
        return $user;
    }

    public static function requireRole(PDO $pdo, array $allowedRoles): array
    {
        $user = self::requireAuth($pdo);
        if (!in_array($user['role'], $allowedRoles, true)) {
            Audit::log(
                $pdo,
                (int)$user['id'],
                "{$user['name']} ({$user['role']})",
                'RBAC_ACCESS_DENIED',
                ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . ($_SERVER['REQUEST_URI'] ?? '')
            );
            Response::error('Forbidden: your role is not authorised for this resource.', 403, ['code' => 'FORBIDDEN']);
        }
        return $user;
    }

    public static function fetchUserById(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT u.id, u.public_id, u.name, u.email, u.phone, u.status, u.admin_sub_role, u.avatar_url,
                    u.is_demo, u.created_at, r.slug AS role,
                    lp.business_name, lp.owner_type, lp.verification_status, lp.verification_doc,
                    tp.occupation, tp.income_bracket, tp.household_size, tp.preferred_suburbs, tp.move_in_date
             FROM users u
             JOIN roles r ON r.id = u.role_id
             LEFT JOIN landlord_profiles lp ON lp.user_id = u.id
             LEFT JOIN tenant_profiles tp ON tp.user_id = u.id
             WHERE u.id = ?"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return self::formatUser($pdo, $row);
    }

    public static function formatUser(PDO $pdo, array $row): array
    {
        $orgStmt = $pdo->prepare(
            "SELECT o.id, o.slug, o.name, ou.org_role
             FROM organisation_users ou
             JOIN organisations o ON o.id = ou.organisation_id
             WHERE ou.user_id = ?"
        );
        $orgStmt->execute([(int)$row['id']]);
        $orgs = $orgStmt->fetchAll();

        $out = [
            'id' => (int)$row['id'],
            'publicId' => $row['public_id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'role' => $row['role'],
            'status' => $row['status'],
            'adminRole' => $row['admin_sub_role'],
            'avatar' => $row['avatar_url'] ?: 'https://i.pravatar.cc/60?img=25',
            'isDemo' => (bool)$row['is_demo'],
            'createdAt' => substr((string)$row['created_at'], 0, 10),
            'organisations' => $orgs,
        ];
        if ($row['role'] === 'landlord') {
            $out['businessName'] = $row['business_name'] ?? '';
            $out['ownerType'] = $row['owner_type'] ?? 'Property Owner';
            $out['verificationStatus'] = $row['verification_status'] ?? 'Pending';
            $out['verificationDoc'] = $row['verification_doc'] ?? '';
        }
        if ($row['role'] === 'tenant') {
            $out['profile'] = [
                'occupation' => $row['occupation'] ?? '',
                'incomeBracket' => $row['income_bracket'] ?? '',
                'householdSize' => $row['household_size'] ?? '',
                'preferredSuburbs' => $row['preferred_suburbs'] ?? '',
                'moveInDate' => $row['move_in_date'] ?? '',
            ];
        }
        return $out;
    }

    public static function userOrgIds(array $user): array
    {
        return array_map(fn($o) => (int)$o['id'], $user['organisations'] ?? []);
    }

    public static function canManageProperty(array $user, array $propRow): bool
    {
        if ($user['role'] === 'admin') {
            return true;
        }
        if ($user['role'] !== 'landlord') {
            return false;
        }
        if ((int)$propRow['landlord_id'] === (int)$user['id']) {
            return true;
        }
        if (!empty($propRow['assigned_staff_id']) && (int)$propRow['assigned_staff_id'] === (int)$user['id']) {
            return true;
        }
        if (!empty($propRow['organisation_id']) && in_array((int)$propRow['organisation_id'], self::userOrgIds($user), true)) {
            return true;
        }
        return false;
    }

    public static function rateLimit(PDO $pdo, string $action, int $maxAttempts, int $windowSeconds): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $key = hash('sha256', $action . '|' . $ip);
        $now = time();

        $stmt = $pdo->prepare('SELECT attempts, window_start FROM rate_limits WHERE bucket_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        if (!$row || ($now - (int)$row['window_start']) >= $windowSeconds) {
            $up = $pdo->prepare(
                Database::driver() === 'mysql'
                    ? 'INSERT INTO rate_limits (bucket_key, attempts, window_start) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE attempts = 1, window_start = VALUES(window_start)'
                    : 'INSERT OR REPLACE INTO rate_limits (bucket_key, attempts, window_start) VALUES (?, 1, ?)'
            );
            $up->execute([$key, $now]);
            return;
        }

        if ((int)$row['attempts'] >= $maxAttempts) {
            Response::error('Too many requests. Please wait a moment and try again.', 429, ['code' => 'RATE_LIMITED']);
        }

        $inc = $pdo->prepare('UPDATE rate_limits SET attempts = attempts + 1 WHERE bucket_key = ?');
        $inc->execute([$key]);
    }
}
