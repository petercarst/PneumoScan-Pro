<?php
// api/scans.php

require_once '../config.php';
cors();

$u = auth();
$p = perms((int)$u['id'], $u['role']);

$m  = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

$scope = can($p, 'view_all_scans')
    ? '1=1'
    : 'pt.owner_id=' . (int)$u['id'];


// ======================================================
// GET SCANS
// ======================================================
if ($m === 'GET') {

    if (!can($p, 'view_all_scans') && !can($p, 'view_own_scans')) {
        out(403, ['error' => 'Permission denied']);
    }

    // ==================================================
    // SINGLE SCAN
    // ==================================================
    if ($id) {

        $st = db()->prepare("
            SELECT
                s.id,
                s.scan_uid,
                s.scan_date,
                s.file_path,
                s.file_type,

                s.spo2,
                s.respiratory_rate,
                s.heart_rate,
                s.temperature,

                CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,

                ai.id AS ai_result_id,

                ai.confidence_level AS score,
                ai.confidence_level AS conf,

                ai.severity_level AS severity,
                ai.diagnosis,
                ai.pneumonia_type AS type,
                ai.pathogen_suspected AS pathogen

            FROM scans s

            JOIN patients pt
                ON pt.id = s.patient_id

            LEFT JOIN ai_results ai
                ON ai.scan_id = s.id

            WHERE s.id = ?
            AND ($scope)

            LIMIT 1
        ");

        $st->execute([$id]);

        $row = $st->fetch();

        if (!$row) {
            out(404, ['error' => 'Scan not found']);
        }

        // Convert decimal confidence to percentage
        // Example: 0.57 => 57.0
        if ($row['score'] !== null) {
            $row['score'] = round(((float)$row['score']) * 100, 1);
        }

        if ($row['conf'] !== null) {
            $row['conf'] = round(((float)$row['conf']) * 100, 1);
        }

        // Frontend uses this
        $row['has_ai_result'] = !empty($row['ai_result_id']);

        out(200, $row);
    }


    // ==================================================
    // SCANS LIST
    // ==================================================
    $st = db()->prepare("
        SELECT
            s.id,
            s.scan_uid,

            CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,

            s.scan_date,

            ai.id AS ai_result_id,

            ai.confidence_level AS score,

            ai.severity_level AS severity

        FROM scans s

        JOIN patients pt
            ON pt.id = s.patient_id

        LEFT JOIN ai_results ai
            ON ai.scan_id = s.id

        WHERE ($scope)

        ORDER BY s.created_at DESC

        LIMIT 100
    ");

    $st->execute();

    $results = $st->fetchAll();

    foreach ($results as &$row) {

        if (
            empty($row['severity']) ||
            $row['severity'] === 'None' ||
            $row['severity'] === 'Pending'
        ) {
            $row['severity'] = '-';
        }

        // Convert decimal to %
        if ($row['score'] !== null) {
            $row['score'] = round(((float)$row['score']) * 100, 1);
        }

        $row['has_ai_result'] = !empty($row['ai_result_id']);
    }

    out(200, $results);
}



// ======================================================
// UPLOAD + AI ANALYSIS
// ======================================================
if ($m === 'POST') {

    need($p, 'upload_scan');

    $patient_id = (int)($_POST['patient_id'] ?? 0);

    if (!$patient_id) {
        out(400, ['error' => 'patient_id is required']);
    }

    // Validate patient access
    $chk = db()->prepare("
        SELECT id
        FROM patients
        WHERE id = ?
        AND (
            " . (
                can($p, 'view_all_patients')
                    ? '1=1'
                    : 'owner_id=' . (int)$u['id']
            ) . "
        )
    ");

    $chk->execute([$patient_id]);

    if (!$chk->fetch()) {
        out(404, ['error' => 'Patient not found or access denied']);
    }

    // Validate upload
    if (
        empty($_FILES['xray']) ||
        $_FILES['xray']['error'] !== UPLOAD_ERR_OK
    ) {
        out(400, ['error' => 'No valid image file uploaded']);
    }

    $file = $_FILES['xray'];

    // File size check
    if ($file['size'] > MAX_MB * 1024 * 1024) {
        out(400, ['error' => 'File size exceeds ' . MAX_MB . 'MB limit']);
    }

    // Upload directory
    $upload_dir = UPLOAD_DIR . date('Y/m/');

    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    // File naming
    $scan_uid = 'scan-' . bin2hex(random_bytes(8));

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    $filename = $scan_uid . '.' . $ext;

    $full_path = $upload_dir . $filename;

    $db_path = 'uploads/scans/' . date('Y/m/') . $filename;

    // Save uploaded file
    if (!move_uploaded_file($file['tmp_name'], $full_path)) {
        out(500, ['error' => 'Failed to save uploaded file']);
    }

    // ==================================================
    // RUN AI  (validate BEFORE saving the scan record)
    // ==================================================
    // If FastAPI rejects this image as "not a chest X-ray" (HTTP 422),
    // XrayValidationException is thrown. We catch it here, delete the
    // uploaded file (no scan row exists yet), and return the exact
    // rejection message to the frontend.
    try {
        $ai = runAI($full_path, $scan_uid);
    } catch (XrayValidationException $e) {
        @unlink($full_path);
        out(422, ['error' => $e->getMessage()]);
    }


    // ==================================================
    // SAVE SCAN
    // ==================================================
    $st = db()->prepare("
        INSERT INTO scans(
            scan_uid,
            patient_id,
            uploaded_by,
            file_path,
            file_type,
            scan_date
        )
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $st->execute([
        $scan_uid,
        $patient_id,
        (int)$u['id'],
        $db_path,
        $ext,
        $_POST['scan_date'] ?? date('Y-m-d')
    ]);

    $scan_id = (int)db()->lastInsertId();

    $result_uid = 'res-' . bin2hex(random_bytes(8));


    // ==================================================
    // SAVE AI RESULT
    // ==================================================
    $st = db()->prepare("
        INSERT INTO ai_results(
            result_uid,
            scan_id,
            patient_id,
            pneumonia_severity_score,
            confidence_level,
            severity_level,
            diagnosis,
            pneumonia_type,
            pathogen_suspected,
            findings,
            next_steps,
            heatmap_path
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $st->execute([
        $result_uid,
        $scan_id,
        $patient_id,

        // score
        $ai['conf'] ?? 0,

        // confidence
        $ai['conf'] ?? 0,

        // severity
        $ai['severity'] ?? '-',

        // diagnosis
        $ai['diagnosis'] ?? 'Normal',

        // pneumonia type
        $ai['type'] ?? 'None',

        // pathogen
        $ai['pathogen'] ?? 'N/A',

        // findings
        $ai['findings'] ?? '[]',

        // next steps
        $ai['next_steps'] ?? '[]',

        // heatmap (Grad-CAM overlay path, if generated)
        $ai['heatmap_path'] ?? null
    ]);


    // ==================================================
    // AUDIT
    // ==================================================
    audit((int)$u['id'], 'SCAN_UPLOADED', 'scan', $scan_uid);

    audit((int)$u['id'], 'AI_ANALYSIS_DONE', 'ai_result', $result_uid);


    // ==================================================
    // RESPONSE
    // ==================================================
    out(201, [
        'success'     => true,
        'scan_id'     => $scan_id,
        'scan_uid'    => $scan_uid,
        'result_uid'  => $result_uid,
        'ai_result'   => $ai
    ]);
}


// ======================================================
// INVALID METHOD
// ======================================================
out(405, ['error' => 'Method not allowed']);