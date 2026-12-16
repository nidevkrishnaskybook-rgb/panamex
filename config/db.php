<?php
/**
 * Panamex Logistics Management OS
 * Database Connection, Auto-Migration & Seed Helpers
 */

if (!function_exists('getDbConfigFile')) {
    function getDbConfigFile() {
        return __DIR__ . '/config.php';
    }
}

if (!function_exists('isDbConfigured')) {
    function isDbConfigured() {
        $file = getDbConfigFile();
        if (!file_exists($file)) return false;
        $cfg = include $file;
        return is_array($cfg) && !empty($cfg['db_name']) && !empty($cfg['db_user']);
    }
}

if (!function_exists('getDbConnection')) {
    function getDbConnection() {
        static $pdo = null;
        if ($pdo !== null) return $pdo;

        $file = getDbConfigFile();
        if (!file_exists($file)) {
            throw new Exception("Database configuration file not found. Please run install.php first.");
        }

        $cfg = include $file;
        if (!is_array($cfg) || empty($cfg['db_name'])) {
            throw new Exception("Invalid database configuration. Please re-run install.php.");
        }

        $host = !empty($cfg['db_host']) ? $cfg['db_host'] : 'localhost';
        $port = !empty($cfg['db_port']) ? $cfg['db_port'] : '3306';
        $dbname = $cfg['db_name'];
        $user = $cfg['db_user'];
        $pass = isset($cfg['db_pass']) ? $cfg['db_pass'] : '';
        $charset = !empty($cfg['charset']) ? $cfg['charset'] : 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE {$charset}_unicode_ci"
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            ensureSchemaUpToDate($pdo);
            return $pdo;
        } catch (PDOException $e) {
            throw new Exception("Database Connection Error: " . $e->getMessage());
        }
    }
}

if (!function_exists('ensureSchemaUpToDate')) {
    function ensureSchemaUpToDate(PDO $pdo) {
        static $checked = false;
        if ($checked) return;
        $checked = true;

        try {
            // Ensure email_notifications table exists
            $pdo->exec("CREATE TABLE IF NOT EXISTS `email_notifications` (
                `id` VARCHAR(64) NOT NULL,
                `recipient` VARCHAR(190) NOT NULL,
                `cc_emails` TEXT DEFAULT NULL,
                `subject` VARCHAR(255) NOT NULL,
                `body` LONGTEXT DEFAULT NULL,
                `email_type` VARCHAR(64) DEFAULT 'alert',
                `container_id` VARCHAR(64) DEFAULT NULL,
                `container_no` VARCHAR(64) DEFAULT NULL,
                `invoice_no` VARCHAR(128) DEFAULT NULL,
                `status` VARCHAR(32) DEFAULT 'Sent',
                `sent_by` VARCHAR(128) DEFAULT NULL,
                `sent_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `raw_data` LONGTEXT DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_email_container` (`container_id`),
                KEY `idx_email_sent_at` (`sent_at`),
                KEY `idx_email_type` (`email_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Ensure new relational columns exist on containers
            $cols = $pdo->query("SHOW COLUMNS FROM `containers`")->fetchAll(PDO::FETCH_COLUMN);
            $colMap = array_flip($cols);
            $alters = [];
            if (!isset($colMap['customer_ref'])) $alters[] = "ADD COLUMN `customer_ref` VARCHAR(128) DEFAULT NULL AFTER `ppl_no`";
            if (!isset($colMap['load_port'])) $alters[] = "ADD COLUMN `load_port` VARCHAR(128) DEFAULT NULL AFTER `shipping_line`";
            if (!isset($colMap['vessel_name'])) $alters[] = "ADD COLUMN `vessel_name` VARCHAR(128) DEFAULT NULL AFTER `discharge_port`";
            if (!isset($colMap['voyage_no'])) $alters[] = "ADD COLUMN `voyage_no` VARCHAR(64) DEFAULT NULL AFTER `vessel_name`";
            if (!isset($colMap['product_description'])) $alters[] = "ADD COLUMN `product_description` TEXT DEFAULT NULL AFTER `container_type`";
            if (!isset($colMap['etd_date'])) $alters[] = "ADD COLUMN `etd_date` DATE DEFAULT NULL AFTER `depot`";
            if (!isset($colMap['clearance_date'])) $alters[] = "ADD COLUMN `clearance_date` DATE DEFAULT NULL AFTER `discharge_date`";
            if (!isset($colMap['free_days'])) $alters[] = "ADD COLUMN `free_days` INT DEFAULT 14 AFTER `clearance_date`";
            if (!isset($colMap['port_free_days'])) $alters[] = "ADD COLUMN `port_free_days` INT DEFAULT 5 AFTER `free_days`";
            if (!isset($colMap['eir_date'])) $alters[] = "ADD COLUMN `eir_date` DATE DEFAULT NULL AFTER `returned_date`";

            if (!empty($alters)) {
                $pdo->exec("ALTER TABLE `containers` " . implode(', ', $alters));
            }
        } catch (Exception $e) {
            // Non-fatal if tables aren't created yet (e.g. during install.php)
        }
    }
}

if (!function_exists('seedDefaultUsersIfEmpty')) {
    function seedDefaultUsersIfEmpty(PDO $pdo) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn();
        if ($count > 0) return;

        $defaults = [
            [
                'id' => 'usr_admin',
                'username' => 'admin',
                'name' => 'Captain David Vagi',
                'email' => 'd.vagi@panamex.com.pg',
                'password' => password_hash('admin123', PASSWORD_DEFAULT),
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

        $stmt = $pdo->prepare("INSERT INTO `users` (id, username, name, email, password, role, active, memoji, raw_data)
            VALUES (:id, :username, :name, :email, :password, :role, :active, :memoji, :raw_data)");
        foreach ($defaults as $u) {
            $safeRaw = $u;
            unset($safeRaw['password']);
            $stmt->execute([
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
    }
}
