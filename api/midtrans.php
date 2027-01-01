<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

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

$action = $_GET['action'] ?? ($_SERVER['REQUEST_METHOD'] === 'POST' ? 'charge' : 'status');
$localSecretsPath = __DIR__ . '/local_secrets.php';
$localSecrets = is_file($localSecretsPath) ? require $localSecretsPath : [];
$midtransServerKey = trim(
    (string) (getenv('MIDTRANS_SERVER_KEY') ?: ($localSecrets['MIDTRANS_SERVER_KEY'] ?? ''))
);
$midtransApiBase = getenv('MIDTRANS_IS_PRODUCTION') === 'true'
    ? 'https://api.midtrans.com'
    : 'https://api.sandbox.midtrans.com';
$appPublicUrl = trim((string) getenv('APP_PUBLIC_URL'));
if ($appPublicUrl === '') {
    $railwayDomain = trim((string) getenv('RAILWAY_PUBLIC_DOMAIN'));
    if ($railwayDomain !== '') {
        $appPublicUrl = 'https://' . $railwayDomain;
    }
}
$appPublicUrl = rtrim($appPublicUrl, '/');
$rajaOngkirApiKey = trim(
    (string) (getenv('RAJAONGKIR_API_KEY') ?: ($localSecrets['RAJAONGKIR_API_KEY'] ?? ''))
);
require_once __DIR__ . '/auth_helpers.php';
$user = null;
if (
    ($action === 'charge' && $_SERVER['REQUEST_METHOD'] === 'POST') ||
    ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') ||
    ($action === 'qr' && $_SERVER['REQUEST_METHOD'] === 'GET')
) {
    $user = requireUser($conn);
}

function requestJson(
    string $method,
    string $url,
    array $headers,
    ?array $payload = null,
    bool $jsonPayload = false
): array {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            $jsonPayload ? json_encode($payload ?? []) : http_build_query($payload ?? [])
        );
    }

    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $failed = $body === false;
    curl_close($ch);

    if ($failed) {
        throw new RuntimeException('Layanan pembayaran tidak dapat dihubungi.');
    }

    return ['status' => $status, 'body' => $body];
}

if ($action === 'notification' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($midtransServerKey === '') {
        respondJson(503, ['message' => 'Notifikasi pembayaran belum dikonfigurasi.']);
    }
    $notification = requestBody();
    $orderId = trim((string) ($notification['order_id'] ?? ''));
    $statusCode = trim((string) ($notification['status_code'] ?? ''));
    $grossAmount = trim((string) ($notification['gross_amount'] ?? ''));
    $signature = strtolower(trim((string) ($notification['signature_key'] ?? '')));
    $expectedSignature = hash('sha512', $orderId . $statusCode . $grossAmount . $midtransServerKey);
    if (
        $orderId === '' || $statusCode === '' || $grossAmount === '' ||
        !preg_match('/^[a-f0-9]{128}$/', $signature) ||
        !hash_equals($expectedSignature, $signature)
    ) {
        respondJson(401, ['message' => 'Signature notifikasi tidak valid.']);
    }

    $stmt = $conn->prepare('SELECT id, total FROM sales WHERE order_id = ? LIMIT 1');
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $sale = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$sale || !is_numeric($grossAmount) || (float) $grossAmount !== (float) $sale['total']) {
        respondJson(404, ['message' => 'Transaksi notifikasi tidak cocok.']);
    }

    $transactionStatus = trim((string) ($notification['transaction_status'] ?? ''));
    $allowedStatuses = ['pending', 'capture', 'settlement', 'deny', 'cancel', 'expire', 'refund', 'partial_refund'];
    if (!in_array($transactionStatus, $allowedStatuses, true)) {
        respondJson(400, ['message' => 'Status transaksi tidak valid.']);
    }
    $saleId = (int) $sale['id'];
    $stmt = $conn->prepare(
        "UPDATE sales SET payment_status = ?
         WHERE id = ?
         AND payment_status NOT IN ('manual_paid', 'proof_rejected')
         AND (payment_status NOT IN ('capture', 'settlement') OR ? IN ('refund', 'partial_refund'))"
    );
    $stmt->bind_param('sis', $transactionStatus, $saleId, $transactionStatus);
    $stmt->execute();
    $stmt->close();
    respondJson(200, ['status' => 'ok']);
}

function calculateShipping(
    int $destinationId,
    string $courier,
    string $service,
    int $weight,
    string $apiKey
): int {
    if (trim($apiKey) === '') {
        throw new RuntimeException('RAJAONGKIR_API_KEY belum dikonfigurasi.');
    }

    $baseUrl = 'https://rajaongkir.komerce.id/api/v1';
    $headers = ['key: ' . $apiKey, 'Accept: application/json'];
    $originResponse = requestJson(
        'GET',
        $baseUrl . '/destination/domestic-destination?search=57136&limit=10',
        $headers
    );
    $originData = json_decode($originResponse['body'], true);
    $originId = $originData['data'][0]['id'] ?? null;
    if ($originResponse['status'] !== 200 || !is_numeric($originId)) {
        throw new RuntimeException('Lokasi asal pengiriman tidak dapat diverifikasi.');
    }

    $costResponse = requestJson(
        'POST',
        $baseUrl . '/calculate/domestic-cost',
        [...$headers, 'Content-Type: application/x-www-form-urlencoded'],
        [
            'origin' => (int) $originId,
            'destination' => $destinationId,
            'weight' => $weight,
            'courier' => $courier,
        ]
    );
    $costData = json_decode($costResponse['body'], true);
    if ($costResponse['status'] !== 200 || !is_array($costData['data'] ?? null)) {
        throw new RuntimeException('Ongkos kirim tidak dapat diverifikasi.');
    }

    foreach ($costData['data'] as $option) {
        if (
            strtolower((string) ($option['code'] ?? '')) === $courier &&
            strtolower(trim((string) ($option['service'] ?? ''))) === strtolower(trim($service)) &&
            is_numeric($option['cost'] ?? null)
        ) {
            return (int) $option['cost'];
        }
    }

    throw new RuntimeException('Layanan kurir yang dipilih sudah tidak tersedia.');
}

if ($action === 'charge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $serverKey = $midtransServerKey;
    if ($serverKey === '') {
        respondJson(500, ['status_message' => 'MIDTRANS_SERVER_KEY belum dikonfigurasi.']);
    }

    $input = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($input)) {
        respondJson(400, ['status_message' => 'Body JSON tidak valid.']);
    }

    $orderId = trim((string) ($input['order_id'] ?? ''));
    $channel = strtolower(trim((string) ($input['channel'] ?? '')));
    $customerName = $user['full_name'];
    $items = $input['items'] ?? null;
    $shipping = $input['shipping'] ?? null;
    $supportedChannels = ['qris', 'bca', 'bni', 'bri', 'cimb', 'permata', 'mandiri', 'gopay', 'shopeepay', 'alfamart', 'indomaret'];

    if ($orderId === '' || strlen($orderId) > 50 || !in_array($channel, $supportedChannels, true)) {
        respondJson(400, ['status_message' => 'Order ID atau metode pembayaran tidak valid.']);
    }
    $stmt = $conn->prepare('SELECT id FROM sales WHERE order_id = ? LIMIT 1');
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $existingSale = $stmt->get_result()->fetch_column();
    $stmt->close();
    if ($existingSale) {
        respondJson(409, ['status_message' => 'Order ID sudah digunakan. Mulai ulang pembayaran.']);
    }
    if (!is_array($items) || $items === [] || !is_array($shipping)) {
        respondJson(400, ['status_message' => 'Item belanja dan alamat pengiriman wajib diisi.']);
    }

    $requestedItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            respondJson(400, ['status_message' => 'Daftar produk tidak valid.']);
        }
        $productId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
        if ($productId === false || $productId <= 0 || $quantity === false || $quantity <= 0 || $quantity > 99) {
            respondJson(400, ['status_message' => 'Daftar produk tidak valid.']);
        }
        $requestedItems[$productId] = ($requestedItems[$productId] ?? 0) + $quantity;
        if ($requestedItems[$productId] > 99) {
            respondJson(400, ['status_message' => 'Jumlah produk melebihi batas.']);
        }
    }

    $destinationId = filter_var($shipping['destination_id'] ?? null, FILTER_VALIDATE_INT);
    $courier = strtolower(trim((string) ($shipping['courier'] ?? '')));
    $service = trim((string) ($shipping['service'] ?? ''));
    $shippingDestination = trim((string) ($shipping['destination'] ?? ''));
    $supportedCouriers = ['jne', 'pos', 'tiki', 'jnt', 'sicepat'];
    if (
        $destinationId === false || $destinationId <= 0 ||
        !in_array($courier, $supportedCouriers, true) ||
        $service === '' || strlen($service) > 50 ||
        $shippingDestination === '' || mb_strlen($shippingDestination) > 255
    ) {
        respondJson(400, ['status_message' => 'Data pengiriman tidak valid.']);
    }

    require_once __DIR__ . '/config.php';
    $stmt = $conn->prepare('SELECT name, price FROM products WHERE id = ?');
    if (!$stmt) {
        respondJson(500, ['status_message' => 'Produk tidak dapat diverifikasi.']);
    }
    $productId = 0;
    $productName = '';
    $productPrice = 0;
    $stmt->bind_param('i', $productId);
    $itemDetails = [];
    $subtotal = 0;
    $totalQuantity = 0;

    foreach ($requestedItems as $productId => $quantity) {
        $stmt->execute();
        $stmt->bind_result($productName, $productPrice);
        if (!$stmt->fetch()) {
            $stmt->close();
            respondJson(400, ['status_message' => 'Produk pada keranjang sudah tidak tersedia.']);
        }
        $stmt->free_result();
        $price = (int) $productPrice;
        if ($price <= 0) {
            $stmt->close();
            respondJson(400, ['status_message' => 'Harga produk tidak valid.']);
        }
        $subtotal += $price * $quantity;
        $totalQuantity += $quantity;
        $itemDetails[] = [
            'id' => (string) $productId,
            'name' => mb_substr((string) $productName, 0, 50),
            'price' => $price,
            'quantity' => $quantity,
        ];
    }
    $stmt->close();

    try {
        $shippingCost = calculateShipping(
            $destinationId,
            $courier,
            $service,
            min(30000, max(250, $totalQuantity * 250)),
            $rajaOngkirApiKey
        );
    } catch (RuntimeException $error) {
        respondJson(502, ['status_message' => $error->getMessage()]);
    }

    $itemDetails[] = [
        'id' => 'shipping_' . $courier,
        'name' => mb_substr('Ongkir ' . $courier . ' ' . $service, 0, 50),
        'price' => $shippingCost,
        'quantity' => 1,
    ];
    $grossAmount = $subtotal + $shippingCost;
    $payload = [
        'transaction_details' => [
            'order_id' => $orderId,
            'gross_amount' => $grossAmount,
        ],
        'item_details' => $itemDetails,
        'customer_details' => [
            'first_name' => mb_substr($customerName !== '' ? $customerName : 'Pelanggan Rupa Rempah', 0, 50),
        ],
    ];

    if (in_array($channel, ['bca', 'bni', 'bri', 'cimb'], true)) {
        $payload['payment_type'] = 'bank_transfer';
        $payload['bank_transfer'] = ['bank' => $channel];
    } elseif ($channel === 'permata') {
        $payload['payment_type'] = 'permata';
    } elseif ($channel === 'mandiri') {
        $payload['payment_type'] = 'echannel';
        $payload['echannel'] = ['bill_info1' => 'Payment:', 'bill_info2' => 'Rupa Rempah'];
    } elseif ($channel === 'gopay') {
        $payload['payment_type'] = 'gopay';
        $payload['gopay'] = ['enable_callback' => false];
    } elseif ($channel === 'shopeepay') {
        $payload['payment_type'] = 'shopeepay';
        $payload['shopeepay'] = [];
        if ($appPublicUrl !== '') {
            $payload['shopeepay']['callback_url'] = $appPublicUrl . '/api/midtrans.php?action=finish';
        }
    } elseif (in_array($channel, ['alfamart', 'indomaret'], true)) {
        $payload['payment_type'] = 'cstore';
        $payload['cstore'] = ['store' => $channel, 'message' => 'Pembayaran Rupa Rempah'];
    } else {
        $payload['payment_type'] = 'qris';
        $payload['qris'] = ['acquirer' => 'airpay shopee'];
    }

    try {
        $response = requestJson(
            'POST',
            $midtransApiBase . '/v2/charge',
            [
                'Authorization: Basic ' . base64_encode($serverKey . ':'),
                'Accept: application/json',
                'Content-Type: application/json',
            ],
            $payload,
            true
        );
    } catch (RuntimeException $error) {
        respondJson(502, ['status_message' => $error->getMessage()]);
    }

    http_response_code($response['status'] > 0 ? $response['status'] : 502);
    $responseBody = json_decode($response['body'], true);
    if (is_array($responseBody) && $response['status'] >= 200 && $response['status'] < 300) {
        $conn->begin_transaction();
        try {
            $paymentStatus = (string) ($responseBody['transaction_status'] ?? 'pending');
            $paymentMethod = $channel;
            $shippingLabel = mb_substr($courier . ' ' . $service, 0, 80);
            $userId = (int) $user['id'];
            $stmt = $conn->prepare(
                'INSERT INTO sales
                 (order_id, user_id, subtotal, shipping_cost, total, payment_method,
                  payment_status, shipping_service, shipping_destination)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'siiiissss',
                $orderId,
                $userId,
                $subtotal,
                $shippingCost,
                $grossAmount,
                $paymentMethod,
                $paymentStatus,
                $shippingLabel,
                $shippingDestination
            );
            $stmt->execute();
            $saleId = (int) $conn->insert_id;
            $stmt->close();

            $stmt = $conn->prepare(
                'INSERT INTO sale_items (sale_id, product_id, product_name, unit_price, quantity)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($requestedItems as $requestedProductId => $quantity) {
                $name = '';
                $price = 0;
                foreach ($itemDetails as $detail) {
                    if ((string) $detail['id'] === (string) $requestedProductId) {
                        $name = (string) $detail['name'];
                        $price = (int) $detail['price'];
                        break;
                    }
                }
                $stmt->bind_param('iisii', $saleId, $requestedProductId, $name, $price, $quantity);
                $stmt->execute();
            }
            $stmt->close();
            $conn->commit();
        } catch (Throwable $error) {
            $conn->rollback();
            error_log('Failed to record sale: ' . $error->getMessage());
            respondJson(500, ['status_message' => 'Transaksi dibuat, tetapi penyimpanan pesanan gagal. Hubungi admin dengan Order ID.']);
        }
        $responseBody['shipping_cost'] = $shippingCost;
        $responseBody['sale_id'] = $saleId;
        echo json_encode($responseBody);
    } else {
        echo $response['body'];
    }
    exit;
}

if ($action === 'finish') {
    header('Content-Type: text/html; charset=utf-8');
    $serverKey = $midtransServerKey;
    $orderId = trim((string) ($_GET['order_id'] ?? ''));
    $paid = false;
    if ($serverKey !== '' && $orderId !== '') {
        try {
            $response = requestJson(
                'GET',
                $midtransApiBase . '/v2/' . rawurlencode($orderId) . '/status',
                [
                    'Authorization: Basic ' . base64_encode($serverKey . ':'),
                    'Accept: application/json',
                ]
            );
            $status = json_decode($response['body'], true);
            $paid = $response['status'] === 200 &&
                in_array($status['transaction_status'] ?? '', ['settlement', 'capture'], true);
        } catch (RuntimeException $error) {
            $paid = false;
        }
    }
    $safeOrderId = htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8');
    $title = $paid ? 'Pembayaran terkonfirmasi' : 'Pembayaran sedang diproses';
    $message = $paid
        ? 'Transaksi Rupa Rempah sudah diterima.'
        : 'Sistem sedang memverifikasi pembayaran kamu. Halaman ini akan memuat ulang otomatis dalam beberapa detik, atau kembali ke aplikasi Rupa Rempah untuk cek status.';
    $refreshMeta = $paid ? '' : "<meta http-equiv='refresh' content='3'>";
    echo "<!doctype html><html lang='id'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'>{$refreshMeta}<title>{$title}</title></head><body style='font-family:sans-serif;padding:24px;text-align:center'><main><h1>{$title}</h1><p>{$message}</p>" .
        ($safeOrderId !== '' ? "<p><strong>Order ID:</strong> {$safeOrderId}</p>" : '') .
        "<p>Silakan kembali ke aplikasi Rupa Rempah.</p></main></body></html>";
    exit;
}

if ($action === 'qr' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $url = trim((string) ($_GET['url'] ?? ''));
    $merchantAppBase = getenv('MIDTRANS_IS_PRODUCTION') === 'true'
        ? 'https://merchants-app.midtrans.com/'
        : 'https://merchants-app.sbx.midtrans.com/';
    $allowedPrefixes = [$midtransApiBase . '/', $merchantAppBase];
    $valid = false;
    foreach ($allowedPrefixes as $prefix) {
        if (str_starts_with($url, $prefix)) {
            $valid = true;
            break;
        }
    }
    if (!$valid) {
        http_response_code(400);
        exit('Invalid QR URL');
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $image = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'image/png';
    curl_close($ch);

    if ($image === false || $status >= 400) {
        http_response_code(502);
        exit('Failed to fetch QR');
    }
    header('Content-Type: ' . $contentType);
    header('Cache-Control: public, max-age=300');
    echo $image;
    exit;
}

if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $serverKey = $midtransServerKey;
    if ($serverKey === '') {
        respondJson(500, ['status_message' => 'MIDTRANS_SERVER_KEY belum dikonfigurasi.']);
    }
    $orderId = trim((string) ($_GET['order_id'] ?? ''));
    if ($orderId === '') {
        respondJson(400, ['status_message' => 'order_id wajib diisi.']);
    }
    $userId = (int) $user['id'];
    $stmt = $conn->prepare('SELECT id FROM sales WHERE order_id = ? AND user_id = ? LIMIT 1');
    $stmt->bind_param('si', $orderId, $userId);
    $stmt->execute();
    $saleId = $stmt->get_result()->fetch_column();
    $stmt->close();
    if (!$saleId) {
        respondJson(404, ['status_message' => 'Transaksi tidak ditemukan.']);
    }

    try {
        $response = requestJson(
            'GET',
                $midtransApiBase . '/v2/' . rawurlencode($orderId) . '/status',
            [
                'Authorization: Basic ' . base64_encode($serverKey . ':'),
                'Accept: application/json',
            ]
        );
    } catch (RuntimeException $error) {
        respondJson(502, ['status_message' => $error->getMessage()]);
    }
    http_response_code($response['status'] > 0 ? $response['status'] : 502);
    $statusBody = json_decode($response['body'], true);
    if ($response['status'] === 200 && is_array($statusBody)) {
        $transactionStatus = (string) ($statusBody['transaction_status'] ?? 'pending');
        $stmt = $conn->prepare(
            "UPDATE sales SET payment_status = ?
             WHERE id = ?
             AND payment_status NOT IN ('manual_paid', 'proof_rejected')
             AND (payment_status NOT IN ('capture', 'settlement') OR ? IN ('refund', 'partial_refund'))"
        );
        $stmt->bind_param('sis', $transactionStatus, $saleId, $transactionStatus);
        $stmt->execute();
        $stmt->close();
    }
    echo $response['body'];
    exit;
}

respondJson(400, [
    'status_message' => 'Action tidak valid. Gunakan POST action=charge atau GET action=status.',
]);
