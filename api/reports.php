<?php
require_once __DIR__ . '/auth_helpers.php';
requireAdmin($conn);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respondJson(405, ['message' => 'Metode tidak diizinkan.']);
}

$from = trim((string) ($_GET['from'] ?? ''));
$to = trim((string) ($_GET['to'] ?? ''));
$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
if (!preg_match($datePattern, $from) || !preg_match($datePattern, $to)) {
    respondJson(400, ['message' => 'Tanggal awal dan akhir wajib menggunakan format YYYY-MM-DD.']);
}
$fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
$fromErrors = DateTimeImmutable::getLastErrors();
$toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
$toErrors = DateTimeImmutable::getLastErrors();
if (
    !$fromDate || !$toDate ||
    ($fromErrors !== false && ($fromErrors['warning_count'] || $fromErrors['error_count'])) ||
    ($toErrors !== false && ($toErrors['warning_count'] || $toErrors['error_count']))
) {
    respondJson(400, ['message' => 'Tanggal laporan tidak valid.']);
}
if ($fromDate > $toDate) {
    respondJson(400, ['message' => 'Tanggal awal tidak boleh melewati tanggal akhir.']);
}

$stmt = $conn->prepare(
    "SELECT s.id, s.order_id, u.full_name AS customer_name, s.subtotal, s.shipping_cost,
            s.total, s.payment_method, s.payment_status, s.shipping_service,
            s.shipping_destination, s.created_at,
            i.product_name, i.unit_price, i.quantity
     FROM sales s
     JOIN users u ON u.id = s.user_id
     LEFT JOIN sale_items i ON i.sale_id = s.id
     WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
       AND s.payment_status IN ('settlement', 'capture', 'manual_paid')
     ORDER BY s.created_at DESC, i.id ASC"
);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
$result = $stmt->get_result();
$sales = [];
$gross = 0;
while ($row = $result->fetch_assoc()) {
    $id = (int) $row['id'];
    if (!isset($sales[$id])) {
        $sales[$id] = [
            'id' => $id,
            'order_id' => $row['order_id'],
            'customer_name' => $row['customer_name'],
            'subtotal' => (int) $row['subtotal'],
            'shipping_cost' => (int) $row['shipping_cost'],
            'total' => (int) $row['total'],
            'payment_method' => $row['payment_method'],
            'payment_status' => $row['payment_status'],
            'shipping_service' => $row['shipping_service'],
            'shipping_destination' => $row['shipping_destination'],
            'created_at' => $row['created_at'],
            'items' => [],
        ];
        $gross += (int) $row['total'];
    }
    if ($row['product_name'] !== null) {
        $sales[$id]['items'][] = [
            'name' => $row['product_name'],
            'price' => (int) $row['unit_price'],
            'quantity' => (int) $row['quantity'],
        ];
    }
}
$stmt->close();
respondJson(200, [
    'from' => $from,
    'to' => $to,
    'count' => count($sales),
    'total' => $gross,
    'data' => array_values($sales),
]);
