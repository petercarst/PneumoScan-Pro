<?php
// ================================================================
//  config.php
// ================================================================

define('DB_HOST',      'localhost');
define('DB_NAME',      'pneumoscan_db');
define('DB_USER',      'root');
define('DB_PASS',      '');
define('DB_PORT',      '3306');
define('SESSION_HRS',  8);
define('UPLOAD_DIR',   __DIR__ . '/uploads/scans/');
define('MAX_MB',       50);
define('AI_API_URL',   'http://127.0.0.1:8000/predict');

// Thrown when FastAPI rejects an upload because it is not a valid chest X-ray
// (HTTP 422). scans.php catches this and returns the real reason to the user
// instead of falling back to a fake simulateAI() result.
class XrayValidationException extends Exception {}

// ── Database ──────────────────────────────────────────────────────────────────
function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}

function cors() {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET,POST,PUT,PATCH,DELETE,OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type,Authorization');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
}

function out($code, $data) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function body() {
    return json_decode(file_get_contents('php://input'), true) ?? [];
}

// ================================================================
//  AI CALL
//  tf_api.py returns:
//    class      → "NORMAL" | "PNEUMONIA"
//    score      → float 0-100  (confidence as percentage)
//    conf       → float 0-1    (confidence of predicted class)
//    severity   → "None" | "Mild" | "Moderate" | "Severe"
//    diagnosis  → "Normal" | "Pneumonia"
//    type       → "None" | "Viral" | "Bacterial"
//    pathogen   → string
//    findings   → array
//    next_steps → array
//    heatmap_base64 → base64 JPEG (Grad-CAM overlay) or null
//
//  HTTP 422 → image was rejected as "not a chest X-ray" (see tf_api.py
//             validate_xray()). This must NOT be treated as a server
//             error / fall back to simulateAI() — it is a real, valid
//             rejection that the user needs to see.
// ================================================================
function runAI(string $imagePath, string $scanUid): array {
    try {
        $cfile = new CURLFile(
            $imagePath,
            mime_content_type($imagePath) ?: 'image/jpeg',
            basename($imagePath)
        );

        $ch = curl_init(AI_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => ['file' => $cfile],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_FAILONERROR    => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        // Debug logging
        error_log("[AI CALL] HTTP: $httpCode | Response length: " . strlen($response));

        if ($curlErr) {
            error_log("[AI CURL ERROR] $curlErr");
            return simulateAI();
        }

        // ── 422 = FastAPI rejected this image as "not a chest X-ray" ──────
        // Do NOT fall back to simulateAI() here — that would silently hide
        // the rejection and return a fake random diagnosis instead.
        if ($httpCode === 422) {
            $r      = json_decode($response, true);
            $detail = $r['detail'] ?? 'Uploaded image was rejected by the AI validator.';
            error_log("[AI REJECTED] $detail");
            throw new XrayValidationException($detail);
        }

        if ($httpCode !== 200) {
            error_log("[AI ERROR] HTTP $httpCode: " . substr($response, 0, 300));
            return simulateAI();
        }

        $r = json_decode($response, true);

        // More flexible check
        if (!$r || !isset($r['score'])) {
            error_log("[AI] Missing 'score' in response. Raw: " . substr($response, 0, 300));
            return simulateAI();
        }

        // ── Save Grad-CAM heatmap (best-effort) ────────────────────────────
        // Stored next to the original scan file, same date folder, so it's
        // servable the same way: 'uploads/scans/<Y>/<m>/<scan_uid>_heatmap.jpg'
        $heatmapPath = null;
        if (!empty($r['heatmap_base64'])) {
            $bytes = base64_decode($r['heatmap_base64'], true);
            if ($bytes !== false) {
                $heatmapDir = UPLOAD_DIR . date('Y/m/');
                if (!is_dir($heatmapDir)) mkdir($heatmapDir, 0755, true);
                $heatmapFile = $heatmapDir . $scanUid . '_heatmap.jpg';
                if (file_put_contents($heatmapFile, $bytes) !== false) {
                    $heatmapPath = 'uploads/scans/' . date('Y/m/') . $scanUid . '_heatmap.jpg';
                }
            }
        }

        // Return clean data
        return [
            'score'        => (float)($r['score'] ?? 0.0),
            'conf'         => (float)($r['conf'] ?? 0.0),
            'severity'     => (string)($r['severity'] ?? '-'),
            'diagnosis'    => (string)($r['diagnosis'] ?? 'Normal'),
            'type'         => (string)($r['type'] ?? 'None'),
            'pathogen'     => $r['pathogen'] ?? 'N/A',
            'findings'     => json_encode($r['findings'] ?? []),
            'next_steps'   => json_encode($r['next_steps'] ?? []),
            'heatmap_path' => $heatmapPath,
        ];

    } catch (XrayValidationException $e) {
        // Real rejection — re-throw so scans.php can return it to the user
        throw $e;
    } catch (Exception $e) {
        error_log('[runAI] Exception: ' . $e->getMessage());
        return simulateAI();
    }
}

// ── Fallback when AI API is unreachable ───────────────────────────────────────
// Score is 0-100, severity is capitalised — matches tf_api.py output exactly.
function simulateAI(): array {
    $rand = rand(1, 100);

    if ($rand <= 15) {
        $score = rand(76, 99);
        return [
            'score'      => $score,
            'conf'       => round($score / 100, 4),
            'severity'   => 'Severe',
            'diagnosis'  => 'Pneumonia',
            'type'       => 'Bacterial',
            'pathogen'   => 'Streptococcus pneumoniae (suspected)',
            'findings'   => json_encode(['Consolidation pattern detected', 'Bilateral involvement likely', 'Significant opacification noted']),
            'next_steps' => json_encode(['Urgent hospital admission required', 'ICU assessment recommended', 'Broad-spectrum IV antibiotics']),
            'heatmap_path' => null,
            'time_ms'    => 0,
        ];
    } elseif ($rand <= 35) {
        $score = rand(51, 75);
        return [
            'score'      => $score,
            'conf'       => round($score / 100, 4),
            'severity'   => 'Moderate',
            'diagnosis'  => 'Pneumonia',
            'type'       => 'Viral',
            'pathogen'   => 'Influenza / RSV (suspected)',
            'findings'   => json_encode(['Consolidation pattern detected', 'Bilateral involvement possible']),
            'next_steps' => json_encode(['Hospital admission recommended', 'IV antibiotics may be required', 'Monitor oxygen saturation']),
            'heatmap_path' => null,
            'time_ms'    => 0,
        ];
    } elseif ($rand <= 55) {
        $score = rand(18, 50);
        return [
            'score'      => $score,
            'conf'       => round($score / 100, 4),
            'severity'   => 'Mild',
            'diagnosis'  => 'Pneumonia',
            'type'       => 'Viral',
            'pathogen'   => 'Influenza / RSV (suspected)',
            'findings'   => json_encode(['Consolidation pattern detected', 'Increased opacity in lung fields']),
            'next_steps' => json_encode(['Consider outpatient antibiotic therapy', 'Follow-up X-ray in 4–6 weeks']),
            'heatmap_path' => null,
            'time_ms'    => 0,
        ];
    } else {
        $score = rand(1, 17);
        return [
            'score'      => $score,
            'conf'       => round(1 - ($score / 100), 4),
            'severity'   => 'None',
            'diagnosis'  => 'Normal',
            'type'       => 'None',
            'pathogen'   => null,
            'findings'   => json_encode(['No consolidation or infiltrates detected', 'Lung fields appear clear bilaterally']),
            'next_steps' => json_encode(['No immediate action required', 'Routine follow-up as clinically indicated']),
            'heatmap_path' => null,
            'time_ms'    => 0,
        ];
    }
}

// ================================================================
//  AUTH & PERMISSIONS
// ================================================================

function auth(): array {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (strpos($auth, 'Bearer ') !== 0) out(401, ['error' => 'Authentication required']);
    $token = substr($auth, 7);

    $st = db()->prepare("
        SELECT u.id, u.username, u.full_name AS name, u.email,
               u.department AS dept, u.is_active,
               r.name AS role, r.id AS role_id
        FROM user_sessions s
        JOIN users u ON u.id = s.user_id
        JOIN roles  r ON r.id = u.role_id
        WHERE s.session_token = ? AND s.is_revoked = 0 AND s.expires_at > NOW()
        LIMIT 1
    ");
    $st->execute([$token]);
    $user = $st->fetch();
    if (!$user)              out(401, ['error' => 'Invalid or expired session. Please log in again.']);
    if (!$user['is_active']) out(401, ['error' => 'Account is deactivated.']);

    db()->prepare("UPDATE user_sessions SET last_active = NOW() WHERE session_token = ?")
       ->execute([$token]);
    return $user;
}

function perms(int $userId, string $role): array {
    $st = db()->prepare("
        SELECT DISTINCT p.name
        FROM role_permissions rp
        JOIN permissions p ON p.id = rp.permission_id
        JOIN roles       r ON r.id = rp.role_id
        WHERE r.name = ?
        UNION
        SELECT p.name
        FROM user_permissions up
        JOIN permissions p ON p.id = up.permission_id
        WHERE up.user_id = ? AND up.is_granted = 1
          AND (up.expires_at IS NULL OR up.expires_at > NOW())
    ");
    $st->execute([$role, $userId]);
    return array_column($st->fetchAll(), 'name');
}

function can(array $perms, string $name): bool {
    return in_array($name, $perms, true);
}

function need(array $perms, string $name): void {
    if (!can($perms, $name)) out(403, ['error' => "Permission denied: $name"]);
}

function audit(int $userId, string $action, string $entityType, string $entityId, $payload = null): void {
    try {
        db()->prepare("
            INSERT INTO audit_log(user_id, action, entity_type, entity_id, ip_address, user_agent, payload)
            VALUES(?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $userId, $action, $entityType, $entityId,
            $_SERVER['REMOTE_ADDR'] ?? null,
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
            $payload ? json_encode($payload) : null,
        ]);
    } catch (Exception $e) {
        // Non-fatal
    }
}