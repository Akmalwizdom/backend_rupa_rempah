<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, key');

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

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/auth_helpers.php';
requireUser($conn);

$localSecretsPath = __DIR__ . '/local_secrets.php';
$localSecrets = is_file($localSecretsPath) ? require $localSecretsPath : [];
$apiKey = trim(
    (string) (getenv('RAJAONGKIR_API_KEY') ?: ($localSecrets['RAJAONGKIR_API_KEY'] ?? ''))
);
$baseUrl = 'https://rajaongkir.komerce.id/api/v1';
$action = $_GET['action'] ?? '';

if ($apiKey === '') {
    http_response_code(500);
    echo json_encode([
        'meta' => [
            'code' => 500,
            'status' => 'error',
            'message' => 'RAJAONGKIR_API_KEY belum dikonfigurasi.',
        ],
        'data' => [],
    ]);
    exit;
}

function forwardRequest(string $method, string $url, string $apiKey, array $postFields = []): void {
    $ch = curl_init();
    $headers = [
        'key: ' . $apiKey,
        'Accept: application/json',
    ];

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    if ($response === false) {
        error_log('RajaOngkir proxy error: ' . $curlError);
        http_response_code(502);
        echo json_encode([
            'meta' => [
                'code' => 502,
                'status' => 'error',
                'message' => 'Layanan pengiriman tidak dapat dihubungi.',
            ],
            'data' => [],
        ]);
        exit;
    }

    http_response_code($httpCode > 0 ? $httpCode : 200);
    echo $response;
    exit;
}

if ($action === 'destination') {
    $search = trim($_GET['search'] ?? '');
    $limit = min(50, max(1, (int)($_GET['limit'] ?? 10)));
    $url = $baseUrl . '/destination/domestic-destination?search=' . urlencode($search) . '&limit=' . $limit;
    forwardRequest('GET', $url, $apiKey);
}

if ($action === 'cost' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $origin = trim($_POST['origin'] ?? '');
    $destination = trim($_POST['destination'] ?? '');
    $weight = trim($_POST['weight'] ?? '');
    $courier = trim($_POST['courier'] ?? '');
    $url = $baseUrl . '/calculate/domestic-cost';
    forwardRequest('POST', $url, $apiKey, [
        'origin' => $origin,
        'destination' => $destination,
        'weight' => $weight,
        'courier' => $courier,
    ]);
}

http_response_code(400);
echo json_encode([
    'meta' => [
        'code' => 400,
        'status' => 'error',
        'message' => 'Invalid action. Use action=destination or POST action=cost.',
    ],
    'data' => [],
]);
