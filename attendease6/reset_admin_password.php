
<?php

require_once __DIR__ . '/db.php';

// Allow this temporary reset script only from the local computer.
$allowedIPs = ['127.0.0.1', '::1'];

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowedIPs, true)) {
    http_response_code(403);
    exit('Access denied.');
}

$email = 'admin@example.edu';
$newPassword = 'AttendEase_Admin#2026';

try {
    $pdo = db();

    // Find the administrator account.
    $stmt = $pdo->prepare(
        "SELECT id FROM users
         WHERE email = ? AND role = 'admin'
         LIMIT 1"
    );

    $stmt->execute([$email]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin) {
        exit('ERROR: Administrator account not found.');
    }

    // Generate a secure password hash.
    $hash = password_hash($newPassword, PASSWORD_DEFAULT);

    if ($hash === false) {
        exit('ERROR: Password hashing failed.');
    }

    // Update the administrator password.
    $update = $pdo->prepare(
        "UPDATE users
         SET password_hash = ?,
             auth_version = auth_version + 1
         WHERE id = ? AND role = 'admin'"
    );

    $update->execute([$hash, $admin['id']]);

    // Verify the saved password.
    $check = $pdo->prepare(
        "SELECT password_hash
         FROM users
         WHERE id = ?"
    );

    $check->execute([$admin['id']]);
    $savedHash = $check->fetchColumn();

    if (!$savedHash || !password_verify($newPassword, $savedHash)) {
        exit('ERROR: Password verification failed.');
    }

    // Clear failed login attempts for this administrator.
    $clear = $pdo->prepare(
        "DELETE FROM login_attempts WHERE email = ?"
    );

    $clear->execute([$email]);

    echo '<h2 style="color:green;">PASSWORD RESET SUCCESSFUL!</h2>';
    echo '<p>Administrator account: ' . htmlspecialchars($email) . '</p>';
    echo '<p>Saved password hash verified successfully.</p>';
    echo '<p>You can now sign in using your new temporary password.</p>';

} catch (Throwable $error) {
    echo '<strong>ERROR:</strong> ';
    echo htmlspecialchars($error->getMessage());
}
