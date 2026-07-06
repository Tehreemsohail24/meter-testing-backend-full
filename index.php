<?php
/**
 * =============================================================================
 * FILE: index.php
 * PURPOSE: Root entry point. Serves as Railway's health-check target and a
 *          simple landing page describing available endpoints.
 * =============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

apply_cors_headers();

// If the client explicitly asks for JSON, respond with a machine-readable
// status payload (handy for uptime monitors / Railway health checks).
$acceptsJson = isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json');

if ($acceptsJson) {
    $dbStatus = 'unknown';
    try {
        get_db_connection();
        $dbStatus = 'connected';
    } catch (Throwable $e) {
        $dbStatus = 'unavailable';
    }

    send_json([
        'success'   => true,
        'service'   => 'MNT Meter Testing API',
        'status'    => 'ok',
        'database'  => $dbStatus,
        'timestamp' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        'endpoints' => [
            'POST /api/login.php' => 'Authenticate and receive a bearer token',
            'POST /api/logout.php' => 'Revoke the current bearer token (Authorization: Bearer <token> required)',
            'GET  /api/data.php'   => 'List meters (Authorization: Bearer <token> required)',
            'POST /api/data.php'   => 'Create a meter (Authorization: Bearer <token> required)',
            'PUT  /api/data.php?id=' => 'Update a meter (Authorization: Bearer <token> required)',
            'DELETE /api/data.php?id=' => 'Delete a meter (Authorization: Bearer <token> required)',
            'GET  /api/inspection.php?reference_number=' => 'Auto-fetch consumer/meter data (Authorization: Bearer <token> required)',
            'GET  /api/inspection.php' => 'List my submitted inspections (Authorization: Bearer <token> required)',
            'POST /api/inspection.php' => 'Submit a completed inspection (Authorization: Bearer <token> required)',
            'GET  /api/config.php' => 'Fetch inspection form dropdown options (public)',
        ],
    ], 200);
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>MNT Meter Testing API</title>
    <style>
        body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; max-width: 720px; margin: 60px auto; color: #1a1a2e; padding: 0 20px; }
        h1 { font-size: 1.5rem; }
        code { background: #f0f0f5; padding: 2px 6px; border-radius: 4px; }
        .status { display: inline-block; padding: 4px 10px; border-radius: 12px; background: #16a34a; color: #fff; font-size: 0.85rem; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        td, th { text-align: left; padding: 8px; border-bottom: 1px solid #eee; font-size: 0.9rem; }
    </style>
</head>
<body>
    <h1>MNT — Meter Testing API <span class="status">Running</span></h1>
    <p>This is the backend REST API for the MNT field inspection application.</p>
    <table>
        <tr><th>Method</th><th>Endpoint</th><th>Description</th></tr>
        <tr><td>POST</td><td><code>/api/login.php</code></td><td>Authenticate and receive a bearer token</td></tr>
        <tr><td>POST</td><td><code>/api/logout.php</code></td><td>Revoke the current bearer token</td></tr>
        <tr><td>GET</td><td><code>/api/data.php</code></td><td>List meters (requires bearer token)</td></tr>
        <tr><td>POST</td><td><code>/api/data.php</code></td><td>Create a meter (requires bearer token)</td></tr>
        <tr><td>PUT</td><td><code>/api/data.php?id=</code></td><td>Update a meter (requires bearer token)</td></tr>
        <tr><td>DELETE</td><td><code>/api/data.php?id=</code></td><td>Delete a meter (requires bearer token)</td></tr>
        <tr><td>GET</td><td><code>/api/inspection.php?reference_number=</code></td><td>Auto-fetch consumer/meter data (requires bearer token)</td></tr>
        <tr><td>POST</td><td><code>/api/inspection.php</code></td><td>Submit an inspection (requires bearer token)</td></tr>
        <tr><td>GET</td><td><code>/api/config.php</code></td><td>Fetch inspection form dropdown options (public)</td></tr>
    </table>
</body>
</html>
