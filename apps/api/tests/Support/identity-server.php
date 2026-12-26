<?php

// Answers logins for AccessTokenConcurrencyTest, run with "php -S". Notes each one, and takes long enough to overlap.

file_put_contents((string) getenv('LOGIN_LOG'), "login\n", FILE_APPEND | LOCK_EX);
usleep(300_000);
header('Content-Type: application/json');
echo json_encode(['access_token' => 'token-'.bin2hex(random_bytes(8)), 'token_type' => 'Bearer', 'expires_in' => 3600]);
