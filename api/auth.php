<?php
require_once '../config.php';
cors();

// Auto-create a demo user in the DB if they don't exist yet, return their record
function getOrCreateDemoUser(array $demo): array {
    $pdo = db();
    $st  = $pdo->prepare(
        "SELECT u.id, u.username, u.full_name AS name, u.email, u.department AS dept,
                r.name AS role
         FROM users u JOIN roles r ON r.id = u.role_id
         WHERE u.username = ? LIMIT 1"
    );
    $st->execute([$demo['username']]);
    $user = $st->fetch();

    if (!$user) {
        $rSt = $pdo->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $rSt->execute([$demo['role']]);
        $rid = $rSt->fetchColumn();
        if (!$rid) out(500, ['error' => 'Role not found: ' . $demo['role']]);

        $hash = password_hash($demo['pass'], PASSWORD_BCRYPT);
        $pdo->prepare(
            "INSERT INTO users(username,email,password_hash,full_name,role_id,department)
             VALUES(?,?,?,?,?,?)"
        )->execute([
            $demo['username'],
            $demo['username'] . '@pneumoscan.local',
            $hash,
            $demo['name'],
            (int)$rid,
            $demo['dept'],
        ]);
        $newId = (int)$pdo->lastInsertId();

        $st = $pdo->prepare(
            "SELECT u.id, u.username, u.full_name AS name, u.email, u.department AS dept,
                    r.name AS role
             FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?"
        );
        $st->execute([$newId]);
        $user = $st->fetch();
    }

    return $user;
}

// Create a session token and store it, return the token
function createSession(int $userId): string {
    $tok = bin2hex(random_bytes(32));
    $exp = date('Y-m-d H:i:s', time() + SESSION_HRS * 3600);

    // Clean up expired sessions for this user
    db()->prepare("DELETE FROM user_sessions WHERE user_id = ? AND expires_at < NOW()")
       ->execute([$userId]);

    db()->prepare(
        "INSERT INTO user_sessions(user_id, session_token, ip_address, user_agent, expires_at)
         VALUES(?, ?, ?, ?, ?)"
    )->execute([
        $userId,
        $tok,
        $_SERVER['REMOTE_ADDR']      ?? '127.0.0.1',
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
        $exp,
    ]);

    db()->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$userId]);
    return $tok;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $b  = body();
    $un = trim($b['username'] ?? '');
    $pw = $b['password']  ?? '';

    if (!$un || !$pw) out(400, ['error' => 'Username and password are required']);

    $DEMO = [
        'admin'       => ['username'=>'admin',       'pass'=>'admin123', 'name'=>'Dr. Administrator', 'role'=>'admin',       'dept'=>'Administration'],
        'dr_mdoe'     => ['username'=>'dr_mdoe',     'pass'=>'pass123',  'name'=>'Dr. Mary Doe',       'role'=>'radiologist', 'dept'=>'Radiology'],
        'dr_amina'    => ['username'=>'dr_amina',    'pass'=>'pass123',  'name'=>'Dr. Amina Hassan',   'role'=>'doctor',      'dept'=>'Pulmonology'],
        'nurse_grace' => ['username'=>'nurse_grace', 'pass'=>'pass123',  'name'=>'Grace Mwangi',       'role'=>'nurse',       'dept'=>'Ward 4'],
    ];

    $user = null;

    if (isset($DEMO[$un]) && $pw === $DEMO[$un]['pass']) {
        $user = getOrCreateDemoUser($DEMO[$un]);
    } else {
        // Normal DB login
        $st = db()->prepare(
            "SELECT u.id, u.username, u.full_name AS name, u.email,
                    u.department AS dept, u.is_active, u.password_hash,
                    r.name AS role
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.username = ? LIMIT 1"
        );
        $st->execute([$un]);
        $row = $st->fetch();
        if ($row && $row['is_active'] && password_verify($pw, $row['password_hash'])) {
            unset($row['password_hash'], $row['is_active']);
            $user = $row;
        }
    }

    if (!$user) out(401, ['error' => 'Invalid username or password']);

    $tok  = createSession((int)$user['id']);
    $perms = perms((int)$user['id'], $user['role']);

    out(200, [
        'token'       => $tok,
        'user'        => $user,
        'permissions' => $perms,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    // Logout: revoke the current session token
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $auth    = $headers['Authorization'] ?? $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (strpos($auth, 'Bearer ') === 0) {
        $tok = substr($auth, 7);
        db()->prepare("UPDATE user_sessions SET is_revoked = 1 WHERE session_token = ?")
           ->execute([$tok]);
    }
    out(200, ['message' => 'Logged out']);
}

out(405, ['error' => 'Method not allowed']);
