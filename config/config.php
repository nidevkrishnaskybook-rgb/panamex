<?php
/**
 * Panamex Logistics Management OS
 * Direct Database Configuration (Local + Hostinger)
 *
 * On Hostinger: replace PUT_YOUR_MYSQL_PASSWORD_HERE below with your MySQL password,
 * OR create config/config.local.php returning your array so git pull never overwrites it.
 */

$localOverride = __DIR__ . '/config.local.php';
if (file_exists($localOverride)) {
    return include $localOverride;
}

$httpHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
$hostOnly = explode(':', $httpHost)[0];
$isLocal = in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true) || php_sapi_name() === 'cli';

if ($isLocal) {
    return [
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => 'panamex_db',
        'db_user' => 'root',
        'db_pass' => '',
        'charset' => 'utf8mb4',
    ];
}

// Hostinger Production MySQL Connection
return [
    'db_host'          => 'localhost',
    'db_fallback_host' => 'srv1948.hstgr.io',
    'db_port'          => '3306',
    'db_name'          => 'u639629121_panamex',
    'db_user'          => 'u639629121_panamexmain',
    'db_pass'          => 'PUT_YOUR_MYSQL_PASSWORD_HERE',
    'charset'          => 'utf8mb4',
];
