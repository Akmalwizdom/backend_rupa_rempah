<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_helpers.php';

$method = $_SERVER['REQUEST_METHOD'];
if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
    requireAdmin($conn);
}

switch ($method) {
    case 'GET':
        $sql = 'SELECT id, name, category, description, price, image_path, accent FROM products ORDER BY id DESC';
        $result = $conn->query($sql);
        $items = [];
        while ($row = $result->fetch_assoc()) {
            $row['id'] = (int) $row['id'];
            $row['price'] = (int) $row['price'];
            $row['accent'] = (int) $row['accent'];
            $items[] = $row;
        }
        echo json_encode(['status' => 'ok', 'data' => $items]);
        break;

    case 'POST':
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $name = trim($input['name'] ?? '');
        $category = trim($input['category'] ?? '');
        $description = trim($input['description'] ?? '');
        $price = (int) ($input['price'] ?? 0);
        $imagePath = trim($input['image_path'] ?? '');
        $accent = (int) ($input['accent'] ?? 4286274870);

        if ($name === '' || $category === '' || $price <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'name, category, dan price wajib diisi']);
            break;
        }

        $stmt = $conn->prepare('INSERT INTO products (name, category, description, price, image_path, accent) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('sssisi', $name, $category, $description, $price, $imagePath, $accent);
        if ($stmt->execute()) {
            http_response_code(201);
            echo json_encode(['status' => 'ok', 'id' => $conn->insert_id]);
        } else {
            error_log('products API query failed: ' . $stmt->error);
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Operasi produk gagal diproses.']);
        }
        $stmt->close();
        break;

    case 'PUT':
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        $name = trim($input['name'] ?? '');
        $category = trim($input['category'] ?? '');
        $description = trim($input['description'] ?? '');
        $price = (int) ($input['price'] ?? 0);
        $imagePath = trim($input['image_path'] ?? '');
        $accent = (int) ($input['accent'] ?? 4286274870);

        if ($id <= 0 || $name === '' || $category === '' || $price <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'id, name, category, dan price wajib diisi']);
            break;
        }

        $stmt = $conn->prepare('UPDATE products SET name = ?, category = ?, description = ?, price = ?, image_path = ?, accent = ? WHERE id = ?');
        $stmt->bind_param('sssisii', $name, $category, $description, $price, $imagePath, $accent, $id);
        if ($stmt->execute()) {
            echo json_encode(['status' => 'ok', 'affected' => $stmt->affected_rows]);
        } else {
            error_log('products API query failed: ' . $stmt->error);
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Operasi produk gagal diproses.']);
        }
        $stmt->close();
        break;

    case 'DELETE':
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int) ($_GET['id'] ?? ($input['id'] ?? 0));
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'id wajib diisi']);
            break;
        }

        $stmt = $conn->prepare('DELETE FROM products WHERE id = ?');
        $stmt->bind_param('i', $id);
        if ($stmt->execute()) {
            echo json_encode(['status' => 'ok', 'affected' => $stmt->affected_rows]);
        } else {
            error_log('products API query failed: ' . $stmt->error);
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Operasi produk gagal diproses.']);
        }
        $stmt->close();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
}

$conn->close();
