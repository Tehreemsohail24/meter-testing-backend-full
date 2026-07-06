<?php
/**
 * =============================================================================
 * FILE: api/inspection.php
 * PURPOSE: Backs the Flutter app's Smart Inspection Form —
 *          the "Auto-Fetch Data" lookup and the final form submission.
 *          Requires a valid bearer token (any authenticated role may use it).
 *
 * GET  /api/inspection.php?reference_number=REF-2025-00142
 *      -> looks up the meters table and returns a ConsumerFetchResult-shaped
 *         payload. 404 if the reference number doesn't exist.
 *
 * GET  /api/inspection.php
 *      -> lists inspections submitted by the current user (optional ?page=,
 *         ?limit=), for a future "my inspections" screen.
 *
 * POST /api/inspection.php
 *      -> creates an inspection record. Body shape matches
 *         InspectionSubmissionPayload.toJson() exactly:
 *         {
 *           "reference_number": "...",
 *           "meter_id": "...",
 *           "consumer_account": "...",
 *           "inspection_datetime": "2026-07-05T10:00:00.000",
 *           "readings": { "kwh": 0, "kvarh": 0, "mdi": 0 },
 *           "tou_readings": { "peak": null, "off_peak": null, "day": null, "night": null },
 *           "infrastructure": { "seal_condition": "INTACT", "ctpt_box_status": "SECURED" },
 *           "load_details": "..."
 *         }
 * =============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

apply_cors_headers();

$currentUser = authenticate_request();
if ($currentUser === null) {
    send_error('Unauthorized. A valid bearer token is required.', 401);
}

$pdo    = get_db_connection();
$method = $_SERVER['REQUEST_METHOD'];

const VALID_SEAL_CONDITIONS  = ['INTACT', 'BROKEN', 'TAMPERED', 'MISSING'];
const VALID_CTPT_BOX_STATUSES = ['SECURED', 'ACCESSIBLE', 'TAMPERED', 'DAMAGED'];

try {
    switch ($method) {

        // ---------------------------------------------------------------
        // GET — auto-fetch by reference_number, or list my inspections
        // ---------------------------------------------------------------
        case 'GET':
            if (!empty($_GET['reference_number'])) {
                $referenceNumber = trim((string) $_GET['reference_number']);

                $stmt = $pdo->prepare(
                    'SELECT meter_number, reference_no, consumer_name, consumer_account,
                            address, tariff_category, sanctioned_load
                     FROM meters
                     WHERE reference_no = :reference_no
                     LIMIT 1'
                );
                $stmt->execute(['reference_no' => $referenceNumber]);
                $meter = $stmt->fetch();

                if (!$meter) {
                    send_error('No record found for this reference number.', 404);
                }

                // Shaped to match ConsumerFetchResult.fromJson() exactly.
                send_json([
                    'success'          => true,
                    'meter_id'         => $meter['meter_number'],
                    'consumer_name'    => $meter['consumer_name'],
                    'consumer_address' => $meter['address'],
                    'consumer_account' => $meter['consumer_account'],
                    'tariff_category'  => $meter['tariff_category'],
                    'sanctioned_load'  => $meter['sanctioned_load'],
                ], 200);
            }

            // No reference_number given → list the current user's own
            // submitted inspections (paginated).
            $page  = isset($_GET['page'])  ? max(1, (int) $_GET['page'])            : 1;
            $limit = isset($_GET['limit']) ? min(100, max(1, (int) $_GET['limit'])) : 20;
            $offset = ($page - 1) * $limit;

            $countStmt = $pdo->prepare('SELECT COUNT(*) AS total FROM inspections WHERE submitted_by = :uid');
            $countStmt->execute(['uid' => $currentUser['id']]);
            $total = (int) $countStmt->fetch()['total'];

            $listStmt = $pdo->prepare(
                'SELECT * FROM inspections
                 WHERE submitted_by = :uid
                 ORDER BY created_at DESC
                 LIMIT :limit OFFSET :offset'
            );
            $listStmt->bindValue(':uid', $currentUser['id'], PDO::PARAM_INT);
            $listStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $listStmt->execute();

            send_json([
                'success'    => true,
                'data'       => $listStmt->fetchAll(),
                'pagination' => [
                    'page'        => $page,
                    'limit'       => $limit,
                    'total'       => $total,
                    'total_pages' => (int) ceil($total / $limit),
                ],
            ], 200);
            break;

        // ---------------------------------------------------------------
        // POST — submit a completed inspection
        // ---------------------------------------------------------------
        case 'POST':
            $body = read_json_body();

            $referenceNumber = trim((string) ($body['reference_number'] ?? ''));
            $meterNumber     = trim((string) ($body['meter_id'] ?? ''));
            $consumerAccount = trim((string) ($body['consumer_account'] ?? ''));
            $inspectionRaw   = (string) ($body['inspection_datetime'] ?? '');
            $readings        = is_array($body['readings'] ?? null) ? $body['readings'] : [];
            $touReadings     = is_array($body['tou_readings'] ?? null) ? $body['tou_readings'] : [];
            $infrastructure  = is_array($body['infrastructure'] ?? null) ? $body['infrastructure'] : [];
            $loadDetails     = isset($body['load_details']) ? (string) $body['load_details'] : null;

            if ($referenceNumber === '' || $meterNumber === '' || $consumerAccount === '') {
                send_error('reference_number, meter_id, and consumer_account are required.', 400);
            }

            if ($inspectionRaw === '') {
                send_error('inspection_datetime is required.', 400);
            }
            try {
                $inspectionDateTime = new DateTimeImmutable($inspectionRaw);
            } catch (Exception $e) {
                send_error('inspection_datetime must be a valid ISO 8601 date/time.', 400);
            }

            foreach (['kwh', 'kvarh', 'mdi'] as $field) {
                if (!isset($readings[$field]) || !is_numeric($readings[$field])) {
                    send_error("readings.{$field} is required and must be numeric.", 400);
                }
            }

            $sealCondition = strtoupper((string) ($infrastructure['seal_condition'] ?? ''));
            $ctptBoxStatus = strtoupper((string) ($infrastructure['ctpt_box_status'] ?? ''));

            if (!in_array($sealCondition, VALID_SEAL_CONDITIONS, true)) {
                send_error('infrastructure.seal_condition is missing or invalid.', 400);
            }
            if (!in_array($ctptBoxStatus, VALID_CTPT_BOX_STATUSES, true)) {
                send_error('infrastructure.ctpt_box_status is missing or invalid.', 400);
            }

            // Resolve the meter master record, if one exists, so we can link
            // meter_id and keep last_inspected_at in sync.
            $meterLookup = $pdo->prepare(
                'SELECT id FROM meters WHERE reference_no = :ref OR meter_number = :meter_number LIMIT 1'
            );
            $meterLookup->execute([
                'ref'          => $referenceNumber,
                'meter_number' => $meterNumber,
            ]);
            $meterRow = $meterLookup->fetch();
            $meterId  = $meterRow ? (int) $meterRow['id'] : null;

            $touValue = static function ($value) {
                return ($value === null || $value === '') ? null : (is_numeric($value) ? $value : null);
            };

            $pdo->beginTransaction();

            try {
                $insert = $pdo->prepare(
                    'INSERT INTO inspections
                        (meter_id, reference_number, meter_number, consumer_account, inspection_datetime,
                         kwh, kvarh, mdi, load_details,
                         tou_peak, tou_off_peak, tou_day, tou_night,
                         seal_condition_code, ctpt_box_status_code, submitted_by)
                     VALUES
                        (:meter_id, :reference_number, :meter_number, :consumer_account, :inspection_datetime,
                         :kwh, :kvarh, :mdi, :load_details,
                         :tou_peak, :tou_off_peak, :tou_day, :tou_night,
                         :seal_condition_code, :ctpt_box_status_code, :submitted_by)'
                );

                $insert->execute([
                    'meter_id'             => $meterId,
                    'reference_number'     => $referenceNumber,
                    'meter_number'         => $meterNumber,
                    'consumer_account'     => $consumerAccount,
                    'inspection_datetime'  => $inspectionDateTime->format('Y-m-d H:i:s'),
                    'kwh'                  => $readings['kwh'],
                    'kvarh'                => $readings['kvarh'],
                    'mdi'                  => $readings['mdi'],
                    'load_details'         => $loadDetails,
                    'tou_peak'             => $touValue($touReadings['peak'] ?? null),
                    'tou_off_peak'         => $touValue($touReadings['off_peak'] ?? null),
                    'tou_day'              => $touValue($touReadings['day'] ?? null),
                    'tou_night'            => $touValue($touReadings['night'] ?? null),
                    'seal_condition_code'  => $sealCondition,
                    'ctpt_box_status_code' => $ctptBoxStatus,
                    'submitted_by'         => $currentUser['id'],
                ]);

                $newId = (int) $pdo->lastInsertId();

                if ($meterId !== null) {
                    $touch = $pdo->prepare(
                        'UPDATE meters SET last_inspected_at = :inspected_at WHERE id = :id'
                    );
                    $touch->execute([
                        'inspected_at' => $inspectionDateTime->format('Y-m-d H:i:s'),
                        'id'           => $meterId,
                    ]);
                }

                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }

            $fetch = $pdo->prepare('SELECT * FROM inspections WHERE id = :id');
            $fetch->execute(['id' => $newId]);

            send_json(['success' => true, 'data' => $fetch->fetch()], 201);
            break;

        default:
            send_error('Method not allowed.', 405);
    }
} catch (Throwable $e) {
    error_log('[INSPECTION ENDPOINT ERROR] ' . $e->getMessage());
    send_error('An unexpected error occurred. Please try again.', 500);
}
