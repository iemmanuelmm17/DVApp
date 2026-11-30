<?php
/**
 * Router for the PHP built-in web server (development / testing only).
 * Usage (from project root):
 *   php -S 127.0.0.1:8000 -t public public/router.php
 * Production on Windows: use Apache/XAMPP with DocumentRoot = public/.
 */

declare(strict_types=1);

$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

if ($path === '/' || $path === '/index.php') {
    require __DIR__ . '/index.php';
    return true;
}
if ($path === '/responder.php') {
    require __DIR__ . '/responder.php';
    return true;
}

// Serve static files from public/ if they exist.
$file = __DIR__ . $path;
if (is_file($file)) {
    return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo "Not found\n";
return true;
