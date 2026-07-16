<?php
// api/treatments.php
require_once '../config.php'; cors();
$u=auth();$p=perms((int)$u['id'],$u['role']);$m=$_SERVER['REQUEST_METHOD'];
$id=isset($_GET['id'])?(int)$_GET['id']:null;
$scope=can($p,'view_all_treatments')?'1=1':'t.prescribed_by='.(int)$u['id'];

if($m==='GET'){
    if(!can($p,'view_all_treatments')&&!can($p,'view_own_treatments')) out(403,['error'=>'Permission denied']);
    $st=db()->prepare("
        SELECT t.id, t.patient_id,
               CONCAT(pt.first_name,' ',pt.last_name) AS patient_name, pt.patient_uid,
               t.antibiotic AS drug, t.dosage, t.duration_days AS days,
               t.oxygen_therapy AS o2, t.target_spo2,
               t.admission_type AS admission, t.outcome,
               t.start_date, t.end_date, t.notes,
               u.full_name AS by_name, t.created_at
        FROM treatments t
        JOIN patients pt ON pt.id=t.patient_id
        JOIN users    u  ON u.id=t.prescribed_by
        WHERE ($scope) ORDER BY t.created_at DESC LIMIT 200
    ");
    $st->execute(); out(200,$st->fetchAll());
}
if($m==='POST'){
    need($p,'prescribe_treatment');$b=body();
    if(empty($b['patient_id'])||empty($b['drug'])) out(400,['error'=>'patient_id and drug required']);
    db()->prepare("
        INSERT INTO treatments(patient_id,prescribed_by,antibiotic,dosage,duration_days,
          oxygen_therapy,target_spo2,admission_type,start_date,outcome,notes)
        VALUES(?,?,?,?,?,?,?,?,?,?,?)
    ")->execute([
        (int)$b['patient_id'],(int)$u['id'],$b['drug'],$b['dosage']??null,
        (int)($b['days']??7),(int)($b['o2']??0),
        isset($b['target_spo2'])?(float)$b['target_spo2']:null,
        $b['admission']??'Outpatient',$b['start_date']??date('Y-m-d'),
        'Ongoing',$b['notes']??null,
    ]);
    $nid=(int)db()->lastInsertId();
    audit((int)$u['id'],'TREATMENT_PRESCRIBED','treatment',(string)$nid);
    $st=db()->prepare("SELECT t.*,CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,pt.patient_uid,t.antibiotic AS drug,t.duration_days AS days,t.oxygen_therapy AS o2,t.admission_type AS admission,u.full_name AS by_name FROM treatments t JOIN patients pt ON pt.id=t.patient_id JOIN users u ON u.id=t.prescribed_by WHERE t.id=?");
    $st->execute([$nid]); out(201,$st->fetch());
}
if($m==='PATCH'){
    need($p,'update_treatment');if(!$id) out(400,['error'=>'ID required']);
    $b=body();
    db()->prepare("UPDATE treatments SET outcome=?,end_date=?,notes=? WHERE id=?")
       ->execute([$b['outcome']??'Ongoing',$b['end_date']??null,$b['notes']??null,$id]);
    audit((int)$u['id'],'TREATMENT_UPDATED','treatment',(string)$id);
    $st=db()->prepare("SELECT * FROM treatments WHERE id=?");$st->execute([$id]);
    out(200,$st->fetch());
}
out(405,['error'=>'Method not allowed']);