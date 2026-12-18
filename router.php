<?php
declare(strict_types=1);

/**
 * Built-in PHP Development Server Router for RentLink ZW.
 * Usage: php -S 127.0.0.1:8000 router.php
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

// Block direct access to sensitive paths (mirrors .htaccess rules)
if (preg_match('#^/(\.env|database/|tests/|storage/data/|storage/uploads/private_docs/|api/config/|api/lib/|api/controllers/)#i', $uri)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    return true;
}

// Route /api/* to api/index.php
if ($uri === '/api' || str_starts_with($uri, '/api/')) {
    require __DIR__ . '/api/index.php';
    return true;
}

// Serve existing static files directly
$filePath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uri);
if ($uri !== '/' && is_file($filePath)) {
    return false;
}
if ($uri === '/' || is_dir($filePath)) {
    $indexFile = rtrim($filePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'index.html';
    if (is_file($indexFile)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($indexFile);
        return true;
    }
}

http_response_code(404);
echo '404 Not Found';
return true;
