<?php
/**
 * Panamex Logistics Management OS
 * SQL-Backed Executive Reports & Analytics API
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/db.php';

applySecurityHeaders();
checkRateLimit('api_reports', 90, 60);

if (!isDbConfigured()) {
    http_response_code(503);
    echo json_encode(['status' => 'not_configured', 'error' => 'Database not configured.']);
    exit;
}

try {
    $pdo = getDbConnection();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'db_error', 'error' => $e->getMessage()]);
    exit;
}

$periodType = $_GET['periodType'] ?? 'all';
$year = (int)($_GET['year'] ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
$quarter = (int)($_GET['quarter'] ?? ceil(date('n') / 3));
$basis = $_GET['basis'] ?? 'eta';

$colMap = [
    'eta' => 'eta_date',
    'clearanceDate' => 'clearance_date',
    'emptyReturnDate' => 'returned_date'
];
$dateCol = $colMap[$basis] ?? 'eta_date';

$whereSql = '1=1';
$params = [];
$label = 'All Time (Full Fleet)';

if ($periodType === 'today') {
    $d = date('Y-m-d');
    $whereSql = "`{$dateCol}` BETWEEN :start AND :end";
    $params = [':start' => $d, ':end' => $d];
    $label = 'Today (' . date('d M Y', strtotime($d)) . ')';
} elseif ($periodType === 'yesterday') {
    $d = date('Y-m-d', strtotime('-1 day'));
    $whereSql = "`{$dateCol}` BETWEEN :start AND :end";
    $params = [':start' => $d, ':end' => $d];
    $label = 'Yesterday (' . date('d M Y', strtotime($d)) . ')';
} elseif ($periodType === 'custom') {
    $rawFrom = trim((string)($_GET['dateFrom'] ?? ''));
    $rawTo = trim((string)($_GET['dateTo'] ?? $rawFrom));
    $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFrom) ? $rawFrom : date('Y-m-d');
    $end = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawTo) ? $rawTo : $start;
    if ($start > $end) { $tmp = $start; $start = $end; $end = $tmp; }
    $whereSql = "`{$dateCol}` BETWEEN :start AND :end";
    $params = [':start' => $start, ':end' => $end];
    $label = date('d M Y', strtotime($start)) . ' – ' . date('d M Y', strtotime($end));
} elseif ($periodType === 'monthly') {
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end = date('Y-m-t', strtotime($start));
    $whereSql = "`{$dateCol}` BETWEEN :start AND :end";
    $params = [':start' => $start, ':end' => $end];
    $label = date('F Y', strtotime($start));
} elseif ($periodType === 'quarterly') {
    $sm = ($quarter - 1) * 3 + 1;
    $start = sprintf('%04d-%02d-01', $year, $sm);
    $end = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $sm + 2)));
    $whereSql = "`{$dateCol}` BETWEEN :start AND :end";
    $params = [':start' => $start, ':end' => $end];
    $label = "Q{$quarter} {$year}";
} elseif ($periodType === 'annual') {
    $start = sprintf('%04d-01-01', $year);
    $end = sprintf('%04d-12-31', $year);
    $whereSql = "`{$dateCol}` BETWEEN :start AND :end";
    $params = [':start' => $start, ':end' => $end];
    $label = "Year {$year}";
}

try {
    // Daily demurrage rate from app_settings if set
    $rate = 150;
    $notifStmt = $pdo->prepare("SELECT setting_value FROM `app_settings` WHERE setting_key = 'portflow_notification_settings' LIMIT 1");
    $notifStmt->execute();
    $notifJson = $notifStmt->fetchColumn();
    if ($notifJson) {
        $notif = json_decode($notifJson, true);
        if (is_array($notif) && !empty($notif['demurrageDailyRate'])) {
            $rate = (float)$notif['demurrageDailyRate'];
        }
    }

    // Aggregate SQL summary
    $aggSql = "SELECT
        COUNT(*) AS total_units,
        SUM(CASE WHEN returned_date IS NOT NULL OR status = 'Returned' THEN 1 ELSE 0 END) AS returned_units,
        SUM(CASE WHEN returned_date IS NULL AND status = 'Overdue' THEN 1 ELSE 0 END) AS overdue_units,
        SUM(CASE WHEN returned_date IS NULL AND status = 'Due Soon' THEN 1 ELSE 0 END) AS soon_units,
        SUM(CASE WHEN returned_date IS NULL AND due_date IS NOT NULL AND due_date < CURDATE() THEN DATEDIFF(CURDATE(), due_date) ELSE 0 END) AS total_overdue_days,
        ROUND(AVG(CASE WHEN discharge_date IS NOT NULL AND clearance_date IS NOT NULL AND clearance_date >= discharge_date THEN DATEDIFF(clearance_date, discharge_date) ELSE NULL END), 1) AS avg_clearance_days,
        ROUND(AVG(CASE WHEN clearance_date IS NOT NULL AND returned_date IS NOT NULL AND returned_date >= clearance_date THEN DATEDIFF(returned_date, clearance_date) ELSE NULL END), 1) AS avg_yard_days
        FROM `containers` WHERE {$whereSql}";

    $aggStmt = $pdo->prepare($aggSql);
    $aggStmt->execute($params);
    $agg = $aggStmt->fetch() ?: [];

    // Carrier breakdown SQL
    $lineSql = "SELECT
        COALESCE(NULLIF(TRIM(shipping_line), ''), 'Unspecified') AS name,
        COUNT(*) AS total,
        SUM(CASE WHEN returned_date IS NOT NULL OR status = 'Returned' THEN 1 ELSE 0 END) AS returned,
        SUM(CASE WHEN returned_date IS NULL AND status = 'Overdue' THEN 1 ELSE 0 END) AS overdue
        FROM `containers` WHERE {$whereSql}
        GROUP BY COALESCE(NULLIF(TRIM(shipping_line), ''), 'Unspecified')
        ORDER BY total DESC";
    $lineStmt = $pdo->prepare($lineSql);
    $lineStmt->execute($params);
    $lines = $lineStmt->fetchAll();

    // Port breakdown SQL
    $portSql = "SELECT
        COALESCE(NULLIF(TRIM(discharge_port), ''), 'Unspecified') AS name,
        COUNT(*) AS total,
        SUM(CASE WHEN returned_date IS NOT NULL OR status = 'Returned' THEN 1 ELSE 0 END) AS returned,
        SUM(CASE WHEN returned_date IS NULL AND status = 'Overdue' THEN 1 ELSE 0 END) AS overdue
        FROM `containers` WHERE {$whereSql}
        GROUP BY COALESCE(NULLIF(TRIM(discharge_port), ''), 'Unspecified')
        ORDER BY total DESC";
    $portStmt = $pdo->prepare($portSql);
    $portStmt->execute($params);
    $ports = $portStmt->fetchAll();

    // Matching rows
    $rowStmt = $pdo->prepare("SELECT * FROM `containers` WHERE {$whereSql} ORDER BY COALESCE(due_date, eta_date, created_at) ASC");
    $rowStmt->execute($params);
    $dbRows = $rowStmt->fetchAll();
    $rows = [];
    foreach ($dbRows as $r) {
        $item = !empty($r['raw_data']) ? json_decode($r['raw_data'], true) : [];
        if (!is_array($item)) $item = [];
        $item['id'] = $r['id'];
        $rows[] = $item;
    }

    $total = (int)($agg['total_units'] ?? 0);
    $returned = (int)($agg['returned_units'] ?? 0);
    $overdue = (int)($agg['overdue_units'] ?? 0);
    $overDays = (int)($agg['total_overdue_days'] ?? 0);
    $compliancePct = $total > 0 ? round((max(0, $total - $overdue) / $total) * 100) : 100;

    echo json_encode([
        'status' => 'ok',
        'source' => 'mysql',
        'range' => ['label' => $label, 'periodType' => $periodType, 'basis' => $basis],
        'metrics' => [
            'total' => $total,
            'returned' => $returned,
            'overdue' => $overdue,
            'soon' => (int)($agg['soon_units'] ?? 0),
            'totalOverdueDays' => $overDays,
            'exposureUsd' => $overDays * $rate,
            'rate' => $rate,
            'compliancePct' => $compliancePct,
            'completionPct' => $total > 0 ? round(($returned / $total) * 100) : 0,
            'avgClearance' => $agg['avg_clearance_days'] !== null ? (string)$agg['avg_clearance_days'] : '—',
            'avgYard' => $agg['avg_yard_days'] !== null ? (string)$agg['avg_yard_days'] : '—',
            'linesArr' => $lines,
            'portsArr' => $ports
        ],
        'rows' => $rows
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'error' => $e->getMessage()]);
}
