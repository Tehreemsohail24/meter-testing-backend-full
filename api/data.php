<?php
/**
 * =============================================================================
 * FILE: api/data.php
 * PURPOSE: Protected sample CRUD endpoint over the `meters` table.
 *          Requires a valid bearer token obtained from api/login.php.
 *
 * REQUEST HEADER (all methods): Authorization: Bearer <token>
 *
 * GET    /api/data.php              -> list meters (optional ?status=, ?search=, ?page=, ?limit=)
 * GET    /api/data.php?id=123       -> fetch a single meter
 * POST   /api/data.php              -> create a meter
 *          { "meter_number": "...", "reference_no": "...", "consumer_name": "...",
 *            "address": "...", "sub_division": "...", "status": "PENDING" }
 * PUT    /api/data.php?id=123       -> update a meter (any subset of the fields above)
 * DELETE /api/data.php?id=123       -> delete a meter
 * =============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

apply_cors_headers();

// -----------------------------------------------------------------------------
// Authenticate every request before touching any data.
// -----------------------------------------------------------------------------
$currentUser = authenticate_request();
if ($currentUser === null) {
    send_error('Unauthorized. A valid bearer token is required.', 401);
}

$pdo    = get_db_connection();
$method = $_SERVER['REQUEST_METHOD'];

const ALLOWED_STATUSES = ['PENDING', 'PASSED', 'FAILED', 'FLAGGED'];

try {
    switch ($method) {

        // ---------------------------------------------------------------
        // GET — list meters, or fetch a single meter by ?id=
        // ---------------------------------------------------------------
        case 'GET':
            if (isset($_GET['id'])) {
                $id = (int) $_GET['id'];
                $stmt = $pdo->prepare('SELECT * FROM meters WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => $id]);
                $meter = $stmt->fetch();

                if (!$meter) {
                    send_error('Meter not found.', 404);
                }

                send_json(['success' => true, 'data' => $meter], 200);
            }

            // Pagination
            $page  = isset($_GET['page'])  ? max(1, (int) $_GET['page'])        : 1;
            $limit = isset($_GET['limit']) ? min(100, max(1, (int) $_GET['limit'])) : 20;
            $offset = ($page - 1) * $limit;

            $where  = [];
            $params = [];

            if (!empty($_GET['status'])) {
                $status = strtoupper((string) $_GET['status']);
                if (in_array($status, ALLOWED_STATUSES, true)) {
                    $where[] = 'status = :status';
                    $params['status'] = $status;
                }
            }

            if (!empty($_GET['search'])) {
                // Note: PDO::ATTR_EMULATE_PREPARES is disabled, and MySQL's native
                // prepared statements do not allow the same named placeholder to
                // repeat, so each occurrence gets its own bound parameter.
                $where[] = '(meter_number LIKE :search1 OR reference_no LIKE :search2 OR consumer_name LIKE :search3)';
                $searchTerm = '%' . $_GET['search'] . '%';
                $params['search1'] = $searchTerm;
                $params['search2'] = $searchTerm;
                $params['search3'] = $searchTerm;
            }

            $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            // Total count for pagination metadata.
            $countStmt = $pdo->prepare("SELECT COUNT(*) AS total FROM meters {$whereSql}");
            $countStmt->execute($params);
            $total = (int) $countStmt->fetch()['total'];

            $listStmt = $pdo->prepare(
                "SELECT * FROM meters {$whereSql}
                 ORDER BY created_at DESC
                 LIMIT :limit OFFSET :offset"
            );
            foreach ($params as $key => $value) {
                $listStmt->bindValue(':' . $key, $value);
            }
            $listStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $listStmt->execute();
            $meters = $listStmt->fetchAll();

            send_json([
                'success'    => true,
                'data'       => $meters,
                'pagination' => [
                    'page'        => $page,
                    'limit'       => $limit,
                    'total'       => $total,
                    'total_pages' => (int) ceil($total / $limit),
                ],
            ], 200);
            break;

        // ---------------------------------------------------------------
        // POST — create a new meter record
        // ---------------------------------------------------------------
        case 'POST':
            $body = read_json_body();

            $required = ['meter_number', 'reference_no', 'consumer_name', 'consumer_account', 'address', 'tariff_category', 'sanctioned_load', 'sub_division'];
            foreach ($required as $field) {
                if (empty($body[$field])) {
                    send_error("Field \"{$field}\" is required.", 400);
                }
            }

            $status = strtoupper((string) ($body['status'] ?? 'PENDING'));
            if (!in_array($status, ALLOWED_STATUSES, true)) {
                send_error('Invalid status value.', 400);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO meters
                    (meter_number, reference_no, consumer_name, consumer_account, address, tariff_category, sanctioned_load, sub_division, status, created_by)
                 VALUES
                    (:meter_number, :reference_no, :consumer_name, :consumer_account, :address, :tariff_category, :sanctioned_load, :sub_division, :status, :created_by)'
            );

            try {
                $stmt->execute([
                    'meter_number'     => trim((string) $body['meter_number']),
                    'reference_no'     => trim((string) $body['reference_no']),
                    'consumer_name'    => trim((string) $body['consumer_name']),
                    'consumer_account' => trim((string) $body['consumer_account']),
                    'address'          => trim((string) $body['address']),
                    'tariff_category'  => trim((string) $body['tariff_category']),
                    'sanctioned_load'  => trim((string) $body['sanctioned_load']),
                    'sub_division'     => trim((string) $body['sub_division']),
                    'status'           => $status,
                    'created_by'       => $currentUser['id'],
                ]);
            } catch (PDOException $e) {
                if ((int) $e->getCode() === 23000) {
                    send_error('A meter with this meter_number or reference_no already exists.', 409);
                }
                throw $e;
            }

            $newId = (int) $pdo->lastInsertId();
            $fetch = $pdo->prepare('SELECT * FROM meters WHERE id = :id');
            $fetch->execute(['id' => $newId]);

            send_json(['success' => true, 'data' => $fetch->fetch()], 201);
            break;

        // ---------------------------------------------------------------
        // PUT — update an existing meter record
        // ---------------------------------------------------------------
        case 'PUT':
            if (!isset($_GET['id'])) {
                send_error('A meter "id" query parameter is required.', 400);
            }
            $id = (int) $_GET['id'];

            $exists = $pdo->prepare('SELECT id FROM meters WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetch()) {
                send_error('Meter not found.', 404);
            }

            $body = read_json_body();
            $updatable = ['meter_number', 'reference_no', 'consumer_name', 'consumer_account', 'address', 'tariff_category', 'sanctioned_load', 'sub_division', 'status'];
            $setClauses = [];
            $params = ['id' => $id];

            foreach ($updatable as $field) {
                if (array_key_exists($field, $body)) {
                    if ($field === 'status') {
                        $status = strtoupper((string) $body['status']);
                        if (!in_array($status, ALLOWED_STATUSES, true)) {
                            send_error('Invalid status value.', 400);
                        }
                        $setClauses[] = 'status = :status';
                        $params['status'] = $status;
                        $setClauses[] = 'last_inspected_at = NOW()';
                    } else {
                        $setClauses[] = "{$field} = :{$field}";
                        $params[$field] = trim((string) $body[$field]);
                    }
                }
            }

            if (empty($setClauses)) {
                send_error('No updatable fields were provided.', 400);
            }

            $sql = 'UPDATE meters SET ' . implode(', ', $setClauses) . ' WHERE id = :id';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $fetch = $pdo->prepare('SELECT * FROM meters WHERE id = :id');
            $fetch->execute(['id' => $id]);

            send_json(['success' => true, 'data' => $fetch->fetch()], 200);
            break;

        // ---------------------------------------------------------------
        // DELETE — remove a meter record
        // ---------------------------------------------------------------
        case 'DELETE':
            if (!isset($_GET['id'])) {
                send_error('A meter "id" query parameter is required.', 400);
            }
            $id = (int) $_GET['id'];

            $stmt = $pdo->prepare('DELETE FROM meters WHERE id = :id');
            $stmt->execute(['id' => $id]);

            if ($stmt->rowCount() === 0) {
                send_error('Meter not found.', 404);
            }

            send_json(['success' => true, 'message' => 'Meter deleted.'], 200);
            break;

        default:
            send_error('Method not allowed.', 405);
    }
} catch (Throwable $e) {
    error_log('[DATA ENDPOINT ERROR] ' . $e->getMessage());
    send_error('An unexpected error occurred. Please try again.', 500);
}
