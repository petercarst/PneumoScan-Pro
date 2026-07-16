<?php
// api/audit_log.php — read-only audit trail
require_once '../config.php';
cors();

$u = auth();
$p = perms((int)$u['id'], $u['role']);
need($p, 'view_audit_log');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') out(405, ['error' => 'Method not allowed']);

$limit  = min((int)($_GET['limit'] ?? 200), 500);
$offset = (int)($_GET['offset'] ?? 0);

$st = db()->prepare("
    SELECT al.id, al.action, al.entity_type, al.entity_id,
           al.ip_address, al.created_at,
           u.full_name AS user_name, u.username
    FROM audit_log al
    LEFT JOIN users u ON u.id = al.user_id
    ORDER BY al.created_at DESC
    LIMIT ? OFFSET ?
");
$st->execute([$limit, $offset]);

out(200, $st->fetchAll());
