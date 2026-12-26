<?php

// Stands in for LHDN in the concurrency tests, run with "php -S". Notes each call, and takes long enough to overlap.

$isLogin = str_ends_with((string) $_SERVER['REQUEST_URI'], '/connect/token');
file_put_contents((string) getenv('LOGIN_LOG'), $isLogin ? "login\n" : "submit\n", FILE_APPEND | LOCK_EX);
usleep(300_000);
header('Content-Type: application/json');

if ($isLogin) {
    echo json_encode(['access_token' => 'token-'.bin2hex(random_bytes(8)), 'token_type' => 'Bearer', 'expires_in' => 3600]);
} else {
    $documents = json_decode((string) file_get_contents('php://input'), true)['documents'];
    http_response_code(202);
    echo json_encode([
        'submissionUid' => bin2hex(random_bytes(13)),
        'acceptedDocuments' => array_map(fn (array $document): array => [
            'uuid' => bin2hex(random_bytes(13)), 'invoiceCodeNumber' => $document['codeNumber'],
        ], $documents),
        'rejectedDocuments' => [],
    ]);
}
