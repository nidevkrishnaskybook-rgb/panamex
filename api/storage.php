<?php
/**
 * Panamex Logistics Management OS
 * Unified MySQL Synchronization & REST Storage API
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/db.php';

applySecurityHeaders();
checkRateLimit('api_read', 180, 60);

if (!isDbConfigured()) {
    http_response_code(503);
    echo json_encode([
        'status' => 'not_configured',
        'error' => 'Hostinger MySQL password not configured. Create config/config.local.php or set db_pass in config/config.php.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = getDbConnection();
    seedDefaultUsersIfEmpty($pdo);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'db_error',
        'error' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $key = isset($_GET['key']) ? trim($_GET['key']) : '';

    if ($key === 'ping' || isset($_GET['ping'])) {
        $cf = getCloudflareMetadata();
        echo json_encode([
            'status' => 'ok',
            'server_time' => date('c'),
            'database' => 'connected',
            'security' => [
                'cloudflare_waf' => $cf['is_cloudflare'],
                'cf_ray' => $cf['cf_ray'],
                'client_ip' => $cf['client_ip'],
                'csrf_active' => !empty($_SESSION['panamex_csrf_token'])
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($key === 'csrf-token') {
        echo json_encode(['csrf_token' => getCsrfToken()]);
        exit;
    }

    if ($key === 'cloudflare-info') {
        echo json_encode(getCloudflareMetadata(), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($key === 'security-audit') {
        require_once __DIR__ . '/security-audit.php';
        exit;
    }

    try {
        switch ($key) {
            case 'containers-v2':
                $stmt = $pdo->query("SELECT * FROM containers ORDER BY created_at DESC");
                $rows = $stmt->fetchAll();
                $result = [];
                foreach ($rows as $row) {
                    $item = !empty($row['raw_data']) ? json_decode($row['raw_data'], true) : [];
                    if (!is_array($item)) $item = [];
                    $item['id'] = $row['id'];
                    $item['containerNo'] = $row['container_no'] ?? ($item['containerNo'] ?? '');
                    $item['invoiceNo'] = $row['invoice_no'] ?? ($item['invoiceNo'] ?? '');
                    $item['jobNo'] = $row['job_no'] ?? ($item['jobNo'] ?? '');
                    $item['customsJobNo'] = $row['customs_job_no'] ?? ($item['customsJobNo'] ?? '');
                    $item['pplNo'] = $row['ppl_no'] ?? ($item['pplNo'] ?? '');
                    $item['customerRef'] = $row['customer_ref'] ?? ($item['customerRef'] ?? '');
                    $item['shippingLine'] = $row['shipping_line'] ?? ($item['shippingLine'] ?? '');
                    $item['loadPort'] = $row['load_port'] ?? ($item['loadPort'] ?? '');
                    $item['dischargePort'] = $row['discharge_port'] ?? ($item['dischargePort'] ?? '');
                    $item['vesselName'] = $row['vessel_name'] ?? ($item['vesselName'] ?? '');
                    $item['voyageNo'] = $row['voyage_no'] ?? ($item['voyageNo'] ?? '');
                    $item['containerType'] = $row['container_type'] ?? ($item['containerType'] ?? '');
                    $item['productDescription'] = $row['product_description'] ?? ($item['productDescription'] ?? '');
                    $item['containerCount'] = (int)($row['container_count'] ?? ($item['containerCount'] ?? 1));
                    $item['operationalStage'] = $row['operational_stage'] ?? ($item['operationalStage'] ?? 'Stage 1: Uploading Data');
                    $item['status'] = $row['status'] ?? ($item['status'] ?? 'Within Free Time');
                    $item['location'] = $row['depot'] ?? ($item['location'] ?? '');
                    $item['etd'] = $row['etd_date'] ?? ($item['etd'] ?? '');
                    $item['eta'] = $row['eta_date'] ?? ($item['eta'] ?? '');
                    $item['fullDischargeDate'] = $row['discharge_date'] ?? ($item['fullDischargeDate'] ?? '');
                    $item['clearanceDate'] = $row['clearance_date'] ?? ($item['clearanceDate'] ?? '');
                    $item['freeDays'] = (int)($row['free_days'] ?? ($item['freeDays'] ?? 14));
                    $item['portFreeDays'] = (int)($row['port_free_days'] ?? ($item['portFreeDays'] ?? 5));
                    $item['dueDate'] = $row['due_date'] ?? ($item['dueDate'] ?? '');
                    $item['emptyReturnDate'] = $row['returned_date'] ?? ($item['emptyReturnDate'] ?? '');
                    $item['eirDate'] = $row['eir_date'] ?? ($item['eirDate'] ?? '');
                    $item['stage2Moved'] = !empty($row['stage2_moved']);
                    $item['stage2InProgress'] = !empty($row['stage2_in_progress']);
                    $item['stage3Moved'] = !empty($row['stage3_moved']);
                    $item['statusLocked'] = !empty($row['status_locked']);
                    $item['notes'] = $row['notes'] ?? ($item['notes'] ?? '');
                    $item['createdAt'] = $row['created_at'] ?? ($item['createdAt'] ?? date('c'));
                    $item['updatedAt'] = $row['updated_at'] ?? ($item['updatedAt'] ?? date('c'));
                    $result[] = $item;
                }
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                break;

            case 'clearance-shipments-v2':
                $stmt = $pdo->query("SELECT * FROM clearance_shipments ORDER BY created_at DESC");
                $rows = $stmt->fetchAll();
                $result = [];
                foreach ($rows as $row) {
                    $item = !empty($row['raw_data']) ? json_decode($row['raw_data'], true) : [];
                    if (!is_array($item)) $item = [];
                    $item['id'] = $row['id'];
                    $item['invoiceNo'] = $row['invoice_no'] ?? ($item['invoiceNo'] ?? '');
                    $item['customsJobNo'] = $row['customs_job_no'] ?? ($item['customsJobNo'] ?? '');
                    $item['status'] = $row['status'] ?? ($item['status'] ?? 'Pending Customs Clearance');
                    $result[] = $item;
                }
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                break;

            case 'users-v1':
                $stmt = $pdo->query("SELECT * FROM users ORDER BY created_at ASC");
                $rows = $stmt->fetchAll();
                $result = [];
                foreach ($rows as $row) {
                    $item = !empty($row['raw_data']) ? json_decode($row['raw_data'], true) : [];
                    if (!is_array($item)) $item = [];
                    unset($item['password']);
                    $item['id'] = $row['id'];
                    $item['username'] = $row['username'];
                    $item['name'] = $row['name'];
                    $item['email'] = $row['email'];
                    $rawRole = strtolower(trim((string)($row['role'] ?? 'staff')));
                    $normRole = ($rawRole === 'admin' || $rawRole === 'administrator') ? 'Admin'
                        : (($rawRole === 'manager' || $rawRole === 'shipping_manager') ? 'Manager' : 'Staff');
                    $item['role'] = $normRole;
                    $item['active'] = !empty($row['active']);
                    $item['memoji'] = $row['memoji'] ?? ($item['memoji'] ?? '👤');
                    $result[] = $item;
                }
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                break;

            case 'audit-log-v1':
                $stmt = $pdo->query("SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 500");
                $rows = $stmt->fetchAll();
                $result = [];
                foreach ($rows as $row) {
                    $changes = !empty($row['changes']) ? json_decode($row['changes'], true) : [];
                    $result[] = [
                        'id' => $row['id'],
                        'action' => $row['action'],
                        'containerId' => $row['container_id'],
                        'containerNo' => $row['container_no'],
                        'userName' => $row['user_name'],
                        'userRole' => $row['user_role'],
                        'ipAddress' => $row['ip_address'],
                        'cfRay' => $row['cf_ray'],
                        'changes' => $changes,
                        'timestamp' => $row['created_at']
                    ];
                }
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                break;

            case 'portflow_email_notifications':
                $stmt = $pdo->query("SELECT * FROM email_notifications ORDER BY sent_at DESC LIMIT 200");
                $rows = $stmt->fetchAll();
                $result = [];
                foreach ($rows as $row) {
                    $item = !empty($row['raw_data']) ? json_decode($row['raw_data'], true) : [];
                    if (!is_array($item)) $item = [];
                    $item['id'] = $row['id'];
                    $item['to'] = $row['recipient'];
                    $item['cc'] = $row['cc_emails'];
                    $item['subject'] = $row['subject'];
                    $item['body'] = $row['body'];
                    $item['type'] = $row['email_type'];
                    $item['containerId'] = $row['container_id'];
                    $item['containerNo'] = $row['container_no'];
                    $item['invoiceNo'] = $row['invoice_no'];
                    $item['status'] = $row['status'];
                    $item['sentBy'] = $row['sent_by'];
                    $item['sentAt'] = $row['sent_at'];
                    $result[] = $item;
                }
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                break;

            case 'current-user-v1':
                $currUser = $_SESSION['panamex_current_user_id'] ?? null;
                echo json_encode($currUser);
                break;

            default:
                $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
                $stmt->execute([$key]);
                $val = $stmt->fetchColumn();
                if ($val !== false && $val !== null) {
                    echo $val;
                } else {
                    echo json_encode(null);
                }
                break;
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($method === 'POST') {
    checkRateLimit('api_write', 90, 60);

    // Enforce CSRF token when header or session token is active
    $incomingToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!empty($_SESSION['panamex_csrf_token']) && $incomingToken !== null && !validateCsrfToken($incomingToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid CSRF token. Please refresh the page.']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true);

    if (!is_array($data) || !isset($data['key'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid payload. "key" is required.']);
        exit;
    }

    $key = trim($data['key']);
    $value = $data['value'] ?? null;
    $clientIp = getClientIp();
    $cf = getCloudflareMetadata();
    $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', 0, 255);

    $formatDate = function($d) {
        if (empty($d)) return null;
        $ts = strtotime((string)$d);
        return $ts ? date('Y-m-d', $ts) : null;
    };

    try {
        switch ($key) {
            case 'containers-v2':
                if (is_array($value)) {
                    $pdo->beginTransaction();

                    $sql = "INSERT INTO containers (
                        id, container_no, invoice_no, job_no, customs_job_no, ppl_no, customer_ref,
                        shipping_line, load_port, discharge_port, vessel_name, voyage_no, vessel_voyage,
                        container_type, product_description, container_count, operational_stage, status,
                        depot, etd_date, eta_date, discharge_date, clearance_date, free_days, port_free_days,
                        due_date, destuff_date, returned_date, eir_date,
                        stage2_moved, stage2_in_progress, stage3_moved, status_locked,
                        notes, raw_data, created_by, updated_by
                    ) VALUES (
                        :id, :container_no, :invoice_no, :job_no, :customs_job_no, :ppl_no, :customer_ref,
                        :shipping_line, :load_port, :discharge_port, :vessel_name, :voyage_no, :vessel_voyage,
                        :container_type, :product_description, :container_count, :operational_stage, :status,
                        :depot, :etd_date, :eta_date, :discharge_date, :clearance_date, :free_days, :port_free_days,
                        :due_date, :destuff_date, :returned_date, :eir_date,
                        :stage2_moved, :stage2_in_progress, :stage3_moved, :status_locked,
                        :notes, :raw_data, :created_by, :updated_by
                    ) ON DUPLICATE KEY UPDATE
                        container_no = VALUES(container_no),
                        invoice_no = VALUES(invoice_no),
                        job_no = VALUES(job_no),
                        customs_job_no = VALUES(customs_job_no),
                        ppl_no = VALUES(ppl_no),
                        customer_ref = VALUES(customer_ref),
                        shipping_line = VALUES(shipping_line),
                        load_port = VALUES(load_port),
                        discharge_port = VALUES(discharge_port),
                        vessel_name = VALUES(vessel_name),
                        voyage_no = VALUES(voyage_no),
                        vessel_voyage = VALUES(vessel_voyage),
                        container_type = VALUES(container_type),
                        product_description = VALUES(product_description),
                        container_count = VALUES(container_count),
                        operational_stage = VALUES(operational_stage),
                        status = VALUES(status),
                        depot = VALUES(depot),
                        etd_date = VALUES(etd_date),
                        eta_date = VALUES(eta_date),
                        discharge_date = VALUES(discharge_date),
                        clearance_date = VALUES(clearance_date),
                        free_days = VALUES(free_days),
                        port_free_days = VALUES(port_free_days),
                        due_date = VALUES(due_date),
                        destuff_date = VALUES(destuff_date),
                        returned_date = VALUES(returned_date),
                        eir_date = VALUES(eir_date),
                        stage2_moved = VALUES(stage2_moved),
                        stage2_in_progress = VALUES(stage2_in_progress),
                        stage3_moved = VALUES(stage3_moved),
                        status_locked = VALUES(status_locked),
                        notes = VALUES(notes),
                        raw_data = VALUES(raw_data),
                        updated_by = VALUES(updated_by)";

                    $stmt = $pdo->prepare($sql);
                    $existingIds = [];

                    foreach ($value as $c) {
                        if (!is_array($c) || empty($c['id'])) continue;
                        $existingIds[] = $c['id'];

                        $vesselName = $c['vesselName'] ?? ($c['vessel_name'] ?? null);
                        $voyageNo = $c['voyageNo'] ?? ($c['voyage_no'] ?? null);
                        $vesselVoyage = $c['vesselVoyage'] ?? trim((string)$vesselName . ' ' . (string)$voyageNo);

                        $stmt->execute([
                            ':id' => $c['id'],
                            ':container_no' => $c['containerNo'] ?? ($c['container_no'] ?? null),
                            ':invoice_no' => $c['invoiceNo'] ?? ($c['invoice_no'] ?? null),
                            ':job_no' => $c['jobNo'] ?? ($c['job_no'] ?? null),
                            ':customs_job_no' => $c['customsJobNo'] ?? ($c['customs_job_no'] ?? null),
                            ':ppl_no' => $c['pplNo'] ?? ($c['ppl_no'] ?? null),
                            ':customer_ref' => $c['customerRef'] ?? ($c['customer_ref'] ?? null),
                            ':shipping_line' => $c['shippingLine'] ?? ($c['shipping_line'] ?? null),
                            ':load_port' => $c['loadPort'] ?? ($c['load_port'] ?? null),
                            ':discharge_port' => $c['dischargePort'] ?? ($c['discharge_port'] ?? null),
                            ':vessel_name' => $vesselName,
                            ':voyage_no' => $voyageNo,
                            ':vessel_voyage' => $vesselVoyage !== '' ? $vesselVoyage : null,
                            ':container_type' => $c['containerType'] ?? ($c['container_type'] ?? null),
                            ':product_description' => $c['productDescription'] ?? ($c['product_description'] ?? null),
                            ':container_count' => (int)($c['containerCount'] ?? ($c['container_count'] ?? 1)),
                            ':operational_stage' => $c['operationalStage'] ?? ($c['operational_stage'] ?? 'Stage 1: Uploading Data'),
                            ':status' => $c['status'] ?? 'Within Free Time',
                            ':depot' => $c['location'] ?? ($c['depot'] ?? null),
                            ':etd_date' => $formatDate($c['etd'] ?? ($c['etdDate'] ?? null)),
                            ':eta_date' => $formatDate($c['eta'] ?? ($c['etaDate'] ?? null)),
                            ':discharge_date' => $formatDate($c['fullDischargeDate'] ?? ($c['dischargeDate'] ?? null)),
                            ':clearance_date' => $formatDate($c['clearanceDate'] ?? null),
                            ':free_days' => (int)($c['freeDays'] ?? 14),
                            ':port_free_days' => (int)($c['portFreeDays'] ?? 5),
                            ':due_date' => $formatDate($c['dueDate'] ?? null),
                            ':destuff_date' => $formatDate($c['destuffDate'] ?? ($c['destuffingDate'] ?? null)),
                            ':returned_date' => $formatDate($c['emptyReturnDate'] ?? ($c['returnedDate'] ?? null)),
                            ':eir_date' => $formatDate($c['eirDate'] ?? null),
                            ':stage2_moved' => !empty($c['stage2Moved']) ? 1 : 0,
                            ':stage2_in_progress' => !empty($c['stage2InProgress']) ? 1 : 0,
                            ':stage3_moved' => !empty($c['stage3Moved']) ? 1 : 0,
                            ':status_locked' => !empty($c['statusLocked']) ? 1 : 0,
                            ':notes' => $c['notes'] ?? null,
                            ':raw_data' => json_encode($c, JSON_UNESCAPED_UNICODE),
                            ':created_by' => $c['createdBy'] ?? null,
                            ':updated_by' => $c['updatedBy'] ?? null
                        ]);
                    }

                    if (count($existingIds) > 0) {
                        $placeholders = implode(',', array_fill(0, count($existingIds), '?'));
                        $delStmt = $pdo->prepare("DELETE FROM containers WHERE id NOT IN ($placeholders)");
                        $delStmt->execute($existingIds);
                    } else {
                        $pdo->exec("DELETE FROM containers");
                    }

                    $pdo->commit();
                }
                echo json_encode(['status' => 'success', 'count' => is_array($value) ? count($value) : 0]);
                break;

            case 'clearance-shipments-v2':
                if (is_array($value)) {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("INSERT INTO clearance_shipments (id, invoice_no, customs_job_no, status, raw_data)
                        VALUES (:id, :invoice_no, :customs_job_no, :status, :raw_data)
                        ON DUPLICATE KEY UPDATE
                            invoice_no = VALUES(invoice_no),
                            customs_job_no = VALUES(customs_job_no),
                            status = VALUES(status),
                            raw_data = VALUES(raw_data)");

                    $ids = [];
                    foreach ($value as $item) {
                        if (!is_array($item) || empty($item['id'])) continue;
                        $ids[] = $item['id'];
                        $stmt->execute([
                            ':id' => $item['id'],
                            ':invoice_no' => $item['invoiceNo'] ?? null,
                            ':customs_job_no' => $item['customsJobNo'] ?? null,
                            ':status' => $item['status'] ?? 'Pending Customs Clearance',
                            ':raw_data' => json_encode($item, JSON_UNESCAPED_UNICODE)
                        ]);
                    }

                    if (count($ids) > 0) {
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        $delStmt = $pdo->prepare("DELETE FROM clearance_shipments WHERE id NOT IN ($placeholders)");
                        $delStmt->execute($ids);
                    } else {
                        $pdo->exec("DELETE FROM clearance_shipments");
                    }

                    $pdo->commit();
                }
                echo json_encode(['status' => 'success']);
                break;

            case 'users-v1':
                if (is_array($value)) {
                    $pdo->beginTransaction();
                    $existingStmt = $pdo->query("SELECT id, password FROM users");
                    $existingHashes = [];
                    foreach ($existingStmt->fetchAll() as $er) {
                        $existingHashes[$er['id']] = $er['password'];
                    }

                    $stmt = $pdo->prepare("INSERT INTO users (id, username, name, email, password, role, active, memoji, raw_data)
                        VALUES (:id, :username, :name, :email, :password, :role, :active, :memoji, :raw_data)
                        ON DUPLICATE KEY UPDATE
                            username = VALUES(username),
                            name = VALUES(name),
                            email = VALUES(email),
                            password = VALUES(password),
                            role = VALUES(role),
                            active = VALUES(active),
                            memoji = VALUES(memoji),
                            raw_data = VALUES(raw_data)");

                    $ids = [];
                    foreach ($value as $u) {
                        if (!is_array($u) || empty($u['id'])) continue;
                        $uid = $u['id'];
                        $ids[] = $uid;
                        $rawPass = isset($u['password']) ? trim((string)$u['password']) : '';
                        if ($rawPass !== '') {
                            $pwInfo = password_get_info($rawPass);
                            $finalPass = !empty($pwInfo['algo']) ? $rawPass : password_hash($rawPass, PASSWORD_DEFAULT);
                        } else {
                            $finalPass = $existingHashes[$uid] ?? password_hash('panamex123', PASSWORD_DEFAULT);
                        }

                        $safeRaw = $u;
                        unset($safeRaw['password']);

                        $stmt->execute([
                            ':id' => $uid,
                            ':username' => $u['username'] ?? ('user_' . substr(md5(uniqid()), 0, 8)),
                            ':name' => $u['name'] ?? 'User',
                            ':email' => $u['email'] ?? '',
                            ':password' => $finalPass,
                            ':role' => $u['role'] ?? 'staff',
                            ':active' => !empty($u['active']) ? 1 : 0,
                            ':memoji' => $u['memoji'] ?? '👤',
                            ':raw_data' => json_encode($safeRaw, JSON_UNESCAPED_UNICODE)
                        ]);
                    }
                    if (count($ids) > 0) {
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        $delStmt = $pdo->prepare("DELETE FROM users WHERE id NOT IN ($placeholders)");
                        $delStmt->execute($ids);
                    }
                    $pdo->commit();
                }
                echo json_encode(['status' => 'success']);
                break;

            case 'audit-log-v1':
                if (is_array($value)) {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("INSERT INTO audit_logs (
                        id, action, container_id, container_no, user_name, user_role,
                        ip_address, user_agent, cf_ray, cf_country, changes, created_at
                    ) VALUES (
                        :id, :action, :container_id, :container_no, :user_name, :user_role,
                        :ip_address, :user_agent, :cf_ray, :cf_country, :changes, :created_at
                    ) ON DUPLICATE KEY UPDATE action = VALUES(action)");

                    foreach ($value as $log) {
                        if (!is_array($log) || empty($log['id'])) continue;
                        $tsRaw = $log['timestamp'] ?? null;
                        $tsSql = $tsRaw ? date('Y-m-d H:i:s', strtotime($tsRaw)) : date('Y-m-d H:i:s');
                        $stmt->execute([
                            ':id' => $log['id'],
                            ':action' => $log['action'] ?? 'action',
                            ':container_id' => $log['containerId'] ?? null,
                            ':container_no' => $log['containerNo'] ?? null,
                            ':user_name' => $log['userName'] ?? ($log['user'] ?? null),
                            ':user_role' => $log['userRole'] ?? ($_SESSION['panamex_user_role'] ?? 'user'),
                            ':ip_address' => $clientIp,
                            ':user_agent' => $userAgent,
                            ':cf_ray' => $cf['cf_ray'],
                            ':cf_country' => $cf['cf_country'],
                            ':changes' => json_encode($log['changes'] ?? [], JSON_UNESCAPED_UNICODE),
                            ':created_at' => $tsSql
                        ]);
                    }
                    $pdo->commit();
                }
                echo json_encode(['status' => 'success']);
                break;

            case 'portflow_email_notifications':
                if (is_array($value)) {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("INSERT INTO email_notifications (
                        id, recipient, cc_emails, subject, body, email_type,
                        container_id, container_no, invoice_no, status, sent_by, sent_at, raw_data
                    ) VALUES (
                        :id, :recipient, :cc_emails, :subject, :body, :email_type,
                        :container_id, :container_no, :invoice_no, :status, :sent_by, :sent_at, :raw_data
                    ) ON DUPLICATE KEY UPDATE
                        status = VALUES(status),
                        raw_data = VALUES(raw_data)");

                    foreach ($value as $em) {
                        if (!is_array($em)) continue;
                        $eid = $em['id'] ?? ('em_' . md5(($em['subject'] ?? '') . ($em['sentAt'] ?? uniqid())));
                        $sentAtSql = !empty($em['sentAt']) ? date('Y-m-d H:i:s', strtotime($em['sentAt'])) : date('Y-m-d H:i:s');
                        $stmt->execute([
                            ':id' => $eid,
                            ':recipient' => $em['to'] ?? ($em['recipient'] ?? ''),
                            ':cc_emails' => $em['cc'] ?? null,
                            ':subject' => substr((string)($em['subject'] ?? 'Panamex Alert'), 0, 255),
                            ':body' => $em['body'] ?? '',
                            ':email_type' => $em['type'] ?? 'alert',
                            ':container_id' => $em['containerId'] ?? null,
                            ':container_no' => $em['containerNo'] ?? null,
                            ':invoice_no' => $em['invoiceNo'] ?? null,
                            ':status' => $em['status'] ?? 'Sent',
                            ':sent_by' => $em['sentBy'] ?? null,
                            ':sent_at' => $sentAtSql,
                            ':raw_data' => json_encode($em, JSON_UNESCAPED_UNICODE)
                        ]);
                    }
                    $pdo->commit();
                }
                echo json_encode(['status' => 'success']);
                break;

            case 'current-user-v1':
                $_SESSION['panamex_current_user_id'] = $value;
                echo json_encode(['status' => 'success', 'user' => $value]);
                break;

            default:
                $json = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE);
                $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value)
                    VALUES (:k, :v)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                $stmt->execute([':k' => $key, ':v' => $json]);
                echo json_encode(['status' => 'success', 'key' => $key]);
                break;
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method Not Allowed']);
