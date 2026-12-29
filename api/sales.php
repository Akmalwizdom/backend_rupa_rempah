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
        "SELECT id FROM sales WHERE id = ? AND user_id = ?
         AND payment_status IN ('pending', 'proof_rejected') LIMIT 1"
    );
    $stmt->bind_param('ii', $saleId, $user['id']);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_column();
    $stmt->close();
    if (!$exists) {
        respondJson(404, ['message' => 'Transaksi tidak ditemukan atau tidak menunggu pembayaran.']);
    }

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
