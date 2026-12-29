<?php
require_once __DIR__ . '/config.php';

function respondJson(int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function requestBody(): array {
    $body = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($body)) {
        respondJson(400, ['message' => 'Body JSON tidak valid.']);
    }
    return $body;
}

function authorizationHeader(): string {
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        $value = $_SERVER[$key] ?? '';
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string) $key, 'Authorization') === 0 && is_string($value)) {
                return $value;
            }
        }
    }

    return '';
}

function issueSession(mysqli $conn, int $userId): array {
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expiresAt = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');
    $stmt = $conn->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)'
    );
    $stmt->bind_param('iss', $userId, $hash, $expiresAt);
    $stmt->execute();
    $stmt->close();

    return ['token' => $token, 'expires_at' => $expiresAt];
}

function currentUser(mysqli $conn): ?array {
    if (!preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/i', trim(authorizationHeader()), $matches)) {
        return null;
    }

    $hash = hash('sha256', $matches[1]);
    $stmt = $conn->prepare(
        'SELECT u.id, u.full_name, u.username, u.email, u.role, u.provider, t.token_hash
         FROM auth_tokens t
         JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.expires_at > NOW() AND u.is_active = 1
         LIMIT 1'
    );
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $user;
}

function requireUser(mysqli $conn): array {
    $user = currentUser($conn);
    if ($user === null) {
        respondJson(401, ['message' => 'Sesi tidak valid atau sudah berakhir. Silakan masuk kembali.']);
    }
    return $user;
}

function requireAdmin(mysqli $conn): array {
    $user = requireUser($conn);
    if ($user['role'] !== 'admin') {
        respondJson(403, ['message' => 'Akses khusus admin.']);
    }
    return $user;
}

function userResponse(array $user): array {
    return [
        'id' => (int) $user['id'],
        'full_name' => $user['full_name'],
        'username' => $user['username'],
        'email' => $user['email'],
        'role' => $user['role'],
        'provider' => $user['provider'],
    ];
}
