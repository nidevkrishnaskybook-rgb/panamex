<?php
/**
 * Panamex Logistics Management OS
 * Main Application Entry Point
 * PHP & MySQL Runtime with Cloudflare Edge Security
 */

require_once __DIR__ . '/config/security.php';
applySecurityHeaders();

$configFile = __DIR__ . '/config/config.php';
$dbConfigured = file_exists($configFile);
$dbError = null;
$sessionUserId = $_SESSION['panamex_current_user_id'] ?? null;

if ($dbConfigured) {
    try {
        require_once __DIR__ . '/config/db.php';
        if (!isDbConfigured()) {
            $dbConfigured = false;
            $dbError = 'Hostinger MySQL password not configured in config/config.local.php or config/config.php.';
        } else {
            $pdo = getDbConnection();
            seedDefaultUsersIfEmpty($pdo);
        }
    } catch (Exception $e) {
        $dbConfigured = false;
        $dbError = $e->getMessage();
    }
}

// Get Cloudflare & security metadata
$cf = getCloudflareMetadata();
$csrfToken = getCsrfToken();

// Serve the main application
$html = file_get_contents(__DIR__ . '/index.html');

// Inject live database, session, and security status variables
$dbStatusScript = "<script>
  window.PANAMEX_PHP_BACKEND = true;
  window.PANAMEX_DB_CONNECTED = " . ($dbConfigured ? 'true' : 'false') . ";
  window.PANAMEX_DB_ERROR = " . json_encode($dbError) . ";
  window.PANAMEX_SESSION_USER_ID = " . json_encode($sessionUserId) . ";
  window.PANAMEX_SECURITY = {
    csrfToken: " . json_encode($csrfToken) . ",
    cloudflareWaf: " . ($cf['is_cloudflare'] ? 'true' : 'false') . ",
    cfRay: " . json_encode($cf['cf_ray']) . ",
    cfCountry: " . json_encode($cf['cf_country']) . ",
    clientIp: " . json_encode($cf['client_ip']) . "
  };
  " . ($dbError ? "console.warn('Panamex DB Error: " . addslashes($dbError) . "');" : "") . "
</script>";

$html = str_replace('</head>', $dbStatusScript . "\n</head>", $html);

echo $html;
