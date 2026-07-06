<?php
/**
 * =============================================================================
 * FILE: api/logout.php
 * PURPOSE: Revokes the caller's current session by deleting its token_hash
 *          row from user_sessions. Once deleted, the token immediately stops
 *          working on api/data.php (or any other protected endpoint).
 *
 * REQUEST:  POST /api/logout.php
 *           Header: Authorization: Bearer <token>
 *           (no body required)
 *
 * RESPONSE (200):
 *           { "success": true, "message": "Logged out successfully." }
 * =============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

apply_cors_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_error('Method not allowed. Use POST.', 405);
}

$token = get_bearer_token();
if ($token === null || $token === '') {
    send_error('Unauthorized. A valid bearer token is required.', 401);
}

$tokenHash = hash('sha256', $token);

try {
    $pdo = get_db_connection();

    $stmt = $pdo->prepare('DELETE FROM user_sessions WHERE token_hash = :token_hash');
    $stmt->execute(['token_hash' => $tokenHash]);

    // Whether or not a row actually matched, the token is no longer valid
    // afterwards — treat both cases as a successful logout so a client
    // retrying a logout call (e.g. after a flaky connection) doesn't see
    // a confusing error.
    send_json([
        'success' => true,
        'message' => 'Logged out successfully.',
    ], 200);

} catch (Throwable $e) {
    error_log('[LOGOUT ERROR] ' . $e->getMessage());
    send_error('An unexpected error occurred. Please try again.', 500);
}
