<?php
/**
 * =============================================================================
 * FILE: api/config.php
 * PURPOSE: Serves admin-configurable dropdown options for the inspection
 *          form, matching inspection_config.dart's FormOptionsConfig.fromJson()
 *          contract exactly. Backed by the `form_options` table so options
 *          can be added/renamed/retired without a Flutter redeploy.
 *
 * GET /api/config.php
 *      -> { "success": true,
 *           "seal_conditions":  [ { "code": "INTACT", "label": "Intact" }, ... ],
 *           "ctpt_box_statuses": [ { "code": "SECURED", "label": "Secured" }, ... ] }
 *
 * This endpoint is intentionally NOT behind bearer-token auth — dropdown
 * labels are non-sensitive reference data, and the login screen/app startup
 * may want to warm this up before a user has even authenticated.
 * =============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

apply_cors_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    send_error('Method not allowed. Use GET.', 405);
}

try {
    $pdo = get_db_connection();

    $stmt = $pdo->prepare(
        'SELECT dropdown_type, code, label, description
         FROM form_options
         WHERE is_active = 1
         ORDER BY dropdown_type, sort_order, label'
    );
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $sealConditions   = [];
    $ctptBoxStatuses  = [];

    foreach ($rows as $row) {
        $entry = [
            'code'  => $row['code'],
            'label' => $row['label'],
        ];
        if (!empty($row['description'])) {
            $entry['description'] = $row['description'];
        }

        if ($row['dropdown_type'] === 'SEAL_CONDITION') {
            $sealConditions[] = $entry;
        } elseif ($row['dropdown_type'] === 'CTPT_BOX_STATUS') {
            $ctptBoxStatuses[] = $entry;
        }
    }

    send_json([
        'success'            => true,
        'seal_conditions'    => $sealConditions,
        'ctpt_box_statuses'  => $ctptBoxStatuses,
    ], 200);

} catch (Throwable $e) {
    error_log('[CONFIG ENDPOINT ERROR] ' . $e->getMessage());
    send_error('An unexpected error occurred. Please try again.', 500);
}
