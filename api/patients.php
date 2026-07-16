<?php
// api/patients.php
require_once '../config.php';
cors();

$u  = auth();
$p  = perms((int)$u['id'], $u['role']);
$m  = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

// Scope: admin/radiologist see all; doctor/nurse see own only
$scope = can($p,'view_all_patients')
    ? '1=1'
    : 'p.owner_id='.(int)$u['id'];

// ── GET list / single ─────────────────────────────────────────────
if ($m === 'GET') {
    if (!can($p,'view_all_patients') && !can($p,'view_own_patients'))
        out(403, ['error'=>'Permission denied']);

    if ($id) {
        $st = db()->prepare("
            SELECT p.id, p.patient_uid AS uid,
                   CONCAT(p.first_name,' ',p.last_name) AS name,
                   p.first_name, p.last_name, p.age, p.gender,
                   p.email, p.phone, p.national_id, p.address,
                   p.baseline_spo2 AS spo2,
                   p.has_diabetes  AS diabetes,
                   p.has_hiv       AS hiv,
                   p.is_smoker     AS smoker,
                   p.is_immunocompromised AS immunocomp,
                   p.created_at,
                   u.full_name AS owner_name,
                   r.name      AS owner_role
            FROM patients p
            JOIN users u ON u.id=p.owner_id
            JOIN roles r ON r.id=u.role_id
            WHERE p.id=? AND ($scope)
        ");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) out(404, ['error'=>'Patient not found']);
        out(200, $row);
    }

    $q     = trim($_GET['q'] ?? '');
    $extra = ''; $args = [];
    if ($q) {
        $extra = "AND (p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_uid LIKE ?)";
        $lk    = "%$q%"; $args = [$lk,$lk,$lk];
    }
    $st = db()->prepare("
        SELECT p.id, p.patient_uid AS uid,
               CONCAT(p.first_name,' ',p.last_name) AS name,
               p.first_name, p.last_name, p.age, p.gender,
               p.email, p.phone,
               p.baseline_spo2 AS spo2,
               p.has_diabetes  AS diabetes,
               p.has_hiv       AS hiv,
               p.is_smoker     AS smoker,
               p.is_immunocompromised AS immunocomp,
               p.created_at,
               u.id AS owner_id, u.full_name AS owner_name,
               r.name AS owner_role
        FROM patients p
        JOIN users u ON u.id=p.owner_id
        JOIN roles r ON r.id=u.role_id
        WHERE ($scope) $extra
        ORDER BY p.created_at DESC LIMIT 300
    ");
    $st->execute($args);
    out(200, $st->fetchAll());
}

// ── POST create ───────────────────────────────────────────────────
if ($m === 'POST') {
    need($p, 'create_patient');
    $b = body();
    foreach (['first_name','last_name','age','gender'] as $f)
        if (empty($b[$f])) out(400, ['error'=>"Field '$f' is required"]);

    $uid = 'PNM-'.date('Y').'-'.strtoupper(substr(bin2hex(random_bytes(3)),0,5));
    db()->prepare("
        INSERT INTO patients(patient_uid,first_name,last_name,date_of_birth,age,gender,
          email,phone,national_id,address,baseline_spo2,
          has_diabetes,has_hiv,is_smoker,is_immunocompromised,owner_id)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ")->execute([
        $uid, trim($b['first_name']), trim($b['last_name']),
        $b['date_of_birth']??null, (int)$b['age'], $b['gender'],
        $b['email']??null, $b['phone']??null, $b['national_id']??null, $b['address']??null,
        isset($b['spo2'])?(float)$b['spo2']:null,
        (int)($b['diabetes']??0),(int)($b['hiv']??0),
        (int)($b['smoker']??0),(int)($b['immunocomp']??0),
        (int)$u['id'],
    ]);
    $newId = (int)db()->lastInsertId();
    audit((int)$u['id'],'PATIENT_CREATED','patient',$uid);
    $st = db()->prepare("SELECT p.*,CONCAT(p.first_name,' ',p.last_name) AS name, p.patient_uid AS uid FROM patients p WHERE p.id=?");
    $st->execute([$newId]); out(201,$st->fetch());
}

// ── PUT update ────────────────────────────────────────────────────
if ($m === 'PUT') {
    need($p,'edit_patient'); if(!$id) out(400,['error'=>'ID required']);
    $chk=db()->prepare("SELECT id FROM patients WHERE id=? AND ($scope)");
    $chk->execute([$id]); if(!$chk->fetch()) out(404,['error'=>'Not found or access denied']);
    $b=body();
    db()->prepare("
        UPDATE patients SET first_name=?,last_name=?,age=?,gender=?,
          email=?,phone=?,address=?,baseline_spo2=?,
          has_diabetes=?,has_hiv=?,is_smoker=?,is_immunocompromised=?
        WHERE id=?
    ")->execute([
        $b['first_name']??'', $b['last_name']??'', (int)($b['age']??0), $b['gender']??'',
        $b['email']??null,$b['phone']??null,$b['address']??null,
        isset($b['spo2'])?(float)$b['spo2']:null,
        (int)($b['diabetes']??0),(int)($b['hiv']??0),
        (int)($b['smoker']??0),(int)($b['immunocomp']??0),$id,
    ]);
    audit((int)$u['id'],'PATIENT_UPDATED','patient',(string)$id);
    $st=db()->prepare("SELECT *,patient_uid AS uid FROM patients WHERE id=?");
    $st->execute([$id]); out(200,$st->fetch());
}

// ── DELETE ────────────────────────────────────────────────────────
if ($m === 'DELETE') {
    need($p,'delete_patient'); if(!$id) out(400,['error'=>'ID required']);
    $st=db()->prepare("SELECT patient_uid FROM patients WHERE id=?");
    $st->execute([$id]); $row=$st->fetch();
    if(!$row) out(404,['error'=>'Patient not found']);
    db()->prepare("DELETE FROM patients WHERE id=?")->execute([$id]);
    audit((int)$u['id'],'PATIENT_DELETED','patient',$row['patient_uid']);
    out(200,['message'=>'Patient deleted']);
}

out(405,['error'=>'Method not allowed']);