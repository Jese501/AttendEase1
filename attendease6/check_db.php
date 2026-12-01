
<?php

require_once __DIR__ . '/db.php';

echo "<h2>AttendEase Database Test</h2>";

if (!function_exists('db')) {
    exit("ERROR: db() FUNCTION NOT FOUND");
}

echo "SUCCESS: db() FUNCTION FOUND<br>";

try {
    $pdo = db();

    echo "SUCCESS: DATABASE CONNECTION WORKING<br>";

    echo "Database: " . htmlspecialchars(
        $pdo->query("SELECT DATABASE()")->fetchColumn()
    );

} catch (Throwable $error) {
    echo "DATABASE ERROR: " . htmlspecialchars($error->getMessage());
}
