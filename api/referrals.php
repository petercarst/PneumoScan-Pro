<?php
// api/referrals.php
require_once '../config.php'; cors();
$u=auth();$p=perms((int)$u['id'],$u['role']);$m=$_SERVER['REQUEST_METHOD'];
$id=isset($_GET['id'])?(int)$_GET['id']:null;
$scope=can($p,'view_all_referrals')?'1=1':'r.referred_by='.(int)$u['id'];

if($m==='GET'){
    if(!can($p,'view_all_referrals')&&!can($p,'view_own_referrals')) out(403,['error'=>'Permission denied']);
    $st=db()->prepare("
        SELECT r.*,
               CONCAT(pt.first_name,' ',pt.last_name) AS patient_name, pt.patient_uid,
               u.full_name AS referred_by_name
        FROM referrals r
        JOIN patients pt ON pt.id=r.patient_id
        JOIN users    u  ON u.id=r.referred_by
        WHERE ($scope) ORDER BY r.created_at DESC LIMIT 200
    ");
    $st->execute(); out(200,$st->fetchAll());
}
if($m==='POST'){
    need($p,'create_referral');$b=body();
    if(empty($b['patient_id'])||empty($b['referred_to'])) out(400,['error'=>'patient_id and referred_to required']);
    db()->prepare("INSERT INTO referrals(patient_id,referred_by,referred_to,reason,urgency,status,referral_date)VALUES(?,?,?,?,?,?,?)")
       ->execute([(int)$b['patient_id'],(int)$u['id'],$b['referred_to'],$b['reason']??'',$b['urgency']??'Routine','Pending',$b['referral_date']??date('Y-m-d')]);
    $nid=(int)db()->lastInsertId();
    audit((int)$u['id'],'REFERRAL_CREATED','referral',(string)$nid);
    $st=db()->prepare("SELECT r.*,CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,pt.patient_uid,u.full_name AS referred_by_name FROM referrals r JOIN patients pt ON pt.id=r.patient_id JOIN users u ON u.id=r.referred_by WHERE r.id=?");
    $st->execute([$nid]); out(201,$st->fetch());
}
if($m==='PATCH'){
    need($p,'update_referral');if(!$id) out(400,['error'=>'ID required']);
    $b=body();
    db()->prepare("UPDATE referrals SET status=? WHERE id=?")->execute([$b['status']??'Pending',$id]);
    audit((int)$u['id'],'REFERRAL_UPDATED','referral',(string)$id);
    $st=db()->prepare("SELECT r.*,CONCAT(pt.first_name,' ',pt.last_name) AS patient_name,pt.patient_uid FROM referrals r JOIN patients pt ON pt.id=r.patient_id WHERE r.id=?");
    $st->execute([$id]); out(200,$st->fetch());
}
out(405,['error'=>'Method not allowed']);