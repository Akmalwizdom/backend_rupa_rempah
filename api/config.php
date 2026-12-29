<?php
header('Content-Type: application/json; charset=utf-8');

$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = array_filter(array_map(
    'trim',
    explode(',', getenv('APP_ALLOWED_ORIGINS') ?: 'http://localhost')
));
$allowLocalhostOrigins = getenv('APP_ALLOW_LOCALHOST_ORIGINS') === 'true';
$originParts = $requestOrigin !== '' ? parse_url($requestOrigin) : false;
$isAllowedLocalhostOrigin = $allowLocalhostOrigins &&
    is_array($originParts) &&
    strtolower($originParts['scheme'] ?? '') === 'http' &&
    in_array(strtolower($originParts['host'] ?? ''), ['localhost', '127.0.0.1'], true) &&
    !isset($originParts['user']) &&
    !isset($originParts['pass']) &&
    !isset($originParts['path']) &&
    !isset($originParts['query']) &&
    !isset($originParts['fragment']) &&
    (!isset($originParts['port']) || ($originParts['port'] >= 1 && $originParts['port'] <= 65535));

if (
    $requestOrigin !== '' &&
    (in_array($requestOrigin, $allowedOrigins, true) || $isAllowedLocalhostOrigin)
) {
    header('Access-Control-Allow-Origin: ' . $requestOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 600');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$db = getenv('DB_NAME') ?: 'rupa_rempah';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') ?: '';
$port = (int) (getenv('DB_PORT') ?: 3306);

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($host, $user, $pass, $db, $port);
if ($conn->connect_errno) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Database connection failed. Check DB_HOST, DB_NAME, DB_USER, and DB_PASSWORD.\n");
        exit(1);
    }
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Koneksi database gagal. Periksa konfigurasi DB_HOST, DB_NAME, DB_USER, dan DB_PASSWORD.',
    ]);
    exit;
}
$conn->set_charset('utf8mb4');
