<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

/**
 * RentLink ZW — Central PHP REST API Front Controller & Router.
 * Supports both clean URLs (/api/auth/login) and query fallback (api/index.php?route=/auth/login).
 */

require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/Response.php';
require_once __DIR__ . '/lib/Audit.php';
require_once __DIR__ . '/lib/Auth.php';
require_once __DIR__ . '/lib/Confidence.php';
require_once __DIR__ . '/lib/Upload.php';
require_once __DIR__ . '/lib/Matching.php';

require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/PropertyController.php';
require_once __DIR__ . '/controllers/VerificationController.php';
require_once __DIR__ . '/controllers/EnquiryController.php';
require_once __DIR__ . '/controllers/ViewingController.php';
require_once __DIR__ . '/controllers/ApplicationController.php';
require_once __DIR__ . '/controllers/NotificationController.php';
require_once __DIR__ . '/controllers/AnalyticsController.php';
require_once __DIR__ . '/controllers/AdminController.php';
require_once __DIR__ . '/controllers/OrganisationController.php';
require_once __DIR__ . '/controllers/UploadController.php';
require_once __DIR__ . '/controllers/FeedbackController.php';

set_exception_handler(function (Throwable $e): void {
    $debug = Env::bool('APP_DEBUG', false);
    Response::error(
        $debug ? ('Server error: ' . $e->getMessage()) : 'An internal server error occurred.',
        500
    );
});

Auth::startSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    Response::ok();
}

// Resolve route cleanly whether behind Apache mod_rewrite or PHP built-in server
$route = $_GET['route'] ?? '';
if ($route === '') {
    $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $apiPos = strpos($uriPath, '/api/');
    if ($apiPos !== false) {
        $route = substr($uriPath, $apiPos + 4);
    } else {
        $route = $uriPath;
    }
}
$route = '/' . trim((string)$route, '/');
if (str_starts_with($route, '/index.php')) {
    $route = '/' . trim(substr($route, strlen('/index.php')), '/');
}

// CSRF verification on mutating routes (login/register/match/csrf exempt so initial unauthenticated login works smoothly,
// while all authenticated mutating routes enforce CSRF token when CSRF_ENABLED=true)
$csrfExempt = ['/auth/login', '/auth/register', '/ai/match'];
if (!in_array($route, $csrfExempt, true)) {
    Auth::verifyCsrf();
}

$pdo = Database::pdo();

// Health check
if ($route === '/health' && $method === 'GET') {
    Response::ok([
        'status' => 'healthy',
        'driver' => Database::driver(),
        'phpVersion' => PHP_VERSION,
    ]);
}

// --- AUTH ROUTES ---
if ($route === '/auth/csrf' && $method === 'GET') AuthController::csrf();
if ($route === '/auth/me' && $method === 'GET') AuthController::me($pdo);
if ($route === '/auth/login' && $method === 'POST') AuthController::login($pdo);
if ($route === '/auth/register' && $method === 'POST') AuthController::register($pdo);
if ($route === '/auth/logout' && $method === 'POST') AuthController::logout($pdo);
if ($route === '/auth/profile' && $method === 'PUT') AuthController::updateProfile($pdo);
if ($route === '/auth/password' && $method === 'PUT') AuthController::changePassword($pdo);

// --- PROPERTIES & DISCOVERY ---
if ($route === '/properties' && $method === 'GET') PropertyController::list($pdo);
if ($route === '/properties' && $method === 'POST') PropertyController::create($pdo);
if (preg_match('#^/properties/(\d+)$#', $route, $m)) {
    if ($method === 'GET') PropertyController::show($pdo, (int)$m[1]);
    if ($method === 'PUT' || $method === 'PATCH') PropertyController::update($pdo, (int)$m[1]);
    if ($method === 'DELETE') PropertyController::delete($pdo, (int)$m[1]);
}
if (preg_match('#^/properties/(\d+)/confirm-availability$#', $route, $m) && $method === 'POST') {
    PropertyController::confirmAvailability($pdo, (int)$m[1]);
}

// --- FAVOURITES & SEARCH HISTORY ---
if ($route === '/favourites' && $method === 'GET') PropertyController::listFavourites($pdo);
if (preg_match('#^/favourites/(\d+)$#', $route, $m) && $method === 'POST') {
    PropertyController::toggleFavourite($pdo, (int)$m[1]);
}
if ($route === '/search-history' && $method === 'GET') PropertyController::searchHistory($pdo);

// --- AI / RULE-BASED MATCHING & LISTING ASSISTANT ---
if ($route === '/ai/match' && $method === 'POST') PropertyController::match($pdo);
if ($route === '/ai/listing-assistant' && $method === 'POST') PropertyController::listingAssistant($pdo);

// --- ENQUIRIES & MESSAGES ---
if ($route === '/enquiries' && $method === 'GET') EnquiryController::list($pdo);
if ($route === '/enquiries' && $method === 'POST') EnquiryController::create($pdo);
if (preg_match('#^/enquiries/(\d+)/messages$#', $route, $m) && $method === 'POST') {
    EnquiryController::sendMessage($pdo, (int)$m[1]);
}
if (preg_match('#^/enquiries/(\d+)/status$#', $route, $m) && ($method === 'PUT' || $method === 'PATCH')) {
    EnquiryController::updateStatus($pdo, (int)$m[1]);
}

// --- VIEWING APPOINTMENTS ---
if ($route === '/viewings' && $method === 'GET') ViewingController::list($pdo);
if ($route === '/viewings' && $method === 'POST') ViewingController::create($pdo);
if (preg_match('#^/viewings/(\d+)$#', $route, $m) && ($method === 'PUT' || $method === 'PATCH')) {
    ViewingController::update($pdo, (int)$m[1]);
}

// --- RENTAL APPLICATIONS ---
if ($route === '/applications' && $method === 'GET') ApplicationController::list($pdo);
if ($route === '/applications' && $method === 'POST') ApplicationController::create($pdo);
if (preg_match('#^/applications/(\d+)$#', $route, $m) && ($method === 'PUT' || $method === 'PATCH')) {
    ApplicationController::updateStatus($pdo, (int)$m[1]);
}

// --- NOTIFICATIONS ---
if ($route === '/notifications' && $method === 'GET') NotificationController::list($pdo);
if ($route === '/notifications/read-all' && $method === 'POST') NotificationController::markAllRead($pdo);

// --- UPLOADS & PRIVATE EVIDENCE ---
if ($route === '/uploads/media' && $method === 'POST') UploadController::uploadPropertyMedia($pdo);
if ($route === '/uploads/evidence' && $method === 'POST') UploadController::uploadEvidence($pdo);
if (preg_match('#^/uploads/evidence/(\d+)$#', $route, $m) && $method === 'GET') {
    UploadController::downloadEvidence($pdo, (int)$m[1]);
}

// --- VERIFICATION ---
if ($route === '/verification/landlord-doc' && $method === 'POST') VerificationController::submitLandlordDoc($pdo);
if (preg_match('#^/admin/landlords/(\d+)/verify$#', $route, $m) && $method === 'POST') {
    VerificationController::reviewLandlord($pdo, (int)$m[1]);
}
if (preg_match('#^/admin/properties/(\d+)/moderate$#', $route, $m) && $method === 'POST') {
    VerificationController::moderateProperty($pdo, (int)$m[1]);
}
if (preg_match('#^/admin/properties/(\d+)/dimension$#', $route, $m) && $method === 'POST') {
    VerificationController::updateDimension($pdo, (int)$m[1]);
}
if (preg_match('#^/admin/properties/(\d+)/dismiss-flag$#', $route, $m) && $method === 'POST') {
    VerificationController::dismissAiFlag($pdo, (int)$m[1]);
}

// --- PILOT FEEDBACK ---
if ($route === '/feedback' && $method === 'GET') FeedbackController::list($pdo);
if ($route === '/feedback' && $method === 'POST') FeedbackController::submit($pdo);

// --- REPORTS ---
if ($route === '/reports' && $method === 'POST') AdminController::createReport($pdo);
if ($route === '/admin/reports' && $method === 'GET') AdminController::listReports($pdo);
if (preg_match('#^/admin/reports/(\d+)/resolve$#', $route, $m) && $method === 'POST') {
    AdminController::resolveReport($pdo, (int)$m[1]);
}

// --- ANALYTICS ---
if ($route === '/analytics/landlord' && $method === 'GET') AnalyticsController::landlord($pdo);
if ($route === '/analytics/admin' && $method === 'GET') AnalyticsController::admin($pdo);

// --- ADMIN USERS, AUDIT, SETTINGS ---
if ($route === '/admin/users' && $method === 'GET') AdminController::listUsers($pdo);
if (preg_match('#^/admin/users/(\d+)/status$#', $route, $m) && $method === 'POST') {
    AdminController::updateUserStatus($pdo, (int)$m[1]);
}
if ($route === '/admin/audit-logs' && $method === 'GET') AdminController::listAuditLogs($pdo);
if ($route === '/admin/settings' && $method === 'GET') AdminController::getSettings($pdo);
if ($route === '/admin/settings' && $method === 'PUT') AdminController::updateSettings($pdo);

// --- ORGANISATIONS ---
if ($route === '/organisations' && $method === 'GET') OrganisationController::list($pdo);
if ($route === '/organisations' && $method === 'POST') OrganisationController::create($pdo);
if (preg_match('#^/organisations/(\d+)/staff$#', $route, $m)) {
    if ($method === 'GET') OrganisationController::staffList($pdo, (int)$m[1]);
    if ($method === 'POST') OrganisationController::assignStaff($pdo, (int)$m[1]);
}

Response::error('API endpoint not found: ' . $route, 404);
