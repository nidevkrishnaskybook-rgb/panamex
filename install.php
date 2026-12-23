<?php
/**
 * Panamex Logistics Management OS - 1-Click Database Installer
 * Designed for Laragon / Apache / Nginx / Hostinger PHP & MySQL environments
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$configFile = __DIR__ . '/config/config.php';
$schemaFile = __DIR__ . '/database/schema.sql';
$isInstalled = file_exists($configFile);
$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dbHost = trim($_POST['db_host'] ?? 'srv1948.hstgr.io');
    $dbPort = trim($_POST['db_port'] ?? '3306');
    $dbName = trim($_POST['db_name'] ?? 'panamex_db');
    $dbUser = trim($_POST['db_user'] ?? 'root');
    $dbPass = $_POST['db_pass'] ?? '';

    $adminName = trim($_POST['admin_name'] ?? 'Captain David Vagi');
    $adminEmail = trim($_POST['admin_email'] ?? 'd.vagi@panamex.com.pg');
    $adminPass = trim($_POST['admin_pass'] ?? 'admin123');

    if (empty($dbName) || empty($dbUser)) {
        $error = "Please fill in all required database details (Database Name & Username).";
    } else {
        try {
            $safeDbName = str_replace('`', '', $dbName);
            $pdoOpts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ];
            $hostsToTry = [$dbHost];
            if ($dbHost !== 'localhost' && $dbHost !== '127.0.0.1') {
                $hostsToTry[] = 'localhost';
            }

            $pdo = null;
            $lastEx = null;
            foreach ($hostsToTry as $tryHost) {
                $tryDsn = "mysql:host={$tryHost};port={$dbPort};dbname={$safeDbName};charset=utf8mb4";
                try {
                    $pdo = new PDO($tryDsn, $dbUser, $dbPass, $pdoOpts);
                    $dbHost = $tryHost;
                    break;
                } catch (PDOException $connectEx) {
                    $lastEx = $connectEx;
                    if (strpos($connectEx->getMessage(), '1049') !== false || $connectEx->getCode() == 1049) {
                        $serverDsn = "mysql:host={$tryHost};port={$dbPort};charset=utf8mb4";
                        $serverPdo = new PDO($serverDsn, $dbUser, $dbPass, $pdoOpts);
                        $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                        $pdo = new PDO($tryDsn, $dbUser, $dbPass, $pdoOpts);
                        $dbHost = $tryHost;
                        break;
                    }
                }
            }
            if (!$pdo) {
                throw $lastEx ?: new Exception("Unable to connect to MySQL.");
            }

            // 3. Execute database/schema.sql statement-by-statement for strict MariaDB/MySQL compatibility
            if (!file_exists($schemaFile)) {
                throw new Exception("schema.sql file not found at " . htmlspecialchars($schemaFile));
            }
            $sql = file_get_contents($schemaFile);
            $lines = preg_split('/\R/', $sql);
            $cleanLines = [];
            foreach ($lines as $line) {
                $trimmed = ltrim($line);
                if (strpos($trimmed, '--') === 0 || $trimmed === '') continue;
                $cleanLines[] = $line;
            }
            $statements = array_filter(array_map('trim', explode(';', implode("\n", $cleanLines))));
            foreach ($statements as $stmtSql) {
                if ($stmtSql !== '') {
                    $pdo->exec($stmtSql);
                }
            }

            require_once __DIR__ . '/config/db.php';
            ensureSchemaUpToDate($pdo);

            // 4. Upsert default users with secure hashed passwords
            $initialUsers = [
                [
                    'id' => 'usr_admin',
                    'username' => 'admin',
                    'name' => $adminName,
                    'email' => $adminEmail,
                    'password' => password_hash($adminPass !== '' ? $adminPass : 'admin123', PASSWORD_DEFAULT),
                    'role' => 'admin',
                    'active' => 1,
                    'memoji' => '🧔🏻‍♂️'
                ],
                [
                    'id' => 'usr_mgr',
                    'username' => 'manager',
                    'name' => 'Sarah Kila (Shipping Lead)',
                    'email' => 's.kila@panamex.com.pg',
                    'password' => password_hash('manager123', PASSWORD_DEFAULT),
                    'role' => 'manager',
                    'active' => 1,
                    'memoji' => '👩🏼‍💼'
                ],
                [
                    'id' => 'usr_staff',
                    'username' => 'staff',
                    'name' => 'Peter Kaupa (Yard Ops)',
                    'email' => 'p.kaupa@panamex.com.pg',
                    'password' => password_hash('staff123', PASSWORD_DEFAULT),
                    'role' => 'staff',
                    'active' => 1,
                    'memoji' => '👨🏾‍💻'
                ]
            ];

            $userStmt = $pdo->prepare("INSERT INTO users (id, username, name, email, password, role, active, memoji, raw_data)
                VALUES (:id, :username, :name, :email, :password, :role, :active, :memoji, :raw_data)
                ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    email = VALUES(email),
                    password = VALUES(password),
                    role = VALUES(role),
                    active = VALUES(active)");

            foreach ($initialUsers as $u) {
                $safeRaw = $u;
                unset($safeRaw['password']);
                $userStmt->execute([
                    ':id' => $u['id'],
                    ':username' => $u['username'],
                    ':name' => $u['name'],
                    ':email' => $u['email'],
                    ':password' => $u['password'],
                    ':role' => $u['role'],
                    ':active' => $u['active'],
                    ':memoji' => $u['memoji'],
                    ':raw_data' => json_encode($safeRaw, JSON_UNESCAPED_UNICODE)
                ]);
            }

            // 5. Write config/config.php
            if (!is_dir(__DIR__ . '/config')) {
                mkdir(__DIR__ . '/config', 0755, true);
            }

            $configContent = "<?php\n/**\n * Panamex Database Config\n * Auto-generated by install.php on " . date('Y-m-d H:i:s') . "\n */\nreturn " . var_export([
                'db_host' => $dbHost,
                'db_port' => $dbPort,
                'db_name' => $safeDbName,
                'db_user' => $dbUser,
                'db_pass' => $dbPass,
                'charset' => 'utf8mb4'
            ], true) . ";\n";

            if (@file_put_contents($configFile, $configContent) === false) {
                throw new Exception("Database tables were created, but could not write config/config.php. Please set permissions on /config/ to 755.");
            }
            $success = true;
            $isInstalled = true;

        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Panamex Logistics OS — PHP &amp; MySQL Installer</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html { background-color: #0E0E11; }
  body {
    font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
    background-color: #0E0E11;
    background-image: radial-gradient(circle at 18% 12%, rgba(200, 37, 87, 0.16) 0%, rgba(122, 13, 50, 0.08) 38%, #0E0E11 75%);
    color: #F4F4F6;
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    padding: 24px 16px;
  }
  .card {
    background: rgba(23, 23, 28, 0.92);
    border: 1px solid rgba(255,255,255,0.09);
    border-radius: 24px;
    width: 100%;
    max-width: 580px;
    padding: 32px;
    box-shadow: 0 28px 60px rgba(0,0,0,0.55);
  }
  .brand-header {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 24px;
    padding-bottom: 18px;
    border-bottom: 1px solid rgba(255,255,255,0.07);
  }
  .brand-logo {
    width: 46px;
    height: 46px;
    background: radial-gradient(circle at 28% 28%, rgba(200, 37, 87, 0.22), rgba(255, 255, 255, 0.04));
    border: 1px solid rgba(255,255,255,0.12);
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .brand-title h1 {
    font-size: 18px;
    font-weight: 700;
    color: #F4F5F3;
    letter-spacing: -0.02em;
  }
  .brand-title p {
    font-size: 12px;
    color: #92968F;
    margin-top: 2px;
  }
  .alert-error {
    background: rgba(242, 118, 107, 0.15);
    border: 1px solid rgba(242, 118, 107, 0.35);
    color: #FCA5A5;
    padding: 12px 14px;
    border-radius: 12px;
    font-size: 12px;
    margin-bottom: 20px;
    line-height: 1.4;
  }
  .alert-success {
    background: rgba(200, 37, 87, 0.14);
    border: 1px solid rgba(200, 37, 87, 0.35);
    color: #F9A8BF;
    padding: 18px;
    border-radius: 16px;
    font-size: 13px;
    margin-bottom: 20px;
    text-align: center;
  }
  .form-group { margin-bottom: 14px; }
  .form-group label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #92968F;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    margin-bottom: 6px;
  }
  .form-group input {
    width: 100%;
    background: rgba(18, 20, 18, 0.85);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 12px;
    padding: 10px 14px;
    color: #F4F5F3;
    font-size: 13px;
    font-family: inherit;
    outline: none;
    transition: border-color 0.2s;
  }
  .form-group input:focus { border-color: #C82557; }
  .form-row { display: grid; grid-template-columns: 2fr 1fr; gap: 12px; }
  .section-tag {
    font-size: 11px;
    font-weight: 700;
    color: #E86A8D;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    margin-top: 18px;
    margin-bottom: 12px;
    display: block;
  }
  .btn-submit {
    width: 100%;
    background: linear-gradient(135deg, #C82557 0%, #8A0F38 100%);
    color: #FFFFFF;
    border: none;
    padding: 13px 20px;
    font-size: 14px;
    font-weight: 700;
    border-radius: 999px;
    cursor: pointer;
    margin-top: 10px;
    transition: background 0.2s, transform 0.15s;
  }
  .btn-submit:hover { background: linear-gradient(135deg, #DE3B6E 0%, #9E1442 100%); transform: translateY(-1px); }
  .btn-launch {
    display: inline-block;
    background: linear-gradient(135deg, #C82557 0%, #8A0F38 100%);
    color: #FFFFFF;
    text-decoration: none;
    padding: 11px 26px;
    font-size: 13.5px;
    font-weight: 700;
    border-radius: 999px;
    margin-top: 14px;
  }
  .hint-box {
    background: rgba(255,255,255,0.03);
    border: 1px dashed rgba(255,255,255,0.1);
    padding: 12px;
    border-radius: 12px;
    font-size: 11px;
    color: #92968F;
    margin-top: 18px;
    line-height: 1.5;
  }
</style>
</head>
<body>

<div class="card">
  <div class="brand-header">
    <div class="brand-logo">
      <svg width="28" height="28" viewBox="0 0 100 100">
        <path fill="#C82557" d="M 33.1 64.1 A 22 22 0 0 1 57.5 29.3 L 55.0 36.4 L 68.7 29.2 L 64.2 11.0 L 61.6 18.0 A 34 34 0 0 0 16.5 44.0 L 6.0 44.0 L 6.0 56.0 L 16.5 56.0 A 34 34 0 0 0 24.0 71.9 Z" />
        <path fill="#F4F5F3" d="M 33.1 64.1 A 22 22 0 0 1 57.5 29.3 L 55.0 36.4 L 68.7 29.2 L 64.2 11.0 L 61.6 18.0 A 34 34 0 0 0 16.5 44.0 L 6.0 44.0 L 6.0 56.0 L 16.5 56.0 A 34 34 0 0 0 24.0 71.9 Z" transform="rotate(180 50 50)" />
      </svg>
    </div>
    <div class="brand-title">
      <h1>Panamex Logistics Management OS</h1>
      <p>PHP 8 &amp; MySQL 1-Click Database Installer</p>
    </div>
  </div>

  <?php if ($success): ?>
    <div class="alert-success">
      <h3 style="font-size: 16px; margin-bottom: 6px;">Installation Completed Successfully</h3>
      <p style="color: #F4F4F6; font-size: 12px;">MySQL schema created, default users seeded with hashed passwords, and <code>config/config.php</code> updated.</p>
      <div style="margin-top: 12px;">
        <a href="index.php" class="btn-launch">Launch Panamex System &rarr;</a>
      </div>
    </div>
  <?php else: ?>

    <?php if ($error): ?>
      <div class="alert-error">
        <strong>Error:</strong> <?php echo htmlspecialchars($error); ?>
      </div>
    <?php elseif ($isInstalled): ?>
      <div style="background: rgba(142, 197, 252, 0.12); border: 1px solid rgba(142, 197, 252, 0.3); color: #8EC5FC; padding: 12px 14px; border-radius: 12px; font-size: 12px; margin-bottom: 20px;">
        <strong>Notice:</strong> Panamex is already installed. Submitting below will test, migrate, and update database credentials.
        <div style="margin-top: 8px;">
          <a href="index.php" style="color: #E86A8D; font-weight: 700;">&rarr; Go directly to Panamex Login</a>
        </div>
      </div>
    <?php endif; ?>

    <form method="POST">
      <span class="section-tag">1. MySQL Database Settings</span>

      <div class="form-row">
        <div class="form-group">
          <label>MySQL Host (Hostinger Server / localhost fallback)</label>
          <input type="text" name="db_host" value="<?php echo htmlspecialchars($_POST['db_host'] ?? 'srv1948.hstgr.io'); ?>" required>
        </div>
        <div class="form-group">
          <label>Port</label>
          <input type="text" name="db_port" value="<?php echo htmlspecialchars($_POST['db_port'] ?? '3306'); ?>" required>
        </div>
      </div>

      <div class="form-group">
        <label>Database Name (from Hostinger hPanel)</label>
        <input type="text" name="db_name" placeholder="e.g. u639629121_panamex" value="<?php echo htmlspecialchars($_POST['db_name'] ?? 'u639629121_panamex'); ?>" required>
      </div>

      <div class="form-group">
        <label>Database Username (from Hostinger hPanel)</label>
        <input type="text" name="db_user" placeholder="e.g. u639629121_panamexmain" value="<?php echo htmlspecialchars($_POST['db_user'] ?? 'u639629121_panamexmain'); ?>" required>
      </div>

      <div class="form-group">
        <label>Database Password</label>
        <div style="position:relative;display:flex;align-items:center;">
          <input type="password" id="dbPassInput" name="db_pass" placeholder="Enter your Hostinger MySQL password" value="<?php echo htmlspecialchars($_POST['db_pass'] ?? ''); ?>" style="padding-right:64px;" autofocus required>
          <button type="button" onclick="var i=document.getElementById('dbPassInput');var show=i.type==='password';i.type=show?'text':'password';this.textContent=show?'Hide':'Show';" style="position:absolute;right:8px;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.12);color:#F4F4F6;border-radius:8px;padding:4px 9px;font-size:11px;font-weight:600;cursor:pointer;">Show</button>
        </div>
      </div>

      <span class="section-tag">2. Admin User Credentials</span>
      <div class="form-group">
        <label>Admin Full Name</label>
        <input type="text" name="admin_name" value="<?php echo htmlspecialchars($_POST['admin_name'] ?? 'Captain David Vagi'); ?>">
      </div>

      <div class="form-row">
        <div class="form-group">
          <label>Admin Email</label>
          <input type="email" name="admin_email" value="<?php echo htmlspecialchars($_POST['admin_email'] ?? 'd.vagi@panamex.com.pg'); ?>">
        </div>
        <div class="form-group">
          <label>Admin Password</label>
          <input type="text" name="admin_pass" value="<?php echo htmlspecialchars($_POST['admin_pass'] ?? 'admin123'); ?>">
        </div>
      </div>

      <button type="submit" class="btn-submit">Test &amp; Complete Installation &rarr;</button>
    </form>

    <div class="hint-box">
      <strong>Local / Hostinger Tip:</strong> Creates the database automatically if permissions allow, applies <code>database/schema.sql</code>, and saves credentials to <code>config/config.php</code>.
    </div>

  <?php endif; ?>
</div>

</body>
</html>
