<?php
require_once __DIR__ . '/auth_helpers.php';

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST' && $action === 'register') {
    $input = requestBody();
    $fullName = trim((string) ($input['full_name'] ?? ''));
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    if (
        $fullName === '' || mb_strlen($fullName) > 120 ||
        !preg_match('/^[A-Za-z0-9_.-]{3,60}$/', $username) ||
        strlen($password) < 10 || strlen($password) > 200
    ) {
        respondJson(400, ['message' => 'Isi nama, username 3-60 karakter, dan password minimal 10 karakter.']);
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare(
        "INSERT INTO users (full_name, username, password_hash) VALUES (?, ?, ?)"
    );
    $stmt->bind_param('sss', $fullName, $username, $passwordHash);
    if (!$stmt->execute()) {
        $duplicate = $stmt->errno === 1062;
        $stmt->close();
        respondJson($duplicate ? 409 : 500, [
            'message' => $duplicate ? 'Username sudah digunakan.' : 'Akun gagal dibuat.',
        ]);
    }
    $userId = (int) $conn->insert_id;
    $stmt->close();

    $session = issueSession($conn, $userId);
    $stmt = $conn->prepare(
        'SELECT id, full_name, username, email, role, provider FROM users WHERE id = ?'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    respondJson(201, ['user' => userResponse($user), 'session' => $session]);
}

if ($method === 'POST' && $action === 'login') {
    $input = requestBody();
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    $rateLimitKey = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '|' . strtolower($username));
    $rateLimitFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rupa_rempah_login_' . $rateLimitKey . '.json';
    $now = time();
    $windowSeconds = 300;
    $maxAttempts = 5;
    $attempts = [];
    if (is_file($rateLimitFile)) {
        $decoded = json_decode((string) file_get_contents($rateLimitFile), true);
        if (is_array($decoded)) {
            $attempts = array_values(array_filter(
                $decoded,
                static fn($ts) => is_int($ts) && ($now - $ts) < $windowSeconds
            ));
        }
    }
    if (count($attempts) >= $maxAttempts) {
        header('Retry-After: ' . $windowSeconds);
        respondJson(429, ['message' => 'Terlalu banyak percobaan masuk. Coba lagi dalam beberapa menit.']);
    }

    $stmt = $conn->prepare(
        'SELECT id, full_name, username, email, role, provider, password_hash, is_active
         FROM users WHERE username = ? LIMIT 1'
    );
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (
        !$user || !(int) $user['is_active'] ||
        !$user['password_hash'] ||
        !password_verify($password, $user['password_hash'])
    ) {
        $attempts[] = $now;
        @file_put_contents($rateLimitFile, json_encode($attempts), LOCK_EX);
        respondJson(401, ['message' => 'Username atau password tidak sesuai.']);
    }

    if (is_file($rateLimitFile)) {
        @unlink($rateLimitFile);
    }

    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $stmt->bind_param('si', $newHash, $user['id']);
        $stmt->execute();
        $stmt->close();
    }
    $session = issueSession($conn, (int) $user['id']);
    respondJson(200, ['user' => userResponse($user), 'session' => $session]);
}

if ($method === 'POST' && $action === 'social') {
    $localSecretsPath = __DIR__ . '/local_secrets.php';
    $localSecrets = is_file($localSecretsPath) ? require $localSecretsPath : [];
    $apiKey = trim(
        (string) (getenv('FIREBASE_WEB_API_KEY') ?: ($localSecrets['FIREBASE_WEB_API_KEY'] ?? ''))
    );
    $idToken = trim((string) (requestBody()['id_token'] ?? ''));
    if ($apiKey === '' || $idToken === '') {
        respondJson(503, ['message' => 'Login Google/Facebook belum dikonfigurasi di Firebase.']);
    }

    $ch = curl_init('https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode($apiKey));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['idToken' => $idToken]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 12,
    ]);
    $responseBody = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $identityResponse = is_string($responseBody) ? json_decode($responseBody, true) : null;
    $identity = $identityResponse['users'][0] ?? null;
    if (
        $status !== 200 || !is_array($identity) ||
        !is_string($identity['localId'] ?? null)
    ) {
        respondJson(401, ['message' => 'Identitas Firebase tidak valid.']);
    }

    $providerInfo = is_array($identity['providerUserInfo'] ?? null)
        ? $identity['providerUserInfo']
        : [];
    $provider = null;
    foreach ($providerInfo as $entry) {
        $providerId = $entry['providerId'] ?? '';
        if ($providerId === 'google.com' || $providerId === 'facebook.com') {
            $provider = $providerId === 'google.com' ? 'google' : 'facebook';
            break;
        }
    }
    if ($provider === null) {
        respondJson(403, ['message' => 'Hanya login Google atau Facebook yang diperbolehkan.']);
    }

    $providerUid = $identity['localId'];
    $emailValue = strtolower(trim((string) ($identity['email'] ?? '')));
    $email = filter_var($emailValue, FILTER_VALIDATE_EMAIL) ? $emailValue : null;
    $fullName = trim((string) ($identity['displayName'] ?? ''));
    if ($fullName === '') {
        $fullName = $email ?? ucfirst($provider) . ' user';
    }
    $stmt = $conn->prepare(
        'SELECT id, full_name, username, email, role, provider
         FROM users WHERE provider = ? AND provider_uid = ? LIMIT 1'
    );
    $stmt->bind_param('ss', $provider, $providerUid);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) {
        $usernameBase = preg_replace(
            '/[^A-Za-z0-9_.-]/',
            '_',
            $email === null ? $provider : (strstr($email, '@', true) ?: $provider)
        );
        $username = mb_substr($usernameBase, 0, 45) . '_' . substr(hash('sha256', $provider . ':' . $providerUid), 0, 10);
        $stmt = $conn->prepare(
            'INSERT INTO users (full_name, username, email, provider, provider_uid)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('sssss', $fullName, $username, $email, $provider, $providerUid);
        if (!$stmt->execute()) {
            $stmt->close();
            respondJson(500, ['message' => 'Akun sosial gagal disimpan.']);
        }
        $userId = (int) $conn->insert_id;
        $stmt->close();
        $stmt = $conn->prepare(
            'SELECT id, full_name, username, email, role, provider FROM users WHERE id = ?'
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    $session = issueSession($conn, (int) $user['id']);
    respondJson(200, ['user' => userResponse($user), 'session' => $session]);
}

if ($method === 'GET' && $action === 'me') {
    $user = requireUser($conn);
    unset($user['token_hash']);
    respondJson(200, ['user' => userResponse($user)]);
}

if ($method === 'PUT' && $action === 'account') {
    $user = requireUser($conn);
    $input = requestBody();
    $fullName = trim((string) ($input['full_name'] ?? ''));
    $username = trim((string) ($input['username'] ?? ''));
    $currentPassword = (string) ($input['current_password'] ?? '');
    $newPassword = (string) ($input['new_password'] ?? '');

    if ($fullName === '' || mb_strlen($fullName) > 120 ||
        !preg_match('/^[A-Za-z0-9_.-]{3,60}$/', $username)) {
        respondJson(400, ['message' => 'Nama dan username tidak valid.']);
    }
    if ($newPassword !== '' && strlen($newPassword) < 10) {
        respondJson(400, ['message' => 'Password baru minimal 10 karakter.']);
    }
    if ($newPassword !== '') {
        $stmt = $conn->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->bind_param('i', $user['id']);
        $stmt->execute();
        $passwordHash = $stmt->get_result()->fetch_column();
        $stmt->close();
        if ($passwordHash && !password_verify($currentPassword, $passwordHash)) {
            respondJson(401, ['message' => 'Password saat ini tidak sesuai.']);
        }
    }

    $stmt = $conn->prepare(
        'UPDATE users SET full_name = ?, username = ?, password_hash = COALESCE(?, password_hash)
         WHERE id = ?'
    );
    $newHash = $newPassword === '' ? null : password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt->bind_param('sssi', $fullName, $username, $newHash, $user['id']);
    if (!$stmt->execute()) {
        $duplicate = $stmt->errno === 1062;
        $stmt->close();
        respondJson($duplicate ? 409 : 500, [
            'message' => $duplicate ? 'Username sudah digunakan.' : 'Data akun gagal diperbarui.',
        ]);
    }
    $stmt->close();
    if ($newPassword !== '') {
        $stmt = $conn->prepare(
            'DELETE FROM auth_tokens WHERE user_id = ? AND token_hash <> ?'
        );
        $stmt->bind_param('is', $user['id'], $user['token_hash']);
        $stmt->execute();
        $stmt->close();
    }
    $stmt = $conn->prepare(
        'SELECT id, full_name, username, email, role, provider FROM users WHERE id = ?'
    );
    $stmt->bind_param('i', $user['id']);
    $stmt->execute();
    $updated = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    respondJson(200, ['user' => userResponse($updated)]);
}

if ($method === 'POST' && $action === 'logout') {
    $user = requireUser($conn);
    $stmt = $conn->prepare('DELETE FROM auth_tokens WHERE token_hash = ?');
    $stmt->bind_param('s', $user['token_hash']);
    $stmt->execute();
    $stmt->close();
    respondJson(200, ['status' => 'ok']);
}

respondJson(404, ['message' => 'Endpoint autentikasi tidak ditemukan.']);
