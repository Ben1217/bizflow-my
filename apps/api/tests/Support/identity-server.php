<?php

// Stands in for LHDN in the concurrency tests, run with "php -S". Notes each call, and takes long enough to overlap.

$isLogin = str_ends_with((string) $_SERVER['REQUEST_URI'], '/connect/token');
$isCheck = $_SERVER['REQUEST_METHOD'] === 'GET';
$isCancel = $_SERVER['REQUEST_METHOD'] === 'PUT';
$call = match (true) {
    $isLogin => "login\n",
    $isCancel => "cancel\n",
    $isCheck => "check\n",
    default => "submit\n",
};
file_put_contents((string) getenv('LOGIN_LOG'), $call, FILE_APPEND | LOCK_EX);
usleep(300_000);
header('Content-Type: application/json');

if ($isLogin) {
    echo json_encode(['access_token' => 'token-'.bin2hex(random_bytes(8)), 'token_type' => 'Bearer', 'expires_in' => 3600]);
} elseif ($isCancel) {
    echo json_encode(['status' => 'Cancelled']);
} elseif ($isCheck) {
    $path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (str_ends_with($path, '/details')) {
        // The reasons, which the app only asks for when a document is invalid.
        echo json_encode(['uuid' => basename(dirname($path)), 'status' => 'Invalid']);
        exit;
    }
    $submissionUid = basename($path);
    // A test chooses the result with the ID.
    $status = match (true) {
        str_starts_with($submissionUid, 'CANCELLED') => 'Cancelled',
        str_starts_with($submissionUid, 'INVALID') => 'Invalid',
        default => 'Valid',
    };
    echo json_encode(['overallStatus' => 'valid', 'documentSummary' => [['uuid' => "DOCUMENT-{$submissionUid}", 'status' => $status]]]);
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
