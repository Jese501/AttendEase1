
<?php

$dbFile = __DIR__ . '/db.php';

echo '<h3>AttendEase Database Diagnostic</h3>';

echo 'Test file location: ' . htmlspecialchars(__FILE__) . '<br>';
echo 'Database file location: ' . htmlspecialchars($dbFile) . '<br>';

if (!file_exists($dbFile)) {
    exit('<strong>ERROR: db.php FILE NOT FOUND.</strong>');
}

require_once $dbFile;

if (!function_exists('db')) {
    echo '<strong>ERROR: The db() function was not loaded.</strong><br>';
    echo 'Please check the actual contents of db.php.';
    exit;
}

echo '<p style="color:green;">SUCCESS: db() FUNCTION FOUND.</p>';

try {
    $pdo = db();

    echo '<p style="color:green;">SUCCESS: DATABASE CONNECTION WORKING.</p>';

    $stmt = $pdo->prepare(
        'SELECT id, email, password_hash, role, is_active
         FROM users
         WHERE email = ?
         LIMIT 1'
    );

    $stmt->execute(['admin@example.edu']);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        exit('RESULT: ADMIN ACCOUNT NOT FOUND.');
    }

    echo 'Email: ' . htmlspecialchars($user['email']) . '<br>';
    echo 'Role: ' . htmlspecialchars($user['role']) . '<br>';
    echo 'Active: ' . htmlspecialchars((string)$user['is_active']) . '<br>';

    if ((int)$user['is_active'] !== 1) {
        exit('RESULT: ACCOUNT IS INACTIVE.');
    }

    if (password_verify('CampusAdmin2026', $user['password_hash'])) {
        echo '<h2 style="color:green;">PASSWORD MATCHES</h2>';
    } else {
        echo '<h2 style="color:red;">PASSWORD DOES NOT MATCH</h2>';
    }

} catch (Throwable $error) {
    echo '<strong>DATABASE ERROR:</strong> ';
    echo htmlspecialchars($error->getMessage());
}
