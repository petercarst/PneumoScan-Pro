<?php
// api/results.php
// GET list/single  PATCH review

require_once '../config.php';
cors();

$u = auth();
$p = perms((int)$u['id'], $u['role']);

$m  = $_SERVER['REQUEST_METHOD'];

/**
 * FIXED: removed $$ bug that was breaking JSON output
 */
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

$scope = can($p, 'view_all_results')
    ? '1=1'
    : 'pt.owner_id=' . (int)$u['id'];


// ======================================================
// GET RESULTS
// ======================================================
if ($m === 'GET') {

    if (
        !can($p, 'view_all_results') &&
        !can($p, 'view_own_results')
    ) {
        out(403, ['error' => 'Permission denied']);
    }

    // ==================================================
    // SINGLE RESULT
    // ==================================================
    if ($id) {

        $st = db()->prepare("
            SELECT
                ai.id,
                ai.result_uid,
                ai.scan_id,

                ai.pneumonia_severity_score AS score,
                ai.confidence_level AS conf,

                ai.severity_level AS severity,

                ai.diagnosis,
                ai.pneumonia_type AS type,

                ai.pathogen_suspected AS pathogen,
                ai.model_version,

                ai.findings,
                ai.next_steps,
                ai.heatmap_path,

                ai.reviewed_by,
                ai.reviewed_at,
                ai.doctor_notes,
                ai.doctor_agrees,

                ai.analysis_time_ms AS time_ms,
                ai.created_at,

                CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,

                pt.patient_uid,
                pt.id AS patient_id,
                pt.age,
                pt.gender,

                sc.file_path AS scan_file_path,

                u.full_name AS reviewed_by_name

            FROM ai_results ai
            JOIN patients pt ON pt.id = ai.patient_id
            JOIN scans sc ON sc.id = ai.scan_id
            LEFT JOIN users u ON u.id = ai.reviewed_by

            WHERE ai.id = ?
            AND ($scope)

            LIMIT 1
        ");

        $st->execute([$id]);
        $row = $st->fetch();

        if (!$row) {
            out(404, ['error' => 'Result not found']);
        }

        // Decode JSON safely
        $row['findings'] = json_decode($row['findings'] ?? '[]', true);
        $row['next_steps'] = json_decode($row['next_steps'] ?? '[]', true);

        // Reviewed flag
        $row['reviewed'] = !empty($row['reviewed_by']);

        // Convert scores to percentage
        $row['score'] = isset($row['score'])
            ? round(((float)$row['score']) * 100, 1)
            : 0;

        $row['conf'] = isset($row['conf'])
            ? round(((float)$row['conf']) * 100, 1)
            : 0;

        out(200, $row);
    }


    // ==================================================
    // RESULTS LIST
    // ==================================================
    $st = db()->prepare("
        SELECT
            ai.id,
            ai.result_uid,
            ai.scan_id,

            ai.pneumonia_severity_score AS score,
            ai.confidence_level AS conf,

            ai.severity_level AS severity,

            ai.diagnosis,
            ai.pneumonia_type AS type,

            ai.pathogen_suspected AS pathogen,

            ai.findings,
            ai.next_steps,

            ai.reviewed_by,
            ai.reviewed_at,
            ai.doctor_notes,

            ai.created_at,

            CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,

            pt.patient_uid,
            pt.id AS patient_id

        FROM ai_results ai
        JOIN patients pt ON pt.id = ai.patient_id

        WHERE ($scope)

        ORDER BY ai.created_at DESC
        LIMIT 300
    ");

    $st->execute();
    $rows = $st->fetchAll();

    foreach ($rows as &$r) {

        $r['findings'] = json_decode($r['findings'] ?? '[]', true);
        $r['next_steps'] = json_decode($r['next_steps'] ?? '[]', true);

        $r['reviewed'] = !empty($r['reviewed_by']);

        $r['score'] = isset($r['score'])
            ? round(((float)$r['score']) * 100, 1)
            : 0;

        $r['conf'] = isset($r['conf'])
            ? round(((float)$r['conf']) * 100, 1)
            : 0;
    }

    out(200, $rows);
}


// ======================================================
// PATCH REVIEW
// ======================================================
if ($m === 'PATCH') {

    need($p, 'review_ai_results');

    if (!$id) {
        out(400, ['error' => 'ID required']);
    }

    $b = body();

    db()->prepare("
        UPDATE ai_results
        SET
            reviewed_by = ?,
            reviewed_at = NOW(),
            doctor_notes = ?,
            doctor_agrees = ?
        WHERE id = ?
    ")
    ->execute([
        (int)$u['id'],
        $b['doctor_notes'] ?? null,
        (int)($b['doctor_agrees'] ?? 1),
        $id
    ]);

    audit(
        (int)$u['id'],
        'REVIEW_AI_RESULT',
        'ai_result',
        (string)$id,
        $b
    );

    $st = db()->prepare("
        SELECT
            ai.*,
            CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,
            pt.patient_uid
        FROM ai_results ai
        JOIN patients pt ON pt.id = ai.patient_id
        WHERE ai.id = ?
    ");

    $st->execute([$id]);
    $row = $st->fetch();

    $row['findings'] = json_decode($row['findings'] ?? '[]', true);
    $row['next_steps'] = json_decode($row['next_steps'] ?? '[]', true);

    $row['reviewed'] = true;

    $row['pneumonia_severity_score'] = isset($row['pneumonia_severity_score'])
        ? round(((float)$row['pneumonia_severity_score']) * 100, 1)
        : 0;

    $row['confidence_level'] = isset($row['confidence_level'])
        ? round(((float)$row['confidence_level']) * 100, 1)
        : 0;

    out(200, $row);
}


// ======================================================
// INVALID METHOD
// ======================================================
out(405, ['error' => 'Method not allowed']);