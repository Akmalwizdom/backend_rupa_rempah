<?php
require_once __DIR__ . '/auth_helpers.php';

$action = $_GET['action'] ?? 'list';
$method = $_SERVER['REQUEST_METHOD'];
$user = requireUser($conn);

function salesRows(mysqli $conn, string $where, string $types, array $params): array {
    $sql = "SELECT s.id, s.order_id, s.user_id, u.full_name, s.subtotal, s.shipping_cost,
                   s.total, s.payment_method, s.payment_status, s.shipping_service,
                   s.shipping_destination, s.proof_path, s.created_at,
                   i.product_id, i.product_name, i.unit_price, i.quantity
            FROM sales s
            JOIN users u ON u.id = s.user_id
            LEFT JOIN sale_items i ON i.sale_id = s.id
            WHERE $where
            ORDER BY s.created_at DESC, i.id ASC";
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $sales = [];
    while ($row = $result->fetch_assoc()) {
        $id = (int) $row['id'];
        if (!isset($sales[$id])) {
            $sales[$id] = [
                'id' => $id,
                'order_id' => $row['order_id'],
                'user_id' => (int) $row['user_id'],
                'customer_name' => $row['full_name'],
                'subtotal' => (int) $row['subtotal'],
                'shipping_cost' => (int) $row['shipping_cost'],
                'total' => (int) $row['total'],
                'payment_method' => $row['payment_method'],
                'payment_status' => $row['payment_status'],
                'shipping_service' => $row['shipping_service'],
                'shipping_destination' => $row['shipping_destination'],
                'has_proof' => $row['proof_path'] !== null,
                'created_at' => $row['created_at'],
                'items' => [],
            ];
        }
        if ($row['product_name'] !== null) {
            $sales[$id]['items'][] = [
                'product_id' => $row['product_id'] === null ? null : (int) $row['product_id'],
                'name' => $row['product_name'],
                'price' => (int) $row['unit_price'],
                'quantity' => (int) $row['quantity'],
            ];
        }
    }
    $stmt->close();
    return array_values($sales);
}

if ($method === 'GET' && $action === 'list') {
    if ($user['role'] === 'admin') {
        $sales = salesRows($conn, '1 = 1', '', []);
    } else {
        $sales = salesRows($conn, 's.user_id = ?', 'i', [(int) $user['id']]);
    }
    respondJson(200, ['data' => $sales]);
}

function calculateManualShipping(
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

    $ch = curl_init($baseUrl . '/destination/domestic-destination?search=57136&limit=10');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $originBody = curl_exec($ch);
    $originStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $originData = is_string($originBody) ? json_decode($originBody, true) : null;
    $originId = $originData['data'][0]['id'] ?? null;
    if ($originStatus !== 200 || !is_numeric($originId)) {
        throw new RuntimeException('Lokasi asal pengiriman tidak dapat diverifikasi.');
    }

    $ch = curl_init($baseUrl . '/calculate/domestic-cost');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [...$headers, 'Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => http_build_query([
            'origin' => (int) $originId,
            'destination' => $destinationId,
            'weight' => $weight,
            'courier' => $courier,
        ]),
    ]);
    $costBody = curl_exec($ch);
    $costStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $costData = is_string($costBody) ? json_decode($costBody, true) : null;
    if ($costStatus !== 200 || !is_array($costData['data'] ?? null)) {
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

if ($method === 'POST' && $action === 'manual') {
    $input = requestBody();
    $orderId = trim((string) ($input['order_id'] ?? ''));
    $rawItems = $input['items'] ?? null;
    $shipping = is_array($input['shipping'] ?? null) ? $input['shipping'] : [];
    $destinationId = filter_var($shipping['destination_id'] ?? null, FILTER_VALIDATE_INT);
    $courier = strtolower(trim((string) ($shipping['courier'] ?? '')));
    $courierService = trim((string) ($shipping['service'] ?? ''));
    $shippingService = mb_substr($courier !== '' ? strtoupper($courier) . ' ' . $courierService : $courierService, 0, 80);
    $shippingDestination = mb_substr(trim((string) ($shipping['destination'] ?? '')), 0, 255);
    $supportedCouriers = ['jne', 'pos', 'tiki', 'jnt', 'sicepat'];

    if ($orderId === '' || strlen($orderId) > 50 || !is_array($rawItems) || count($rawItems) === 0) {
        respondJson(400, ['message' => 'Data pesanan transfer manual tidak lengkap.']);
    }
    if (
        $destinationId === false || $destinationId <= 0 ||
        !in_array($courier, $supportedCouriers, true) ||
        $courierService === '' || strlen($courierService) > 50 ||
        $shippingDestination === ''
    ) {
        respondJson(400, ['message' => 'Data pengiriman tidak valid.']);
    }

    $stmt = $conn->prepare('SELECT id FROM sales WHERE order_id = ? LIMIT 1');
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $existingSale = $stmt->get_result()->fetch_column();
    $stmt->close();
    if ($existingSale) {
        respondJson(409, ['message' => 'Order ID sudah digunakan. Mulai ulang pembayaran.']);
    }

    $requestedItems = [];
    foreach ($rawItems as $item) {
        if (!is_array($item)) continue;
        $productId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
        $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
        if (!$productId || $productId <= 0 || !$qty || $qty <= 0 || $qty > 99) {
            respondJson(400, ['message' => 'Item pesanan tidak valid.']);
        }
        $requestedItems[$productId] = ($requestedItems[$productId] ?? 0) + $qty;
        if ($requestedItems[$productId] > 99) {
            respondJson(400, ['message' => 'Jumlah produk melebihi batas.']);
        }
    }
    if (count($requestedItems) === 0) {
        respondJson(400, ['message' => 'Item pesanan kosong.']);
    }

    $ids = array_keys($requestedItems);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    $stmt = $conn->prepare("SELECT id, name, price FROM products WHERE id IN ($placeholders)");
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $res = $stmt->get_result();
    $products = [];
    while ($row = $res->fetch_assoc()) {
        $products[(int) $row['id']] = [
            'name' => (string) $row['name'],
            'price' => (int) $row['price'],
        ];
    }
    $stmt->close();

    $subtotal = 0;
    $totalQuantity = 0;
    foreach ($requestedItems as $productId => $qty) {
        if (!isset($products[$productId])) {
            respondJson(404, ['message' => 'Salah satu produk tidak ditemukan.']);
        }
        $subtotal += $products[$productId]['price'] * $qty;
        $totalQuantity += $qty;
    }

    $localSecretsPath = __DIR__ . '/local_secrets.php';
    $localSecrets = is_file($localSecretsPath) ? require $localSecretsPath : [];
    $rajaOngkirApiKey = trim(
        (string) (getenv('RAJAONGKIR_API_KEY') ?: ($localSecrets['RAJAONGKIR_API_KEY'] ?? ''))
    );
    try {
        $shippingCost = calculateManualShipping(
            (int) $destinationId,
            $courier,
            $courierService,
            min(30000, max(250, $totalQuantity * 250)),
            $rajaOngkirApiKey
        );
    } catch (RuntimeException $error) {
        respondJson(502, ['message' => $error->getMessage()]);
    }
    $total = $subtotal + $shippingCost;

    $conn->begin_transaction();
    try {
        $paymentMethod = 'manual_transfer';
        $paymentStatus = 'pending';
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
            $total,
            $paymentMethod,
            $paymentStatus,
            $shippingService,
            $shippingDestination
        );
        $stmt->execute();
        $saleId = (int) $conn->insert_id;
        $stmt->close();

        $stmt = $conn->prepare(
            'INSERT INTO sale_items (sale_id, product_id, product_name, unit_price, quantity)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($requestedItems as $productId => $qty) {
            $name = $products[$productId]['name'];
            $price = $products[$productId]['price'];
            $stmt->bind_param('iisii', $saleId, $productId, $name, $price, $qty);
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        respondJson(500, ['message' => 'Gagal membuat pesanan transfer manual.']);
    }

    respondJson(201, [
        'status' => 'ok',
        'sale_id' => $saleId,
        'order_id' => $orderId,
        'subtotal' => $subtotal,
        'shipping_cost' => $shippingCost,
        'total' => $total,
        'payment_method' => 'manual_transfer',
        'payment_status' => 'pending',
    ]);
}

if ($method === 'POST' && $action === 'proof') {
    $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
    $file = $_FILES['proof'] ?? null;
    if (!$saleId || $saleId <= 0 || !is_array($file) || $file['error'] !== UPLOAD_ERR_OK) {
        respondJson(400, ['message' => 'Pilih bukti pembayaran yang valid.']);
    }
    if ($file['size'] <= 0 || $file['size'] > 5 * 1024 * 1024) {
        respondJson(413, ['message' => 'Ukuran bukti pembayaran maksimal 5 MB.']);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];
    if (!isset($extensions[$mime])) {
        respondJson(415, ['message' => 'Format bukti harus JPG, PNG, WebP, atau PDF.']);
    }

    $stmt = $conn->prepare(
        "SELECT id, proof_path FROM sales WHERE id = ? AND user_id = ?
         AND payment_status IN ('pending', 'proof_rejected') LIMIT 1"
    );
    $stmt->bind_param('ii', $saleId, $user['id']);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$existing) {
        respondJson(404, ['message' => 'Transaksi tidak ditemukan atau tidak menunggu pembayaran.']);
    }
    $oldProofFile = $existing['proof_path'] ?? null;

    $proofDirectory = getenv('PAYMENT_PROOF_DIR') ?: dirname(__DIR__) . '/storage/payment-proofs';
    if (!is_dir($proofDirectory) && !mkdir($proofDirectory, 0700, true) && !is_dir($proofDirectory)) {
        respondJson(500, ['message' => 'Penyimpanan bukti pembayaran tidak tersedia.']);
    }
    $fileName = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
    $destination = rtrim($proofDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        respondJson(500, ['message' => 'Bukti pembayaran gagal disimpan.']);
    }

    $relativePath = $fileName;
    $stmt = $conn->prepare(
        "UPDATE sales SET proof_path = ?, payment_status = 'pending'
         WHERE id = ? AND user_id = ? AND payment_status IN ('pending', 'proof_rejected')"
    );
    $stmt->bind_param('sii', $relativePath, $saleId, $user['id']);
    if (!$stmt->execute() || $stmt->affected_rows !== 1) {
        $stmt->close();
        @unlink($destination);
        respondJson(409, ['message' => 'Transaksi berubah saat bukti diunggah. Coba lagi.']);
    }
    $stmt->close();
    if (is_string($oldProofFile) && $oldProofFile !== '' && basename($oldProofFile) === $oldProofFile) {
        $oldPath = rtrim($proofDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $oldProofFile;
        if (is_file($oldPath)) {
            @unlink($oldPath);
        }
    }
    respondJson(201, ['status' => 'ok']);
}

if ($method === 'GET' && $action === 'proof') {
    requireAdmin($conn);
    $saleId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$saleId || $saleId <= 0) {
        respondJson(400, ['message' => 'ID transaksi tidak valid.']);
    }
    $stmt = $conn->prepare('SELECT proof_path FROM sales WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $saleId);
    $stmt->execute();
    $fileName = $stmt->get_result()->fetch_column();
    $stmt->close();
    if (!is_string($fileName) || $fileName === '' || basename($fileName) !== $fileName) {
        respondJson(404, ['message' => 'Bukti pembayaran tidak ditemukan.']);
    }
    $proofDirectory = getenv('PAYMENT_PROOF_DIR') ?: dirname(__DIR__) . '/storage/payment-proofs';
    $filePath = rtrim($proofDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
    if (!is_file($filePath)) {
        respondJson(404, ['message' => 'Berkas bukti pembayaran tidak tersedia.']);
    }
    header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($filePath));
    header('Content-Disposition: inline; filename="' . basename($filePath) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($filePath);
    exit;
}

if ($method === 'POST' && $action === 'review') {
    requireAdmin($conn);
    $input = requestBody();
    $saleId = filter_var($input['sale_id'] ?? null, FILTER_VALIDATE_INT);
    $status = $input['status'] ?? '';
    if (!$saleId || $saleId <= 0 || !in_array($status, ['manual_paid', 'proof_rejected'], true)) {
        respondJson(400, ['message' => 'Keputusan pembayaran tidak valid.']);
    }
    $stmt = $conn->prepare(
        "UPDATE sales SET payment_status = ?
         WHERE id = ? AND proof_path IS NOT NULL AND payment_status = 'pending'"
    );
    $stmt->bind_param('si', $status, $saleId);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    if ($affected !== 1) {
        respondJson(409, ['message' => 'Transaksi tidak menunggu verifikasi bukti.']);
    }
    respondJson(200, ['status' => 'ok']);
}

respondJson(405, ['message' => 'Metode atau aksi tidak diizinkan.']);
