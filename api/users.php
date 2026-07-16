<?php
// api/users.php — admin only
require_once '../config.php'; cors();
$u=auth();$p=perms((int)$u['id'],$u['role']);$m=$_SERVER['REQUEST_METHOD'];
$id=isset($_GET['id'])?(int)$_GET['id']:null;
need($p,'manage_users');

if($m==='GET'){
    $st=db()->query("
        SELECT u.id,u.username,u.full_name AS name,u.email,u.department AS dept,
               u.phone,u.is_active,u.last_login,u.created_at,
               r.name AS role, r.label AS role_label
        FROM users u JOIN roles r ON r.id=u.role_id
        ORDER BY u.created_at DESC
    ");
    out(200,$st->fetchAll());
}
if($m==='POST'){
    $b=body();
    foreach(['username','email','full_name','password','role'] as $f)
        if(empty($b[$f])) out(400,['error'=>"Field '$f' required"]);

    $rSt=db()->prepare("SELECT id FROM roles WHERE name=?");
    $rSt->execute([$b['role']]); $rid=$rSt->fetchColumn();
    if(!$rid) out(400,['error'=>'Invalid role']);

    $hash=password_hash($b['password'],PASSWORD_BCRYPT);
    db()->prepare("INSERT INTO users(username,email,password_hash,full_name,role_id,department,phone)VALUES(?,?,?,?,?,?,?)")
       ->execute([$b['username'],$b['email'],$hash,$b['full_name'],(int)$rid,$b['dept']??null,$b['phone']??null]);
    $nid=(int)db()->lastInsertId();
    audit((int)$u['id'],'USER_CREATED','user',$b['username']);
    $st=db()->prepare("SELECT u.*,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?");
    $st->execute([$nid]); out(201,$st->fetch());
}
if($m==='PUT'){
    if(!$id) out(400,['error'=>'ID required']);$b=body();
    db()->prepare("UPDATE users SET full_name=?,email=?,department=?,phone=?,is_active=? WHERE id=?")
       ->execute([$b['full_name']??'',$b['email']??'',$b['dept']??null,$b['phone']??null,(int)($b['is_active']??1),$id]);
    if(!empty($b['password']))
        db()->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($b['password'],PASSWORD_BCRYPT),$id]);
    audit((int)$u['id'],'USER_UPDATED','user',(string)$id);
    $st=db()->prepare("SELECT u.*,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?");
    $st->execute([$id]); out(200,$st->fetch());
}
if($m==='PATCH'){
    // Change role
    need($p,'assign_roles'); if(!$id) out(400,['error'=>'ID required']); $b=body();
    $rSt=db()->prepare("SELECT id FROM roles WHERE name=?");$rSt->execute([$b['role']??'']); $rid=$rSt->fetchColumn();
    if(!$rid) out(400,['error'=>'Invalid role']);
    db()->prepare("UPDATE users SET role_id=? WHERE id=?")->execute([$rid,$id]);
    // Revoke all sessions for this user (force re-login)
    db()->prepare("UPDATE user_sessions SET is_revoked=1 WHERE user_id=?")->execute([$id]);
    audit((int)$u['id'],'ROLE_ASSIGNED','user',(string)$id,['new_role'=>$b['role']]);
    out(200,['message'=>'Role updated — user must re-login']);
}
if($m==='DELETE'){
    if(!$id) out(400,['error'=>'ID required']);
    if($id===(int)$u['id']) out(400,['error'=>'Cannot deactivate your own account']);
    db()->prepare("UPDATE users SET is_active=0 WHERE id=?")->execute([$id]);
    db()->prepare("UPDATE user_sessions SET is_revoked=1 WHERE user_id=?")->execute([$id]);
    audit((int)$u['id'],'USER_DEACTIVATED','user',(string)$id);
    out(200,['message'=>'User deactivated']);
}
out(405,['error'=>'Method not allowed']);