<?php
/**
 * =============================================================================
 * FILE: config/database.php
 * PURPOSE: Central database connection (PDO) + shared API helper functions.
 *
 * All credentials are read exclusively from environment variables ($_ENV).
 * On Railway, set these under your service's "Variables" tab (or link the
 * MySQL plugin, which auto-injects MYSQL* vars — see .env.example for names
 * to map them to).
 *
 * This file is included by every API endpoint (api/login.php, api/data.php)
 * and is safe to include multiple times (guarded by function_exists checks).
 * =============================================================================
 */

declare(strict_types=1);

// -----------------------------------------------------------------------------
// Environment bootstrap
// -----------------------------------------------------------------------------
// Railway injects environment variables directly into the process environment.
// For local development, a lightweight .env loader is included below so a
// plain ".env" file (copied from .env.example) works without extra packages.
// -----------------------------------------------------------------------------

if (!function_exists('load_env_file')) {
    function load_env_file(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);
            $value = trim($value, "\"'");

            if ($key === '') {
                continue;
            }

            // Do not override variables already set by the real environment
            // (Railway's injected variables always win).
            if (getenv($key) === false) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
            }
        }
    }
}

// Only attempt to load a local .env file if one exists (Railway won't have one).
load_env_file(__DIR__ . '/../.env');

if (!function_exists('env_get')) {
    /**
     * Reads an environment variable, checking $_ENV, $_SERVER, then getenv()
     * (different SAPIs / hosts populate these differently).
     */
    function env_get(string $key, ?string $default = null): ?string
    {
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string) $_SERVER[$key];
        }
        $value = getenv($key);
        return $value === false || $value === '' ? $default : $value;
    }
}

// -----------------------------------------------------------------------------
// PDO connection
// -----------------------------------------------------------------------------

if (!function_exists('get_db_connection')) {
    /**
     * Returns a shared PDO connection, created lazily on first call.
     * Throws a RuntimeException (caught by callers) if the connection fails.
     */
    function get_db_connection(): PDO
    {
        static $pdo = null;

        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $host     = env_get('DB_HOST', '127.0.0.1');
        $port     = env_get('DB_PORT', '3306');
        $database = env_get('DB_DATABASE', 'railway');
        $user     = env_get('DB_USER', 'root');
        $password = env_get('DB_PASSWORD', '');

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $host,
            $port,
            $database
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
        ];

        try {
            $pdo = new PDO($dsn, $user, $password, $options);
        } catch (PDOException $e) {
            // Never leak DSN/credentials to the client. Log server-side only.
            error_log('[DB CONNECTION ERROR] ' . $e->getMessage());
            throw new RuntimeException('Database connection failed.');
        }

        return $pdo;
    }
}

// -----------------------------------------------------------------------------
// CORS handling
// -----------------------------------------------------------------------------

if (!function_exists('apply_cors_headers')) {
    /**
     * Applies CORS headers so the Flutter app (web/mobile) can call this API
     * from a different origin. Handles the OPTIONS preflight request too.
     */
    function apply_cors_headers(): void
    {
        $allowedOrigin = env_get('CORS_ALLOWED_ORIGIN', '*');

        header("Access-Control-Allow-Origin: {$allowedOrigin}");
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Max-Age: 86400');

        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}

// -----------------------------------------------------------------------------
// JSON response helpers
// -----------------------------------------------------------------------------

if (!function_exists('send_json')) {
    /**
     * Emits a JSON response with the given HTTP status code and terminates
     * the script. Every endpoint should funnel its output through this.
     */
    function send_json(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('send_error')) {
    function send_error(string $message, int $statusCode = 400): void
    {
        send_json([
            'success' => false,
            'error'   => $message,
        ], $statusCode);
    }
}

if (!function_exists('read_json_body')) {
    /**
     * Reads and decodes the raw JSON request body into an associative array.
     * Returns an empty array if the body is missing or malformed.
     */
    function read_json_body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}

// -----------------------------------------------------------------------------
// Bearer token authentication (used by protected endpoints e.g. api/data.php)
// -----------------------------------------------------------------------------

if (!function_exists('get_bearer_token')) {
    function get_bearer_token(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? null;

        if ($header === null && function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            foreach ($headers as $key => $value) {
                if (strtolower($key) === 'authorization') {
                    $header = $value;
                    break;
                }
            }
        }

        if ($header === null || !preg_match('/Bearer\s+(\S+)/i', $header, $matches)) {
            return null;
        }

        return $matches[1];
    }
}

if (!function_exists('authenticate_request')) {
    /**
     * Validates the Authorization: Bearer <token> header against the
     * user_sessions table. Returns the authenticated user row (array) on
     * success, or null if the token is missing, invalid, or expired.
     *
     * The raw token is never stored — only its SHA-256 hash — so a leaked
     * database cannot be used to impersonate active sessions.
     */
    function authenticate_request(): ?array
    {
        $token = get_bearer_token();
        if ($token === null || $token === '') {
            return null;
        }

        $tokenHash = hash('sha256', $token);

        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare(
                'SELECT u.id, u.employee_id, u.full_name, u.username,
                        u.role_code, u.scope_code, u.scope_name
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.token_hash = :token_hash
                   AND s.expires_at > NOW()
                   AND u.is_active = 1
                 LIMIT 1'
            );
            $stmt->execute(['token_hash' => $tokenHash]);
            $user = $stmt->fetch();

            return $user ?: null;
        } catch (Throwable $e) {
            error_log('[AUTH ERROR] ' . $e->getMessage());
            return null;
        }
    }
}
