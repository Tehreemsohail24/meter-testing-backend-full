<?php
/**
 * =============================================================================
 * FILE: api/login.php
 * PURPOSE: Authenticates a user against the `users` table and issues a
 *          bearer token (stored server-side only as a SHA-256 hash).
 *
 * REQUEST:  POST /api/login.php
 *           { "username": "g.mustafa", "password": "Test@1234" }
 *
 * RESPONSE (200): matches the Flutter app's UserModel.fromJson() contract
 *           {
 *             "success": true,
 *             "employee_id": "EMP-1042",
 *             "full_name": "Ghulam Mustafa",
 *             "username": "g.mustafa",
 *             "role_code": "MT",
 *             "scope_code": "SUB_DIVISION",
 *             "scope_name": "Multan North Sub-Division",
 *             "token": "…64 hex chars…",
 *             "is_first_login": false,
 *             "contact_masked": "03**-***-7892"
 *           }
 * =============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

apply_cors_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_error('Method not allowed. Use POST.', 405);
}

$body     = read_json_body();
$username = isset($body['username']) ? trim((string) $body['username']) : '';
$password = isset($body['password']) ? (string) $body['password'] : '';

if ($username === '' || $password === '') {
    send_error('Both "username" and "password" are required.', 400);
}

// Basic throttling guard: cap absurdly long input to avoid abuse of bcrypt cost.
if (strlen($username) > 100 || strlen($password) > 255) {
    send_error('Invalid credentials.', 400);
}

try {
    $pdo = get_db_connection();

    $stmt = $pdo->prepare(
        'SELECT id, employee_id, full_name, username, password_hash,
                role_code, scope_code, scope_name, contact_masked,
                is_first_login, is_active
         FROM users
         WHERE username = :username
         LIMIT 1'
    );
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch();

    // Deliberately generic error message — never reveal whether the
    // username exists or the password was wrong (prevents user enumeration).
    if (!$user || !password_verify($password, $user['password_hash'])) {
        send_error('Invalid username or password.', 401);
    }

    if ((int) $user['is_active'] !== 1) {
        send_error('This account has been deactivated. Contact your administrator.', 403);
    }

    // --- Issue a new bearer token ------------------------------------------
    $token     = bin2hex(random_bytes(32));   // 64-character random token
    $tokenHash = hash('sha256', $token);
    $expiresAt = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');

    $insertSession = $pdo->prepare(
        'INSERT INTO user_sessions (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, :expires_at)'
    );
    $insertSession->execute([
        'user_id'    => $user['id'],
        'token_hash' => $tokenHash,
        'expires_at' => $expiresAt,
    ]);

    // Opportunistically clear this user's expired sessions to keep the table tidy.
    $cleanup = $pdo->prepare(
        'DELETE FROM user_sessions WHERE user_id = :user_id AND expires_at <= NOW()'
    );
    $cleanup->execute(['user_id' => $user['id']]);

    // Update last login timestamp.
    $touch = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
    $touch->execute(['id' => $user['id']]);

    send_json([
        'success'         => true,
        'employee_id'     => $user['employee_id'],
        'full_name'       => $user['full_name'],
        'username'        => $user['username'],
        'role_code'       => $user['role_code'],
        'scope_code'      => $user['scope_code'],
        'scope_name'      => $user['scope_name'],
        'token'           => $token,
        'is_first_login'  => (bool) $user['is_first_login'],
        'contact_masked'  => $user['contact_masked'],
    ], 200);

} catch (Throwable $e) {
    error_log('[LOGIN ERROR] ' . $e->getMessage());
    send_error('An unexpected error occurred. Please try again.', 500);
}
