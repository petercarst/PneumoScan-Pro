<?php
// test_db.php
error_reporting(E_ALL);
ini_set('display_errors', 1);

define('DB_HOST', 'localhost');
define('DB_NAME', 'pneumoscan_db');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_PORT', '3306');

try {
    $pdo = new PDO(
        "mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME.";charset=utf8mb4",
        DB_USER, 
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    echo "<h2 style='color:green'>Database Connection SUCCESSFUL!</h2>";
    
    // Check if users table has data
    $count = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    echo "<p>Total users in database: <strong>$count</strong></p>";

} catch (PDOException $e) {
    echo "<h2 style='color:red'>❌ Database Connection FAILED</h2>";
    echo "<pre>" . $e->getMessage() . "</pre>";
}
?>