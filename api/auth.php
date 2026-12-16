<?php
/**
 * Panamex Logistics Management OS
 * Server-Side Authentication & Security Audit API
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/db.php';

applySecurityHeaders();

if (!isDbConfigured()) {
    http_response_code(503);
    echo json_encode(['status' => 'not_configured', 'error' => 'Database not configured.']);
    exit;
}

try {
    $pdo = getDbConnection();
    seedDefaultUsersIfEmpty($pdo);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'db_error', 'error' => $e->getMessage()]);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

function normalizeAppRole($role) {
    $r = strtolower(trim((string)$role));
    if ($r === 'admin' || $r === 'administrator') return 'Admin';
    if ($r === 'manager' || $r === 'shipping_manager') return 'Manager';
    if ($r === 'staff' || $r === 'yard_staff' || $r === 'yard') return 'Staff';
    return $role ?: 'Staff';
}

function sanitizeUserRecord(array $row) {
    $raw = !empty($row['raw_data']) ? json_decode($row['raw_data'], true) : [];
    if (!is_array($raw)) $raw = [];
    unset($raw['password']);
    return array_merge($raw, [
        'id' => $row['id'],
        'username' => $row['username'],
        'name' => $row['name'],
        'email' => $row['email'],
        'role' => normalizeAppRole($row['role'] ?? 'Staff'),
        'active' => !empty($row['active']),
        'memoji' => $row['memoji'] ?? ($raw['memoji'] ?? '👤')
    ]);
}

function logLoginAttempt(PDO $pdo, $username, $status, $reason = null) {
    try {
        $cf = getCloudflareMetadata();
        $stmt = $pdo->prepare("INSERT INTO `login_security_logs` (username, ip_address, cf_ray, cf_country, status, failure_reason)
            VALUES (:u, :ip, :ray, :country, :st, :reason)");
        $stmt->execute([
            ':u' => substr((string)$username, 0, 64),
            ':ip' => getClientIp(),
            ':ray' => $cf['cf_ray'],
            ':country' => $cf['cf_country'],
            ':st' => $status,
            ':reason' => $reason ? substr($reason, 0, 128) : null
        ]);
    } catch (Exception $e) {
        // Non-fatal logging fallback
    }
}

if ($method === 'GET' && $action === 'session') {
    $uid = $_SESSION['panamex_current_user_id'] ?? null;
    if (!$uid) {
        echo json_encode(['authenticated' => false, 'user' => null]);
        exit;
    }
    $stmt = $pdo->prepare("SELECT * FROM `users` WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $uid]);
    $row = $stmt->fetch();
    if (!$row || empty($row['active'])) {
        unset($_SESSION['panamex_current_user_id'], $_SESSION['panamex_user_role']);
        echo json_encode(['authenticated' => false, 'user' => null]);
        exit;
    }
    echo json_encode(['authenticated' => true, 'user' => sanitizeUserRecord($row)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    $rawInput = file_get_contents('php://input');
    $payload = json_decode($rawInput, true);
    if (!is_array($payload)) $payload = $_POST;

    $postAction = $payload['action'] ?? $action;

    if ($postAction === 'logout') {
        unset($_SESSION['panamex_current_user_id'], $_SESSION['panamex_user_role']);
        echo json_encode(['status' => 'ok', 'authenticated' => false]);
        exit;
    }

    if ($postAction === 'login') {
        checkRateLimit('auth_login', 30, 60);

        $identifier = strtolower(trim((string)($payload['username'] ?? '')));
        $password = trim((string)($payload['password'] ?? ''));

        if ($identifier === '' || $password === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'error' => 'Username and password are required.']);
            exit;
        }

        // Lookup by username, id, email, email prefix, name, or role alias
        $stmt = $pdo->query("SELECT * FROM `users`");
        $allUsers = $stmt->fetchAll();
        $matched = null;
        foreach ($allUsers as $row) {
            $uname = strtolower($row['username'] ?? '');
            $uid = strtolower($row['id'] ?? '');
            $email = strtolower($row['email'] ?? '');
            $emailPrefix = explode('@', $email)[0];
            $name = strtolower($row['name'] ?? '');
            $role = strtolower($row['role'] ?? '');

            if ($identifier === $uname || $identifier === $uid || $identifier === $email || $identifier === $emailPrefix || $identifier === $name) {
                $matched = $row;
                break;
            }
            if ($identifier === 'admin' && ($role === 'admin' || $uid === 'usr_admin')) { $matched = $row; break; }
            if ($identifier === 'manager' && ($role === 'manager' || $uid === 'usr_mgr')) { $matched = $row; break; }
            if ($identifier === 'staff' && ($role === 'staff' || $role === 'yard_staff' || $uid === 'usr_staff')) { $matched = $row; break; }
        }

        if (!$matched) {
            logLoginAttempt($pdo, $identifier, 'FAILED', 'User not found');
            http_response_code(401);
            echo json_encode(['status' => 'error', 'error' => 'Operator username not found. Please verify your credentials.']);
            exit;
        }

        if (empty($matched['active'])) {
            logLoginAttempt($pdo, $matched['username'], 'BLOCKED', 'Account deactivated');
            http_response_code(403);
            echo json_encode(['status' => 'error', 'error' => 'This operator account has been deactivated. Please contact Port Administration.']);
            exit;
        }

        $storedHash = (string)($matched['password'] ?? '');
        $pwInfo = password_get_info($storedHash);
        $valid = false;
        $needsRehash = false;

        if (!empty($pwInfo['algo'])) {
            $valid = password_verify($password, $storedHash);
            $needsRehash = $valid && password_needs_rehash($storedHash, PASSWORD_DEFAULT);
        } else {
            // Legacy plaintext stored in DB -> verify and upgrade to bcrypt/argon hash
            $valid = ($storedHash !== '' && hash_equals($storedHash, $password));
            if ($valid) $needsRehash = true;
        }

        // Preserve default demo alias passwords if matched user is one of seeded demo accounts and still using default
        if (!$valid && in_array($matched['id'], ['usr_admin', 'usr_mgr', 'usr_staff'], true)) {
            $demoDefaults = ['admin123', 'manager123', 'staff123', 'panamex'];
            if (in_array($password, $demoDefaults, true) && $storedHash === '') {
                $valid = true;
                $needsRehash = true;
            }
        }

        if (!$valid) {
            logLoginAttempt($pdo, $matched['username'], 'FAILED', 'Invalid password');
            http_response_code(401);
            echo json_encode(['status' => 'error', 'error' => 'Invalid password. Please check and try again.']);
            exit;
        }

        if ($needsRehash) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $upStmt = $pdo->prepare("UPDATE `users` SET password = :p WHERE id = :id");
            $upStmt->execute([':p' => $newHash, ':id' => $matched['id']]);
        }

        session_regenerate_id(true);
        $_SESSION['panamex_current_user_id'] = $matched['id'];
        $_SESSION['panamex_user_role'] = $matched['role'];

        logLoginAttempt($pdo, $matched['username'], 'SUCCESS', null);

        $userSafe = sanitizeUserRecord($matched);
        echo json_encode([
            'status' => 'ok',
            'authenticated' => true,
            'user' => $userSafe,
            'csrf_token' => getCsrfToken()
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

http_response_code(400);
echo json_encode(['status' => 'error', 'error' => 'Unsupported auth request.']);
