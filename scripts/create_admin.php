<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/config.php';

$fullName = trim((string) getenv('ADMIN_FULL_NAME'));
$username = trim((string) getenv('ADMIN_USERNAME'));
$password = (string) getenv('ADMIN_PASSWORD');
if (
    $fullName === '' ||
    mb_strlen($fullName) > 120 ||
    !preg_match('/^[A-Za-z0-9_.-]{3,60}$/', $username) ||
    strlen($password) < 10 ||
    strlen($password) > 200
) {
    fwrite(STDERR, "Set ADMIN_FULL_NAME, ADMIN_USERNAME, and a 10-200 character ADMIN_PASSWORD.\n");
    exit(2);
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $conn->prepare(
    "INSERT INTO users (full_name, username, password_hash, role)
     VALUES (?, ?, ?, 'admin')"
);
$stmt->bind_param('sss', $fullName, $username, $passwordHash);
if (!$stmt->execute()) {
    $duplicate = $stmt->errno === 1062;
    $stmt->close();
    fwrite(STDERR, $duplicate ? "Username already exists.\n" : "Admin account creation failed.\n");
    exit(1);
}
$stmt->close();
fwrite(STDOUT, "Admin account created. Keep the credentials in a password manager.\n");
