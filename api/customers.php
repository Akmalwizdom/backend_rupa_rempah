<?php
require_once __DIR__ . '/auth_helpers.php';
requireAdmin($conn);

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $result = $conn->query(
        "SELECT id, full_name, username, email, provider, is_active, created_at
         FROM users WHERE role = 'customer' ORDER BY created_at DESC LIMIT 500"
    );
    respondJson(200, ['data' => $result->fetch_all(MYSQLI_ASSOC)]);
}

if ($method === 'POST') {
    $input = requestBody();
    $name = trim((string) ($input['full_name'] ?? ''));
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]{3,60}$/', $username) || strlen($password) < 10) {
        respondJson(400, ['message' => 'Isi nama, username 3-60 karakter, dan password minimal 10 karakter.']);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare(
        "INSERT INTO users (full_name, username, password_hash, role)
         VALUES (?, ?, ?, 'customer')"
    );
    $stmt->bind_param('sss', $name, $username, $hash);
    if (!$stmt->execute()) {
        $duplicate = $stmt->errno === 1062;
        $stmt->close();
        respondJson($duplicate ? 409 : 500, [
            'message' => $duplicate ? 'Username sudah digunakan.' : 'Konsumen gagal dibuat.',
        ]);
    }
    $stmt->close();
    respondJson(201, ['status' => 'ok']);
}

if ($method === 'PUT') {
    $input = requestBody();
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    $name = trim((string) ($input['full_name'] ?? ''));
    $active = filter_var($input['is_active'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if (!$id || $name === '' || mb_strlen($name) > 120 || $active === null) {
        respondJson(400, ['message' => 'Data konsumen tidak valid.']);
    }
    $stmt = $conn->prepare(
        "UPDATE users SET full_name = ?, is_active = ?
         WHERE id = ? AND role = 'customer'"
    );
    $activeInt = (int) $active;
    $stmt->bind_param('sii', $name, $activeInt, $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    if (!$active) {
        $stmt = $conn->prepare('DELETE FROM auth_tokens WHERE user_id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
    }
    respondJson(200, ['status' => 'ok', 'affected' => $affected]);
}

if ($method === 'DELETE') {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id <= 0) {
        respondJson(400, ['message' => 'ID konsumen tidak valid.']);
    }
    $stmt = $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ? AND role = 'customer'");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    $stmt = $conn->prepare('DELETE FROM auth_tokens WHERE user_id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    respondJson(200, ['status' => 'ok', 'affected' => $affected]);
}

respondJson(405, ['message' => 'Metode tidak diizinkan.']);
