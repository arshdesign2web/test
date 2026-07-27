<?php
/**
 * Database Connection Handler
 * 
 * Provides a secure, reusable database connection for all PHP scripts.
 * Uses PDO with prepared statements to prevent SQL injection.
 */

// Prevent direct access if needed (uncomment for extra security)
// define('APP_ROOT', dirname(__DIR__));
// if (!defined('APP_ROOT')) { exit('Direct access not allowed'); }

/**
 * Get database configuration from config.ini
 */
function getDbConfig() {
    $configPath = __DIR__ . '/config.ini';
    
    if (!file_exists($configPath)) {
        die("Configuration file not found: {$configPath}");
    }
    
    $config = parse_ini_file($configPath);
    
    return [
        'host' => $config['host'] ?? 'localhost',
        'port' => $config['port'] ?? 3306,
        'dbname' => $config['dbname'] ?? 'deal_tracker',
        'user' => $config['user'] ?? 'root',
        'password' => $config['password'] ?? ''
    ];
}

/**
 * Create and return a PDO database connection
 * 
 * @return PDO Database connection
 * @throws PDOException If connection fails
 */
function getDbConnection() {
    static $pdo = null;
    
    if ($pdo === null) {
        $config = getDbConfig();
        
        $dsn = sprintf(
            "mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4",
            $config['host'],
            $config['port'],
            $config['dbname']
        );
        
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
        ];
        
        try {
            $pdo = new PDO($dsn, $config['user'], $config['password'], $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            die("Database connection failed. Please check your configuration.");
        }
    }
    
    return $pdo;
}

/**
 * Execute a prepared statement safely
 * 
 * @param string $sql SQL query with placeholders
 * @param array $params Parameters to bind
 * @return PDOStatement Executed statement
 */
function dbQuery($sql, $params = []) {
    $pdo = getDbConnection();
    
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        error_log("Database query failed: " . $e->getMessage());
        error_log("SQL: " . $sql);
        throw $e;
    }
}

/**
 * Fetch a single row
 * 
 * @param string $sql SQL query
 * @param array $params Parameters
 * @return array|null Single row or null if not found
 */
function dbFetchOne($sql, $params = []) {
    $stmt = dbQuery($sql, $params);
    $result = $stmt->fetch();
    return $result ?: null;
}

/**
 * Fetch all rows
 * 
 * @param string $sql SQL query
 * @param array $params Parameters
 * @return array All rows
 */
function dbFetchAll($sql, $params = []) {
    $stmt = dbQuery($sql, $params);
    return $stmt->fetchAll();
}

/**
 * Get last inserted ID
 * 
 * @return int Last insert ID
 */
function dbLastInsertId() {
    return getDbConnection()->lastInsertId();
}

/**
 * Begin a transaction
 */
function dbBeginTransaction() {
    getDbConnection()->beginTransaction();
}

/**
 * Commit a transaction
 */
function dbCommit() {
    getDbConnection()->commit();
}

/**
 * Rollback a transaction
 */
function dbRollback() {
    getDbConnection()->rollBack();
}

/**
 * Escape HTML output to prevent XSS
 * 
 * @param string $string String to escape
 * @return string Escaped string
 */
function e($string) {
    return htmlspecialchars($string ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Redirect to another page
 * 
 * @param string $url URL to redirect to
 */
function redirect($url) {
    header("Location: {$url}");
    exit;
}

/**
 * Check if user is authenticated (simple password protection)
 * 
 * @return bool True if authenticated
 */
function isAuthenticated() {
    session_start();
    
    // Simple password check - in production, use proper authentication
    $config = parse_ini_file(__DIR__ . '/config.ini');
    $adminPassword = $config['admin_password'] ?? '';
    
    // Check if password is set in session
    if (isset($_SESSION['authenticated']) && $_SESSION['authenticated'] === true) {
        return true;
    }
    
    // Check if form was submitted
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if (password_verify($_POST['password'], $adminPassword) || 
            $_POST['password'] === $adminPassword) {
            $_SESSION['authenticated'] = true;
            return true;
        }
    }
    
    return false;
}

/**
 * Require authentication, show login form if not authenticated
 */
function requireAuth() {
    if (!isAuthenticated()) {
        // Show login form
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Login - Deal Tracker</title>
            <style>
                body { font-family: Arial, sans-serif; display: flex; justify-content: center; align-items: center; min-height: 100vh; margin: 0; background: #f5f5f5; }
                .login-form { background: white; padding: 2rem; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
                h1 { margin-top: 0; color: #333; }
                input[type="password"] { width: 100%; padding: 10px; margin: 10px 0; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; }
                button { background: #007bff; color: white; border: none; padding: 10px 20px; border-radius: 4px; cursor: pointer; width: 100%; }
                button:hover { background: #0056b3; }
                .error { color: red; margin-bottom: 10px; }
            </style>
        </head>
        <body>
            <div class="login-form">
                <h1>Deal Tracker Admin</h1>
                <?php if (isset($_GET['error'])): ?>
                    <div class="error">Invalid password</div>
                <?php endif; ?>
                <form method="post">
                    <label for="password">Password:</label>
                    <input type="password" id="password" name="password" required autofocus>
                    <button type="submit">Login</button>
                </form>
            </div>
        </body>
        </html>
        <?php
        exit;
    }
}

/**
 * Get configuration value
 * 
 * @param string $key Configuration key
 * @param mixed $default Default value
 * @return mixed Configuration value
 */
function getConfig($key, $default = null) {
    static $config = null;
    
    if ($config === null) {
        $config = parse_ini_file(__DIR__ . '/config.ini');
    }
    
    return $config[$key] ?? $default;
}
