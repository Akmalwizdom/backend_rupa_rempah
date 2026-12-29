<?php
require_once __DIR__ . '/config.php';

http_response_code(200);
echo json_encode(['status' => 'ok']);
