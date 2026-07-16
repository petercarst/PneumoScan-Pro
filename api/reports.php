<?php
// api/reports.php
require_once '../config.php';
cors();

$u  = auth();
$p  = perms((int)$u['id'], $u['role']);
$m  = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

$scope = can($p, 'view_all_reports') ? '1=1' : 'r.generated_by = ' . (int)$u['id'];

if ($m === 'GET') {
    if (!can($p, 'view_all_reports') && !can($p, 'view_own_reports') && !can($p, 'generate_report'))
        out(403, ['error' => 'Permission denied']);

    if ($id) {
        $st = db()->prepare("
            SELECT r.id, r.report_uid, r.doctor_notes AS report_notes, r.created_at,
                   u.full_name AS generated_by_name, u.department AS generated_by_dept,

                   pt.id AS patient_id, pt.patient_uid,
                   pt.first_name, pt.last_name,
                   CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,
                   pt.date_of_birth, pt.age, pt.gender,
                   pt.email AS patient_email, pt.phone AS patient_phone,
                   pt.national_id, pt.address,
                   pt.baseline_spo2, pt.has_diabetes, pt.has_hiv,
                   pt.is_smoker, pt.is_immunocompromised,

                   sc.scan_uid, sc.scan_date, sc.body_part, sc.view_position,
                   sc.spo2, sc.respiratory_rate, sc.temperature,
                   sc.heart_rate, sc.blood_pressure, sc.notes AS scan_notes,
                   sc.file_path AS scan_file_path, sc.file_type,

                   ai.id AS ai_id, ai.result_uid,
                   ai.severity_level AS severity, ai.diagnosis,
                   ai.confidence_level AS confidence,
                   ai.pneumonia_severity_score AS score,
                   ai.pneumonia_type, ai.pathogen_suspected,
                   ai.findings, ai.next_steps,
                   ai.model_version, ai.analysis_time_ms,
                   ai.doctor_agrees, ai.doctor_notes AS ai_doctor_notes,
                   ai.reviewed_at,
                   rv.full_name AS reviewed_by_name, rv.department AS reviewer_dept

            FROM reports r
            JOIN patients  pt ON pt.id = r.patient_id
            JOIN users      u ON u.id  = r.generated_by
            LEFT JOIN scans sc ON sc.id = r.scan_id
            LEFT JOIN ai_results ai ON ai.id = r.ai_result_id
            LEFT JOIN users rv ON rv.id = ai.reviewed_by
            WHERE r.id = ? AND ($scope)
        ");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) out(404, ['error' => 'Report not found']);
        $row['findings']   = json_decode($row['findings']  ?? '[]');
        $row['next_steps'] = json_decode($row['next_steps'] ?? '[]');
        out(200, $row);
    }

    $st = db()->prepare("
        SELECT r.id, r.report_uid, r.doctor_notes, r.created_at,
               CONCAT(pt.first_name,' ',pt.last_name) AS patient_name, pt.patient_uid,
               u.full_name AS generated_by_name,
               ai.severity_level AS severity, ai.diagnosis
        FROM reports r
        JOIN patients pt ON pt.id = r.patient_id
        JOIN users    u  ON u.id  = r.generated_by
        LEFT JOIN ai_results ai ON ai.id = r.ai_result_id
        WHERE ($scope)
        ORDER BY r.created_at DESC LIMIT 200
    ");
    $st->execute();
    out(200, $st->fetchAll());
}

if ($m === 'POST') {
    need($p, 'generate_report');
    $b = body();
    if (empty($b['scan_id']) || empty($b['patient_id']))
        out(400, ['error' => 'scan_id and patient_id are required']);

    $uid = 'rpt-' . bin2hex(random_bytes(8));
    db()->prepare("
        INSERT INTO reports(report_uid, scan_id, patient_id, ai_result_id, generated_by, doctor_notes)
        VALUES(?, ?, ?, ?, ?, ?)
    ")->execute([
        $uid,
        (int)$b['scan_id'],
        (int)$b['patient_id'],
        !empty($b['ai_result_id']) ? (int)$b['ai_result_id'] : null,
        (int)$u['id'],
        $b['doctor_notes'] ?? null,
    ]);
    $nid = (int)db()->lastInsertId();
    audit((int)$u['id'], 'REPORT_GENERATED', 'report', $uid);

    $st = db()->prepare("
        SELECT r.id, r.report_uid, r.doctor_notes, r.created_at,
               CONCAT(pt.first_name,' ',pt.last_name) AS patient_name, pt.patient_uid,
               u.full_name AS generated_by_name,
               ai.severity_level AS severity, ai.diagnosis
        FROM reports r
        JOIN patients pt ON pt.id = r.patient_id
        JOIN users    u  ON u.id  = r.generated_by
        LEFT JOIN ai_results ai ON ai.id = r.ai_result_id
        WHERE r.id = ?
    ");
    $st->execute([$nid]);
    out(201, $st->fetch());
}

if ($m === 'DELETE') {
    need($p, 'generate_report');
    if (!$id) out(400, ['error' => 'ID required']);
    db()->prepare("DELETE FROM reports WHERE id = ? AND generated_by = ?")->execute([$id, (int)$u['id']]);
    audit((int)$u['id'], 'REPORT_DELETED', 'report', (string)$id);
    out(200, ['message' => 'Report deleted']);
}

out(405, ['error' => 'Method not allowed']);
